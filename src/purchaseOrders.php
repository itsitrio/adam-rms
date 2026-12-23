<?php
require_once __DIR__ . '/common/headSecure.php';
require_once __DIR__ . '/common/libs/bCMS/purchaseOrderEmails.php';
require_once __DIR__ . '/common/libs/bCMS/purchaseOrderTemplates.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Purchase Orders", "BREADCRUMB" => false];

if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['filters'] = [];
foreach (["q", "status", "type", "vendor", "project", "show"] as $filter) $PAGEDATA['filters'][$filter] = (isset($_GET[$filter]) and is_string($_GET[$filter])) ? trim($_GET[$filter]) : "";
$page = (isset($_GET['page']) and is_string($_GET['page'])) ? max(1, min(1000000, intval($_GET['page']))) : 1;
$list = purchaseOrdersList($PAGEDATA['filters'], $page);
$PAGEDATA['purchaseOrders'] = $list['purchaseOrders'];
$PAGEDATA['sent'] = purchaseOrdersLastSent(array_column($list['purchaseOrders'], "purchaseOrders_id"));
$PAGEDATA['pagination'] = ["page" => $page, "total" => $list['pages']];

//What each filter can be: the vendors and projects are those that have purchase orders, and the ones being filtered by
$PAGEDATA['choices'] = [
	"status" => array_map(fn($status) => $status['name'], PURCHASE_ORDER_STATUSES),
	"type" => array_map(fn($type) => $type['name'], PURCHASE_ORDER_TYPES),
	"show" => PURCHASE_ORDER_SHOWS,
];
foreach (["vendor" => ["vendors", "vendors_id", "vendors_name"], "project" => ["projects", "projects_id", "projects_name"]] as $filter => [$table, $id, $name]) {
	$DBLIB->where($table . ".instances_id", $AUTH->data['instance']['instances_id']);
	$DBLIB->where($table . "." . $table . "_deleted", 0);
	$DBLIB->where("(" . $table . "." . $id . " = ? OR " . $table . "." . $id . " IN (SELECT purchaseOrders." . $id . " FROM purchaseOrders WHERE purchaseOrders.instances_id = ? AND purchaseOrders.purchaseOrders_deleted = 0))", [$PAGEDATA['filters'][$filter], $AUTH->data['instance']['instances_id']]);
	$DBLIB->orderBy($table . "." . $name, "ASC");
	$PAGEDATA['choices'][$filter] = array_column($DBLIB->get($table, null, [$table . "." . $id, $table . "." . $name]), $name, $id);
}

if ($AUTH->instancePermissionCheck("PURCHASE_ORDERS:CREATE") or $AUTH->instancePermissionCheck("PURCHASE_ORDERS:EDIT")) $PAGEDATA['templates'] = purchaseOrderTemplates();

echo $TWIG->render('purchaseOrders.twig', $PAGEDATA);
