<?php
require_once __DIR__ . '/purchaseOrderReceiving.php';

/**
 * The vendors' own invoices, noted against the purchase orders they are for: their number, date, total and a file. There can
 * be several for one purchase order. They have no status here: nothing is approved or paid. A vendor bill can refer to one
 * by its purchaseOrderInvoices_id, and to the lines of the receipts it is for.
 */

const PURCHASE_ORDER_INVOICE_FILE_TYPE = 26; //s3files_meta_type of an invoice's file, whose subType is its purchaseOrderInvoices_id

/** One of the business's invoices, with its purchase order as "purchaseOrder", or null. The ID can be as it was sent in a request */
function purchaseOrderInvoiceById($id): ?array
{
    global $DBLIB;
    if (!is_scalar($id) or !ctype_digit((string) $id)) return null;
    $DBLIB->where("purchaseOrderInvoices_id", $id);
    $DBLIB->where("purchaseOrderInvoices_deleted", 0);
    $invoice = $DBLIB->getOne("purchaseOrderInvoices");
    $purchaseOrder = $invoice ? purchaseOrderById($invoice['purchaseOrders_id']) : null;
    return $purchaseOrder ? $invoice + ["purchaseOrder" => $purchaseOrder] : null;
}

/** The invoices of a purchase order, or with $column "vendors_id" of a vendor, newest first. Each has its "files" and its purchase order's "number" */
function purchaseOrderInvoices(int $id, string $column = "purchaseOrders_id", ?int $limit = null): array
{
    global $DBLIB, $AUTH, $bCMS;
    $DBLIB->join("purchaseOrders", "purchaseOrderInvoices.purchaseOrders_id=purchaseOrders.purchaseOrders_id", "INNER");
    $DBLIB->join("documents", "purchaseOrders.documents_id=documents.documents_id", "LEFT");
    $DBLIB->where("purchaseOrders.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("purchaseOrders.purchaseOrders_deleted", 0);
    $DBLIB->where("purchaseOrders." . $column, $id);
    $DBLIB->where("purchaseOrderInvoices.purchaseOrderInvoices_deleted", 0);
    $DBLIB->orderBy("purchaseOrderInvoices.purchaseOrderInvoices_date", "DESC");
    $DBLIB->orderBy("purchaseOrderInvoices.purchaseOrderInvoices_id", "DESC");
    return array_map(fn($invoice) => $invoice + ["files" => $bCMS->s3List(PURCHASE_ORDER_INVOICE_FILE_TYPE, $invoice['purchaseOrderInvoices_id'])],
        $DBLIB->get("purchaseOrderInvoices", $limit, ["purchaseOrderInvoices.*", "CONCAT(documents.documents_prefix, documents.documents_number) AS number"]));
}

/**
 * How what has been invoiced for a purchase order compares with what was received of it
 *
 * @param int $received the total of purchaseOrderReceivedTotals()
 * @return ?array ["invoiced" => int, "received" => int, "difference" => int, more than nothing if the vendor asks for too much], or null without an invoice
 */
function purchaseOrderInvoicesMatch(array $invoices, int $received): ?array
{
    if (count($invoices) == 0) return null;
    $invoiced = array_sum(array_map("intval", array_column($invoices, "purchaseOrderInvoices_amount")));
    return ["invoiced" => $invoiced, "received" => $received, "difference" => $invoiced - $received];
}
