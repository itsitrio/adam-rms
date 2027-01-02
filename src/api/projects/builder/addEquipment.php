<?php
/**
 * API
 * \projects\builder\addEquipment.php
 * Puts units of an asset type on a project: the assets in assets_ids, or a number of those that are free. If they aren't all
 * free none are added, unless noteShort is 1: then what is free is added, and the rest noted as short (QuoteBuilder/demand.php).
 * It assigns them as projects/assets/assign.php does.
 *
 * An asset has only one assignment on each project, so more units of a counted one that is already on it are in "more" instead:
 * send each to projects/assets/setQuantity.php, then what is in "settle" to projects/builder/editDemand.php.
 * projects/quote/place.php puts the units under a heading. projectsQuoteSections_id only says which, for what was short there.
 */
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/QuoteBuilder/endpoint.php';
require_once __DIR__ . '/../../../common/libs/QuoteBuilder/addPanel.php';
require_once __DIR__ . '/../../../common/libs/QuoteBuilder/groups.php';

if (!$AUTH->instancePermissionCheck(QUOTE_BUILDER_ADD_PERMISSION)) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
quoteBuilderRefuse();
if (!isset($_POST['assetTypes_id']) or !is_scalar($_POST['assetTypes_id'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
$quantity = isset($_POST['quantity']) ? (is_scalar($_POST['quantity']) ? intval($_POST['quantity']) : 0) : 1;
if ($quantity < 1) finish(false, ["message" => "Quantity must be at least one"]);
if ($quantity > QUOTE_BUILDER_MAX_UNITS) finish(false, ["message" => "That is too many"]);
$picked = [];
if (isset($_POST['assets_ids']) and $_POST['assets_ids'] !== "") {
    if (!is_string($_POST['assets_ids']) or !preg_match('/^\d{1,9}(,\d{1,9})*$/D', $_POST['assets_ids'])) finish(false, ["code" => "PARAM-ERROR", "message" => "Those assets aren't valid"]);
    $picked = array_values(array_unique(array_map("intval", explode(",", $_POST['assets_ids']))));
}
$id = quoteBuilderProject($_POST['projects_id'] ?? null);
projectTypeRefuse($id, "assets");
$project = projectForAssigning($id);
if (is_string($project)) finish(false, ["message" => $project]);

$section = is_scalar($_POST['projectsQuoteSections_id'] ?? 0) ? max(0, intval($_POST['projectsQuoteSections_id'] ?? 0)) : 0;
if ($section > 0 and !in_array($section, array_column(quoteGroupSections($id), "projectsQuoteSections_id"))) finish(false, ["message" => "Cannot find section"]);

$added = quoteBuilderAssign($project, intval($_POST['assetTypes_id']), $quantity, $picked, $section, ($_POST['noteShort'] ?? 0) == 1);
if (is_string($added)) finish(false, ["message" => $added]);
finish(true, null, $added);

/**
 *  @OA\Post(
 *      path="/projects/builder/addEquipment.php",
 *      summary="Add Equipment in the Quote Builder",
 *      description="Assigns chosen assets, or a number of units of an asset type, to a project, from those free for its dates, or none if there aren't enough. With noteShort, adds those that are free and notes the rest as short. Returns the new assignments, the tags of the assets it took, and in more the units to add to assignments the project already has with projects/assets/setQuantity.php. Part of the Quote Builder beta, and refused to anyone who doesn't have it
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
 *      @OA\Parameter(
 *          name="assets_ids",
 *          in="query",
 *          description="The assets to add, with commas between their ids, in place of quantity",
 *          required="false",
 *          @OA\Schema(
 *              type="string",
 *          ),
 *      ),
 *      @OA\Parameter(
 *          name="projectsQuoteSections_id",
 *          in="query",
 *          description="The quote heading they are for, whose shortages they meet first",
 *          required="false",
 *          @OA\Schema(
 *              type="number",
 *          ),
 *      ),
 *      @OA\Parameter(
 *          name="noteShort",
 *          in="query",
 *          description="1 to add what is free and note the rest as short",
 *          required="false",
 *          @OA\Schema(
 *              type="number",
 *          ),
 *      ),
 *  )
 */
