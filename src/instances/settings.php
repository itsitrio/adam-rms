<?php
require_once __DIR__ . '/../common/headSecure.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Business Basic Settings", "BREADCRUMB" => false];

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$DBLIB->orderBy("assetsAssignmentsStatus_order", "ASC");
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("assetsAssignmentsStatus_deleted", 0);
$PAGEDATA['USERDATA']['instance']['assetStatus'] = $DBLIB->get("assetsAssignmentsStatus");


//Who hasn't set up two-step verification, for the business's policy on it
$DBLIB->join("instancePositions", "userInstances.instancePositions_id=instancePositions.instancePositions_id", "LEFT");
$DBLIB->join("users", "userInstances.users_userid=users.users_userid", "LEFT");
$DBLIB->where("instancePositions.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("userInstances.userInstances_deleted", 0);
$DBLIB->where("(userInstances.userInstances_archived IS NULL OR userInstances.userInstances_archived >= ?)", [date('Y-m-d H:i:s')]);
$DBLIB->where("users.users_deleted", 0);
$DBLIB->where("users.users_password IS NOT NULL");
$PAGEDATA['mfaUsersWithout'] = 0;
foreach ($DBLIB->get("userInstances", null, ["users.users_userid"]) as $member) {
    if (!mfa::enabled($member['users_userid'])) $PAGEDATA['mfaUsersWithout']++;
}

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

echo $TWIG->render('instances/instances_settings.twig', $PAGEDATA);
?>
