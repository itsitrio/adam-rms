<?php
require_once __DIR__ . '/../../common/headSecure.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Documents", "BREADCRUMB" => false];

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));


//What to preview the settings on: made-up projects and purchase orders, for those who can see real ones, and the newest real one of each
require_once __DIR__ . '/../../common/libs/Documents/sampleDocuments.php';
$PAGEDATA['previewSamples'] = sampleChoices();

//The newest project
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects_deleted", 0);
$DBLIB->orderBy("projects_id", "DESC");
$PAGEDATA['previewProject'] = $AUTH->instancePermissionCheck("PROJECTS:VIEW") ? $DBLIB->getOne("projects", ["projects_id", "projects_name"]) : null;

//The newest purchase order, for the same
$PAGEDATA['previewPurchaseOrder'] = null;
if ($AUTH->instancePermissionCheck("PURCHASE_ORDERS:VIEW")) {
    $PAGEDATA['previewPurchaseOrder'] = purchaseOrderRows("", [], 1)[0] ?? null;
}

echo $TWIG->render('instances/configuration/instances_configuration_invoices.twig', $PAGEDATA);
?>
