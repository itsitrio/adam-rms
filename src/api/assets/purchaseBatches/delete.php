<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("ASSETS:EDIT") or !isset($_POST['assetsPurchaseBatches_id'])) die("404");

$DBLIB->where("assetsPurchaseBatches.assetsPurchaseBatches_id", $_POST['assetsPurchaseBatches_id']);
$DBLIB->where("assetsPurchaseBatches.assetsPurchaseBatches_deleted", 0);
$DBLIB->join("assets", "assetsPurchaseBatches.assets_id=assets.assets_id", "LEFT");
$DBLIB->where("assets.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("assets.assets_deleted", 0);
$batch = $DBLIB->getOne("assetsPurchaseBatches", ["assetsPurchaseBatches.assetsPurchaseBatches_id", "assetsPurchaseBatches.assets_id"]);
if (!$batch) finish(false, ["code" => "NOT-FOUND", "message" => "Purchase not found"]);

$DBLIB->where("assetsPurchaseBatches_id", $batch['assetsPurchaseBatches_id']);
if (!$DBLIB->update("assetsPurchaseBatches", ["assetsPurchaseBatches_deleted" => 1])) finish(false);
$bCMS->auditLog("DELETE-PURCHASE-BATCH", "assets", "Removed purchase " . $batch['assetsPurchaseBatches_id'], $AUTH->data['users_userid'], null, null, $batch['assets_id']);
finish(true);

/** @OA\Post(
 *     path="/assets/purchaseBatches/delete.php",
 *     summary="Remove a Purchase of Units",
 *     description="Remove a purchase batch from an unserialized asset
Requires Instance Permission ASSETS:EDIT
",
 *     operationId="deleteAssetPurchaseBatch",
 *     tags={"assets"},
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
 *         name="assetsPurchaseBatches_id",
 *         in="query",
 *         description="Purchase batch ID",
 *         required="true",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 * )
 */
