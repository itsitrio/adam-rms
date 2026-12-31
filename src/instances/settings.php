<?php
require_once __DIR__ . '/../common/headSecure.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Business Profile", "BREADCRUMB" => false];

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$DBLIB->orderBy("assetsAssignmentsStatus_order", "ASC");
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("assetsAssignmentsStatus_deleted", 0);
$PAGEDATA['USERDATA']['instance']['assetStatus'] = $DBLIB->get("assetsAssignmentsStatus");


//The business's addresses besides its main one, and what uses each, so removing one that is in use can say so
$PAGEDATA['businessAddresses'] = businessAddresses();
$mailPaymentsTo = documentSettingsStored()['mailPaymentsTo'];
foreach ($PAGEDATA['businessAddresses'] as &$address) {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects_deleted", 0);
    $DBLIB->where("instancesAddresses_id", $address['instancesAddresses_id']);
    $address['projects'] = (int) $DBLIB->getValue("projects", "COUNT(*)");
    $address['mailPaymentsTo'] = $mailPaymentsTo === (int) $address['instancesAddresses_id'];
}
unset($address);

//The Beta features card, for those who can change it: each beta the server lets this business have
$PAGEDATA['betaSettings'] = $AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT") ? BetaFeatures::businessSettings() : [];
if ($PAGEDATA['betaSettings']) $PAGEDATA['betaRoles'] = BetaFeatures::roles((int) $AUTH->data['instance']['instances_id']);

echo $TWIG->render('instances/instances_settings.twig', $PAGEDATA);
?>
