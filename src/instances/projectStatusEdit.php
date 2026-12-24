<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/bCMS/projectStatuses.php';

// One project status's settings (?id=), or a new one's
$PAGEDATA['pageConfig'] = ["TITLE" => isset($_GET['id']) ? "Edit Project Status" : "New Project Status", "BREADCRUMB" => false];

if (!$AUTH->instancePermissionCheck(isset($_GET['id']) ? "PROJECTS:PROJECT_STATUSES:EDIT" : "PROJECTS:PROJECT_STATUSES:CREATE")) die($TWIG->render('404.twig', $PAGEDATA));

$default = projectStatusDefault($AUTH->data['instance']['instances_id']);
$PAGEDATA['status'] = null;
$PAGEDATA['projects'] = 0;
$PAGEDATA['isHeading'] = false;
$PAGEDATA['startedBy'] = [];
$PAGEDATA['canDelete'] = false;
$PAGEDATA['isDefault'] = ($default === null); //A business's first status has to be the one projects start in
if (isset($_GET['id'])) {
    $DBLIB->where("projectsStatuses_deleted", 0);
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projectsStatuses_id", $_GET['id']);
    $PAGEDATA['status'] = $DBLIB->getOne("projectsStatuses");
    if (!$PAGEDATA['status']) die($TWIG->render('404.twig', $PAGEDATA));
    $PAGEDATA['projects'] = projectStatusProjects($PAGEDATA['status']['projectsStatuses_id']);
    $PAGEDATA['isHeading'] = projectStatusIsHeading($PAGEDATA['status']['projectsStatuses_id']);
    $PAGEDATA['startedBy'] = projectStatusStartedBy($AUTH->data['instance']['instances_id'], $PAGEDATA['status']['projectsStatuses_id']);
    $PAGEDATA['isDefault'] = ($default === $PAGEDATA['status']['projectsStatuses_id']);
    $PAGEDATA['canDelete'] = ($AUTH->instancePermissionCheck("PROJECTS:PROJECT_STATUSES:DELETE") and projectStatusDeleteRefused($PAGEDATA['status']) === null);
}

//The statuses it could be a sub-status of, with why those that can't take one yet can't
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projectsStatuses_deleted", 0);
$DBLIB->where("projectsStatuses_retired", 0);
$DBLIB->where("projectsStatuses_parent", null, "IS");
if ($PAGEDATA['status']) $DBLIB->where("projectsStatuses_id", $PAGEDATA['status']['projectsStatuses_id'], "!=");
$DBLIB->orderBy("projectsStatuses_rank", "ASC");
$PAGEDATA['parents'] = $DBLIB->get("projectsStatuses") ?: [];
foreach ($PAGEDATA['parents'] as &$parent) $parent['inUse'] = (projectStatusParentRefused($parent) !== null);
unset($parent);

$PAGEDATA['colors'] = PROJECT_STATUS_COLORS;
//Colors saved before they were checked could be anything
$color = strtolower($PAGEDATA['status']['projectsStatuses_backgroundColour'] ?? "");
$PAGEDATA['color'] = preg_match('/^#[0-9a-f]{6}$/D', $color) ? $color : PROJECT_STATUS_COLORS["Light gray"];
$PAGEDATA['pipelineStages'] = PROJECT_PIPELINE_STAGES;
$PAGEDATA['stageHelp'] = PROJECT_STATUS_STAGE_HELP;

echo $TWIG->render('instances/projectStatusEdit.twig', $PAGEDATA);
