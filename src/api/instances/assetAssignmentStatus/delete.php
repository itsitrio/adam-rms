<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$statuses = array_column(assetStatuses($AUTH->data['instance']['instances_id']), "assetsAssignmentsStatus_order", "assetsAssignmentsStatus_id");
if (!isset($_POST['statusId']) or !is_numeric($_POST['statusId']) or !array_key_exists(intval($_POST['statusId']), $statuses)) finish(false, ["code" => "NOT-FOUND", "message" => "Status not found"]);
$statusId = intval($_POST['statusId']);

//Assets that haven't been given a status yet are in the first one
$counts = assetStatusCounts($AUTH->data['instance']['instances_id']);
$inUse = ($counts[$statusId] ?? 0) + ($statusId === array_key_first($statuses) ? $counts['unset'] : 0);
if ($inUse > 0) finish(false, ["code" => "IN-USE", "message" => ($inUse == 1 ? "1 asset has this status. Move it" : $inUse . " assets have this status. Move them") . " to another status first"]);

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("assetsAssignmentsStatus_deleted", 0);
$DBLIB->where("assetsAssignmentsStatus_id", $statusId);
$updateQuery = $DBLIB->update("assetsAssignmentsStatus", ["assetsAssignmentsStatus_deleted" => 1]);
if (!$updateQuery) finish(false, ["code" => "REMOVE-STATUS-FAIL", "message"=> "Could not remove asset status from Business"]);

if (!assetStatusesNumber($AUTH->data['instance']['instances_id'])) finish(false, ["code" => "REMOVE-STATUS-FAIL", "message"=> "Could not resequence remaining asset statuses"]);

finish(true);

/** @OA\Post(
 *     path="/instances/assetAssignmentStatus/delete.php", 
 *     summary="Delete Asset Assignment Status", 
 *     description="Delete an asset assignment status. Refused with the code IN-USE while any asset on a project has it (an asset that hasn't been given a status has the first one)  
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
 *                     type="array", 
 *                     description="A null Array",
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
 * )
 */