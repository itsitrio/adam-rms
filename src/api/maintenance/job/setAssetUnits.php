<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("MAINTENANCE_JOBS:EDIT:ASSET_BLOCKS") or !isset($_POST['maintenanceJobs_id']) or !isset($_POST['assets_id'])) die("404");

$DBLIB->where("maintenanceJobs.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("maintenanceJobs.maintenanceJobs_deleted", 0);
$DBLIB->where("maintenanceJobs_id", $_POST['maintenanceJobs_id']);
$job = $DBLIB->getOne("maintenanceJobs", ["maintenanceJobs_assets", "maintenanceJobs_id"]);
if (!$job) die("404");

//Only an asset that's on the job, belongs to the business and is held as a quantity of units can have some of its units taken
if (!in_array(intval($_POST['assets_id']), array_map('intval', explode(",", (string) $job['maintenanceJobs_assets'])), true)) finish(false, ["code" => "PARAM-ERROR", "message" => "That asset isn't on this job"]);
$DBLIB->where("assets.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("assets.assets_deleted", 0);
$DBLIB->where("assets.assets_id", $_POST['assets_id']);
$asset = $DBLIB->getOne("assets", ["assets_id", "assets_tag", "assets_unserialized", "assets_quantity"]);
if (!$asset) finish(false, ["code" => "PARAM-ERROR", "message" => "Asset not found"]);
if ($asset['assets_unserialized'] != 1) finish(false, ["code" => "PARAM-ERROR", "message" => "Only an unserialized asset can have some of its units taken out of service - this job takes the whole asset"]);

//Nothing sent means the whole asset, which is how a job works without a count
$quantity = null;
if (isset($_POST['maintenanceJobsAssets_quantity']) and $_POST['maintenanceJobsAssets_quantity'] !== "") {
    if (!preg_match('/^\d+$/', (string) $_POST['maintenanceJobsAssets_quantity']) or intval($_POST['maintenanceJobsAssets_quantity']) < 1 or intval($_POST['maintenanceJobsAssets_quantity']) > intval($asset['assets_quantity'])) finish(false, ["code" => "PARAM-ERROR", "message" => "Take between 1 and " . intval($asset['assets_quantity']) . " units out of service"]);
    $quantity = intval($_POST['maintenanceJobsAssets_quantity']);
}

$DBLIB->where("maintenanceJobs_id", $job['maintenanceJobs_id']);
$DBLIB->where("assets_id", $asset['assets_id']);
$existing = $DBLIB->getOne("maintenanceJobsAssets", ["maintenanceJobsAssets_id"]);
if ($existing) {
    $DBLIB->where("maintenanceJobsAssets_id", $existing['maintenanceJobsAssets_id']);
    if (!$DBLIB->update("maintenanceJobsAssets", ["maintenanceJobsAssets_quantity" => $quantity]) and $DBLIB->getLastErrno() != 0) finish(false);
} elseif (!$DBLIB->insert("maintenanceJobsAssets", ["maintenanceJobs_id" => $job['maintenanceJobs_id'], "assets_id" => $asset['assets_id'], "maintenanceJobsAssets_quantity" => $quantity])) finish(false);

$bCMS->auditLog("SET-ASSET-UNITS", "maintenanceJobs", $bCMS->aTag($asset['assets_tag']) . ": " . ($quantity === null ? "all units" : $quantity . " of " . intval($asset['assets_quantity']) . " units") . " out of service", $AUTH->data['users_userid'], null, null, $job['maintenanceJobs_id']);
finish(true);

/** @OA\Post(
 *     path="/maintenance/job/setAssetUnits.php",
 *     summary="Set Units Out of Service",
 *     description="Set how many units of an unserialized asset on a maintenance job the job takes out of service. While the job blocks its assets, only those units are unavailable rather than the whole asset. Send an empty quantity for the whole asset, which is how a job works without a count
Requires Instance Permission MAINTENANCE_JOBS:EDIT:ASSET_BLOCKS
",
 *     operationId="setAssetUnits",
 *     tags={"maintenanceJobs"},
 *     @OA\Response(
 *         response="200",
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
 *         ),
 *     ),
 *     @OA\Response(
 *         response="404",
 *         description="Permission Error",
 *     ),
 *     @OA\Parameter(
 *         name="maintenanceJobs_id",
 *         in="query",
 *         description="Maintenance Job ID",
 *         required="true",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="assets_id",
 *         in="query",
 *         description="Asset ID - an unserialized asset on the job",
 *         required="true",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="maintenanceJobsAssets_quantity",
 *         in="query",
 *         description="Units out of service, from 1 to what the asset holds - empty for the whole asset",
 *         required="false",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 * )
 */
