<?php
/**
 * API
 * \projects\builder\editGroup.php
 * Renames a group of quote headings
 */
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/QuoteBuilder/endpoint.php';
require_once __DIR__ . '/../../../common/libs/QuoteBuilder/groups.php';

if (!$AUTH->instancePermissionCheck(QUOTE_GROUP_PERMISSION)) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
quoteBuilderRefuse();
$name = quoteGroupName($_POST['projectsQuoteGroups_name'] ?? null);
$group = quoteGroupAsked($_POST['projectsQuoteGroups_id'] ?? null);

$DBLIB->where("projectsQuoteGroups_id", $group['projectsQuoteGroups_id']);
if (!$DBLIB->update("projectsQuoteGroups", ["projectsQuoteGroups_name" => $name])) finish(false, ["message" => "Could not rename group"]);
$bCMS->auditLog("UPDATE", "projectsQuoteGroups", json_encode(["projectsQuoteGroups_id" => $group['projectsQuoteGroups_id'], "projectsQuoteGroups_name" => $name]), $AUTH->data['users_userid'], null, $group['projects_id']);
finish(true);

/**
 *  @OA\Post(
 *      path="/projects/builder/editGroup.php",
 *      summary="Rename a Group of Quote Headings",
 *      description="Rename a group of quote headings. Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:QUOTE_SECTIONS_AND_LINES. Part of the Quote Builder beta, and refused to anyone who doesn't have it",
 *      operationId="projectQuoteBuilderEditGroup",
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
 *          name="projectsQuoteGroups_id",
 *          in="query",
 *          description="Group ID",
 *          required="true",
 *          @OA\Schema(
 *              type="number",
 *          ),
 *      ),
 *      @OA\Parameter(
 *          name="projectsQuoteGroups_name",
 *          in="query",
 *          description="Name",
 *          required="true",
 *          @OA\Schema(
 *              type="string",
 *          ),
 *      ),
 *  )
 */
