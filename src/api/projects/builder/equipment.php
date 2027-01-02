<?php
/**
 * API
 * \projects\builder\equipment.php
 * The equipment the Quote Builder's "Add equipment" panel lists for a search, with how much of it is free for a project's dates
 */
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/QuoteBuilder/endpoint.php';
require_once __DIR__ . '/../../../common/libs/QuoteBuilder/addPanel.php';

if (!$AUTH->instancePermissionCheck(QUOTE_BUILDER_ADD_PERMISSION)) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
quoteBuilderRefuse();
$id = quoteBuilderProject($_POST['projects_id'] ?? null);
projectTypeRefuse($id, "assets");
$project = projectForAssigning($id);
if (is_string($project)) finish(false, ["message" => $project]);
$search = (isset($_POST['search']) and is_string($_POST['search'])) ? $_POST['search'] : "";
$page = (isset($_POST['page']) and is_scalar($_POST['page'])) ? min(100000, max(1, intval($_POST['page']))) : 1;

$open = (isset($_POST['open']) and is_string($_POST['open'])) ? array_map("intval", explode(",", $_POST['open'])) : [];
$only = (isset($_POST['assetTypes_id']) and is_scalar($_POST['assetTypes_id'])) ? intval($_POST['assetTypes_id']) : null;

$found = quoteBuilderEquipment($project, $search, $page, $open, $only);
finish(true, null, ["html" => $TWIG->render('project/twigIncludes/quoteBuilder/addPanelResults.twig', ["types" => $found['types'], "hasFinance" => projectTypeFeaturesOf($id)['finance'], "page" => $page, "searched" => trim($search) !== ""] + $PAGEDATA), "more" => $found['more']]);

/**
 *  @OA\Post(
 *      path="/projects/builder/equipment.php",
 *      summary="Search Equipment for the Quote Builder",
 *      description="A page of the business's asset types that match a search, as HTML, with how many of each are free for a project's dates. Part of the Quote Builder beta, and refused to anyone who doesn't have it
Requires Instance Permission PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN
",
 *      operationId="projectQuoteBuilderEquipment",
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
 *          name="search",
 *          in="query",
 *          description="Words to find in the name, manufacturer, description or category. Lists everything if left out",
 *          required="false",
 *          @OA\Schema(
 *              type="string",
 *          ),
 *      ),
 *      @OA\Parameter(
 *          name="page",
 *          in="query",
 *          description="Page of the results, from 1",
 *          required="false",
 *          @OA\Schema(
 *              type="number",
 *          ),
 *      ),
 *      @OA\Parameter(
 *          name="open",
 *          in="query",
 *          description="The ids of the asset types whose assets are listed too, with commas between them",
 *          required="false",
 *          @OA\Schema(
 *              type="string",
 *          ),
 *      ),
 *      @OA\Parameter(
 *          name="assetTypes_id",
 *          in="query",
 *          description="Only this asset type, whatever the search",
 *          required="false",
 *          @OA\Schema(
 *              type="number",
 *          ),
 *      ),
 *  )
 */
