<?php
require_once __DIR__ . '/engine.php';

/**
 * The accounting export: invoices, bills and payments of a period as rows for accounting software to import.
 *
 * It is one file rather than one for each kind, so that an import only has to be set up once, and so that the rows of a
 * document stay together in date order. "Type" tells the kinds apart, and the page can export one of them alone.
 *
 * Every row has all of ACCOUNTING_COLUMNS. They and the types must not be renamed or moved, as people's imports rely on them: a
 * new column goes at the end. The rows with the same "Document ID" are one document, and their amounts add up to what it comes
 * to. Amounts are always what the document says, so nothing is a debit or a credit: a bill for 50.00 and the payment of it are both 50.00.
 */
const ACCOUNTING_COLUMNS = ["Type", "Document ID", "Document number", "Date", "Due date", "Name", "Description", "Category", "Account code", "Project", "Purchase order", "Method", "Reference", "Applies to", "Amount", "Currency"];
//The kinds that can be exported, and the permission each needs besides FINANCE:REPORTS:VIEW
const ACCOUNTING_KINDS = [
    "invoices" => ["name" => "Client invoices", "permission" => "FINANCE:PAYMENTS_LEDGER:VIEW", "description" => "Each line of the invoices that aren't void, by the date of their newest revision. Deposit invoices have one row, for Client deposits. Invoices from before the app kept what each one bills aren't here."],
    "clientPayments" => ["name" => "Payments received", "permission" => "FINANCE:PAYMENTS_LEDGER:VIEW", "description" => "Each payment, with the invoice it is for if it was recorded for one."],
    "clientCredits" => ["name" => "Deposits and credit used", "permission" => "FINANCE:PAYMENTS_LEDGER:VIEW", "description" => "How much of an invoice was to be paid from a deposit or other money the client had already paid."],
    "vendorBills" => ["name" => "Vendor bills", "permission" => "VENDOR_BILLS:VIEW", "description" => "Each line of the bills that have been approved, then their sales tax and shipping."],
    "vendorPayments" => ["name" => "Payments to vendors", "permission" => "VENDOR_BILLS:VIEW", "description" => "A row for each bill a payment went to, and one for what hasn't been put to a bill. Discounts for paying early are documents of their own."],
    "vendorCredits" => ["name" => "Vendor credits", "permission" => "VENDOR_BILLS:VIEW", "description" => "Credits from vendors, with a row for each bill they went to. One used on a bill for several projects has a row for each project, shared out as the bill is."],
];

/** The kinds the user can export */
function accountingKinds(): array
{
    global $AUTH;
    return array_filter(ACCOUNTING_KINDS, fn($kind) => $AUTH->instancePermissionCheck($kind['permission']));
}

/** The rows of these kinds that are dated in the context's period, by date: each a list in the order of ACCOUNTING_COLUMNS */
function accountingRows(ReportContext $ctx, array $kinds): array
{
    global $DBLIB;
    $codes = documentSettingsStored()['accountCodes'];
    $rows = [];
    //$account is a key of ACCOUNT_CODES
    $add = function (string $type, string $id, string $date, string $account, $amount, array $more) use (&$rows, $codes, $ctx) {
        $row = array_fill_keys(ACCOUNTING_COLUMNS, "");
        $rows[] = array_replace($row, ["Type" => $type, "Document ID" => $id, "Date" => substr($date, 0, 10), "Category" => ACCOUNT_CODES[$account], "Account code" => $codes[$account], "Amount" => $ctx->decimal($ctx->money($amount)), "Currency" => $ctx->currency->getCode()], $more);
    };
    $between = [$ctx->start . " 00:00:00", $ctx->end . " 23:59:59"];
    $projects = array_intersect_key(ACCOUNTING_KINDS, array_flip($kinds)) ? reportProjects($ctx) : [];

    if (array_intersect($kinds, ["invoices", "clientCredits"])) {
        $DBLIB->where("instances_id", $ctx->instanceId);
        $DBLIB->where("documents_type", "invoice");
        $DBLIB->where("documents_kind", null, "IS NOT");
        $DBLIB->where("documents_deleted", 0);
        $DBLIB->where("documents_created", $between, "BETWEEN");
        $with = array_column($DBLIB->get("documents", null, ["DISTINCT projects_id"]) ?: [], "projects_id");
        $invoices = array_filter(invoicesOf($with), fn($invoice) => $invoice['inForce'] and $ctx->inPeriod($invoice['documents_created']) and isset($projects[$invoice['projects_id']]));
        $billed = invoicesBilled($invoices);
        foreach ($invoices as $key => $invoice) {
            $number = $key;
            $project = $projects[$invoice['projects_id']];
            if ($invoice['documents_number'] === null) $number = "imported-" . $invoice['documents_id'];
            $about = ["Document number" => $invoice['printed'], "Due date" => $invoice['documents_dueDate'] ?? "", "Name" => $project['clients_name'] ?? "", "Project" => $project['projects_name']];
            if (in_array("invoices", $kinds)) {
                if ($invoice['documents_kind'] == "deposit") $add("Invoice", "invoice-" . $number, $invoice['documents_created'], "deposits", $invoice['documents_total'], ["Description" => "Deposit"] + $about);
                else foreach ($billed[$key]['billed'] as $bill) $add("Invoice", "invoice-" . $number, $invoice['documents_created'], ["subHire" => "subrentalRevenue", "sales" => "salesRevenue", "staff" => "laborRevenue"][$bill['line']['group']] ?? "equipmentRevenue", $bill['amount'],
                    ["Description" => $bill['line']['description'], "Project" => $projects[$bill['line']['project']]['projects_name'] ?? $project['projects_name']] + $about);
            }
            if (in_array("clientCredits", $kinds) and $invoice['documents_kind'] != "deposit" and $invoice['documents_credit'] > 0) $add("Client credit used", "client-credit-" . $number, $invoice['documents_created'], "deposits", $invoice['documents_credit'], ["Description" => "Deposits and other credit used", "Applies to" => $invoice['printed'], "Due date" => ""] + $about);
        }
    }
    if (in_array("clientPayments", $kinds)) {
        $numbers = [];
        $payments = array_filter(reportPayments($ctx, [1], null, $ctx->start, $ctx->end), fn($payment) => $payment['projects_deleted'] == 0);
        $ids = array_filter(array_unique(array_column($payments, "documents_id")));
        if ($ids) {
            $DBLIB->where("instances_id", $ctx->instanceId);
            $DBLIB->where("documents_id", $ids, "IN");
            foreach ($DBLIB->get("documents", null, ["documents_id", "documents_prefix", "documents_number", "documents_created"]) as $document) $numbers[$document['documents_id']] = DocumentNumbers::printed($document + ["documents_revision" => 1]);
        }
        foreach ($payments as $payment) $add("Payment received", "payment-" . $payment['payments_id'], $payment['payments_date'], "paymentsReceived", $payment['total'], [
            "Name" => $payment['clients_name'] ?? "", "Description" => (string) $payment['payments_comment'], "Project" => $payment['projects_name'], "Method" => (string) $payment['payments_method'], "Reference" => (string) $payment['payments_reference'], "Applies to" => $numbers[$payment['documents_id'] ?? 0] ?? "",
        ]);
    }
    if (in_array("vendorBills", $kinds)) {
        $bills = vendorBillRows("vendorBills_approved IS NOT NULL AND vendorBills_status NOT IN ('draft', 'void') AND vendorBills_date BETWEEN ? AND ?", [$ctx->start, $ctx->end], "vendorBills_date, vendorBills_id");
        $lines = vendorBillLinesOf(array_column($bills, "vendorBills_id"));
        foreach ($bills as $bill) {
            $about = ["Document number" => $bill['vendorBills_number'], "Due date" => $bill['vendorBills_dueDate'] ?? "", "Name" => $bill['vendorBills_payeeName'], "Reference" => ""];
            $row = fn($account, $amount, $more) => $add("Vendor bill", "vendor-bill-" . $bill['vendorBills_id'], $bill['vendorBills_date'], $account, $amount, $more + $about);
            foreach ($lines[$bill['vendorBills_id']] as $line) $row($line['purchaseOrders_type'] ? $line['purchaseOrders_type'] . "Cost" : "expenses", $line['vendorBillLines_amount'], ["Description" => (string) $line['vendorBillLines_description'], "Project" => $line['projects_name'] ?? "", "Purchase order" => $line['number'] ?? ""]);
            if (intval($bill['vendorBills_tax']) != 0) $row("salesTax", $bill['vendorBills_tax'], ["Description" => "Sales tax"]);
            if (intval($bill['vendorBills_shipping']) != 0) $row("shipping", $bill['vendorBills_shipping'], ["Description" => "Shipping"]);
        }
    }
    if (array_intersect($kinds, ["vendorPayments", "vendorCredits"])) {
        $payments = array_reverse(vendorPaymentRows("vendorPayments_deleted = 0 AND vendorPayments_date BETWEEN ? AND ?", [$ctx->start, $ctx->end]));
        $lines = vendorBillLinesOf(array_merge([], ...array_map(fn($payment) => array_column($payment['bills'], "vendorBills_id"), $payments)));
        foreach ($payments as $payment) {
            $isCredit = $payment['vendorPayments_type'] == "credit";
            if (!in_array($isCredit ? "vendorCredits" : "vendorPayments", $kinds)) continue;
            $about = ["Name" => $payment['vendorPayments_payeeName'], "Description" => (string) $payment['vendorPayments_note'], "Method" => (string) $payment['vendorPayments_method'], "Reference" => (string) $payment['vendorPayments_reference']];
            $row = fn($bill, $amount, $project = "") => $add($isCredit ? "Vendor credit" : "Vendor payment", ($isCredit ? "vendor-credit-" : "vendor-payment-") . $payment['vendorPayments_id'], $payment['vendorPayments_date'], $isCredit ? "vendorCredits" : "vendorPayments", $amount, ["Applies to" => $bill, "Project" => $project] + $about);
            foreach ($payment['bills'] as $bill) {
                $amount = intval($bill['vendorPaymentAllocations_amount']);
                //A credit lowers what the projects on the bill cost, so says which they are
                $byProject = $isCredit ? [] : ["" => $amount];
                if ($isCredit) foreach (vendorBillSplit($lines[$bill['vendorBills_id']], $amount) as $i => $share) $byProject[$lines[$bill['vendorBills_id']][$i]['project'] ?? ""][] = $share;
                foreach ($byProject as $id => $share) if (($share = array_sum((array) $share)) != 0) $row($bill['vendorBills_number'], $share, $projects[$id]['projects_name'] ?? "");
            }
            if ($payment['unapplied'] != 0) $row("", $payment['unapplied']);
            foreach ($payment['bills'] as $bill) if (intval($bill['vendorPaymentAllocations_discount']) != 0) $add("Vendor discount", "vendor-discount-" . $payment['vendorPayments_id'], $payment['vendorPayments_date'], "vendorDiscounts", $bill['vendorPaymentAllocations_discount'], ["Applies to" => $bill['vendorBills_number'], "Description" => "Discount for paying early"] + $about);
        }
    }
    usort($rows, fn($a, $b) => $a['Date'] <=> $b['Date']); //Keeps the order of those on the same day, so a document's rows stay together
    return array_map("array_values", $rows);
}
