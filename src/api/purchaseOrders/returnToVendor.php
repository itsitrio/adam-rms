<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/vendorBills.php';

if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:RECEIVE")) die("404");
$purchaseOrder = purchaseOrderById($_POST['purchaseOrders_id'] ?? null);
if (!$purchaseOrder) die("404");

$returned = purchaseOrderReturn($purchaseOrder['purchaseOrders_id'], purchaseOrderReceiptFromPost());
if (is_string($returned)) finish(false, ["code" => "PARAM-ERROR", "message" => $returned]);
vendorBillsCloseOrders([$purchaseOrder['purchaseOrders_id']]);
finish(true, null, ["purchaseOrderReceipts_id" => $returned['id']]);

/** @OA\Post(
 *     path="/purchaseOrders/returnToVendor.php",
 *     summary="Return a Subrental",
 *     description="Record that rented gear on a subrental purchase order has gone back to its vendor. No more than is out can be returned
Requires Instance Permission PURCHASE_ORDERS:RECEIVE",
 *     operationId="returnPurchaseOrder",
 *     tags={"purchaseOrders"},
 *     @OA\Response(
 *         response="200",
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
 *         ),
 *     ),
 *     @OA\Response(response="404", description="Permission Error"),
 *     @OA\Parameter(name="purchaseOrders_id", in="query", description="The purchase order", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="date", in="query", description="When it went back, as YYYY-MM-DD", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="note", in="query", description="A note", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="lines", in="query", description="A JSON list of what went back: {line: a line's ID, quantity}", required="true", @OA\Schema(type="string")),
 * )
 */
