<?php
require_once __DIR__ . '/common/headSecure.php';
require_once __DIR__ . '/common/libs/bCMS/vendorBills.php';
//The vendors' bills, or one of the other tabs: what has been received but not billed, and payments

$PAGEDATA['pageConfig'] = ["TITLE" => "Vendor Bills", "BREADCRUMB" => false];

if (!$AUTH->instancePermissionCheck("VENDOR_BILLS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['views'] = ["bills" => "Bills", "unbilled" => "Received, not billed", "payments" => "Payments"];
if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:VIEW")) unset($PAGEDATA['views']['unbilled']);
$view = (isset($_GET['view']) and is_string($_GET['view']) and isset($PAGEDATA['views'][$_GET['view']])) ? $_GET['view'] : "bills";
$PAGEDATA['view'] = $view;

$PAGEDATA['filters'] = [];
foreach (["q", "status", "due", "vendor", "project"] as $filter) $PAGEDATA['filters'][$filter] = (isset($_GET[$filter]) and is_string($_GET[$filter])) ? trim($_GET[$filter]) : "";
$page = (isset($_GET['page']) and is_string($_GET['page'])) ? max(1, min(1000000, intval($_GET['page']))) : 1;

if ($view == "bills") {
    $list = vendorBillsList($PAGEDATA['filters'], $page);
    $PAGEDATA['bills'] = $list['bills'];
    $PAGEDATA['pagination'] = ["page" => $page, "total" => $list['pages']];
    $PAGEDATA['pay'] = vendorPayDialog();
} elseif ($view == "unbilled") {
    $PAGEDATA['unbilled'] = vendorBillsUnbilled($PAGEDATA['filters']['vendor']);
} else {
    $PAGEDATA['pay'] = vendorPayDialog(); //To void one
    $PAGEDATA['payments'] = vendorPaymentRows($PAGEDATA['filters']['vendor'] !== "" ? "vendorPayments.vendors_id = ?" : "1=1", $PAGEDATA['filters']['vendor'] !== "" ? [$PAGEDATA['filters']['vendor']] : [], 200);
}

//What each filter can be: the vendors and projects are those that have bills, purchase orders or payments, and the ones being filtered by
$PAGEDATA['choices'] = ["status" => ["open" => "Anything owed"] + array_map(fn($status) => $status['name'], VENDOR_BILL_STATUSES), "due" => VENDOR_BILL_DUE];
$used = [
    "vendor" => ["vendors", "SELECT vendors_id FROM vendorBills WHERE vendorBills_deleted = 0 AND instances_id = ? UNION SELECT vendors_id FROM vendorPayments WHERE instances_id = ? UNION SELECT purchaseOrders.vendors_id FROM purchaseOrders JOIN purchaseOrderReceipts USING (purchaseOrders_id) WHERE purchaseOrders_deleted = 0 AND purchaseOrders.instances_id = ?", 3],
    "project" => ["projects", "SELECT COALESCE(vendorBillLines.projects_id, purchaseOrders.projects_id) FROM vendorBillLines JOIN vendorBills USING (vendorBills_id) LEFT JOIN purchaseOrders ON vendorBillLines.purchaseOrders_id = purchaseOrders.purchaseOrders_id WHERE vendorBillLines_deleted = 0 AND vendorBills_deleted = 0 AND vendorBills.instances_id = ?", 1],
];
foreach ($used as $filter => [$table, $sql, $times]) {
    $DBLIB->where($table . ".instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where($table . "." . $table . "_deleted", 0);
    $DBLIB->where("(" . $table . "." . $table . "_id = ? OR " . $table . "." . $table . "_id IN (" . $sql . "))", [$PAGEDATA['filters'][$filter], ...array_fill(0, $times, $AUTH->data['instance']['instances_id'])]);
    $DBLIB->orderBy($table . "." . $table . "_name", "ASC");
    $PAGEDATA['choices'][$filter] = array_column($DBLIB->get($table, null, [$table . "." . $table . "_id", $table . "." . $table . "_name"]), $table . "_name", $table . "_id");
}

echo $TWIG->render('vendorBills.twig', $PAGEDATA);
