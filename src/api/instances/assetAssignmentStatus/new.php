<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
if (!isset($_POST['statusOrder']) or !is_numeric($_POST['statusOrder'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No order for the status"]);
$name = assetStatusNameFromPost();

$effect = null;
if (isset($_POST['statusEffect']) and $_POST['statusEffect'] !== '') {
    if (!array_key_exists($_POST['statusEffect'], ASSET_STATUS_EFFECTS)) finish(false, ["code" => "PARAM-ERROR", "message" => "Unknown status effect"]);
    $effect = $_POST['statusEffect'];
}
$location = assetStatusLocationFromPost($effect);

$assignmentsStatus = $DBLIB->insert("assetsAssignmentsStatus", [
    "instances_id" => $AUTH->data['instance']['instances_id'],
    "assetsAssignmentsStatus_name" => $name,
    "assetsAssignmentsStatus_order" => intval($_POST['statusOrder']),
    "assetsAssignmentsStatus_effect" => $effect,
    "assetsAssignmentsStatus_locations_id" => $location,
]);

if (!$assignmentsStatus) finish(false, ["code" => "ADD-STATUS-FAIL", "message"=> "Could not create new assignment status"]);
assetStatusesNumber($AUTH->data['instance']['instances_id']);
finish(true, null, ["assetsAssignmentsStatus_id" => $assignmentsStatus]);

/** @OA\Post(
 *     path="/instances/assetAssignmentStatus/new.php", 
 *     summary="Create Asset Assignment Status", 
 *     description="Create an asset assignment status  
Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:EDIT
", 
 *     operationId="createAssetAssignmentStatus", 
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
 *                     description="The new status's id, as assetsAssignmentsStatus_id",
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
 *         name="statusName",
 *         in="query",
 *         description="The status name, up to 200 characters",
 *         required="true", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="statusOrder",
 *         in="query",
 *         description="The position to add the status at, counting from 0. The business's statuses are then renumbered with no gaps",
 *         required="true", 
 *         @OA\Schema(
 *             type="integer"), 
 *         ), 
 *     @OA\Parameter(
 *         name="statusEffect",
 *         in="query",
 *         description="What the status does to where the gear is: LEAVES_WAREHOUSE, RETURNS_TO_WAREHOUSE, MOVES_TO_LOCATION, or empty for no effect",
 *         required="false", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="statusLocation",
 *         in="query",
 *         description="The location a MOVES_TO_LOCATION status moves gear to",
 *         required="false", 
 *         @OA\Schema(
 *             type="integer"), 
 *         ), 
 * )
 */