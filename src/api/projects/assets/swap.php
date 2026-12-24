<?php
/**
 * API
 * \assets\swap.php
 * updates the asset associated with a given asset Assignment
 *
 * Arguments:
 *  - assetsAssignments_id: an Asset Assignment ID
 *  - assets_id: the asset to replace in the assignment
 */

require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/projectFinance.php';
use Money\Currency;
use Money\Money;

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN")) die("404");
if (!(isset($_POST['assetsAssignments_id'])) || !(isset($_POST['assets_id']))) finish(false);

$DBLIB->where("assetsAssignments.assetsAssignments_id", $_POST['assetsAssignments_id']);
$DBLIB->where("assetsAssignments.assetsAssignments_deleted", 0);
$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects_dates_deliver_start",NULL,"IS NOT");
$DBLIB->where("projects_dates_deliver_end",NULL,"IS NOT");
$DBLIB->join("assetsAssignments", "assetsAssignments.assets_id = assets.assets_id");
$DBLIB->join("projects", "assetsAssignments.projects_id = projects.projects_id");
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("projects.projects_archived", 0);
$DBLIB->where('assets_deleted', 0);
$currentAsset = $DBLIB->getone("assets");
if (!$currentAsset) finish(false);
projectTypeRefuse($currentAsset['projects_id'], "assets");

// Check Asset is free and available
$DBLIB->where("assets.assets_id", $_POST['assets_id']);
$DBLIB->where("assets.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("assets.assetTypes_id", $currentAsset["assetTypes_id"]);
$DBLIB->where ("(assets.assets_endDate IS NULL OR assets.assets_endDate >= '" . date ("Y-m-d H:i:s") . "')");
$DBLIB->where('assets.assets_deleted', 0);
$assetToSwap = $DBLIB->getone("assets", ["assets_id", "assets_quantity", "assets_dayRate", "assets_weekRate", "assets_value", "assets_mass"]);
if (!$assetToSwap) finish(false);

//An asset gets one assignment per project, so it can't be swapped onto a project that already has it
$DBLIB->where("assetsAssignments.assets_id", $assetToSwap['assets_id']);
$DBLIB->where("assetsAssignments.projects_id", $currentAsset['projects_id']);
$DBLIB->where("assetsAssignments.assetsAssignments_deleted", 0);
if ($DBLIB->getValue("assetsAssignments", "count(*)") > 0) finish(false, ["message" => "That asset is already assigned to this project"]);

//The replacement has to be able to cover every unit the assignment took
$quantity = (intval($currentAsset['assetsAssignments_quantity']) > 0 ? intval($currentAsset['assetsAssignments_quantity']) : 1);
if (!assetBookingsLock()) finish(false, ["message" => "Someone else is booking assets. Please try again"]);
$availability = assetAvailableQuantity($assetToSwap, $currentAsset["projects_dates_deliver_start"], $currentAsset["projects_dates_deliver_end"]);
$flagsBlocks = assetFlagsAndBlocks($assetToSwap['assets_id']);

if ($availability['available'] >= $quantity and $flagsBlocks['COUNT']['BLOCK'] < 1) {
    // Both assets are the same type, but either can have its own rates, value and mass, so take the old asset's off the project's finances and add the new one's
    $DBLIB->where("assetTypes_id", $currentAsset['assetTypes_id']);
    $assetType = $DBLIB->getone("assetTypes", ["assetTypes_dayRate", "assetTypes_weekRate", "assetTypes_value", "assetTypes_mass"]);
    // The old asset comes off at the rates saved when it was added, and the new one goes on at its rates now, which the assignment keeps from here on
    $currentAsset['rates'] = ["dayRate" => projectFinance::assignmentRate(array_merge($assetType, $currentAsset), 'dayRate'), "weekRate" => projectFinance::assignmentRate(array_merge($assetType, $currentAsset), 'weekRate')];
    $assetToSwap['rates'] = ["dayRate" => projectFinance::currentRate(array_merge($assetType, $assetToSwap), 'dayRate'), "weekRate" => projectFinance::currentRate(array_merge($assetType, $assetToSwap), 'weekRate')];

    $DBLIB->where('assetsAssignments_id', $currentAsset['assetsAssignments_id']);
    $assignment = $DBLIB->update("assetsAssignments", ["assets_id" => $assetToSwap['assets_id'], "assetsAssignments_dayRate" => $assetToSwap['rates']['dayRate'], "assetsAssignments_weekRate" => $assetToSwap['rates']['weekRate']],1);
    if (!$assignment) finish(false);

    $projectFinanceHelper = new projectFinance();
    $priceMaths = $projectFinanceHelper->durationMaths($currentAsset['projects_id']);
    $projectFinanceCacher = new projectFinanceCacher($currentAsset['projects_id']);
    foreach ([[$currentAsset, true], [$assetToSwap, false]] as [$asset, $subtract]) {
        //Everything an assignment contributes is per unit, so scales with the number of units it took
        $projectFinanceCacher->adjust('projectsFinanceCache_mass', ($asset['assets_mass'] !== null ? $asset['assets_mass'] : $assetType['assetTypes_mass']) * $quantity, $subtract);
        $projectFinanceCacher->adjust('projectsFinanceCache_value', (new Money(($asset['assets_value'] !== null ? $asset['assets_value'] : $assetType['assetTypes_value']), new Currency($AUTH->data['instance']['instances_config_currency'])))->multiply($quantity), $subtract);
        if ($currentAsset['assetsAssignments_customPrice'] == null and $currentAsset['assetsAssignments_excludedFromTotals'] != 1) { // A custom price stays the same whichever asset it's for, and an assignment left out of the totals isn't charged for
            $price = new Money(null, new Currency($AUTH->data['instance']['instances_config_currency']));
            $price = $price->add((new Money($asset['rates']['dayRate'], new Currency($AUTH->data['instance']['instances_config_currency'])))->multiply($priceMaths['days']));
            $price = $price->add((new Money($asset['rates']['weekRate'], new Currency($AUTH->data['instance']['instances_config_currency'])))->multiply($priceMaths['weeks']));
            $price = $price->multiply($quantity);
            $projectFinanceCacher->adjust('projectsFinanceCache_equipmentSubTotal', $price, $subtract);
            if ($currentAsset['assetsAssignments_discount'] > 0) $projectFinanceCacher->adjust('projectsFinanceCache_equiptmentDiscounts', $price->subtract($price->multiply(1 - ($currentAsset['assetsAssignments_discount'] / 100))), $subtract);
        }
    }
    if (!$projectFinanceCacher->save()) finish(false, ["message" => "Finance Cacher Save failed"]);
    finish(true);
} else finish(false);

/** @OA\Post(
 *     path="/projects/assets/swap.php", 
 *     summary="Swap Asset Assignment", 
 *     description="Swap an asset in a project  
Requires Instance Permission PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN
", 
 *     operationId="swapAssetAssignment", 
 *     tags={"project_assets"}, 
 *     @OA\Response(
 *         response="200", 
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema( 
 *                 type="object", 
 *                 @OA\Property(
 *                     property="result", 
 *                     type="boolean", 
 *                     description="Whether the request was successful",
 *                 ),
 *             ),
 *         ),
 *     ), 
 *     @OA\Response(
 *         response="404", 
 *         description="Permission Error",
 *     ), 
 *     @OA\Parameter(
 *         name="assetsAssignments_id",
 *         in="query",
 *         description="Asset Assignment ID",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="assets_id",
 *         in="query",
 *         description="Project ID",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 * )
 */