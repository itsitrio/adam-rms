<?php
require_once __DIR__ . '/common/headSecure.php';
require_once __DIR__ . '/common/libs/bCMS/vendorBills.php';
//One vendor's bill, or without an id, a new one: for a purchase order or a vendor if one is given

if (!$AUTH->instancePermissionCheck("VENDOR_BILLS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$lines = [];
if (isset($_GET['id'])) {
    $bill = vendorBillById($_GET['id']);
    if (!$bill) die($TWIG->render('404.twig', $PAGEDATA));
    $id = $bill['vendorBills_id'];
    $lines = vendorBillLinesOf([$id])[$id];
    $PAGEDATA['match'] = vendorBillMatch($bill, $lines);
    $PAGEDATA['paperwork'] = $bill['status']['open'] ? vendorBillPaperwork($bill['vendors_id']) : [];
    $PAGEDATA['own'] = $bill['vendorBills_status'] == "awaiting" ? vendorBillOwn($bill) : null;
    $PAGEDATA['actions'] = array_filter(vendorBillActions($bill), fn($action) => $AUTH->instancePermissionCheck(vendorBillActionPermission($bill, $action)), ARRAY_FILTER_USE_KEY);
    $PAGEDATA['payments'] = vendorPaymentsOfBill($id);
    $PAGEDATA['pay'] = vendorPayDialog($bill['payee']);
    $PAGEDATA['payTo'] = vendorPayTo($bill, "vendorBills");
    $PAGEDATA['history'] = vendorBillHistory($id);
    $PAGEDATA['files'] = $bCMS->s3List(VENDOR_BILL_FILE_TYPE, $id);
    $discount = vendorBillTerms($bill['vendorBills_terms'], $bill['vendorBills_date'])['discount'];
    if ($discount and in_array($bill['vendorBills_status'], ["draft", "awaiting", ...VENDOR_BILL_PAYABLE], true)) $PAGEDATA['discountOffer'] = ["amount" => vendorBillDiscount($bill, $discount['until']), "until" => $discount['until']];
    //Once it's approved only the note and due date can be changed, and nothing on a void one
    $PAGEDATA['canEdit'] = ($AUTH->instancePermissionCheck("VENDOR_BILLS:EDIT") and $bill['vendorBills_status'] != "void");
    $PAGEDATA['canEditMoney'] = ($PAGEDATA['canEdit'] and $bill['status']['editable']);
} else {
    if (!$AUTH->instancePermissionCheck("VENDOR_BILLS:CREATE")) die($TWIG->render('404.twig', $PAGEDATA));
    $bill = ["vendors_id" => null, "vendorBills_payeeUser" => null, "vendorBills_payeeName" => "", "vendorBills_number" => "", "vendorBills_date" => date("Y-m-d"), "vendorBills_terms" => null, "vendorBills_dueDate" => null,
        "vendorBills_amount" => null, "vendorBills_tax" => null, "vendorBills_shipping" => null, "vendorBills_note" => null];
    $purchaseOrder = (isset($_GET['purchaseOrder']) and $AUTH->instancePermissionCheck("PURCHASE_ORDERS:VIEW")) ? purchaseOrderById($_GET['purchaseOrder']) : null;
    if ($purchaseOrder and $purchaseOrder['status']['issued']) {
        $bill = array_replace($bill, ["vendors_id" => $purchaseOrder['vendors_id'], "vendorBills_payeeUser" => $purchaseOrder['purchaseOrders_payeeUser'], "vendorBills_payeeName" => $purchaseOrder['purchaseOrders_payeeName'], "vendorBills_terms" => $purchaseOrder['purchaseOrders_terms']]);
        $PAGEDATA['startWith'] = $purchaseOrder['purchaseOrders_id'];
    } elseif (isset($_GET['vendor']) and $AUTH->instancePermissionCheck("VENDORS:VIEW") and $vendor = vendorById($_GET['vendor'])) {
        $bill = array_replace($bill, ["vendors_id" => $vendor['vendors_id'], "vendorBills_payeeName" => $vendor['vendors_name'], "vendorBills_terms" => $vendor['vendors_terms']]);
    }
    $PAGEDATA['canEdit'] = $PAGEDATA['canEditMoney'] = true;
}
$PAGEDATA['bill'] = $bill;
$PAGEDATA['orders'] = ($PAGEDATA['canEditMoney'] and $bill['vendorBills_payeeName'] !== "" and $AUTH->instancePermissionCheck("PURCHASE_ORDERS:VIEW")) ? vendorBillOrderChoices(vendorPayeeKey($bill, "vendorBills"), array_column($lines, "purchaseOrders_id")) : [];
$PAGEDATA['lines'] = $lines;

//The projects an expense can be for. Archived ones and those of a type without purchasing aren't offered, but those that lines are already for are
$PAGEDATA['projects'] = [];
if ($PAGEDATA['canEditMoney']) {
    $current = implode(",", array_map("intval", [0, ...array_filter(array_column($lines, "projects_id"))]));
    projectTypeWhere("purchasing", (int) $AUTH->data['instance']['instances_id'], array_column($lines, "projects_id"));
    $DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects.projects_deleted", 0);
    $DBLIB->where($AUTH->instancePermissionCheck("PROJECTS:VIEW") ? "(projects.projects_archived = 0 OR projects.projects_id IN ($current))" : "projects.projects_id IN ($current)");
    $DBLIB->orderBy("projects.projects_name", "ASC");
    $PAGEDATA['projects'] = $DBLIB->get("projects", null, ["projects.projects_id", "projects.projects_name"]);
}
$PAGEDATA['locale'] = str_replace("_", "-", moneyLocale());
$PAGEDATA['filesStored'] = vendorPaperworkFilesOn();

$PAGEDATA['pageConfig'] = ["TITLE" => isset($_GET['id']) ? "Bill " . $bill['vendorBills_number'] : "New Vendor Bill", "BREADCRUMB" => false];
echo $TWIG->render('vendorBill.twig', $PAGEDATA);
