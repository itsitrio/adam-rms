<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/crewWeeks.php';
require_once __DIR__ . '/../../../common/libs/bCMS/projectStatuses.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_STATUSES:EDIT")) die("404");

$array = [];
foreach ($_POST['formData'] ?? [] as $item) {
    $array[$item['name']] = $item['value'];
}
if (!is_numeric($array['projectsStatuses_id'] ?? null)) finish(false, ["code" => "PARAM-ERROR", "message"=> "No data for action"]);

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projectsStatuses_deleted", 0);
$DBLIB->where("projectsStatuses_id", $array['projectsStatuses_id']);
$status = $DBLIB->getOne("projectsStatuses");
if (!$status) finish(false, ["code" => "PARAM-ERROR", "message" => "Project status not found"]);

if (projectStatusDeletePosted($array)) {
    if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_STATUSES:DELETE")) die("404");
    $refused = projectStatusDeleteRefused($status);
    if ($refused) finish(false, ["code" => "IN-USE", "message" => $refused]);
    $fields = ["projectsStatuses_deleted" => 1, "projectsStatuses_default" => 0];
} else {
    $fields = projectStatusFieldsToSave($array, $AUTH->data['instance']['instances_id'], $status);
    if (is_string($fields)) finish(false, ["code" => "PARAM-ERROR", "message" => $fields]);
    if (count($fields) < 1) finish(false, ["code" => "PARAM-ERROR", "message"=> "No data for action"]);
}

//Taking back the assets the status's projects had released is only allowed if none are booked elsewhere since. Nothing else can be booked until it's settled
$holdAssets = ($status['projectsStatuses_assetsReleased'] == 1 and ($fields['projectsStatuses_assetsReleased'] ?? 1) == 0);
if ($holdAssets and !assetBookingsLock()) finish(false, ["code" => "BUSY", "message" => "Someone else is booking assets. Please try again"]);
$DBLIB->startTransaction();
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projectsStatuses_deleted", 0);
$DBLIB->where("projectsStatuses_id", $status['projectsStatuses_id']);
if (!$DBLIB->update("projectsStatuses", $fields)) {
    $DBLIB->rollback();
    finish(false);
}
$clashes = $holdAssets ? projectStatusHoldClashes($status) : [];
if (count($clashes) > 0) {
    $DBLIB->rollback();
    finish(false, ["code" => "ASSETS-CLASH", "message" => "Can't hold assets for projects in this status yet: some of their equipment is also booked on other projects at the same time", "clashes" => $clashes]);
}
if (($fields['projectsStatuses_default'] ?? 0) == 1) projectStatusOnlyDefault($AUTH->data['instance']['instances_id'], $status['projectsStatuses_id']);
if (array_key_exists("projectsStatuses_parent", $fields) or isset($fields['projectsStatuses_rank'])) projectStatusRenumber($AUTH->data['instance']['instances_id']);
$DBLIB->commit();
if (isset($fields['projectsStatuses_pipelineStage']) and $fields['projectsStatuses_pipelineStage'] !== $status['projectsStatuses_pipelineStage']) {
    //Lost and cancelled projects don't count toward weekly overtime
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projectsStatuses_id", $status['projectsStatuses_id']);
    $DBLIB->where("projects_deleted", 0);
    if (!crewProjectsRecalculate(array_column($DBLIB->get("projects", null, ["projects_id"]) ?: [], "projects_id"))) finish(false, ["code" => "OVERTIME-FAIL", "message" => "The status was saved, but crew's weekly overtime could not be updated"]);
}

$bCMS->auditLog("EDIT", "projectsStatuses", json_encode(["projectsStatuses_id" => $status['projectsStatuses_id']] + $fields), $AUTH->data['users_userid']);
finish(true);

/**
 *  @OA\Post(
 *      path="/instances/projectStatus/edit.php",
 *      summary="Edit Project Status",
 *      description="Edit Project Status details. Only what is sent is changed  
Requires Instance Permission PROJECTS:PROJECT_STATUSES:EDIT, and PROJECTS:PROJECT_STATUSES:DELETE to delete one, which can't have projects or sub-statuses, or be where new projects start
",
 *      operationId="editProjectStatus",
 *      tags={"projectStatus"},
 *      @OA\Response(
 *          response="200",
 *          description="Success",
 *          @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
 *         ),
 *      ),
 *      @OA\Parameter(
 *          name="formData",
 *          in="query",
 *          description="Project Status Data",
 *          required="true",
 *          @OA\Schema(
 *              type="object",
 *              @OA\Property(
 *                  property="projectsStatuses_id",
 *                  type="integer",
 *                  description="The status to edit",
 *              ),
 *              @OA\Property(
 *                  property="projectsStatuses_deleted",
 *                  type="boolean",
 *                  description="Delete the status. Nothing else sent with it is saved",
 *              ),
 *              @OA\Property(
 *                  property="projectsStatuses_name",
 *                  type="string",
 *                  description="The status's name",
 *              ),
 *              @OA\Property(
 *                  property="projectsStatuses_description",
 *                  type="string",
 *                  description="Shown with the name when choosing a status",
 *              ),
 *              @OA\Property(
 *                  property="projectsStatuses_fontAwesome",
 *                  type="string",
 *                  description="Font Awesome classes for its icon, such as ""fas fa-check"", or empty for none",
 *              ),
 *              @OA\Property(
 *                  property="projectsStatuses_backgroundColour",
 *                  type="string",
 *                  description="A #rrggbb color. The text color is worked out from it",
 *              ),
 *              @OA\Property(
 *                  property="projectsStatuses_pipelineStage",
 *                  type="string",
 *                  description="LEAD, OPPORTUNITY, WON, LOST or CANCELLED",
 *              ),
 *              @OA\Property(
 *                  property="projectsStatuses_assetsReleased",
 *                  type="boolean",
 *                  description="Assets on projects with this status are free for other bookings. Turning it off is refused, with the code ASSETS-CLASH and a list of clashes, if its projects' assets are booked elsewhere",
 *              ),
 *              @OA\Property(
 *                  property="projectsStatuses_default",
 *                  type="boolean",
 *                  description="New projects start in this status",
 *              ),
 *              @OA\Property(
 *                  property="projectsStatuses_retired",
 *                  type="boolean",
 *                  description="Don't offer this status for projects that don't have it",
 *              ),
 *              @OA\Property(
 *                  property="projectsStatuses_parent",
 *                  type="integer",
 *                  description="The status this is a sub-status of, or empty for none",
 *              ),
 *              @OA\Property(
 *                  property="projectsStatuses_rank",
 *                  type="integer",
 *                  description="Its place in the list of statuses. A sub-status follows the one it is under",
 *              ),
 *          ),
 *      ),
 *  )
 */