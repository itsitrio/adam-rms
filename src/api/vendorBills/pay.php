<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/vendorBills.php';

if (!$AUTH->instancePermissionCheck("VENDOR_BILLS:PAY")) die("404");

$bills = vendorPaymentAllocationsFromPost();
foreach (array_keys($bills) as $id) if (!vendorBillById($id)) die("404");
$payee = count($bills) > 0 ? null : vendorPayeeFromPost("vendorPayments");
$paid = vendorPaymentRecord(vendorPaymentFromPost("payment"), $bills, $payee);
if (is_string($paid)) finish(false, ["code" => "PARAM-ERROR", "message" => $paid]);
finish(true, null, ["vendorPayments_id" => $paid['id'], "unapplied" => $paid['unapplied'], "warnings" => $paid['warnings']]);

/** @OA\Post(
 *     path="/vendorBills/pay.php",
 *     summary="Pay Vendor Bills",
 *     description="Record a payment to a vendor, for one or more of its approved bills. Nothing is sent to a bank. What is left over after the bills is credit, to use on a later one. Without bills, all of it is
Requires Instance Permission VENDOR_BILLS:PAY",
 *     operationId="payVendorBills",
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
 *     @OA\Parameter(name="bills", in="query", description="What goes to each bill: a JSON list of {bill: ID, amount, discount: taken off as well for paying early}", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="vendors_id", in="query", description="The vendor. Or payeeUser (a user's ID) or payeeName, for someone who isn't a vendor", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="date", in="query", description="As YYYY-MM-DD", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="amount", in="query", description="The whole payment, as a decimal", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="method", in="query", description="Such as Check, ACH, Card or Cash", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="reference", in="query", description="Such as the check number", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="note", in="query", description="A note", required="false", @OA\Schema(type="string")),
 * )
 */
