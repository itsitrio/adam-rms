<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/projectStatuses.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:CREATE") or !isset($_POST['projects_name'])) die("404");
if (!$bCMS->instanceHasProjectCapacity($AUTH->data['instance']['instances_id'])) finish(false, ["code" => "PROJECT-LIMIT-REACHED", "message" => $bCMS->instanceLimitReachedMessage($AUTH->data['instance']['instances_id'], "project")]);

$projectsStatus = projectStatusDefault($AUTH->data['instance']['instances_id']);

//The project type, parent project and manager must all be in this business
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projectsTypes_deleted", 0);
$DBLIB->where("projectsTypes_id", $_POST['projectsType_id']);
$projectType = $DBLIB->getOne("projectsTypes", ["projectsTypes_id", "projectsTypes_startStatus", "projectsTypes_retired"]);
if (!$projectType) finish(false, ["code" => "PARAM-ERROR", "message" => "Project type not found"]);
if ($projectType['projectsTypes_retired'] == 1) finish(false, ["code" => "TYPE-RETIRED", "message" => "That project type is retired, so it can't be used for new projects"]);
if ($projectType['projectsTypes_startStatus']) {
    //The status the type starts projects with, unless it has been deleted or retired since
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projectsStatuses_deleted", 0);
    $DBLIB->where("projectsStatuses_retired", 0);
    $DBLIB->where("NOT " . PROJECT_STATUS_IS_HEADING);
    $DBLIB->where("projectsStatuses_id", $projectType['projectsTypes_startStatus']);
    $projectsStatus = $DBLIB->getValue("projectsStatuses", "projectsStatuses_id") ?: $projectsStatus;
}
if (isset($_POST['projects_parent_project_id']) and $_POST['projects_parent_project_id'] !== "") {
    $DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects_deleted", 0);
    $DBLIB->where("projects_id", $_POST['projects_parent_project_id']);
    $DBLIB->join("projectsTypes", "projects.projectsTypes_id=projectsTypes.projectsTypes_id", "LEFT");
    $parentProject = $DBLIB->getOne("projects", ["projects_id", "projects_manager", "instancesAddresses_id", "projectsTypes_config_subprojects"]);
    if (!$parentProject) finish(false, ["code" => "PARAM-ERROR", "message" => "Parent project not found"]);
    if (!projectTypeHas($parentProject, "subprojects")) finish(false, ["code" => "TYPE-FEATURE-OFF", "message" => "The parent project's type doesn't use sub-projects"]);
}
if (!$bCMS->userIsInInstance($_POST['projects_manager'], $AUTH->data['instance']['instances_id'])) {
    // Sub-projects created from the project page take the parent's manager, who may since have left the business: they're managed by whoever creates them instead
    if (isset($parentProject) and $parentProject['projects_manager'] == $_POST['projects_manager']) $_POST['projects_manager'] = $AUTH->data['users_userid'];
    else finish(false, ["code" => "PARAM-ERROR", "message" => "Project manager not found"]);
}
$hasProjectDates = isset($_POST['projects_dates_use_start']) and isset($_POST['projects_dates_use_end']);

$project = $DBLIB->insert("projects", [
    "projects_name" => $_POST['projects_name'],
    "instances_id" => $AUTH->data['instance']['instances_id'],
    "projects_description" => $_POST['projects_description'] ?? null,
    "projects_created" => date('Y-m-d H:i:s'),
    "projects_manager" => $_POST['projects_manager'],
    "projectsTypes_id" => $_POST['projectsType_id'],
    "projectsStatuses_id" => $projectsStatus,
    "projects_parent_project_id" => ($_POST['projects_parent_project_id'] ?? null),
    "instancesAddresses_id" => isset($parentProject) ? $parentProject['instancesAddresses_id'] : null, //A sub-project is run from the same address as its parent
    "projects_dates_use_start" => $hasProjectDates ? date("Y-m-d H:i:s", strtotime($_POST['projects_dates_use_start'])) : null,
    "projects_dates_use_end" => $hasProjectDates ? date("Y-m-d H:i:s", strtotime($_POST['projects_dates_use_end'])) : null
]);
if (!$project) finish(false, ["code" => "CREATE-PROJECT-FAIL", "message"=> "Could not create new project"]);

$bCMS->auditLog("INSERT", "projects",null, $AUTH->data['users_userid'],null, $project);
$bCMS->auditLog("UPDATE-NAME", "projects", "Set the name to ". $_POST['projects_name'], $AUTH->data['users_userid'],null, $project);
finish(true, null, ["projects_id" => $project]);

/** @OA\Post(
 *     path="/projects/new.php", 
 *     summary="New", 
 *     description="Create a new project  
Requires Instance Permission PROJECTS:CREATE
", 
 *     operationId="new", 
 *     tags={"projects"}, 
 *     @OA\Response(
 *         response="200", 
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema( 
 *                 type="object", 
 *                 @OA\Property(
 *                     property="result", 
 *                     type="boolean", 
 *                     description="Whether the request was successful",
 *                 ),
 *             ),
 *         ),
 *     ), 
 *     @OA\Response(
 *         response="404", 
 *         description="Permission Error",
 *     ), 
 *     @OA\Parameter(
 *         name="projects_name",
 *         in="query",
 *         description="Project Name",
 *         required="true", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="projects_manager",
 *         in="query",
 *         description="Project Manager User ID",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="projectsType_id",
 *         in="query",
 *         description="Project Type ID",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="projects_parent_project_id",
 *         in="query",
 *         description="Parent Project ID",
 *         required="false", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="projects_dates_use_start",
 *         in="query",
 *         description="Project Start date/time, both this and projects_dates_use_end required to set this property",
 *         required="false", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="projects_dates_use_end",
 *         in="query",
 *         description="Project End date/time, both this and projects_dates_use_start required to set this property",
 *         required="false", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 * )
 */