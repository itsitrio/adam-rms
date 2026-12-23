<?php
require_once __DIR__ . '/common/headSecure.php';
require_once __DIR__ . '/common/libs/bCMS/purchaseOrders.php';
require_once __DIR__ . '/common/libs/bCMS/vendorPaperwork.php';
require_once __DIR__ . '/common/libs/bCMS/vendorBills.php';
//One vendor: its details, who it is linked to, its purchase orders, bills and payments, and its paperwork

if (!$AUTH->instancePermissionCheck("VENDORS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));
$vendor = vendorById($_GET['id'] ?? null);
if (!$vendor) die($TWIG->render('404.twig', $PAGEDATA));

//A client that has been deleted no longer counts, and one is only named to those who can see clients
$client = ($vendor['linkedClient'] and $AUTH->instancePermissionCheck("CLIENTS:VIEW")) ? vendorClientById($vendor['linkedClient']) : null;
$PAGEDATA['vendor'] = array_replace($vendor, ["clients_id" => $vendor['linkedClient'], "clients_name" => $client['clients_name'] ?? null]);
$PAGEDATA['linkedUser'] = vendorUser($vendor);
$PAGEDATA['unlinkedClients'] = ($AUTH->instancePermissionCheck("VENDORS:EDIT") and $AUTH->instancePermissionCheck("CLIENTS:VIEW")) ? clientsWithoutVendor() : [];

if ($AUTH->instancePermissionCheck("PURCHASE_ORDERS:VIEW")) {
    $list = purchaseOrdersList(["vendor" => $vendor['vendors_id']], 1, 10);
    $PAGEDATA['purchaseOrders'] = $list['purchaseOrders'];
    $PAGEDATA['morePurchaseOrders'] = $list['pages'] > 1;
    //However old they are, unlike the list of the latest
    $PAGEDATA['waiting'] = [];
    foreach (["toReceive", "toReturn", "overdue"] as $show) $PAGEDATA['waiting'][$show] = purchaseOrdersList(["vendor" => $vendor['vendors_id'], "show" => $show], 1, 1)['pages'];
}
if ($AUTH->instancePermissionCheck("VENDOR_BILLS:VIEW")) {
    $payee = "vendor:" . $vendor['vendors_id'];
    $list = vendorBillsList(["vendor" => $vendor['vendors_id']], 1, 10);
    $PAGEDATA['bills'] = $list['bills'];
    $PAGEDATA['moreBills'] = $list['pages'] > 1;
    $PAGEDATA['payments'] = vendorPaymentRows("vendorPayments.vendors_id = ?", [$vendor['vendors_id']], 10);
    $PAGEDATA['payables'] = vendorPayables($payee);
    $PAGEDATA['payee'] = $payee;
    $PAGEDATA['pay'] = vendorPayDialog($payee);
    $PAGEDATA['payTo'] = vendorPayTo(["vendors_id" => $vendor['vendors_id'], "vendors_payeeName" => $vendor['vendors_name']], "vendors");
}

$PAGEDATA['paperworkOn'] = vendorPaperworkOn();
$PAGEDATA['paperworkWarnings'] = vendorPaperworkWarnings([$vendor['vendors_id']])[$vendor['vendors_id']];
if ($PAGEDATA['paperworkOn'] and $AUTH->instancePermissionCheck("VENDORS:PAPERWORK:VIEW")) {
    $PAGEDATA['paperwork'] = vendorPaperworkOf([$vendor['vendors_id']])[$vendor['vendors_id']];
    $PAGEDATA['paperworkFilesOn'] = vendorPaperworkFilesOn();
}

$PAGEDATA['pageConfig'] = ["TITLE" => $vendor['vendors_name'], "BREADCRUMB" => false];
echo $TWIG->render('vendor.twig', $PAGEDATA);
