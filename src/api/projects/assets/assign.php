<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/projectAssets.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN") or !isset($_POST['projects_id'])) die("404");

$project = projectForAssigning($_POST['projects_id']);
if (is_string($project)) finish(false,["message"=>$project]);
projectTypeRefuse($project['projects_id'], "assets");

//How many units of each asset to take. Only unserialized assets can give more than one
$quantityWanted = (isset($_POST['assetsAssignments_quantity']) ? intval($_POST['assetsAssignments_quantity']) : 1);
if ($quantityWanted < 1) finish(false,["message"=>"Quantity must be at least one"]);
if ($quantityWanted > 1 and !isset($_POST['assets_id'])) finish(false,["message"=>"A quantity can only be given when assigning a single asset"]);

if (isset($_POST['assetGroups_id'])) {
    $DBLIB->where("(users_userid IS NULL OR users_userid = '" . $AUTH->data['users_userid'] . "')");
    $DBLIB->where("instances_id",$AUTH->data['instance']["instances_id"]);
    $DBLIB->where("assetGroups_id", $_POST['assetGroups_id']);
    $DBLIB->where("assetGroups_deleted",0);
    $group = $DBLIB->getOne("assetGroups",["assetGroups_id"]);
    if (!$group) finish(false,["message"=>"Group not found"]);

    $DBLIB->where("FIND_IN_SET(" . $group['assetGroups_id'] . ", assets.assets_assetGroups)");
} elseif (isset($_POST['assets_id'])) $DBLIB->where("assets_id", $_POST['assets_id']);
elseif (isset($_POST['assetTypes_id'])) $DBLIB->where("assets.assetTypes_id", $_POST['assetTypes_id']);
elseif ($AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_ALL_BUSINESS_ASSETS")) {
    $DBLIB->where("(assets_linkedTo IS NULL)"); //We'll handle linked assets later in the script but for now add all assets
    $DBLIB->where("assets.instances_id", $AUTH->data['instance']['instances_id']);
} else finish(false,["message"=>"Cannot add all assets"]);
$DBLIB->where("(assets.assets_endDate IS NULL OR assets.assets_endDate >= '" . $project["projects_dates_deliver_end"] . "')");
$DBLIB->where("assets.instances_id", $AUTH->data['instance_ids'], 'IN');
$DBLIB->where("assets_deleted", 0);
if (isset($_POST['assets_ids'])) {
    //Narrows whichever set of assets was chosen above to the ones listed, such as the ones a search of an asset type found
    $onlyAssetIds = array_values(array_filter(array_map('intval', explode(",", strval($_POST['assets_ids']))), function ($assetId) {
        return $assetId > 0;
    }));
    if (count($onlyAssetIds) < 1) finish(false,["message"=>"No assets to add"]);
    $DBLIB->where("assets.assets_id", $onlyAssetIds, "IN");
}
$DBLIB->join("assetTypes","assets.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
$assetIDs = $DBLIB->get("assets", null, PROJECT_ASSIGN_ASSET_FIELDS);

$assigned = assignAssetsToProject($project, $assetIDs, isset($_POST['assets_id']) ? $_POST['assets_id'] : null, $quantityWanted);
if (is_string($assigned)) finish(false,["message"=>$assigned]);
finish(true, null, ["failed" => $assigned['failed']]);

/** @OA\Post(
 *     path="/projects/assets/assign.php", 
 *     summary="Assign Asset to Project", 
 *     description="Assign an asset to a project  
Requires Instance Permission PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN
", 
 *     operationId="assignAssetToProject", 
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
 *         name="projects_id",
 *         in="query",
 *         description="Project ID",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="assetGroups_id",
 *         in="query",
 *         description="Asset Group ID",
 *         required="false", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="assets_id",
 *         in="query",
 *         description="Asset ID",
 *         required="false", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="assetsAssignments_quantity",
 *         in="query",
 *         description="Number of units to assign, for unserialized assets. Only valid alongside assets_id, and defaults to 1",
 *         required="false", 
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="assets_ids",
 *         in="query",
 *         description="Comma-separated Asset IDs: only these assets, of the ones the other parameters select, are assigned",
 *         required="false", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 * )
 */