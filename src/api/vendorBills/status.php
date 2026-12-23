<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/vendorBills.php';

$bill = vendorBillById($_POST['vendorBills_id'] ?? null);
$action = $_POST['action'] ?? null;
if (!$AUTH->instancePermissionCheck("VENDOR_BILLS:EDIT") and !$AUTH->instancePermissionCheck("VENDOR_BILLS:APPROVE")) die("404");
if (!$bill) die("404");
if (!is_string($action) or !isset(VENDOR_BILL_ACTIONS[$action])) finish(false, ["code" => "PARAM-ERROR", "message" => "Action not recognized"]);
if (!$AUTH->instancePermissionCheck(vendorBillActionPermission($bill, $action))) finish(false, ["code" => "AUTH-ERROR", "message" => "You don't have permission to do that to this bill"]);

$result = vendorBillSetStatus($bill['vendorBills_id'], $action, is_string($_POST['reason'] ?? null) ? mb_substr(trim($_POST['reason']), 0, 500) : "");
if (is_string($result)) finish(false, ["code" => "PARAM-ERROR", "message" => $result]);
finish(true, null, $result);

/** @OA\Post(
 *     path="/vendorBills/status.php",
 *     summary="Change a Vendor Bill's Status",
 *     description="Submit a bill for approval, approve it, take back its approval, dispute it, resolve a dispute or void it. A bill with anything paid on it can't be voided until its payments are. Bills are never deleted
Requires Instance Permission VENDOR_BILLS:EDIT, or VENDOR_BILLS:APPROVE to approve one, or to take back, put back or void what has been approved",
 *     operationId="changeVendorBillStatus",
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
 *     @OA\Parameter(name="vendorBills_id", in="query", description="The bill", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="action", in="query", description="submit, approve, sendBack (to draft), unapprove, dispute, resolve or void", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="reason", in="query", description="Why. Needed for dispute and void", required="false", @OA\Schema(type="string")),
 * )
 */
