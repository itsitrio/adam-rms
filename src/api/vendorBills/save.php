<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/vendorBills.php';

$bill = null;
if (($_POST['vendorBills_id'] ?? "") !== "") {
    if (!$AUTH->instancePermissionCheck("VENDOR_BILLS:EDIT")) die("404");
    $bill = vendorBillById($_POST['vendorBills_id']);
    if (!$bill) die("404");
} elseif (!$AUTH->instancePermissionCheck("VENDOR_BILLS:CREATE")) die("404");

[$fields, $lines] = vendorBillFromPost($bill);
$upload = purchaseOrderFileFromPost();
$saved = vendorBillSave($bill['vendorBills_id'] ?? null, $fields, $lines, ($_POST['submit'] ?? "") === "1");
if (is_string($saved)) finish(false, ["code" => "PARAM-ERROR", "message" => $saved]);
if ($upload and !purchaseOrderStoreFile($upload, VENDOR_BILL_FILE_TYPE, $saved['id'], "Bill " . ($fields['vendorBills_number'] ?? $bill['vendorBills_number']))) $saved['warnings'][] = "The bill was saved, but its file couldn't be stored";
finish(true, null, ["vendorBills_id" => $saved['id'], "status" => $saved['status'], "warnings" => $saved['warnings']]);

/** @OA\Post(
 *     path="/vendorBills/save.php",
 *     summary="Save a Vendor Bill",
 *     description="Enter a bill from a vendor, or change one that hasn't been approved. When changing one, only what is sent changes. The note and due date can be changed later too. A file can be sent as multipart/form-data in the field file. Warnings say what doesn't match its purchase orders, and whether it looks like another bill. The same number from the same vendor is refused
Requires Instance Permission VENDOR_BILLS:CREATE, or VENDOR_BILLS:EDIT to change one",
 *     operationId="saveVendorBill",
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
 *     @OA\Parameter(name="vendorBills_id", in="query", description="The bill to change, instead of adding one", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="vendors_id", in="query", description="The vendor. Or payeeUser (a user's ID) or payeeName, for someone who isn't a vendor", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="number", in="query", description="The vendor's number for it", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="date", in="query", description="Its date, as YYYY-MM-DD", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="amount", in="query", description="Its total, as a decimal", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="tax", in="query", description="How much of the total is sales tax, if the lines don't have it in them. Also shipping", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="terms", in="query", description="Such as Net 30. The purchase order's or the vendor's if it isn't sent", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="dueDate", in="query", description="As YYYY-MM-DD. Worked out from the terms if it is empty", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="note", in="query", description="A note", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="lines", in="query", description="What it is for: a JSON list of {purchaseOrder: ID, receiptLine: optionally the ID of the line of a receipt, quantity, amount} or, for an expense, {description, amount, project: optional ID, addsCost: false if one of the project's own lines already has its cost}. With only one line, the amount can be left out", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="submit", in="query", description="1 to submit it for approval too", required="false", @OA\Schema(type="string")),
 * )
 */
