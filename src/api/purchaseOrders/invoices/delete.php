<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/purchaseOrderInvoices.php';

if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:EDIT")) die("404");
$invoice = purchaseOrderInvoiceById($_POST['purchaseOrderInvoices_id'] ?? null);
if (!$invoice) die("404");

$DBLIB->where("purchaseOrderInvoices_id", $invoice['purchaseOrderInvoices_id']);
if (!$DBLIB->update("purchaseOrderInvoices", ["purchaseOrderInvoices_deleted" => 1])) finish(false);
foreach ($bCMS->s3List(PURCHASE_ORDER_INVOICE_FILE_TYPE, $invoice['purchaseOrderInvoices_id']) as $file) vendorPaperworkDeleteFile($file['s3files_id']);
$bCMS->auditLog("DELETE-INVOICE", "purchaseOrders", "Deleted the vendor's invoice " . $invoice['purchaseOrderInvoices_number'] . " for " . purchaseOrderAmount(intval($invoice['purchaseOrderInvoices_amount'])), $AUTH->data['users_userid'], null, null, $invoice['purchaseOrders_id']);
finish(true);

/** @OA\Post(
 *     path="/purchaseOrders/invoices/delete.php",
 *     summary="Delete a Vendor's Invoice",
 *     description="Take a vendor's invoice, and its file, off a purchase order
Requires Instance Permission PURCHASE_ORDERS:EDIT",
 *     operationId="deletePurchaseOrderInvoice",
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
 *     @OA\Parameter(name="purchaseOrderInvoices_id", in="query", description="The invoice", required="true", @OA\Schema(type="number")),
 * )
 */
