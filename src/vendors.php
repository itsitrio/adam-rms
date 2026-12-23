<?php
require_once __DIR__ . '/common/headSecure.php';
require_once __DIR__ . '/common/libs/bCMS/vendorPaperwork.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Vendors", "BREADCRUMB" => false];

if (!$AUTH->instancePermissionCheck("VENDORS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['search'] = (isset($_GET['q']) and is_string($_GET['q'])) ? trim($_GET['q']) : "";
//Links from before a vendor had a page of its own
if (isset($_GET['id']) and is_string($_GET['id']) and ctype_digit($_GET['id'])) {
	header("Location: " . $CONFIG['ROOTURL'] . "/vendor.php?id=" . $_GET['id']);
	exit;
}
$PAGEDATA['showArchived'] = isset($_GET['archive']);

$page = (isset($_GET['page']) and is_string($_GET['page'])) ? max(1, intval($_GET['page'])) : 1;
$DBLIB->pageLimit = 20;
$DBLIB->where("vendors.vendors_archived", $PAGEDATA['showArchived'] ? 1 : 0);
$DBLIB->where("vendors.vendors_deleted", 0);
$DBLIB->where("vendors.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->join("clients", "vendors.clients_id=clients.clients_id AND clients.clients_deleted=0 AND clients.instances_id=vendors.instances_id", "LEFT");
$DBLIB->orderBy("vendors.vendors_name", "ASC");
$DBLIB->orderBy("vendors.vendors_id", "ASC");
if (strlen($PAGEDATA['search']) > 0) {
	$DBLIB->where("(
		vendors.vendors_name LIKE ? OR
		vendors.vendors_contactName LIKE ? OR
		vendors.vendors_address LIKE ? OR
		vendors.vendors_email LIKE ? OR
		vendors.vendors_website LIKE ? OR
		vendors.vendors_phone LIKE ? OR
		vendors.vendors_terms LIKE ? OR
		vendors.vendors_notes LIKE ?
	)", array_fill(0, 8, '%' . $PAGEDATA['search'] . '%'));
}
$PAGEDATA['vendors'] = $DBLIB->arraybuilder()->paginate('vendors', $page, ["vendors.vendors_id", "vendors.vendors_name", "vendors.vendors_contactName", "vendors.vendors_email", "vendors.vendors_phone", "vendors.vendors_website", "vendors.vendors_address", "vendors.vendors_terms", "vendors.vendors_notes", "vendors.vendors_archived", "vendors.vendors_syncWithClient", "vendors.vendors_isCarrier", "clients.clients_id", "clients.clients_name"]);
$PAGEDATA['paperworkWarnings'] = array_map(fn($warnings) => array_filter($warnings, fn($warning) => $warning['problem'] != "missing"), vendorPaperworkWarnings(array_column($PAGEDATA['vendors'], "vendors_id")));
$PAGEDATA['pagination'] = ["page" => $page, "total" => $DBLIB->totalPages];

$PAGEDATA['unlinkedClients'] = ($AUTH->instancePermissionCheck("VENDORS:EDIT") and $AUTH->instancePermissionCheck("CLIENTS:VIEW")) ? clientsWithoutVendor() : [];

echo $TWIG->render('vendors.twig', $PAGEDATA);
