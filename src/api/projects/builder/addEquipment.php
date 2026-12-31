<?php
/**
 * API
 * \projects\builder\addEquipment.php
 * Puts a number of units of an asset type on a project, choosing from those that are free, or none of them if there aren't
 * enough. It assigns them as projects/assets/assign.php does.
 *
 * An asset has only one assignment on each project, so more units of a counted one that is already on it are in "more" instead:
 * send each to projects/assets/setQuantity.php. projects/quote/place.php puts the units under a heading.
 */
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/QuoteBuilder/endpoint.php';
require_once __DIR__ . '/../../../common/libs/QuoteBuilder/addPanel.php';

if (!$AUTH->instancePermissionCheck(QUOTE_BUILDER_ADD_PERMISSION)) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
quoteBuilderRefuse();
if (!isset($_POST['assetTypes_id']) or !is_scalar($_POST['assetTypes_id'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
$quantity = isset($_POST['quantity']) ? (is_scalar($_POST['quantity']) ? intval($_POST['quantity']) : 0) : 1;
if ($quantity < 1) finish(false, ["message" => "Quantity must be at least one"]);
$id = quoteBuilderProject($_POST['projects_id'] ?? null);
projectTypeRefuse($id, "assets");
$project = projectForAssigning($id);
if (is_string($project)) finish(false, ["message" => $project]);

$added = quoteBuilderAssign($project, intval($_POST['assetTypes_id']), $quantity);
if (is_string($added)) finish(false, ["message" => $added]);
finish(true, null, $added);

/**
 *  @OA\Post(
 *      path="/projects/builder/addEquipment.php",
 *      summary="Add Equipment in the Quote Builder",
 *      description="Assigns a number of units of an asset type to a project, from those free for its dates, or none if there aren't enough. Returns the new assignments, and in more the units to add to assignments the project already has with projects/assets/setQuantity.php. Part of the Quote Builder beta, and refused to anyone who doesn't have it
Requires Instance Permission PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN
",
 *      operationId="projectQuoteBuilderAddEquipment",
 *      tags={"project_quote"},
 *      @OA\Response(
 *          response="200",
 *          description="Success",
 *          @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
 *         ),
 *      ),
 *      @OA\Parameter(
 *          name="projects_id",
 *          in="query",
 *          description="Project ID",
 *          required="true",
 *          @OA\Schema(
 *              type="number",
 *          ),
 *      ),
 *      @OA\Parameter(
 *          name="assetTypes_id",
 *          in="query",
 *          description="Asset Type ID",
 *          required="true",
 *          @OA\Schema(
 *              type="number",
 *          ),
 *      ),
 *      @OA\Parameter(
 *          name="quantity",
 *          in="query",
 *          description="How many units to add. Defaults to 1",
 *          required="false",
 *          @OA\Schema(
 *              type="number",
 *          ),
 *      ),
 *  )
 */
