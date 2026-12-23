<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/crewWeeks.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:EDIT") or !isset($_POST['crewAssignments_id'])) die("404");

$DBLIB->where("crewAssignments_id", $_POST['crewAssignments_id']);
$DBLIB->where("crewAssignments_deleted", 0);
$DBLIB->join("projects", "crewAssignments.projects_id=projects.projects_id", "LEFT");
$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$assignment = $DBLIB->getone("crewAssignments", ["crewAssignments.crewAssignments_id", "crewAssignments.users_userid", "projects.projects_id", "projects.projects_name","crewAssignments.crewAssignments_role", "crewAssignments.projectsVacantRolesApplications_id"]);
if (!$assignment) finish(false);
else {
    //Anyone who can remove crew can remove someone with a price: their Staff line goes with them. Locked so removing them twice at once can't take their price off the totals twice
    if (!crewWeeksBegin()) finish(false, ["code" => "BUSY", "message" => "Someone else is changing the crew. Please try again"]);
    $DBLIB->where("crewAssignments_id", $assignment['crewAssignments_id']);
    $DBLIB->where("crewAssignments_deleted", 0);
    $current = $DBLIB->setQueryOption("FOR UPDATE")->getOne("crewAssignments");
    if (!$current) finish(false);
    $DBLIB->where("crewAssignments_id", $assignment['crewAssignments_id']);
    if (!$DBLIB->update("crewAssignments", ["crewAssignments_deleted" => 1])) finish(false);
    //Their later shifts that week can have less weekly overtime without this one
    if (!crewWeeksSync([$current], [], $assignment['crewAssignments_id'])) finish(false, ["code" => "PRICE-FAIL", "message" => "Could not take their price off the project"]);
    crewWeeksCommit();

    $bCMS->auditLog("UNASSIGN-CREW", "crewAssignments", $assignment['crewAssignments_id'], $AUTH->data['users_userid'],null, $assignment['projects_id']);
    if ($assignment["users_userid"]) {
        notify(10, $assignment["users_userid"], $AUTH->data['instance']['instances_id'], $AUTH->data['users_name1'] . " " . $AUTH->data['users_name2'] . " removed you from the crew of the project " . $assignment['projects_name'] . " in the role of " . $assignment["crewAssignments_role"]);
    }

    if ($assignment["projectsVacantRolesApplications_id"]) {
        //They got this role through a vacancy, so give the vacancy its place back
        $DBLIB->join("projectsVacantRoles", "projectsVacantRolesApplications.projectsVacantRoles_id=projectsVacantRoles.projectsVacantRoles_id", "LEFT");
        $DBLIB->where("projectsVacantRolesApplications.projectsVacantRolesApplications_id", $assignment['projectsVacantRolesApplications_id']);
        $DBLIB->where("projectsVacantRoles.projects_id", $assignment['projects_id']);
        $DBLIB->where("projectsVacantRolesApplications.projectsVacantRolesApplications_status", 1);
        $application = $DBLIB->getOne("projectsVacantRolesApplications", ["projectsVacantRolesApplications.projectsVacantRolesApplications_id", "projectsVacantRoles.projectsVacantRoles_id"]);
        if ($application) {
            //Marking the application unsuccessful stops it giving the place back a second time
            $DBLIB->where("projectsVacantRolesApplications_id", $application['projectsVacantRolesApplications_id']);
            $DBLIB->where("projectsVacantRolesApplications_status", 1);
            $DBLIB->update("projectsVacantRolesApplications", ["projectsVacantRolesApplications_status" => 2]);
            if ($DBLIB->count > 0) {
                //Decrement in the database rather than writing back a value read earlier, so concurrent changes can't overwrite each other
                $DBLIB->where("projectsVacantRoles_id", $application['projectsVacantRoles_id']);
                $DBLIB->where("projectsVacantRoles_slotsFilled", 0, ">");
                $DBLIB->update("projectsVacantRoles", ["projectsVacantRoles_slotsFilled" => $DBLIB->dec(1)], 1);
            }
        }
    }
    finish(true);
}

/** @OA\Post(
 *     path="/projects/crew/unassign.php", 
 *     summary="Unassign Crew", 
 *     description="Unassign crew from a project  
Requires Instance Permission PROJECTS:PROJECT_CREW:EDIT. If they have a price, their Staff line on the project's finances is deleted too, and weekly overtime is worked out again for the rest of their week.
", 
 *     operationId="unassignCrew", 
 *     tags={"crew"}, 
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
 *         name="crewAssignments_id",
 *         in="query",
 *         description="Crew Assignment ID",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 * )
 */