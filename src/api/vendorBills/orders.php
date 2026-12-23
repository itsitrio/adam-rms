<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/vendorBills.php';

if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:VIEW") or (!$AUTH->instancePermissionCheck("VENDOR_BILLS:CREATE") and !$AUTH->instancePermissionCheck("VENDOR_BILLS:EDIT"))) die("404");

$payee = vendorPayeeFromPost("vendorBills");
finish(true, null, ["orders" => vendorBillOrderChoices(vendorPayeeKey($payee, "vendorBills")), "terms" => $payee['vendors_id'] ? vendorById($payee['vendors_id'])['vendors_terms'] : null]);

/** @OA\Post(
 *     path="/vendorBills/orders.php",
 *     summary="Purchase Orders to Bill",
 *     description="The issued purchase orders for a vendor, that a bill from it can be for, with what has been received and billed on each. Amounts are in minor units
Requires Instance Permission PURCHASE_ORDERS:VIEW, and VENDOR_BILLS:CREATE or VENDOR_BILLS:EDIT",
 *     operationId="listVendorBillOrders",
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
 * )
 */
