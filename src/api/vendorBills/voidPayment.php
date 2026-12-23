<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/vendorBills.php';

if (!$AUTH->instancePermissionCheck("VENDOR_BILLS:PAY")) die("404");
$payment = vendorPaymentById($_POST['vendorPayments_id'] ?? null);
if (!$payment) die("404");

$error = vendorPaymentVoid($payment['vendorPayments_id'], is_string($_POST['reason'] ?? null) ? mb_substr(trim($_POST['reason']), 0, 500) : "");
if ($error !== null) finish(false, ["code" => "PARAM-ERROR", "message" => $error]);
finish(true);

/** @OA\Post(
 *     path="/vendorBills/voidPayment.php",
 *     summary="Void a Vendor Payment",
 *     description="Void a payment to a vendor, or a credit from one. What it paid is owed again. It stays in the history
Requires Instance Permission VENDOR_BILLS:PAY",
 *     operationId="voidVendorPayment",
 *     tags={"vendorBills"},
 *     @OA\Response(
 *         response="200",
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
 *         ),
 *     ),
 *     @OA\Response(response="404", description="Permission Error"),
 *     @OA\Parameter(name="vendorPayments_id", in="query", description="The payment or credit", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="reason", in="query", description="Why", required="true", @OA\Schema(type="string")),
 * )
 */
