<?php
require_once __DIR__ . '/common/headSecure.php';
require_once __DIR__ . '/common/libs/bCMS/purchaseOrders.php';
//A purchase order as a PDF. With preview it is only shown; otherwise it is stored with the purchase order, where files are
//kept and the user may edit it, and downloaded
if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));
//The document settings page can preview made-up ones
$sample = null;
if (isset($_GET['preview']) and $AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:VIEW")) {
    require_once __DIR__ . '/common/libs/Documents/sampleDocuments.php';
    $sample = samplePurchaseOrder($_GET['id'] ?? null);
}
$purchaseOrder = $sample ?? purchaseOrderById($_GET['id'] ?? null);
if (!$purchaseOrder) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['purchaseOrder'] = $purchaseOrder;
//One that only asks for a quote mustn't look like an order
$PAGEDATA['TITLE'] = $purchaseOrder['purchaseOrders_status'] == "quoteRequested" ? "Request for Quote" : $purchaseOrder['type']['title'];
$PAGEDATA['lines'] = purchaseOrderLinesPrinted($sample['lines'] ?? purchaseOrderLines($purchaseOrder['purchaseOrders_id']));
$PAGEDATA['totals'] = purchaseOrderTotalsFor($purchaseOrder, $PAGEDATA['lines']);

$PAGEDATA['DOCUMENTS'] = documentSettings();
$PAGEDATA['PREVIEW'] = isset($_GET['preview']);
//The settings page previews settings before they are saved by posting them, as projectInvoice.php does: they change nothing,
//and go through the same checks as saving them does
if ($PAGEDATA['PREVIEW'] and count($_POST) > 0) {
    $previewSettings = documentSettingsFromInput(documentSettingsStored(), $_POST);
    if (!is_array($previewSettings)) die($TWIG->render('project/pdfProblem.twig', ["message" => $previewSettings]));
    $PAGEDATA['DOCUMENTS'] = documentSettingsForDisplay($previewSettings);
    //As one made with these settings would be numbered
    if ($purchaseOrder['documents_number'] !== null) $purchaseOrder['numberPrinted'] = DocumentNumbers::printed(array_merge($purchaseOrder, ["documents_prefix" => DocumentNumbers::prefix($purchaseOrder['type']['document'], $previewSettings)]));
    $PAGEDATA['purchaseOrder'] = $purchaseOrder;
}
//Purchase orders came with the boxed layouts, so there is no older one for "Current" to keep
if ($PAGEDATA['DOCUMENTS']['layout'] == "current") $PAGEDATA['DOCUMENTS']['layout'] = "ruled";

//Shown in a hidden frame by the purchase order's page, which emails the PDF
$PAGEDATA['SEND'] = isset($_GET['send']);
$PAGEDATA['STOREDOCUMENT'] = (!$PAGEDATA['PREVIEW'] and $CONFIG['FILES_ENABLED'] == "Enabled" and $AUTH->data['instance']['instances_storageEnabled'] == 1 and $AUTH->instancePermissionCheck("PURCHASE_ORDERS:EDIT"));
$PAGEDATA['INSTANCELOGO'] = $AUTH->data['instance']['instances_logo'] ? $bCMS->s3DataUri($AUTH->data['instance']['instances_logo']) : false;
$PAGEDATA['OURDETAILS'] = documentOurDetails();
$PAGEDATA['TERMSTEXT'] = documentFormattedText($PAGEDATA['DOCUMENTS']['poTerms'], [
    "{vendor}" => $purchaseOrder['purchaseOrders_payeeName'], "{project}" => (string) $purchaseOrder['projects_name'], "{business}" => $AUTH->data['instance']['instances_name'],
    "{manager}" => (string) $purchaseOrder['accountManagerName'], "{managerEmail}" => (string) $purchaseOrder['accountManagerEmail'], "{document}" => $PAGEDATA['TITLE'],
    "{date}" => date($PAGEDATA['DOCUMENTS']['dateFormat']), "{documentNumber}" => $purchaseOrder['numberPrinted'],
], $PAGEDATA['DOCUMENTS']['contentWidth'], $PAGEDATA['DOCUMENTS']['accentColour'] ?: "#000000");

echo $TWIG->render('purchaseOrderPdf.twig', $PAGEDATA);
