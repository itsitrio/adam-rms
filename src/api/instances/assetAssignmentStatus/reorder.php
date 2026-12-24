<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
if (!isset($_POST['order']) or !is_array($_POST['order'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No order for the statuses"]);

$statuses = array_column(assetStatuses($AUTH->data['instance']['instances_id']), "assetsAssignmentsStatus_id");
$order = [];
foreach ($_POST['order'] as $item) {
    if ($item === "") continue;
    if (!is_numeric($item) or !in_array(intval($item), $statuses)) finish(false, ["code" => "NOT-FOUND", "message" => "Status not found - reload the page and try again"]);
    $order[] = intval($item);
}
if (count($order) < 1) finish(false, ["code" => "PARAM-ERROR", "message" => "No order for the statuses"]);
if (!assetStatusesNumber($AUTH->data['instance']['instances_id'], $order)) finish(false, ["code" => "RANK-STATUS-FAIL", "message" => "Could not change the order of the statuses"]);
$bCMS->auditLog("RANK-ASSETSTATUS", "assetStatuses", "Set the order of statuses", $AUTH->data['users_userid']);
finish(true);

/** @OA\Post(
 *     path="/instances/assetAssignmentStatus/reorder.php", 
 *     summary="Reorder Asset Assignment Status", 
 *     description="Reorder asset assignment statuses  
Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:EDIT
", 
 *     operationId="reorderAssetAssignmentStatus", 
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
 *         name="order",
 *         in="query",
 *         description="The ids of the business's statuses, in order. Any left out go after them",
 *         required="true", 
 *         @OA\Schema(
 *             type="array"), 
 *         ), 
 * )
 */