<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/purchaseOrders.php';

if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:EDIT")) die("404");

$purchaseOrder = purchaseOrderById($_POST['purchaseOrders_id'] ?? null);
if (!$purchaseOrder) die("404");

$lines = purchaseOrderLinesFromPost();
if ($lines === null) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);

$result = purchaseOrderUpdate($purchaseOrder['purchaseOrders_id'], [], $lines, $AUTH->instancePermissionCheck("PURCHASE_ORDERS:ISSUE"));
if (is_string($result)) finish(false, ["code" => "PARAM-ERROR", "message" => $result]);
finish(true, null, $result);

/** @OA\Post(
 *     path="/purchaseOrders/lines.php",
 *     summary="Save Purchase Order Lines",
 *     description="Replace a purchase order's lines with the ones sent. Its lines that aren't sent are deleted. If it has been issued this makes a new revision, which also needs PURCHASE_ORDERS:ISSUE
Requires Instance Permission PURCHASE_ORDERS:EDIT",
 *     operationId="savePurchaseOrderLines",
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
 *     @OA\Parameter(
 *         name="lines",
 *         in="query",
 *         description="A JSON list of its lines, in order: [{id, quantity, description, notes, unit, timeQuantity, rate, start, end, partNumber, quote, subrows: [{id, description}]}]. rate is an amount such as 45.00, timeQuantity multiplies it, and subrows are notes under the line. Leave out id for a new line. What a line made from one of the project's says can't be changed here, except for quote: what the vendor quoted for one unit, on a line that is one of several quotes",
 *         required="true",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 * )
 */
