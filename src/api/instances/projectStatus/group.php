<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/projectStatuses.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_STATUSES:EDIT") or !isset($_POST['name']) or !is_string($_POST['name'])) die("404");

$instanceId = $AUTH->data['instance']['instances_id'];
$group = projectStatusGroupable($instanceId)[mb_strtolower(trim($_POST['name']))] ?? null;
if (!$group) finish(false, ["code" => "PARAM-ERROR", "message" => "There aren't two or more statuses that start with that name"]);

$DBLIB->startTransaction();
//One of that name may be a heading already, or be free to become one
$DBLIB->where("instances_id", $instanceId);
$DBLIB->where("projectsStatuses_deleted", 0);
$DBLIB->where("projectsStatuses_parent", null, "IS");
$DBLIB->where("projectsStatuses_name", $group['name']);
$heading = $DBLIB->getOne("projectsStatuses");
if ($heading and projectStatusParentRefused($heading) === null) $headingId = $heading['projectsStatuses_id'];
else {
    //It goes where the first of them is, so that one and those after it make room
    $first = $group['statuses'][0];
    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("projectsStatuses_rank", $first['projectsStatuses_rank'], ">=");
    $DBLIB->update("projectsStatuses", ["projectsStatuses_rank" => $DBLIB->inc(1)]);
    $fields = projectStatusFieldsToSave(["projectsStatuses_name" => $group['name'], "projectsStatuses_pipelineStage" => $first['projectsStatuses_pipelineStage'], "projectsStatuses_rank" => $first['projectsStatuses_rank']], $instanceId);
    $headingId = is_array($fields) ? $DBLIB->insert("projectsStatuses", ["instances_id" => $instanceId, "projectsStatuses_default" => 0] + $fields) : false;
    if (!$headingId) {
        $DBLIB->rollback();
        finish(false, ["code" => "GROUP-FAIL", "message" => "Could not group the statuses"]);
    }
}
foreach ($group['statuses'] as $status) {
    $DBLIB->where("projectsStatuses_id", $status['projectsStatuses_id']);
    if (!$DBLIB->update("projectsStatuses", ["projectsStatuses_parent" => $headingId, "projectsStatuses_name" => $status['newName']])) {
        $DBLIB->rollback();
        finish(false, ["code" => "GROUP-FAIL", "message" => "Could not group the statuses"]);
    }
}
projectStatusRenumber($instanceId);
$DBLIB->commit();

$bCMS->auditLog("GROUP", "projectsStatuses", json_encode(["projectsStatuses_id" => $headingId, "projectsStatuses_name" => $group['name'], "subStatuses" => array_column($group['statuses'], "projectsStatuses_id")]), $AUTH->data['users_userid']);
finish(true, null, ["projectsStatuses_id" => $headingId]);

/**
 *  @OA\Post(
 *      path="/instances/projectStatus/group.php",
 *      summary="Group Project Statuses",
 *      description="Put the statuses named ""X / something"" under a status named X, as its sub-statuses, and take the X off their names  
Requires Instance Permission PROJECTS:PROJECT_STATUSES:EDIT
",
 *      operationId="groupProjectStatuses",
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
 *          name="name",
 *          in="query",
 *          description="The X that two or more statuses' names start with",
 *          required="true",
 *          @OA\Schema(
 *              type="string",
 *          ),
 *      ),
 *  )
 */
