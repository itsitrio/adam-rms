<?php
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:EDIT:PROJECT_TYPE") or !isset($_POST['projects_id'])) die("404");

$DBLIB->where("projectsTypes_id",$_POST['projectsTypes_id']);
$DBLIB->where("projectsTypes_deleted", 0);
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$type = $DBLIB->getOne("projectsTypes");
if (!$type) finish(false);

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects_deleted", 0);
$DBLIB->where("projects_id", $_POST['projects_id']);
$current = $DBLIB->getOne("projects", ["projects_id", "projectsTypes_id"]);
if (!$current) finish(false);
if ($current['projectsTypes_id'] != $type['projectsTypes_id']) {
    if ($type['projectsTypes_retired'] == 1) finish(false, ["code" => "TYPE-ERROR", "message" => "That project type is retired, so projects can't be changed to it"]);
    //Anything that costs money or books something has to be removed first. The rest is only hidden, once the user has said they know
    $hides = projectTypeChangeHides((int) $AUTH->data['instance']['instances_id'], (int) $current['projects_id'], $type);
    if ($hides['blocks'] !== null) finish(false, ["code" => "TYPE-ERROR", "message" => "This project has " . $hides['blocks'] . ", which this type doesn't include. Remove them first, or choose another type."]);
    if ($hides['hides'] !== null and ($_POST['confirmed'] ?? null) != 1) finish(false, ["code" => "TYPE-CONFIRM", "message" => "This project has " . $hides['hides'] . ", which this type doesn't show. They are kept but hidden. Change type?"]);
}

$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("projects.projects_id", $_POST['projects_id']);
$project = $DBLIB->update("projects", ["projects.projectsTypes_id" => $type['projectsTypes_id']]);
if (!$project) finish(false);

$bCMS->auditLog("CHANGE-TYPE", "projects", "Set the project type to ". $type['projectsTypes_name'], $AUTH->data['users_userid'],null, $_POST['projects_id']);
finish(true);

/** @OA\Post(
 *     path="/projects/changeProjectType.php", 
 *     summary="Change Project Type", 
 *     description="Change the project type of a project. Retired types can't be chosen. If the project has equipment, sales, subrentals, crew, purchasing or payments that the type doesn't include, it is refused (TYPE-ERROR). If it has anything else the type doesn't show, it has to be sent again with confirmed (TYPE-CONFIRM)
Requires Instance Permission PROJECTS:EDIT:PROJECT_TYPE
", 
 *     operationId="changeProjectType", 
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
 *         name="projects_id",
 *         in="query",
 *         description="Project ID",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="projectsTypes_id",
 *         in="query",
 *         description="Project Type id",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="confirmed",
 *         in="query",
 *         description="1 to change it although some of what the project has will be hidden",
 *         required="false", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 * )
 */