<?php
/**
 * API
 * \projects\builder\newGroupTemplate.php
 * Saves the names of a group's headings as a template, for everyone in the business to start groups from
 */
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/QuoteBuilder/endpoint.php';
require_once __DIR__ . '/../../../common/libs/QuoteBuilder/groups.php';

if (!$AUTH->instancePermissionCheck(QUOTE_GROUP_TEMPLATE_PERMISSION)) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
quoteBuilderRefuse();
$name = quoteGroupName($_POST['projectsQuoteGroupTemplates_name'] ?? null);
$group = quoteGroupAsked($_POST['projectsQuoteGroups_id'] ?? null);
$sections = [];
foreach (quoteGroups((int) $group['projects_id']) as $item) if ($item['id'] == $group['projectsQuoteGroups_id']) $sections = array_column($item['sections'], "projectsQuoteSections_name");
if (!$sections) finish(false, ["message" => "This group has no headings to save"]);

$template = ["instances_id" => $AUTH->data['instance']['instances_id'], "projectsQuoteGroupTemplates_name" => $name, "projectsQuoteGroupTemplates_sections" => json_encode($sections)];
$id = $DBLIB->insert("projectsQuoteGroupTemplates", $template);
if (!$id) finish(false, ["message" => "Could not save template"]);
$bCMS->auditLog("INSERT", "projectsQuoteGroupTemplates", json_encode($template), $AUTH->data['users_userid'], null, null, $id);
finish(true, null, ["projectsQuoteGroupTemplates_id" => $id]);

/**
 *  @OA\Post(
 *      path="/projects/builder/newGroupTemplate.php",
 *      summary="Save a Group as a Template",
 *      description="Save the names of a group's quote headings as a template for the business. Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:QUOTE_SECTIONS_AND_LINES. Part of the Quote Builder beta, and refused to anyone who doesn't have it",
 *      operationId="projectQuoteBuilderNewGroupTemplate",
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
 *          name="projectsQuoteGroupTemplates_name",
 *          in="query",
 *          description="Name",
 *          required="true",
 *          @OA\Schema(
 *              type="string",
 *          ),
 *      ),
 *  )
 */
