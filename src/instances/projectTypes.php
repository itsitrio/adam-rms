<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/bCMS/projectTypeSettings.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Project Types", "BREADCRUMB" => false];

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_TYPES:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

if (isset($_GET['q'])) $PAGEDATA['search'] = $bCMS->sanitizeString($_GET['q']);
else $PAGEDATA['search'] = null;

$DBLIB->where("projectsTypes_deleted", 0);
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->orderBy("projectsTypes_retired", "ASC");
$DBLIB->orderBy("projectsTypes_name", "ASC");
if (strlen($PAGEDATA['search']) > 0) {
    //Search
    $DBLIB->where("(
		projectsTypes_name LIKE ? OR projectsTypes_description LIKE ?
    )", ['%' . $PAGEDATA['search'] . '%', '%' . $PAGEDATA['search'] . '%']);
}
$PAGEDATA['types'] = $DBLIB->get("projectsTypes",null,["projectsTypes.*", "(SELECT COUNT(*) FROM projects WHERE projects.projectsTypes_id=projectsTypes.projectsTypes_id AND projects.projects_deleted=0) AS count"]);
foreach ($PAGEDATA['types'] as &$type) {
    $type['on'] = $type['off'] = [];
    foreach (projectTypeFeatures($type) as $feature => $on) $type[$on ? 'on' : 'off'][] = PROJECT_TYPE_FEATURES[$feature]['name'];
}
unset($type);
$PAGEDATA['startersMissing'] = projectTypeStartersMissing($AUTH->data['instance']['instances_id']);

echo $TWIG->render('instances/projectTypes.twig', $PAGEDATA);
