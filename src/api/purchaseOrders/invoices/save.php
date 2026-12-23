<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/purchaseOrderInvoices.php';

if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:EDIT")) die("404");
$invalid = function ($message) { finish(false, ["code" => "PARAM-ERROR", "message" => $message]); };

//Changes an invoice if purchaseOrderInvoices_id is sent, and otherwise adds one to the purchase order
$invoice = null;
if (($_POST['purchaseOrderInvoices_id'] ?? "") !== "") {
    $invoice = purchaseOrderInvoiceById($_POST['purchaseOrderInvoices_id']);
    if (!$invoice) die("404");
}
$purchaseOrder = $invoice ? $invoice['purchaseOrder'] : purchaseOrderById($_POST['purchaseOrders_id'] ?? null);
if (!$purchaseOrder) die("404");
if (!$purchaseOrder['status']['issued']) $invalid("Issue the purchase order before adding the vendor's invoice");

$number = $_POST['number'] ?? "";
if (!is_string($number) or trim($number) === "" or mb_strlen(trim($number)) > 200) $invalid("Enter the invoice's number, up to 200 characters");
$date = vendorPaperworkDate($_POST['date'] ?? null);
if (!$date) $invalid("Enter the invoice's date");
$amount = moneyInputParse($_POST['amount'] ?? null, $AUTH->data['instance']['instances_config_currency']);
if ($amount === null or $amount === false or $amount > PURCHASE_ORDER_AMOUNT_LIMIT) $invalid("Enter the invoice's total, like 250.00");
$note = $_POST['note'] ?? "";
if (!is_string($note) or strlen($note) > 5000) $invalid("The note is too long");
foreach (purchaseOrderInvoices($purchaseOrder['purchaseOrders_id']) as $other) {
    if (mb_strtolower($other['purchaseOrderInvoices_number']) === mb_strtolower(trim($number)) and $other['purchaseOrderInvoices_id'] != ($invoice['purchaseOrderInvoices_id'] ?? null)) $invalid("Invoice " . $other['purchaseOrderInvoices_number'] . " is already on this purchase order");
}
$upload = purchaseOrderFileFromPost();

$save = ["purchaseOrderInvoices_number" => trim($number), "purchaseOrderInvoices_date" => $date, "purchaseOrderInvoices_amount" => intval($amount), "purchaseOrderInvoices_note" => trim($note) === "" ? null : trim($note)];
if ($invoice) {
    $id = $invoice['purchaseOrderInvoices_id'];
    $DBLIB->where("purchaseOrderInvoices_id", $id);
    if (!$DBLIB->update("purchaseOrderInvoices", $save)) finish(false);
} else {
    $id = $DBLIB->insert("purchaseOrderInvoices", $save + ["purchaseOrders_id" => $purchaseOrder['purchaseOrders_id'], "users_userid" => $AUTH->data['users_userid'], "purchaseOrderInvoices_created" => date("Y-m-d H:i:s")]);
    if (!$id) finish(false);
}
$warnings = [];
if ($upload) {
    $before = $bCMS->s3List(PURCHASE_ORDER_INVOICE_FILE_TYPE, $id);
    if (purchaseOrderStoreFile($upload, PURCHASE_ORDER_INVOICE_FILE_TYPE, $id, "Invoice " . trim($number) . " for " . $purchaseOrder['number'])) foreach ($before as $file) vendorPaperworkDeleteFile($file['s3files_id']);
    else $warnings[] = "The invoice was saved, but its file couldn't be stored";
}
$bCMS->auditLog($invoice ? "EDIT-INVOICE" : "ADD-INVOICE", "purchaseOrders", ($invoice ? "Changed" : "Added") . " the vendor's invoice " . trim($number) . " for " . purchaseOrderAmount(intval($amount)), $AUTH->data['users_userid'], null, null, $purchaseOrder['purchaseOrders_id']);
finish(true, null, ["purchaseOrderInvoices_id" => $id, "warnings" => $warnings]);

/** @OA\Post(
 *     path="/purchaseOrders/invoices/save.php",
 *     summary="Save a Vendor's Invoice",
 *     description="Note an invoice a vendor sent for a purchase order, or change one. A file can be sent as multipart/form-data in the field file; it takes the place of the one there was
Requires Instance Permission PURCHASE_ORDERS:EDIT",
 *     operationId="savePurchaseOrderInvoice",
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
 *     @OA\Parameter(name="purchaseOrders_id", in="query", description="The purchase order to add it to", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="purchaseOrderInvoices_id", in="query", description="The invoice to change, instead of adding one", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="number", in="query", description="The vendor's number for it", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="date", in="query", description="Its date, as YYYY-MM-DD", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="amount", in="query", description="Its total, as a decimal", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="note", in="query", description="A note", required="false", @OA\Schema(type="string")),
 * )
 */
