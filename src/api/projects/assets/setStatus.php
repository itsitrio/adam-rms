<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS") || !isset($_POST['assetsAssignments_status']) || !(isset($_POST['assetsAssignments_id']) || isset($_POST['projects_id']))) finish(false);

if (isset($_POST['assetsAssignments_id'])){
    $DBLIB->where("assetsAssignments_id", $_POST['assetsAssignments_id'], (is_array($_POST['assetsAssignments_id'])? 'IN' : '='));
} elseif (isset($_POST['projects_id'])) {
    $DBLIB->where("assetsAssignments.projects_id", $_POST['projects_id']);
} else {
    finish(false);
}

$DBLIB->where("assetsAssignments.assetsAssignments_deleted", 0);
$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->join("projects", "assetsAssignments.projects_id=projects.projects_id", "LEFT");
$DBLIB->join("assets", "assetsAssignments.assets_id=assets.assets_id", "LEFT");
$matchedAssignments = $DBLIB->get("assetsAssignments", null, ["assetsAssignments.assetsAssignments_id", "assetsAssignments.projects_id", "assets.instances_id"]);
if (!$matchedAssignments) finish(false);
foreach (array_unique(array_column($matchedAssignments, "projects_id")) as $projectId) projectTypeRefuse($projectId, "assets");

// Find which of the matched assets' instances actually have the requested status (not deleted) - an asset
// can belong to a different instance to the project (e.g. a sub-project asset, or "Supermarket Sweep"), and a
// bulk selection (assetsAssignments_id as an array, or projects_id) can span multiple instances with entirely
// different status catalogs, so only apply the change to the assignments it's actually valid for.
$assetInstanceIds = array_unique(array_column($matchedAssignments, 'instances_id'));
$DBLIB->where("assetsAssignmentsStatus_id", $_POST['assetsAssignments_status']);
$DBLIB->where("instances_id", $assetInstanceIds, "IN");
$DBLIB->where("assetsAssignmentsStatus_deleted", 0);
$validInstances = array_column($DBLIB->get("assetsAssignmentsStatus", null, ["instances_id"]), 'instances_id');
$validAssignmentIds = array_column(array_filter($matchedAssignments, function ($assignment) use ($validInstances) {
    return in_array($assignment['instances_id'], $validInstances);
}), 'assetsAssignments_id');
if (empty($validAssignmentIds)) finish(false, ["message" => "Status not found", "code" => "STATUSNOTFOUND"]);

// Gear that's about to leave the warehouse can be held back, or need someone to sign it off
$wentOut = assetDispatchHoldsForStatusChange($validAssignmentIds, $_POST['assetsAssignments_status'], $_POST['projects_id'] ?? null);

// Re-apply the same scoping as the original match, in case any of these assignments were released/unassigned
// in the time since the initial query above
$DBLIB->where("assetsAssignments_id", $validAssignmentIds, "IN");
$DBLIB->where("assetsAssignments.assetsAssignments_deleted", 0);
$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->join("projects", "assetsAssignments.projects_id=projects.projects_id", "LEFT");
$assignment = $DBLIB->update("assetsAssignments", ["assetsAssignmentsStatus_id" => $_POST['assetsAssignments_status']]);

if (!$assignment) finish(false);
// Where the status has moved the gear to
assetMovementsForStatusChange($validAssignmentIds, $_POST['assetsAssignments_status'], $wentOut);
finish(true);

/** @OA\Post(
 *     path="/projects/assets/setStatus.php", 
 *     summary="Set Asset Assignment Status", 
 *     description="Set the status for an asset assignment  
Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS
", 
 *     operationId="setAssetAssignmentStatus", 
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
 *     @OA\Parameter(
 *         name="assetsAssignments_status",
 *         in="query",
 *         description="Status",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="assetsAssignments_id",
 *         in="query",
 *         description="Asset Assignment ID",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="projects_id",
 *         in="query",
 *         description="Project ID",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="status_is_order",
 *         in="query",
 *         description="Whether the status is an ordering rather than a status",
 *         required="false", 
 *         @OA\Schema(
 *             type="boolean"), 
 *         ), 
 * )
 */