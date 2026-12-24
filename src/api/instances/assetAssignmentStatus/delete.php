<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$statuses = array_column(assetStatuses($AUTH->data['instance']['instances_id']), "assetsAssignmentsStatus_order", "assetsAssignmentsStatus_id");
if (!isset($_POST['statusId']) or !is_numeric($_POST['statusId']) or !array_key_exists(intval($_POST['statusId']), $statuses)) finish(false, ["code" => "NOT-FOUND", "message" => "Status not found"]);
$statusId = intval($_POST['statusId']);

//The status to give the assets that have this one
$moveTo = null;
if (isset($_POST['moveTo']) and $_POST['moveTo'] !== "") {
    if (!is_numeric($_POST['moveTo']) or !array_key_exists(intval($_POST['moveTo']), $statuses)) finish(false, ["code" => "NOT-FOUND", "message" => "The status to move the assets to wasn't found - reload the page and try again"]);
    $moveTo = intval($_POST['moveTo']);
    if ($moveTo === $statusId) finish(false, ["code" => "PARAM-ERROR", "message" => "Choose a different status to move the assets to"]);
}

//Assets that haven't been given a status yet are in the first one. They're in whichever is first after this, so aren't moved
$counts = assetStatusCounts($AUTH->data['instance']['instances_id']);
$has = ["assets" => $counts['current'][$statusId] ?? 0, "archived" => $counts['archived'][$statusId] ?? 0, "unset" => $counts['current']['unset'], "unsetArchived" => $counts['archived']['unset']];
$isFirst = $statusId === array_key_first($statuses);
$archived = $has['archived'] + ($isFirst ? $has['unsetArchived'] : 0);
$inUse = $has['assets'] + ($isFirst ? $has['unset'] : 0) + $archived;
if ($inUse > 0 and $moveTo === null) {
    $message = $inUse == 1 ? "1 asset has this status" : $inUse . " assets have this status";
    if ($archived > 0) $message .= $inUse == 1 ? ", on an archived project" : ($archived == $inUse ? ", all on archived projects" : ", " . $archived . " of them on archived projects");
    finish(false, ["code" => "IN-USE", "message" => $message . ". Move " . ($inUse == 1 ? "it" : "them") . " to another status first"] + $has);
}

$DBLIB->startTransaction();
if ($moveTo !== null) {
    //On every project, archived ones too. This only changes the status they're labelled with: unlike setting an asset's
    //status, it doesn't record that the equipment has moved or check its holds, as nothing has happened to it
    $DBLIB->where("assetsAssignmentsStatus_id", $statusId);
    $DBLIB->where("assetsAssignments_deleted", 0);
    if (!$DBLIB->update("assetsAssignments", ["assetsAssignmentsStatus_id" => $moveTo])) {
        $DBLIB->rollback();
        finish(false, ["code" => "MOVE-ASSETS-FAIL", "message" => "Could not move the assets to the other status"]);
    }
    $moved = $DBLIB->count;
}

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("assetsAssignmentsStatus_deleted", 0);
$DBLIB->where("assetsAssignmentsStatus_id", $statusId);
$updateQuery = $DBLIB->update("assetsAssignmentsStatus", ["assetsAssignmentsStatus_deleted" => 1]);
if (!$updateQuery) {
    $DBLIB->rollback();
    finish(false, ["code" => "REMOVE-STATUS-FAIL", "message"=> "Could not remove asset status from Business"]);
}
if (!assetStatusesNumber($AUTH->data['instance']['instances_id'])) {
    $DBLIB->rollback();
    finish(false, ["code" => "REMOVE-STATUS-FAIL", "message"=> "Could not resequence remaining asset statuses"]);
}
if ($moveTo !== null) $bCMS->auditLog("DELETE-MOVE-ASSETS", "assetsAssignmentsStatus", "Deleted status " . $statusId . " and gave the " . $moved . " asset assignments that had it status " . $moveTo, $AUTH->data['users_userid'], null, null, $statusId);
$DBLIB->commit();

if ($moveTo === null) finish(true);
$counts = assetStatusCounts($AUTH->data['instance']['instances_id']);
finish(true, null, ["moved" => $moved, "assets" => $counts['current'][$moveTo] ?? 0, "archived" => $counts['archived'][$moveTo] ?? 0]);

/** @OA\Post(
 *     path="/instances/assetAssignmentStatus/delete.php", 
 *     summary="Delete Asset Assignment Status", 
 *     description="Delete an asset assignment status. Without moveTo, refused with the code IN-USE while any asset on a project, archived or not, has it (an asset that hasn't been given a status has the first one)  
Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:EDIT
", 
 *     operationId="deleteAssetAssignmentStatus", 
 *     tags={"assetAssignmentStatus"}, 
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
 *                 @OA\Property(
 *                     property="response", 
 *                     type="object", 
 *                     description="With moveTo: moved, how many asset assignments were given that status, and how many assets now have it: assets on current projects, and archived on archived ones",
 *                 ),
 *             ),
 *         ),
 *     ), 
 *     @OA\Response(
 *         response="default", 
 *         description="Error",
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
 *     @OA\Parameter(
 *         name="statusId",
 *         in="query",
 *         description="The status id",
 *         required="true", 
 *         @OA\Schema(
 *             type="integer"), 
 *         ), 
 *     @OA\Parameter(
 *         name="moveTo",
 *         in="query",
 *         description="The id of another of the business's statuses, to give the assets that have this one, on every project. Only their status changes: no movement of the equipment is recorded",
 *         required="false", 
 *         @OA\Schema(
 *             type="integer"), 
 *         ), 
 * )
 */