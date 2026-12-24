<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/bCMS/projectStatuses.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Project Statuses", "BREADCRUMB" => false];

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_STATUSES:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->orderBy("projectsStatuses_rank", "ASC");
$DBLIB->orderBy("projectsStatuses_id", "ASC");
$statuses = $DBLIB->get("projectsStatuses", null, ["projectsStatuses.*", PROJECT_STATUS_FULL_NAME, "(SELECT COUNT(*) FROM projects WHERE projects.projectsStatuses_id=projectsStatuses.projectsStatuses_id AND projects.projects_deleted=0) AS count"]);

$PAGEDATA['statuses'] = []; //Those that stand on their own, and headings with their "subStatuses"
$PAGEDATA['deletedStatuses'] = []; //Deleted while projects still had them, which isn't allowed any more
foreach ($statuses as $status) {
    if ($status['projectsStatuses_deleted'] == 1) {
        if ($status['count'] > 0) $PAGEDATA['deletedStatuses'][] = $status;
    } elseif ($status['projectsStatuses_parent'] === null) $PAGEDATA['statuses'][$status['projectsStatuses_id']] = $status + ["subStatuses" => []];
}
foreach ($statuses as $status) {
    if ($status['projectsStatuses_deleted'] == 0 and $status['projectsStatuses_parent'] !== null) $PAGEDATA['statuses'][$status['projectsStatuses_parent']]['subStatuses'][] = $status;
}

$PAGEDATA['stages'] = [];
foreach (PROJECT_PIPELINE_STAGES as $stage => $name) $PAGEDATA['stages'][$stage] = ["name" => $name, "count" => 0] + PROJECT_STATUS_STAGE_HELP[$stage];
foreach ($PAGEDATA['statuses'] as &$status) {
    foreach ($status['subStatuses'] ?: [$status] as $real) if ($real['projectsStatuses_retired'] == 0) $PAGEDATA['stages'][$real['projectsStatuses_pipelineStage']]['count']++;
    if ($status['subStatuses']) $status['count'] = array_sum(array_column($status['subStatuses'], "count"));
}
unset($status);
$PAGEDATA['defaultStatus'] = projectStatusDefault($AUTH->data['instance']['instances_id']);
$PAGEDATA['groupable'] = projectStatusGroupable($AUTH->data['instance']['instances_id']);

echo $TWIG->render('instances/projectStatuses.twig', $PAGEDATA);
