<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$statuses = array_column(assetStatuses($AUTH->data['instance']['instances_id']), "assetsAssignmentsStatus_id");
if (!isset($_POST['statusId']) or !is_numeric($_POST['statusId']) or !in_array(intval($_POST['statusId']), $statuses)) finish(false, ["code" => "NOT-FOUND", "message" => "Status not found"]);

$update = ["assetsAssignmentsStatus_name" => assetStatusNameFromPost()];
if (isset($_POST['statusEffect'])) { //Left out, the status keeps the effect it has
    if ($_POST['statusEffect'] !== '' and !array_key_exists($_POST['statusEffect'], ASSET_STATUS_EFFECTS)) finish(false, ["code" => "PARAM-ERROR", "message" => "Unknown status effect"]);
    $update["assetsAssignmentsStatus_effect"] = $_POST['statusEffect'] === '' ? null : $_POST['statusEffect'];
    $update["assetsAssignmentsStatus_locations_id"] = assetStatusLocationFromPost($update["assetsAssignmentsStatus_effect"]);
}
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("assetsAssignmentsStatus_deleted", 0);
$DBLIB->where("assetsAssignmentsStatus_id", intval($_POST['statusId']));
$updateQuery = $DBLIB->update("assetsAssignmentsStatus", $update);

if (!$updateQuery) finish(false, ["code" => "UPDATE-STATUS-FAIL", "message"=> "Could not Update asset status"]);
finish(true);

/** @OA\Post(
 *     path="/instances/assetAssignmentStatus/edit.php", 
 *     summary="Edit Asset Assignment Status", 
 *     description="Edit an asset assignment status  
Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:EDIT
", 
 *     operationId="editAssetAssignmentStatus", 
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
 *     @OA\Parameter(
 *         name="statusName",
 *         in="query",
 *         description="The status name, up to 200 characters",
 *         required="true", 
 *         @OA\Schema(
 *             type="string"), 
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