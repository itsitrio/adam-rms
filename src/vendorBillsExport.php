<?php
require_once __DIR__ . '/common/headSecure.php';
require_once __DIR__ . '/common/libs/bCMS/vendorBills.php';
require_once __DIR__ . '/common/libs/reports/csv.php';
//The bills, with the filters of their page, or the payments, as a CSV file

if (!$AUTH->instancePermissionCheck("VENDOR_BILLS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$formatter = new Money\Formatter\DecimalMoneyFormatter(new Money\Currencies\ISOCurrencies());
$currency = new Money\Currency($AUTH->data['instance']['instances_config_currency']);
$decimal = fn($amount) => $amount === null ? "" : $formatter->format(new Money\Money($amount, $currency));

if (($_GET['type'] ?? "bills") === "payments") {
    $vendor = (isset($_GET['vendor']) and is_string($_GET['vendor'])) ? trim($_GET['vendor']) : "";
    $payments = vendorPaymentRows($vendor !== "" ? "vendorPayments.vendors_id = ?" : "1=1", $vendor !== "" ? [$vendor] : []);
    $write = csvStart("vendor-payments-" . date("Y-m-d"));
    $write(["Date", "Type", "Vendor", "Amount", "Discount taken", "Not used yet", "Method", "Reference", "Bills", "Note", "Recorded by", "Voided", "Why it was voided"]);
    foreach ($payments as $payment) $write([
        $payment['vendorPayments_date'], $payment['vendorPayments_type'] == "credit" ? "Credit" : "Payment", $payment['vendorPayments_payeeName'], $decimal($payment['vendorPayments_amount']), $decimal($payment['discount']), $decimal($payment['unapplied']),
        $payment['vendorPayments_method'], $payment['vendorPayments_reference'], implode("; ", array_column($payment['bills'], "vendorBills_number")), $payment['vendorPayments_note'], $payment['recordedByName'],
        $payment['vendorPayments_deleted'] ? substr($payment['vendorPayments_voided'], 0, 10) : "", $payment['vendorPayments_voidedReason'],
    ]);
    exit;
}

$filters = [];
foreach (["q", "status", "due", "vendor", "project"] as $filter) if (isset($_GET[$filter]) and is_string($_GET[$filter])) $filters[$filter] = $_GET[$filter];
$bills = vendorBillsList($filters, null)['bills'];
$write = csvStart("vendor-bills-" . date("Y-m-d"));
$write(["Number", "Vendor", "Status", "Bill date", "Due date", "Terms", "Purchase orders", "Expenses", "Projects", "Sales tax", "Shipping", "Total", "Paid", "Discount taken", "Owed", "Days overdue", "Approved", "Approved by", "Entered by", "Note"]);
foreach ($bills as $bill) $write([
    $bill['vendorBills_number'], $bill['vendorBills_payeeName'], $bill['status']['name'], $bill['vendorBills_date'], $bill['vendorBills_dueDate'], $bill['vendorBills_terms'],
    implode("; ", array_unique(array_filter(array_column($bill['lines'], "number")))), implode("; ", array_column(array_filter($bill['lines'], fn($line) => !$line['purchaseOrders_id']), "vendorBillLines_description")), implode("; ", array_unique(array_filter(array_column($bill['lines'], "projects_name")))),
    $decimal($bill['vendorBills_tax']), $decimal($bill['vendorBills_shipping']), $decimal($bill['vendorBills_amount']), $decimal($bill['paid']), $decimal($bill['discount']), $decimal($bill['balance']), $bill['daysOverdue'],
    substr((string) $bill['vendorBills_approved'], 0, 10), $bill['vendorBills_approved'] ? ($bill['vendorBills_approvedBy'] ? $bill['approvedByName'] : "Automatic") : "", $bill['enteredByName'], $bill['vendorBills_note'],
]);
