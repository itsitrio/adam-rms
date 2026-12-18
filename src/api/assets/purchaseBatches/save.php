<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/reports/moneyInput.php';

if (!$AUTH->instancePermissionCheck("ASSETS:EDIT") or !(isset($_POST['assets_id']) or isset($_POST['assetsPurchaseBatches_id']))) die("404");

//Only the fields sent are changed, so an existing batch can be changed one field at a time
$fields = [];
if (isset($_POST['assetsPurchaseBatches_quantity'])) {
    if (!preg_match('/^\d+$/', (string) $_POST['assetsPurchaseBatches_quantity']) or intval($_POST['assetsPurchaseBatches_quantity']) < 1 or intval($_POST['assetsPurchaseBatches_quantity']) > 1000000) finish(false, ["code" => "PARAM-ERROR", "message" => "A purchase is of at least one unit"]);
    $fields['assetsPurchaseBatches_quantity'] = intval($_POST['assetsPurchaseBatches_quantity']);
}
if (isset($_POST['assetsPurchaseBatches_date'])) {
    $date = (string) $_POST['assetsPurchaseBatches_date'];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) or !checkdate(intval(substr($date, 5, 2)), intval(substr($date, 8, 2)), intval(substr($date, 0, 4)))) finish(false, ["code" => "PARAM-ERROR", "message" => "The purchase date isn't a date"]);
    $fields['assetsPurchaseBatches_date'] = $date;
}
if (isset($_POST['assetsPurchaseBatches_unitCost'])) {
    $cost = moneyInputParse($_POST['assetsPurchaseBatches_unitCost'], $AUTH->data['instance']['instances_config_currency']);
    if ($cost === false or $cost === null) finish(false, ["code" => "PARAM-ERROR", "message" => "The cost per unit must be an amount, like 12.50"]);
    $fields['assetsPurchaseBatches_unitCost'] = intval($cost);
}
if (isset($_POST['assetsPurchaseBatches_note'])) {
    $note = mb_substr(trim(strip_tags((string) $_POST['assetsPurchaseBatches_note'])), 0, 500);
    $fields['assetsPurchaseBatches_note'] = ($note === "" ? null : $note);
}

if (isset($_POST['assetsPurchaseBatches_id'])) {
    $DBLIB->where("assetsPurchaseBatches.assetsPurchaseBatches_id", $_POST['assetsPurchaseBatches_id']);
    $DBLIB->where("assetsPurchaseBatches.assetsPurchaseBatches_deleted", 0);
    $DBLIB->join("assets", "assetsPurchaseBatches.assets_id=assets.assets_id", "LEFT");
    $DBLIB->where("assets.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("assets.assets_deleted", 0);
    $batch = $DBLIB->getOne("assetsPurchaseBatches", ["assetsPurchaseBatches.assetsPurchaseBatches_id", "assetsPurchaseBatches.assets_id"]);
    if (!$batch) finish(false, ["code" => "NOT-FOUND", "message" => "Purchase not found"]);
    if (count($fields) < 1) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
    $DBLIB->where("assetsPurchaseBatches_id", $batch['assetsPurchaseBatches_id']);
    if (!$DBLIB->update("assetsPurchaseBatches", $fields) and $DBLIB->getLastErrno() != 0) finish(false);
    $bCMS->auditLog("EDIT-PURCHASE-BATCH", "assets", json_encode($fields), $AUTH->data['users_userid'], null, null, $batch['assets_id']);
    finish(true, null, ["assetsPurchaseBatches_id" => $batch['assetsPurchaseBatches_id']]);
}

//A new purchase, of units of an unserialized asset the business owns
$DBLIB->where("assets.assets_id", $_POST['assets_id']);
$DBLIB->where("assets.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("assets.assets_deleted", 0);
$asset = $DBLIB->getOne("assets", ["assets_id", "assets_unserialized"]);
if (!$asset) finish(false, ["code" => "NOT-FOUND", "message" => "Asset not found"]);
if ($asset['assets_unserialized'] != 1) finish(false, ["code" => "PARAM-ERROR", "message" => "Only an unserialized asset has purchases of several units - give this asset its purchase cost and date instead"]);
foreach (["assetsPurchaseBatches_quantity" => "how many units were bought", "assetsPurchaseBatches_date" => "when they were bought", "assetsPurchaseBatches_unitCost" => "what each unit cost"] as $field => $what) {
    if (!array_key_exists($field, $fields)) finish(false, ["code" => "PARAM-ERROR", "message" => "Say " . $what]);
}
$id = $DBLIB->insert("assetsPurchaseBatches", $fields + [
    "assets_id" => $asset['assets_id'],
    "users_userid" => $AUTH->data['users_userid'],
    "assetsPurchaseBatches_added" => date("Y-m-d H:i:s"),
    "assetsPurchaseBatches_deleted" => 0,
]);
if (!$id) finish(false);
$bCMS->auditLog("NEW-PURCHASE-BATCH", "assets", json_encode($fields), $AUTH->data['users_userid'], null, null, $asset['assets_id']);
finish(true, null, ["assetsPurchaseBatches_id" => $id]);

/** @OA\Post(
 *     path="/assets/purchaseBatches/save.php",
 *     summary="Record a Purchase of Units, or Change One",
 *     description="A purchase batch is a number of units of an unserialized asset bought on a date at a cost per unit. The reports work out the asset's book value batch by batch. Send assets_id with every field to record a purchase, or assetsPurchaseBatches_id with the fields to change
Requires Instance Permission ASSETS:EDIT
",
 *     operationId="saveAssetPurchaseBatch",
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
 *         name="assets_id",
 *         in="query",
 *         description="Asset ID, to record a purchase of it",
 *         required="false",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="assetsPurchaseBatches_id",
 *         in="query",
 *         description="Purchase batch ID, to change it",
 *         required="false",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="assetsPurchaseBatches_quantity",
 *         in="query",
 *         description="Units bought",
 *         required="false",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="assetsPurchaseBatches_date",
 *         in="query",
 *         description="When they were bought (YYYY-MM-DD)",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="assetsPurchaseBatches_unitCost",
 *         in="query",
 *         description="What each unit cost, as a decimal amount like 12.50",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="assetsPurchaseBatches_note",
 *         in="query",
 *         description="A note, such as the supplier or order number",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 * )
 */
