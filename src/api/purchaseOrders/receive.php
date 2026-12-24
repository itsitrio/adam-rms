<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/vendorBills.php';

if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:RECEIVE")) die("404");
$purchaseOrder = purchaseOrderById($_POST['purchaseOrders_id'] ?? null);
if (!$purchaseOrder) die("404");

$receipt = purchaseOrderReceiptFromPost();
$upload = purchaseOrderFileFromPost();
$received = purchaseOrderReceive($purchaseOrder['purchaseOrders_id'], $receipt);
if (is_string($received)) finish(false, ["code" => "PARAM-ERROR", "message" => $received]);
if ($upload and !purchaseOrderStoreFile($upload, PURCHASE_ORDER_RECEIPT_FILE_TYPE, $received['id'], "Receipt for " . $purchaseOrder['number'])) $received['warnings'][] = "The receipt was saved, but its file couldn't be stored";
vendorBillsCloseOrders([$purchaseOrder['purchaseOrders_id']]); //If its bills came first
finish(true, null, ["purchaseOrderReceipts_id" => $received['id'], "status" => purchaseOrderById($purchaseOrder['purchaseOrders_id'])['purchaseOrders_status'], "assets" => $received['assets'], "assigned" => $received['assigned'], "notAssigned" => $received['notAssigned'], "warnings" => $received['warnings']]);

/** @OA\Post(
 *     path="/purchaseOrders/receive.php",
 *     summary="Receive a Purchase Order",
 *     description="Record that some or all of an issued purchase order has come. More than was ordered can be received, which is pointed out in warnings and in its history. A file, such as a packing slip or timesheet, can be sent as multipart/form-data in the field file
Requires Instance Permission PURCHASE_ORDERS:RECEIVE. Changing crew entries also needs PROJECTS:PROJECT_CREW:EDIT and permission to set their costs or prices, and adding assets needs ASSETS:CREATE, with ASSETS:ASSET_TYPES:CREATE for a new asset type, and PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN to assign them to the project",
 *     operationId="receivePurchaseOrder",
 *     tags={"purchaseOrders"},
 *     @OA\Response(
 *         response="200",
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(
 *                 type="object",
 *                 @OA\Property(property="result", type="boolean", description="Whether the request was successful"),
 *                 @OA\Property(property="response", type="object",
 *                     @OA\Property(property="purchaseOrderReceipts_id", type="number", description="The new receipt"),
 *                     @OA\Property(property="status", type="string", description="The purchase order's status now"),
 *                     @OA\Property(property="assets", type="array", @OA\Items(type="number"), description="The IDs of the assets that were added"),
 *                     @OA\Property(property="assigned", type="array", @OA\Items(type="number"), description="The IDs of those that were assigned to the project"),
 *                     @OA\Property(property="notAssigned", type="array", @OA\Items(type="object"), description="Those that should have been but couldn't be, which are kept: assets_id, assets_tag and message, which is why. They are in warnings too"),
 *                     @OA\Property(property="warnings", type="array", @OA\Items(type="string"), description="Such as a line that more came of than was ordered"),
 *                 ),
 *             ),
 *         ),
 *     ),
 *     @OA\Response(response="404", description="Permission Error"),
 *     @OA\Parameter(name="purchaseOrders_id", in="query", description="The purchase order", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="date", in="query", description="When it came, as YYYY-MM-DD", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="note", in="query", description="A note", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="lines", in="query", description="A JSON list of what came: {line: a line's ID, quantity, time: how many hours or days each really took if the line has a time (as ordered without it), assets: to add them to the assets, {type: an asset type's ID, or new: {name, manufacturer, category}, count, together: true for one asset with that quantity, assign: the ID of the purchase order's project, to assign them to it}}", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crew", in="query", description="A JSON list of the time really worked by crew the purchase order was made from: {source: such as crew:12, time: the hours, days or weeks in all, update: empty to leave their crew entry, cost to change only what they cost, or price to change what the client pays too}", required="false", @OA\Schema(type="string")),
 * )
 */
