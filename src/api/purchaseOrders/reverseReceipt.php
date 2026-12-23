<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/purchaseOrderReceiving.php';

if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:RECEIVE")) die("404");
$receipt = purchaseOrderReceiptById($_POST['purchaseOrderReceipts_id'] ?? null);
if (!$receipt) die("404");

$reason = is_string($_POST['reason'] ?? null) ? trim($_POST['reason']) : "";
if ($reason === "" or mb_strlen($reason) > 500) finish(false, ["code" => "PARAM-ERROR", "message" => "Say why it's being reversed, in up to 500 characters"]);
$reversed = purchaseOrderReverseReceipt($receipt, $reason);
if (is_string($reversed)) finish(false, ["code" => "PARAM-ERROR", "message" => $reversed]);
finish(true, null, ["warnings" => $reversed['warnings'], "assets" => array_map(fn($asset) => ["assets_id" => $asset['assets_id'], "assets_tag" => $asset['assets_tag'], "assetTypes_name" => $asset['assetTypes_name']], $reversed['assets'])]);

/** @OA\Post(
 *     path="/purchaseOrders/reverseReceipt.php",
 *     summary="Reverse a Receipt",
 *     description="Undo a receipt, or a return to the vendor. It stays in the purchase order's history. Crew entries it changed get the time they had back, unless they have been changed since. Assets that were added from it aren't deleted, and are listed in the response
Requires Instance Permission PURCHASE_ORDERS:RECEIVE",
 *     operationId="reversePurchaseOrderReceipt",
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
 *     @OA\Parameter(name="purchaseOrderReceipts_id", in="query", description="The receipt", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="reason", in="query", description="Why", required="true", @OA\Schema(type="string")),
 * )
 */
