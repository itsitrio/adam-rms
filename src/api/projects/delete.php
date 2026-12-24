<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/crewWeeks.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:DELETE") or !isset($_POST['projects_id'])) die("404");

$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("projects.projects_id", $_POST['projects_id']);
$found = array_column($DBLIB->get("projects", null, ["projects_id"]) ?: [], "projects_id");
if (count($found) < 1) finish(false, ["code" => "NOT-FOUND", "message" => "Project not found"]);

//Its sub-projects go with it, and theirs: the app only offers one level, but the API allows more
$projects = [];
while (count($found) > 0) {
    $projects = array_merge($projects, $found);
    $DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects.projects_deleted", 0);
    $DBLIB->where("projects.projects_parent_project_id", $found, "IN");
    $DBLIB->where("projects.projects_id", $projects, "NOT IN");
    $found = array_column($DBLIB->get("projects", null, ["projects_id"]) ?: [], "projects_id");
}

$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_id", $projects, "IN");
if (!$DBLIB->update("projects", ["projects.projects_deleted" => 1])) finish(false);
//Their crew's hours no longer count toward their weekly overtime on other projects
if (!crewProjectsRecalculate($projects)) finish(false, ["code" => "OVERTIME-FAIL", "message" => "The project was deleted, but its crew's weekly overtime on other projects could not be updated"]);

foreach ($projects as $project) {
    $bCMS->auditLog("DELETE", "projects", $project == $projects[0] ? "Deleted the project and its subprojects" : "Deleted with its parent project", $AUTH->data['users_userid'],null, $project);
}
finish(true);

/** @OA\Post(
 *     path="/projects/delete.php", 
 *     summary="Delete", 
 *     description="Delete a project and its sub-projects  
Requires Instance Permission PROJECTS:DELETE
", 
 *     operationId="delete", 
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
 * )
 */