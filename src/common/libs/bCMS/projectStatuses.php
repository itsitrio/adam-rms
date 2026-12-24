<?php
/**
 * Project statuses: the status new projects start in, and what the settings pages and their endpoints save.
 * The stages of the sales pipeline are PROJECT_PIPELINE_STAGES in head.php.
 */
require_once __DIR__ . '/projectTypeSettings.php';

/**
 * A status can have sub-statuses (projectsStatuses_parent), one level deep. It is then a heading: projects sit on one of
 * its sub-statuses and never on it, and its own stage, colors and switches aren't used. PROJECT_STATUS_IS_HEADING in
 * head.php finds one, and PROJECT_STATUS_FULL_NAME there is how a sub-status is shown on projects.
 */

/** The background colors offered on a status's settings page, name => #rrggbb. Any other can be picked too */
const PROJECT_STATUS_COLORS = ["Light gray" => "#f5f5f5"] + PROJECT_TYPE_COLORS;

/** What each stage of the pipeline is for: the color of its dot and a short hint for the list, and what it does to a project for the edit page */
const PROJECT_STATUS_STAGE_HELP = [
    "LEAD" => ["dot" => "#64748b", "hint" => "Possible work, not quoted yet", "explanation" => "Projects count in the pipeline as leads, not as revenue."],
    "OPPORTUNITY" => ["dot" => "#ca8a04", "hint" => "Quoted, waiting for an answer", "explanation" => "Projects count in the pipeline as opportunities, not as revenue."],
    "WON" => ["dot" => "#16a34a", "hint" => "Confirmed work, from booking to close", "explanation" => "Projects count as revenue in receivables and reports."],
    "LOST" => ["dot" => "#dc2626", "hint" => "Work that went elsewhere", "explanation" => "Projects never count as revenue or pipeline, and their crew's hours don't count toward weekly overtime."],
    "CANCELLED" => ["dot" => "#7c3aed", "hint" => "Work that was called off", "explanation" => "Projects never count as revenue or pipeline, and their crew's hours don't count toward weekly overtime."],
];

/** The text color, black or white, that is easier to read on a #rrggbb background (by WCAG contrast). projectStatusEdit.twig works it out the same way */
function projectStatusTextColor(string $background): string
{
    $light = 0;
    foreach ([1 => 0.2126, 3 => 0.7152, 5 => 0.0722] as $offset => $weight) {
        $channel = hexdec(substr($background, $offset, 2)) / 255;
        $light += $weight * ($channel <= 0.04045 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4);
    }
    return (($light + 0.05) / 0.05 >= 1.05 / ($light + 0.05)) ? "#000000" : "#ffffff";
}

/** The status a business's new projects start in: its default, or else the first that isn't retired or a heading. Null if it has none */
function projectStatusDefault(int $instanceId): ?int
{
    global $DBLIB;
    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("projectsStatuses_deleted", 0);
    $DBLIB->where("projectsStatuses_retired", 0);
    $DBLIB->where("NOT " . PROJECT_STATUS_IS_HEADING);
    $DBLIB->orderBy("projectsStatuses_default", "DESC");
    $DBLIB->orderBy("projectsStatuses_rank", "ASC");
    $DBLIB->orderBy("projectsStatuses_id", "ASC");
    return $DBLIB->getValue("projectsStatuses", "projectsStatuses_id") ?: null;
}

/** New projects start in only one status: stops the business's others being it */
function projectStatusOnlyDefault(int $instanceId, int $statusId): void
{
    global $DBLIB;
    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("projectsStatuses_id", $statusId, "!=");
    $DBLIB->where("projectsStatuses_default", 1);
    $DBLIB->update("projectsStatuses", ["projectsStatuses_default" => 0]);
}

/** How many projects have a status */
function projectStatusProjects(int $statusId): int
{
    global $DBLIB;
    $DBLIB->where("projectsStatuses_id", $statusId);
    $DBLIB->where("projects_deleted", 0);
    return (int) $DBLIB->getValue("projects", "COUNT(*)");
}

/** Whether a status has sub-statuses, so is only a heading for them */
function projectStatusIsHeading(int $statusId): bool
{
    global $DBLIB;
    $DBLIB->where("projectsStatuses_parent", $statusId);
    $DBLIB->where("projectsStatuses_deleted", 0);
    return $DBLIB->getValue("projectsStatuses", "COUNT(*)") > 0;
}

/** Why a status can't be given sub-statuses, or null if it can */
function projectStatusParentRefused(array $parent): ?string
{
    if ($parent['projectsStatuses_parent'] !== null) return "A sub-status can't have sub-statuses of its own";
    if (projectStatusIsHeading($parent['projectsStatuses_id'])) return null;
    if ($parent['projectsStatuses_retired'] == 1) return "A retired status can't have sub-statuses";
    $projects = projectStatusProjects($parent['projectsStatuses_id']);
    if ($projects > 0) return $projects . ($projects == 1 ? " project is" : " projects are") . " on the status you want to put this one under, and a status with sub-statuses can't have projects of its own. Move " . ($projects == 1 ? "it" : "them") . " to another status first";
    if (projectStatusDefault($parent['instances_id']) === $parent['projectsStatuses_id']) return "New projects start in the status you want to put this one under. Choose another for them to start in first";
    if (count(projectStatusStartedBy($parent['instances_id'], $parent['projectsStatuses_id'])) > 0) return "A project type starts its projects in the status you want to put this one under. Change where that type starts first";
    return null;
}

/** The names of the project types that start their projects in a status */
function projectStatusStartedBy(int $instanceId, int $statusId): array
{
    global $DBLIB;
    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("projectsTypes_deleted", 0);
    $DBLIB->where("projectsTypes_startStatus", $statusId);
    $DBLIB->orderBy("projectsTypes_name", "ASC");
    return array_column($DBLIB->get("projectsTypes", null, ["projectsTypes_name"]) ?: [], "projectsTypes_name");
}

/**
 * The projectsStatuses columns to save from what was posted, or a message saying what's wrong with it. Anything that
 * isn't a setting of the status (its business, its deleted flag, a column that doesn't exist) is left out, as is a
 * text color: that follows from the background.
 * $status is the status being edited, or null for a new one.
 */
function projectStatusFieldsToSave(array $posted, int $instanceId, ?array $status = null): array|string
{
    global $DBLIB;
    foreach ($posted as $value) if ($value !== null and !is_scalar($value)) return "That project status couldn't be read";
    $fields = [];

    if (array_key_exists("projectsStatuses_name", $posted) or $status === null) {
        $fields['projectsStatuses_name'] = trim($posted['projectsStatuses_name'] ?? "");
        if ($fields['projectsStatuses_name'] === "") return "Enter a name for the project status";
        if (mb_strlen($fields['projectsStatuses_name']) > 200) return "The name can't be longer than 200 characters";
    }
    if (array_key_exists("projectsStatuses_description", $posted) or $status === null) {
        $fields['projectsStatuses_description'] = trim($posted['projectsStatuses_description'] ?? "");
        if (mb_strlen($fields['projectsStatuses_description']) > 9000) return "The description can't be longer than 9000 characters";
    }
    if (array_key_exists("projectsStatuses_fontAwesome", $posted)) {
        $fields['projectsStatuses_fontAwesome'] = trim($posted['projectsStatuses_fontAwesome'] ?? "") ?: null;
        if ($fields['projectsStatuses_fontAwesome'] !== null and !preg_match('/^[a-z0-9 -]{1,100}$/iD', $fields['projectsStatuses_fontAwesome'])) return "Choose an icon from the list";
    }
    if (array_key_exists("projectsStatuses_backgroundColour", $posted) or $status === null) {
        $fields['projectsStatuses_backgroundColour'] = strtolower($posted['projectsStatuses_backgroundColour'] ?? PROJECT_STATUS_COLORS["Light gray"]);
        if (!preg_match('/^#[0-9a-f]{6}$/D', $fields['projectsStatuses_backgroundColour'])) return "Choose a color";
        $fields['projectsStatuses_foregroundColour'] = projectStatusTextColor($fields['projectsStatuses_backgroundColour']);
    }
    if (array_key_exists("projectsStatuses_pipelineStage", $posted)) {
        $fields['projectsStatuses_pipelineStage'] = (string) $posted['projectsStatuses_pipelineStage'];
        if (!array_key_exists($fields['projectsStatuses_pipelineStage'], PROJECT_PIPELINE_STAGES)) return "Unknown pipeline stage";
    }
    if (array_key_exists("projectsStatuses_rank", $posted)) {
        if (!preg_match('/^\d{1,6}$/D', (string) $posted['projectsStatuses_rank'])) return "The status's place in the list must be a number";
        $fields['projectsStatuses_rank'] = (int) $posted['projectsStatuses_rank'];
    }
    foreach (["projectsStatuses_assetsReleased", "projectsStatuses_default", "projectsStatuses_retired"] as $switch) {
        if (array_key_exists($switch, $posted)) $fields[$switch] = in_array($posted[$switch], [1, "1", true, "true", "on"], true) ? 1 : 0;
    }

    $isHeading = ($status !== null and projectStatusIsHeading($status['projectsStatuses_id']));
    if (array_key_exists("projectsStatuses_parent", $posted)) {
        $fields['projectsStatuses_parent'] = null;
        if (!in_array($posted['projectsStatuses_parent'], [null, "", "0", 0], true)) {
            if ($isHeading) return "This status has sub-statuses, so it can't be a sub-status itself";
            $DBLIB->where("instances_id", $instanceId);
            $DBLIB->where("projectsStatuses_deleted", 0);
            $DBLIB->where("projectsStatuses_id", intval($posted['projectsStatuses_parent']));
            $parent = $DBLIB->getOne("projectsStatuses");
            if (!$parent) return "The status to put this one under wasn't found";
            if ($status !== null and $parent['projectsStatuses_id'] == $status['projectsStatuses_id']) return "A status can't be a sub-status of itself";
            $refused = $parent['projectsStatuses_id'] == ($status['projectsStatuses_parent'] ?? null) ? null : projectStatusParentRefused($parent);
            if ($refused) return $refused;
            $fields['projectsStatuses_parent'] = $parent['projectsStatuses_id'];
        }
    }
    if ($isHeading) {
        if (($fields['projectsStatuses_default'] ?? 0) == 1) return "New projects can't start in a status that has sub-statuses. Choose one of those";
        if (($fields['projectsStatuses_retired'] ?? 0) == 1) return "A status that has sub-statuses can't be retired. Retire those instead";
        return $fields;
    }

    $default = projectStatusDefault($instanceId);
    $isDefault = ($status !== null and $default === $status['projectsStatuses_id']);
    if (($fields['projectsStatuses_retired'] ?? $status['projectsStatuses_retired'] ?? 0) == 1) {
        if (($fields['projectsStatuses_default'] ?? 0) == 1) return "New projects can't start in a retired status";
        if ($isDefault) return "New projects start in this status. Choose another for them to start in before retiring it";
        if ($default === null) return "New projects need a status to start in, so the only one can't be retired";
        $fields['projectsStatuses_default'] = 0;
    } elseif ($isDefault and ($fields['projectsStatuses_default'] ?? 1) == 0) {
        return "New projects need a status to start in. Turn this on for another status instead";
    } elseif ($default === null) $fields['projectsStatuses_default'] = 1; //The business's only status that isn't retired
    return $fields;
}

/** Whether an edit asks for the status to be deleted */
function projectStatusDeletePosted(array $posted): bool
{
    return in_array($posted['projectsStatuses_deleted'] ?? null, [1, "1", true, "true", "on"], true);
}

/** Why a status can't be deleted, or null if it can */
function projectStatusDeleteRefused(array $status): ?string
{
    if (projectStatusIsHeading($status['projectsStatuses_id'])) return "This status has sub-statuses. Move or delete those first";
    $projects = projectStatusProjects($status['projectsStatuses_id']);
    if ($projects > 0) return "This status is used by " . $projects . ($projects == 1 ? " project" : " projects") . ", so it can't be deleted. Retire it instead";
    if (count(projectStatusStartedBy($status['instances_id'], $status['projectsStatuses_id'])) > 0) return "A project type starts its projects in this status. Change where that type starts before deleting it";
    if (projectStatusDefault($status['instances_id']) === $status['projectsStatuses_id']) return "New projects start in this status. Choose another for them to start in before deleting it";
    return null;
}

/**
 * Numbers a business's statuses from 0 in the order they're shown in: each in the order of its rank, with a heading's
 * sub-statuses straight after it. Everything else sorts by rank alone, so call this after a change to a rank or a parent
 */
function projectStatusRenumber(int $instanceId): void
{
    global $DBLIB;
    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("projectsStatuses_deleted", 0);
    $DBLIB->orderBy("projectsStatuses_rank", "ASC");
    $DBLIB->orderBy("projectsStatuses_id", "ASC");
    $statuses = $DBLIB->get("projectsStatuses", null, ["projectsStatuses_id", "projectsStatuses_rank", "projectsStatuses_parent"]) ?: [];
    $rank = 0;
    foreach ($statuses as $top) {
        if ($top['projectsStatuses_parent'] !== null) continue;
        foreach ([$top, ...array_filter($statuses, fn($status) => $status['projectsStatuses_parent'] === $top['projectsStatuses_id'])] as $status) {
            if ($status['projectsStatuses_rank'] !== $rank) {
                $DBLIB->where("projectsStatuses_id", $status['projectsStatuses_id']);
                $DBLIB->update("projectsStatuses", ["projectsStatuses_rank" => $rank]);
            }
            $rank++;
        }
    }
}

/**
 * What stops the projects with a status holding their assets, once it no longer releases them: each assignment that
 * needs more units than are left after everything else booked on its project's dates, including the status's other
 * projects. Call it after saving the change, in a transaction with assetBookingsLock(), and undo that if there are any.
 */
function projectStatusHoldClashes(array $status): array
{
    global $DBLIB;
    $DBLIB->where("projects.projectsStatuses_id", $status['projectsStatuses_id']);
    $DBLIB->where("projects.projects_deleted", 0);
    $DBLIB->where("projects.projects_dates_deliver_start IS NOT NULL AND projects.projects_dates_deliver_end IS NOT NULL");
    $DBLIB->where("assetsAssignments.assetsAssignments_deleted", 0);
    $DBLIB->join("projects", "assetsAssignments.projects_id=projects.projects_id", "INNER");
    $DBLIB->join("assets", "assetsAssignments.assets_id=assets.assets_id", "INNER");
    $DBLIB->join("assetTypes", "assets.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
    $DBLIB->orderBy("projects.projects_dates_deliver_start", "ASC");
    $DBLIB->orderBy("assetsAssignments.assetsAssignments_id", "ASC");
    $assignments = $DBLIB->get("assetsAssignments", null, ["assetsAssignments.assetsAssignments_id", "assetsAssignments.assetsAssignments_quantity", "assets.assets_id", "assets.assets_quantity", "assets.assets_tag", "assetTypes.assetTypes_name", "projects.projects_id", "projects.projects_name", "projects.projects_dates_deliver_start", "projects.projects_dates_deliver_end"]) ?: [];
    $clashes = [];
    foreach ($assignments as $assignment) {
        //The same check as changeStatus.php makes when a project moves out of a status that releases assets
        $availability = assetAvailableQuantity($assignment, $assignment['projects_dates_deliver_start'], $assignment['projects_dates_deliver_end'], null, $assignment['assetsAssignments_id'], false);
        if ($availability['available'] >= max(1, (int) $assignment['assetsAssignments_quantity'])) continue;
        $others = array_values(array_unique(array_column($availability['assignments'], "projects_id")));
        $names = [];
        if (count($others) > 0) {
            //A project of another business the asset is shared with isn't named
            $DBLIB->where("projects_id", $others, "IN");
            $DBLIB->where("instances_id", $status['instances_id']);
            $names = array_column($DBLIB->get("projects", null, ["projects_name"]) ?: [], "projects_name");
            if (count($names) < count($others)) $names[] = "a project in another business";
        }
        $clashes[] = [
            "projects_id" => $assignment['projects_id'], "projects_name" => $assignment['projects_name'],
            "assets_id" => $assignment['assets_id'], "assets_tag" => $assignment['assets_tag'], "assetTypes_name" => $assignment['assetTypes_name'],
            "bookedOn" => $names,
        ];
    }
    return $clashes;
}

/** "Returned / Invoiced" as ["Returned", "Invoiced"], or null for a name that isn't like that. "A/V prep" isn't: there has to be a space by the slash */
function projectStatusSplitName(string $name): ?array
{
    return preg_match('~^(.*?\S)(?:\s+/\s*|/\s+)(\S.*)$~us', trim($name), $parts) ? [$parts[1], $parts[2]] : null;
}

/**
 * Statuses named as if they were sub-statuses: "X / something" for two or more with the same X.
 * Returns lowercase X => ["name" => X, "statuses" => [...rows, each with "newName"]]
 */
function projectStatusGroupable(int $instanceId): array
{
    global $DBLIB;
    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("projectsStatuses_deleted", 0);
    $DBLIB->where("projectsStatuses_parent", null, "IS");
    $DBLIB->where("NOT " . PROJECT_STATUS_IS_HEADING);
    $DBLIB->orderBy("projectsStatuses_rank", "ASC");
    $DBLIB->orderBy("projectsStatuses_id", "ASC");
    $groups = [];
    foreach ($DBLIB->get("projectsStatuses") ?: [] as $status) {
        $name = projectStatusSplitName($status['projectsStatuses_name']);
        if ($name === null) continue;
        $key = mb_strtolower($name[0]);
        $groups[$key]['name'] ??= $name[0];
        $groups[$key]['statuses'][] = $status + ["newName" => $name[1]];
    }
    return array_filter($groups, fn($group) => count($group['statuses']) > 1);
}
