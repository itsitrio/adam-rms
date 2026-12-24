<?php
require_once __DIR__ . '/common/headSecure.php';
require_once __DIR__ . '/common/libs/Documents/documentSearch.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Documents", "BREADCRUMB" => false];

//Which documents there are to see is up to documentSearchSources()
$PAGEDATA['choices'] = documentSearchChoices();
if (!$PAGEDATA['choices']['type']) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['filters'] = documentSearchFilters([
	"q" => $_GET['q'] ?? "", "type" => $_GET['type'] ?? [], "status" => $_GET['status'] ?? "", "from" => $_GET['from'] ?? "", "to" => $_GET['to'] ?? "", "project" => $_GET['project'] ?? "",
	"client" => $_GET['client'] ?? "", "vendor" => $_GET['vendor'] ?? "", "min" => $_GET['min'] ?? "", "max" => $_GET['max'] ?? "", "imported" => $_GET['imported'] ?? "", "revised" => $_GET['revised'] ?? "", "revisions" => $_GET['revisions'] ?? "",
]);
$sort = (isset($_GET['sort']) and in_array($_GET['sort'], DOCUMENT_SEARCH_SORTS, true)) ? $_GET['sort'] : "date";
$descending = !(isset($_GET['order']) and $_GET['order'] === "asc");

if (isset($_GET['format']) and $_GET['format'] === "csv") {
	documentSearchSendCsv($PAGEDATA['filters'], $sort, $descending);
	exit;
}

$page = (isset($_GET['page']) and is_string($_GET['page'])) ? max(1, min(1000000, intval($_GET['page']))) : 1;
$found = documentSearch($PAGEDATA['filters'], $sort, $descending, 25, ($page - 1) * 25);
$PAGEDATA['documents'] = documentSearchRows($found['rows']);
$PAGEDATA['found'] = $found['total'];
$PAGEDATA['sort'] = ["by" => $sort, "descending" => $descending];
$PAGEDATA['pagination'] = ["page" => $page, "total" => (int) ceil($found['total'] / 25)];
$PAGEDATA['seesPrices'] = (documentSearchSeesMoney() or documentSearchSeesQuotes() or $AUTH->instancePermissionCheck("PURCHASE_ORDERS:VIEW") or $AUTH->instancePermissionCheck("VENDOR_BILLS:VIEW"));

echo $TWIG->render('documents.twig', $PAGEDATA);
