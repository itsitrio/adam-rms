<?php
/**
 * API
 * \projects\builder\quoteLens.php
 * The Quote Builder's Quote lens as it is now, to draw again after a change
 */
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/QuoteBuilder/endpoint.php';
require_once __DIR__ . '/../../../common/libs/QuoteBuilder/quoteLens.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
quoteBuilderRefuse();
$_GET['id'] = $_POST['id'] = quoteBuilderProject($_POST['projects_id'] ?? null);
unset($_POST['formData']); //data.php would take the project's id from it
require_once __DIR__ . '/../data.php';
$PAGEDATA['quoteLens'] = quoteLens($PAGEDATA['project'], $PAGEDATA['FINANCIALS'], $CONFIG['ROOTURL'] . "/project/?id=" . $_GET['id']);
finish(true, null, ["html" => $TWIG->render('project/twigIncludes/quoteBuilder/quoteLens.twig', $PAGEDATA)]);

/**
 *  @OA\Post(
 *      path="/projects/builder/quoteLens.php",
 *      summary="Get the Quote Builder's Quote Lens",
 *      description="The Quote lens of a project as HTML, with the lines, prices and controls the user has permission for. Part of the Quote Builder beta, and refused to anyone who doesn't have it",
 *      operationId="projectQuoteBuilderLens",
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
 *  )
 */
