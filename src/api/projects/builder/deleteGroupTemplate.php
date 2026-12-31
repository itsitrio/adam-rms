<?php
/**
 * API
 * \projects\builder\deleteGroupTemplate.php
 * Deletes one of the business's templates for groups. Groups made from it stay as they are
 */
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/QuoteBuilder/endpoint.php';
require_once __DIR__ . '/../../../common/libs/QuoteBuilder/groups.php';

if (!$AUTH->instancePermissionCheck(QUOTE_GROUP_TEMPLATE_PERMISSION)) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
quoteBuilderRefuse();
$template = quoteGroupTemplateAsked($_POST['projectsQuoteGroupTemplates_id'] ?? null);

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projectsQuoteGroupTemplates_id", $template['id']);
if (!$DBLIB->update("projectsQuoteGroupTemplates", ["projectsQuoteGroupTemplates_deleted" => 1])) finish(false, ["message" => "Could not delete template"]);
$bCMS->auditLog("DELETE", "projectsQuoteGroupTemplates", $template['id'], $AUTH->data['users_userid'], null, null, $template['id']);
finish(true);

/**
 *  @OA\Post(
 *      path="/projects/builder/deleteGroupTemplate.php",
 *      summary="Delete a Template for Groups",
 *      description="Delete one of the business's templates for groups of quote headings. Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:QUOTE_SECTIONS_AND_LINES. Part of the Quote Builder beta, and refused to anyone who doesn't have it",
 *      operationId="projectQuoteBuilderDeleteGroupTemplate",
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
 *          name="projectsQuoteGroupTemplates_id",
 *          in="query",
 *          description="Template ID",
 *          required="true",
 *          @OA\Schema(
 *              type="number",
 *          ),
 *      ),
 *  )
 */
