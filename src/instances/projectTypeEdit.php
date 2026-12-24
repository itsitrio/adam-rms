<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/bCMS/projectTypeSettings.php';
require_once __DIR__ . '/../common/libs/bCMS/projectStatuses.php';

// One project type's settings (?id=), or a new one's
$PAGEDATA['pageConfig'] = ["TITLE" => isset($_GET['id']) ? "Edit Project Type" : "New Project Type", "BREADCRUMB" => false];

if (!$AUTH->instancePermissionCheck(isset($_GET['id']) ? "PROJECTS:PROJECT_TYPES:EDIT" : "PROJECTS:PROJECT_TYPES:CREATE")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['type'] = null;
$PAGEDATA['hiddenData'] = [];
if (isset($_GET['id'])) {
    $DBLIB->where("projectsTypes_deleted", 0);
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projectsTypes_id", $_GET['id']);
    $PAGEDATA['type'] = $DBLIB->getOne("projectsTypes");
    if (!$PAGEDATA['type']) die($TWIG->render('404.twig', $PAGEDATA));
    //What the type's projects would stop showing if a part was turned off
    if (function_exists("projectTypeHiddenData")) $PAGEDATA['hiddenData'] = projectTypeHiddenData($AUTH->data['instance']['instances_id'], $PAGEDATA['type']['projectsTypes_id']);
}

$PAGEDATA['features'] = PROJECT_TYPE_FEATURES;
$PAGEDATA['featureGroups'] = [];
foreach (PROJECT_TYPE_FEATURES as $feature => $details) {
    //What was chosen, whether or not the part it needs is on: the page's script works out the rest
    $PAGEDATA['featureGroups'][$details['group']][$feature] = $details + ["on" => ($PAGEDATA['type'][$details['column']] ?? 1) == 1];
}
$PAGEDATA['colors'] = PROJECT_TYPE_COLORS;
$color = $PAGEDATA['type']['projectsTypes_color'] ?? null;
if ($color and !in_array($color, PROJECT_TYPE_COLORS)) $PAGEDATA['colors']["Current color"] = $color;

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projectsStatuses_deleted", 0);
$DBLIB->where("NOT " . PROJECT_STATUS_IS_HEADING);
$DBLIB->where("(projectsStatuses_retired = 0 OR projectsStatuses_id = ?)", [$PAGEDATA['type']['projectsTypes_startStatus'] ?? 0]);
$DBLIB->orderBy("projectsStatuses_rank", "ASC");
$PAGEDATA['statuses'] = $DBLIB->get("projectsStatuses", null, ["projectsStatuses_id", PROJECT_STATUS_FULL_NAME, "projectsStatuses_retired"]);
$PAGEDATA['defaultStatus'] = array_column($PAGEDATA['statuses'], "projectsStatuses_fullName", "projectsStatuses_id")[projectStatusDefault($AUTH->data['instance']['instances_id'])] ?? null;

echo $TWIG->render('instances/projectTypeEdit.twig', $PAGEDATA);
