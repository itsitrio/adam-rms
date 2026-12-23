<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/vendorBills.php';

if (!$AUTH->instancePermissionCheck("VENDOR_BILLS:PAY")) die("404");
$credit = vendorPaymentById($_POST['vendorPayments_id'] ?? null);
if (!$credit) die("404");

$bills = vendorPaymentAllocationsFromPost();
foreach (array_keys($bills) as $id) if (!vendorBillById($id)) die("404");
foreach ($bills as $allocation) if ($allocation['discount'] > 0) finish(false, ["code" => "PARAM-ERROR", "message" => "A discount can only be taken with a payment"]);
$applied = vendorPaymentApply($credit['vendorPayments_id'], $bills, date("Y-m-d"));
if (is_string($applied)) finish(false, ["code" => "PARAM-ERROR", "message" => $applied]);
finish(true, null, $applied);

/** @OA\Post(
 *     path="/vendorBills/applyCredit.php",
 *     summary="Use a Vendor Credit",
 *     description="Use what is left of a vendor's credit, or of a payment that was for too much, on that vendor's approved bills
Requires Instance Permission VENDOR_BILLS:PAY",
 *     operationId="applyVendorCredit",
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
 *     @OA\Parameter(name="vendorPayments_id", in="query", description="The credit or payment", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="bills", in="query", description="A JSON list of {bill: ID, amount}", required="true", @OA\Schema(type="string")),
 * )
 */
