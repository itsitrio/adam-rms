<?php
/**
 * What a project's call sheet lists: its crew by day, and who to contact. Never any money.
 *
 * Someone is listed under the day they start. If they work for more than a day they are listed under each day they are
 * there. Crew without a start time come last, under no day.
 *
 * @param array $project $PAGEDATA['project'] of api/projects/data.php, with its crewAssignments
 * @param array $options days (a list of Y-m-d, and "none" for those without a time; every one if left out), phones and vacancies (whether to list them)
 * @return array days: [{date: Y-m-d or null, crew: [{role, name (null if nobody is doing it yet), phone, comment, start, end}]}], hasPhones, contacts: [{title, name, lines}]
 */
function callSheet(array $project, array $options): array
{
    global $DBLIB, $AUTH;
    $chosen = is_array($options['days'] ?? null) ? $options['days'] : null;
    $phones = !empty($options['phones']) ? callSheetPhones((int) $project['projects_id']) : [];
    $sheet = ["days" => [], "hasPhones" => !empty($options['phones']), "contacts" => []];
    foreach (callSheetDays($project['crewAssignments']) as $day => $crew) {
        if ($chosen !== null and !in_array((string) $day, $chosen, true)) continue;
        $rows = [];
        foreach ($crew as $assignment) {
            $name = callSheetPerson($assignment);
            if ($name === null and empty($options['vacancies'])) continue;
            $rows[] = [
                "role" => $assignment['crewAssignments_role'], "name" => $name, "phone" => $phones[$assignment['users_userid']] ?? "", "comment" => $assignment['crewAssignments_comment'],
                "start" => $assignment['crewAssignments_start'], "end" => $assignment['crewAssignments_end'],
            ];
        }
        if ($rows) $sheet['days'][] = ["date" => $day === "none" ? null : $day, "crew" => $rows];
    }

    if ($project['projects_manager_name'] ?? null) $sheet['contacts'][] = ["title" => "accountManager", "name" => $project['projects_manager_name'], "lines" => [$project['projects_manager_email'] ?? ""]];
    $client = ($project['projectsTypes_config_client'] == 1 and $project['clients_id']) ? $project['clients_id'] : null;
    if ($client) $sheet['contacts'][] = ["title" => "client", "name" => $project['clients_name'], "lines" => [$project['clients_phone'] ?? "", $project['clients_email'] ?? ""]];
    //A venue has no contact of its own, but can belong to a client that does
    if ($project['projectsTypes_config_venue'] == 1 and $project['locations_id']) {
        $venue = $DBLIB->rawQueryOne("SELECT clients.clients_id, clients_name, clients_phone, clients_email FROM locations JOIN clients ON clients.clients_id = locations.clients_id WHERE locations_id = ? AND locations.instances_id = ? AND clients.instances_id = locations.instances_id AND clients_deleted = 0", [$project['locations_id'], $AUTH->data['instance']['instances_id']]);
        if ($venue and $venue['clients_id'] != $client) $sheet['contacts'][] = ["title" => "venue", "name" => $venue['clients_name'], "lines" => [$venue['clients_phone'], $venue['clients_email']]];
    }
    return $sheet;
}

/** Crew assignments by the days they are listed under (Y-m-d, then "none"), each day in the order they start */
function callSheetDays(array $assignments): array
{
    $days = [];
    foreach ($assignments as $assignment) {
        if (!$assignment['crewAssignments_start']) {
            $days["none"][] = $assignment;
            continue;
        }
        $start = new DateTime($assignment['crewAssignments_start']);
        $day = $start->format("Y-m-d");
        $days[$day][] = $assignment;
        if (!$assignment['crewAssignments_end']) continue;
        //A shift that finishes after midnight is still one day's work. A year is more than anyone works without a break
        $end = new DateTime($assignment['crewAssignments_end']);
        if ($end->getTimestamp() - $start->getTimestamp() <= 86400) continue;
        for ($next = (clone $start)->setTime(0, 0)->modify("+1 day"), $count = 0; $next < $end and $count < 366; $next->modify("+1 day"), $count++) $days[$next->format("Y-m-d")][] = $assignment;
    }
    ksort($days); //"none" is after every date
    foreach ($days as $day => $crew) usort($days[$day], fn($a, $b) => [$a['crewAssignments_start'], $a['crewAssignments_rank'], $a['crewAssignments_id']] <=> [$b['crewAssignments_start'], $b['crewAssignments_rank'], $b['crewAssignments_id']]);
    return $days;
}

/** Who is doing an assignment, or null if nobody is yet */
function callSheetPerson(array $assignment): ?string
{
    $name = trim($assignment['users_name1'] !== null ? $assignment['users_name1'] . " " . $assignment['users_name2'] : (string) $assignment['crewAssignments_personName']);
    return $name === "" ? null : $name;
}

/** The phone numbers known for a project's crew, by user: those given when applying for one of its roles, as users have none of their own */
function callSheetPhones(int $projectId): array
{
    global $DBLIB;
    $DBLIB->join("projectsVacantRoles", "projectsVacantRoles.projectsVacantRoles_id = projectsVacantRolesApplications.projectsVacantRoles_id");
    $DBLIB->where("projects_id", $projectId);
    $DBLIB->where("projectsVacantRolesApplications_deleted", 0);
    $DBLIB->where("projectsVacantRolesApplications_withdrawn", 0);
    $DBLIB->where("projectsVacantRolesApplications_status", 1);
    $DBLIB->orderBy("projectsVacantRolesApplications_id", "ASC");
    return array_column($DBLIB->get("projectsVacantRolesApplications", null, ["projectsVacantRolesApplications.users_userid", "projectsVacantRolesApplications_phone"]) ?: [], "projectsVacantRolesApplications_phone", "users_userid");
}
