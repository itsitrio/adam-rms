<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/vendorBills.php';

if (!$AUTH->instancePermissionCheck("VENDOR_BILLS:PAY")) die("404");

$credit = vendorPaymentRecord(vendorPaymentFromPost("credit"), [], vendorPayeeFromPost("vendorPayments"));
if (is_string($credit)) finish(false, ["code" => "PARAM-ERROR", "message" => $credit]);
finish(true, null, ["vendorPayments_id" => $credit['id']]);

/** @OA\Post(
 *     path="/vendorBills/credit.php",
 *     summary="Record a Vendor Credit",
 *     description="Record a credit that a vendor gave, to use on its bills with applyCredit.php
Requires Instance Permission VENDOR_BILLS:PAY",
 *     operationId="recordVendorCredit",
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
 *     @OA\Parameter(name="vendors_id", in="query", description="The vendor. Or payeeUser (a user's ID) or payeeName, for someone who isn't a vendor", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="date", in="query", description="As YYYY-MM-DD", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="amount", in="query", description="As a decimal", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="reference", in="query", description="The credit note's number", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="note", in="query", description="A note", required="false", @OA\Schema(type="string")),
 * )
 */
