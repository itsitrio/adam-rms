<?php
require_once __DIR__ . '/../../common/headSecure.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Business Asset Status Settings", "BREADCRUMB" => false];

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$DBLIB->orderBy("assetsAssignmentsStatus_order", "ASC");
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("assetsAssignmentsStatus_deleted", 0);
$PAGEDATA['USERDATA']['instance']['assetStatus'] = $DBLIB->get("assetsAssignmentsStatus");

//The locations a status can move gear to - and any archived since a status was given one, so it still shows
$statusLocations = array_filter(array_column($PAGEDATA['USERDATA']['instance']['assetStatus'], "assetsAssignmentsStatus_locations_id"));
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("locations_deleted", 0);
if (count($statusLocations) > 0) $DBLIB->where("(locations_archived = 0 OR locations_id IN (" . implode(",", array_map("intval", $statusLocations)) . "))");
else $DBLIB->where("locations_archived", 0);
$DBLIB->orderBy("locations_name", "ASC");
$PAGEDATA['locations'] = $DBLIB->get("locations", null, ["locations_id", "locations_name", "locations_archived"]);


echo $TWIG->render('instances/configuration/instances_configuration_asset_status.twig', $PAGEDATA);
?>
