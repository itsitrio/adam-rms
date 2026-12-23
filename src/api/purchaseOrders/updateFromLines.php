<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/purchaseOrders.php';

if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:EDIT") or !$AUTH->instancePermissionCheck("PURCHASE_ORDERS:ISSUE")) die("404");

$purchaseOrder = purchaseOrderById($_POST['purchaseOrders_id'] ?? null);
if (!$purchaseOrder) die("404");

$result = purchaseOrderUpdateFromSources($purchaseOrder['purchaseOrders_id']);
if (is_string($result)) finish(false, ["code" => "PARAM-ERROR", "message" => $result]);
finish(true, null, $result);

/** @OA\Post(
 *     path="/purchaseOrders/updateFromLines.php",
 *     summary="Update Purchase Order From Project Lines",
 *     description="Bring an issued purchase order up to date with the project lines it was made from, as a new revision. Before it is issued it follows them by itself.
Requires Instance Permissions PURCHASE_ORDERS:EDIT and PURCHASE_ORDERS:ISSUE",
 *     operationId="updatePurchaseOrderFromLines",
 *     tags={"purchaseOrders"},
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
 *                     @OA\Property(property="changed", type="array", description="Names of what changed", @OA\Items(type="string")),
 *                     @OA\Property(property="revised", type="boolean", description="Whether this made a new revision"),
 *                     @OA\Property(property="revision", type="integer", description="Its revision now"),
 *                 ),
 *             ),
 *         ),
 *     ),
 *     @OA\Response(
 *         response="404",
 *         description="Permission Error",
 *     ),
 *     @OA\Parameter(
 *         name="purchaseOrders_id",
 *         in="query",
 *         description="The purchase order's ID",
 *         required="true",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 * )
 */
