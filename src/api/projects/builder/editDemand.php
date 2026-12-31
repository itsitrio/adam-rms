<?php
/**
 * API
 * \projects\builder\editDemand.php
 * Changes how many units a project is noted as short of (QuoteBuilder/demand.php). A quantity of 0 dismisses it
 */
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/QuoteBuilder/endpoint.php';
require_once __DIR__ . '/../../../common/libs/QuoteBuilder/demand.php';

if (!$AUTH->instancePermissionCheck(QUOTE_BUILDER_ADD_PERMISSION)) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
quoteBuilderRefuse();
if (!isset($_POST['projectsQuoteDemand_id']) or !is_scalar($_POST['projectsQuoteDemand_id']) or !isset($_POST['projectsQuoteDemand_quantity']) or !is_scalar($_POST['projectsQuoteDemand_quantity'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
$quantity = (string) $_POST['projectsQuoteDemand_quantity'];
if (!preg_match('/^\d{1,9}$/D', $quantity) or $quantity > QUOTE_BUILDER_MAX_UNITS) finish(false, ["message" => "Enter a whole number of units"]);

$DBLIB->join("projects", "projectsQuoteDemand.projects_id=projects.projects_id", "INNER");
$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("projectsQuoteDemand.projectsQuoteDemand_deleted", 0);
$DBLIB->where("projectsQuoteDemand.projectsQuoteDemand_id", $_POST['projectsQuoteDemand_id']);
$demand = $DBLIB->getone("projectsQuoteDemand", ["projectsQuoteDemand.projectsQuoteDemand_id", "projectsQuoteDemand.projects_id"]);
if (!$demand) finish(false, ["message" => "Cannot find what is short"]);
projectTypeRefuse($demand['projects_id'], "assets");

if (!quoteBuilderDemandSet((int) $demand['projects_id'], (int) $demand['projectsQuoteDemand_id'], (int) $quantity)) finish(false, ["message" => "Could not change what is short"]);
finish(true);

/**
 *  @OA\Post(
 *      path="/projects/builder/editDemand.php",
 *      summary="Change What a Project Is Short Of",
 *      description="Change how many units of an asset type a project is noted as short of in the Quote Builder. Nothing is booked, priced or printed for these. Part of the Quote Builder beta, and refused to anyone who doesn't have it
Requires Instance Permission PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN
",
 *      operationId="projectQuoteBuilderEditDemand",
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
 *          name="projectsQuoteDemand_id",
 *          in="query",
 *          description="ID of what is short",
 *          required="true",
 *          @OA\Schema(
 *              type="number",
 *          ),
 *      ),
 *      @OA\Parameter(
 *          name="projectsQuoteDemand_quantity",
 *          in="query",
 *          description="How many units it is short of, or 0 to dismiss it",
 *          required="true",
 *          @OA\Schema(
 *              type="number",
 *          ),
 *      ),
 *  )
 */
