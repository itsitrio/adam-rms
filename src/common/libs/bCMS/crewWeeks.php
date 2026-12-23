<?php
require_once __DIR__ . '/crewPricing.php';
require_once __DIR__ . '/purchaseOrderSources.php';

/**
 * Weekly overtime: how many of each hourly crew assignment's hours fall past its weekly threshold, given the same
 * person's other assignments that week, on any of the business's projects.
 *
 * The answer is saved on each assignment (crewAssignments_weeklyOvertime), for crewBreakdown() to use. So whatever changes
 * a person's week has to work it out again for all of them, with crewWeeksSync() inside the same transaction as the
 * change, or with crewProjectsRecalculate() after a change to whole projects.
 *
 * How hours are counted:
 *  - The same person is the same user, or for names that were typed in, the same name whatever its case and the spaces
 *    around it. A typed name is never taken to be a user.
 *  - An assignment is in the week its start is in, all of it. Weeks start at midnight on the business's chosen day. One
 *    without a start isn't in any week, so it isn't counted and has no weekly overtime.
 *  - Only hourly assignments count, with or without a cost or price, on projects that aren't deleted, lost or cancelled
 *    (by their status's pipeline stage, as in the crew report).
 *  - They're taken in the order they start, then in the order they were added. Each adds its regular hours: not those paid
 *    as daily overtime or double time, and not hours added to reach a minimum call.
 *  - Regular hours past the threshold in the assignment's own saved rules are its weekly overtime. If two assignments in a
 *    week have different rules, each is judged by its own.
 *  - It's done once with the hours quoted, and again with the hours really worked where those have been recorded
 *    (crewAssignments_actualQuantity). What a client pays goes by the first, so it never moves because of the second.
 *    Where they differ the second is saved as crewAssignments_actualWeeklyOvertime, which the cost goes by.
 */

/**
 * Starts a transaction that changes crew, once any other in the business has finished: two people changing the same
 * person's week would otherwise deadlock, or each miss the other's change. End it with crewWeeksCommit(). If the request
 * ends first, the transaction is rolled back and the lock let go. Returns whether it got the lock.
 *
 * It's a named lock and not a lock on the business's row, as each request's log in locks the user's row and then the
 * business's, and saving to the audit log here needs the user's.
 */
function crewWeeksBegin(): bool
{
    global $DBLIB, $AUTH;
    if ($DBLIB->rawQueryOne("SELECT GET_LOCK(CONCAT('crewWeeks:', MD5(DATABASE()), ':', ?), 20) AS locked", [$AUTH->data['instance']['instances_id']])['locked'] != 1) return false;
    $DBLIB->startTransaction();
    return true;
}

/** Saves what has changed since crewWeeksBegin(), or with false undoes it, and lets the next change to crew start. Returns whether it was saved */
function crewWeeksCommit(bool $save = true): bool
{
    global $DBLIB, $AUTH;
    $saved = $save ? $DBLIB->commit() : !$DBLIB->rollback();
    $DBLIB->rawQueryOne("SELECT RELEASE_LOCK(CONCAT('crewWeeks:', MD5(DATABASE()), ':', ?)) AS released", [$AUTH->data['instance']['instances_id']]);
    return $saved;
}

/** Who an assignment is for, to match with their others: "user:12" or "name:sam smith". Null for a vacant role */
function crewWeekPerson($assignment): ?string
{
    if (!empty($assignment['users_userid'])) return "user:" . intval($assignment['users_userid']);
    $name = mb_strtolower(trim((string) ($assignment['crewAssignments_personName'] ?? "")));
    return $name === "" ? null : "name:" . $name;
}

/** The week a date and time is in: [when it starts, when the next one does], or null without a date */
function crewWeekOf($start): ?array
{
    global $AUTH;
    if (!$start) return null;
    $day = new DateTimeImmutable(substr($start, 0, 10));
    $first = $day->modify("-" . ((intval($day->format("w")) - intval($AUTH->data['instance']['instances_config_weekStart']) + 7) % 7) . " days");
    return [$first->format("Y-m-d 00:00:00"), $first->modify("+7 days")->format("Y-m-d 00:00:00")];
}

/** A person's assignments in a week, in the order their hours count. "counted" is whether they do, "regular" is how many, in hundredths, and "regularWorked" is that for the hours really worked */
function crewWeekEntries(string $person, array $week): array
{
    global $DBLIB, $AUTH;
    [$kind, $who] = explode(":", $person, 2);
    $DBLIB->join("projects", "crewAssignments.projects_id=projects.projects_id", "INNER");
    $DBLIB->join("projectsStatuses", "projects.projectsStatuses_id=projectsStatuses.projectsStatuses_id", "LEFT");
    $DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects.projects_deleted", 0);
    $DBLIB->where("crewAssignments.crewAssignments_deleted", 0);
    $DBLIB->where("crewAssignments.crewAssignments_start", $week[0], ">=");
    $DBLIB->where("crewAssignments.crewAssignments_start", $week[1], "<");
    if ($kind == "user") $DBLIB->where("crewAssignments.users_userid", $who);
    else $DBLIB->where("crewAssignments.users_userid", NULL, "IS");
    $DBLIB->orderBy("crewAssignments.crewAssignments_start", "ASC");
    $DBLIB->orderBy("crewAssignments.crewAssignments_id", "ASC");
    $entries = [];
    foreach ($DBLIB->get("crewAssignments", null, ["crewAssignments.*", "projectsStatuses.projectsStatuses_pipelineStage"]) ?: [] as $entry) {
        if (crewWeekPerson($entry) !== $person) continue; //Names are compared here, as the database would take José and Jose to be the same
        $entry['counted'] = ($entry['crewAssignments_rateUnit'] == "hour" and !in_array($entry['projectsStatuses_pipelineStage'], ["LOST", "CANCELLED"]));
        $entry['regular'] = $entry['counted'] ? crewRegularHundredths($entry['crewAssignments_quantity'], crewRulesDecode($entry['crewAssignments_overtime'])) : 0;
        $entry['regularWorked'] = $entry['counted'] ? crewRegularHundredths(crewCostQuantity($entry), crewRulesDecode($entry['crewAssignments_overtime'])) : 0;
        $entries[] = $entry;
    }
    return $entries;
}

/** The weekly overtime of each of crewWeekEntries(), by assignment ID, in hundredths. $hours is which of their hours to count: "regular" or "regularWorked" */
function crewWeekOvertime(array $entries, string $hours): array
{
    $worked = 0;
    $overtime = [];
    foreach ($entries as $entry) {
        $rules = crewRulesDecode($entry['crewAssignments_overtime']);
        $overtime[$entry['crewAssignments_id']] = isset($rules['weeklyAfter']) ? max(0, min($entry[$hours], $worked + $entry[$hours] - crewHundredths($rules['weeklyAfter']))) : 0;
        $worked += $entry[$hours];
    }
    return $overtime;
}

/**
 * Works out the weekly overtime of everyone's weeks that $changes touch, then brings the Staff lines and running totals of
 * every assignment it changed up to date, on whichever projects they're on, and the lines of purchase orders for them
 * that haven't been issued. Goes between
 * crewWeeksBegin() and crewWeeksCommit().
 *
 * $changes are assignments' rows as they were and as they are now, of which it uses who they're for and when they start.
 * $syncIds are assignments whose lines need updating anyway, and $removedId is one that has been taken off its project.
 * Returns whether it worked.
 */
function crewWeeksSync(array $changes, array $syncIds = [], $removedId = null): bool
{
    global $DBLIB, $AUTH, $bCMS;
    $weeks = [];
    foreach ($changes as $change) {
        $person = crewWeekPerson($change);
        $week = crewWeekOf($change['crewAssignments_start'] ?? null);
        if ($person !== null and $week !== null) $weeks[$week[0] . $person] = [$person, $week];
    }
    if ($removedId !== null) $syncIds[] = $removedId;
    foreach ($weeks as [$person, $week]) {
        $entries = crewWeekEntries($person, $week);
        $quoted = crewWeekOvertime($entries, "regular");
        $worked = crewWeekOvertime($entries, "regularWorked");
        foreach ($entries as $entry) {
            $id = $entry['crewAssignments_id'];
            $actual = $worked[$id] === $quoted[$id] ? null : $worked[$id];
            $update = [];
            if ($quoted[$id] !== crewHundredths($entry[CREW_WEEKLY_FIELD])) $update[CREW_WEEKLY_FIELD] = number_format($quoted[$id] / 100, 2, ".", "");
            if ($actual !== ($entry[CREW_ACTUAL_WEEKLY_FIELD] === null ? null : crewHundredths($entry[CREW_ACTUAL_WEEKLY_FIELD]))) $update[CREW_ACTUAL_WEEKLY_FIELD] = $actual === null ? null : number_format($actual / 100, 2, ".", "");
            if (count($update) == 0) continue;
            $DBLIB->where("crewAssignments_id", $entry['crewAssignments_id']);
            if (!$DBLIB->update("crewAssignments", $update)) return false;
            $bCMS->auditLog("WEEKLY-OVERTIME", "crewAssignments", json_encode($update), $AUTH->data['users_userid'], null, $entry['projects_id'], $entry['crewAssignments_id']);
            $syncIds[] = $entry['crewAssignments_id'];
        }
    }
    if (count($syncIds) < 1) return true;

    //Always in the order of the projects' IDs, so their totals are locked in the same order by everyone
    $DBLIB->where("crewAssignments_id", array_values(array_unique(array_map("intval", $syncIds))), "IN");
    $DBLIB->orderBy("projects_id", "ASC");
    $DBLIB->orderBy("crewAssignments_id", "ASC");
    $projects = [];
    foreach ($DBLIB->get("crewAssignments", null, ["crewAssignments_id", "projects_id"]) as $row) $projects[$row['projects_id']][] = $row['crewAssignments_id'];
    foreach ($projects as $projectId => $ids) {
        $cacher = new projectFinanceCacher($projectId);
        foreach ($ids as $id) if (!crewPaymentSync($id, $cacher, $id == $removedId)) return false;
        if (!$cacher->save()) return false;
    }
    purchaseOrderSourcesSync(array_map(fn($id) => "crew:" . $id, array_merge(...array_values($projects))));
    return true;
}

/** Works out weekly overtime again for everyone on these projects, after they were deleted or their status changed. Returns whether it worked */
function crewProjectsRecalculate(array $projectIds): bool
{
    global $DBLIB, $AUTH;
    if (count($projectIds) < 1) return true;
    if (!crewWeeksBegin()) return false;
    //Most businesses have no weekly overtime, so there's nothing to look through everyone's weeks for
    $DBLIB->join("projects", "crewAssignments.projects_id=projects.projects_id", "INNER");
    $DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("crewAssignments.crewAssignments_overtime", '%"weeklyAfter"%', "LIKE");
    $used = $DBLIB->getOne("crewAssignments", ["crewAssignments.crewAssignments_id"]);
    if ($used) {
        $DBLIB->join("projects", "crewAssignments.projects_id=projects.projects_id", "INNER");
        $DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->where("crewAssignments.projects_id", array_map("intval", array_values($projectIds)), "IN");
        $DBLIB->where("crewAssignments.crewAssignments_deleted", 0);
        $DBLIB->where("crewAssignments.crewAssignments_rateUnit", "hour");
        $crew = $DBLIB->get("crewAssignments", null, ["crewAssignments.users_userid", "crewAssignments.crewAssignments_personName", "crewAssignments.crewAssignments_start"]) ?: [];
        if (!crewWeeksSync($crew)) return crewWeeksCommit(false);
    }
    return crewWeeksCommit();
}
