<?php
require_once __DIR__ . '/common/headSecure.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Vendors", "BREADCRUMB" => false];

if (!$AUTH->instancePermissionCheck("VENDORS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['search'] = (isset($_GET['q']) and is_string($_GET['q'])) ? trim($_GET['q']) : "";
//One vendor, which links from its client use: shown whether or not it's archived
$PAGEDATA['vendorId'] = (isset($_GET['id']) and is_string($_GET['id']) and ctype_digit($_GET['id'])) ? intval($_GET['id']) : null;
$PAGEDATA['showArchived'] = isset($_GET['archive']);

if ($PAGEDATA['vendorId'] !== null) $DBLIB->where("vendors.vendors_id", $PAGEDATA['vendorId']);
else $DBLIB->where("vendors.vendors_archived", $PAGEDATA['showArchived'] ? 1 : 0);

$page = (isset($_GET['page']) and is_string($_GET['page'])) ? max(1, intval($_GET['page'])) : 1;
$DBLIB->pageLimit = 20;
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
$PAGEDATA['vendors'] = $DBLIB->arraybuilder()->paginate('vendors', $page, ["vendors.vendors_id", "vendors.vendors_name", "vendors.vendors_contactName", "vendors.vendors_email", "vendors.vendors_phone", "vendors.vendors_website", "vendors.vendors_address", "vendors.vendors_terms", "vendors.vendors_notes", "vendors.vendors_archived", "vendors.vendors_syncWithClient", "clients.clients_id", "clients.clients_name"]);
$PAGEDATA['pagination'] = ["page" => $page, "total" => $DBLIB->totalPages];

//The clients a vendor can be linked to: those that don't have a vendor already
$PAGEDATA['unlinkedClients'] = [];
if ($AUTH->instancePermissionCheck("VENDORS:EDIT") and $AUTH->instancePermissionCheck("CLIENTS:VIEW")) {
	$DBLIB->where("clients.instances_id", $AUTH->data['instance']['instances_id']);
	$DBLIB->where("clients.clients_deleted", 0);
	$DBLIB->where("clients.clients_archived", 0);
	$DBLIB->join("vendors", "vendors.clients_id=clients.clients_id AND vendors.vendors_deleted=0", "LEFT");
	$DBLIB->where("vendors.vendors_id", null, "IS");
	$DBLIB->orderBy("clients.clients_name", "ASC");
	$PAGEDATA['unlinkedClients'] = $DBLIB->get("clients", null, ["clients.clients_id", "clients.clients_name"]);
}

echo $TWIG->render('vendors.twig', $PAGEDATA);
