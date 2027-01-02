<?php
/**
 * API
 * \projects\builder\newGroup.php
 * Adds a group of headings to a project's quote: empty, from one of the business's templates, or with the same headings as another group
 */
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/QuoteBuilder/endpoint.php';
require_once __DIR__ . '/../../../common/libs/QuoteBuilder/groups.php';

if (!$AUTH->instancePermissionCheck(QUOTE_GROUP_PERMISSION)) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
quoteBuilderRefuse();
$projectId = quoteBuilderProject($_POST['projects_id'] ?? null);
$name = quoteGroupName($_POST['projectsQuoteGroups_name'] ?? null);
$sections = [];
$copied = null;
if (!empty($_POST['copy'])) {
    $copied = quoteGroupAsked($_POST['copy']);
    if ($copied['projects_id'] != $projectId) finish(false, ["message" => "Cannot find group"]);
} elseif (!empty($_POST['projectsQuoteGroupTemplates_id'])) $sections = quoteGroupTemplateAsked($_POST['projectsQuoteGroupTemplates_id'])['sections'];

quoteGroupsStart($projectId);
$items = quoteGroupIds($projectId);
$at = count($items);
//After the one it's like. Only its headings: its lines are what the project has booked, and can only be in one place
if ($copied) foreach (quoteGroups($projectId) as $index => $item) if ($item['id'] == $copied['projectsQuoteGroups_id']) {
    $sections = array_column($item['sections'], "projectsQuoteSections_name");
    $at = $index + 1;
}
$groupId = $DBLIB->insert("projectsQuoteGroups", ["projects_id" => $projectId, "projectsQuoteGroups_name" => $name]);
if (!$groupId) finish(false, ["message" => "Could not create group"]);
array_splice($items, $at, 0, [["id" => $groupId, "sections" => array_map(fn($section) => quoteGroupNewSection($projectId, $section), $sections)]]);
quoteGroupsSave($projectId, $items);
$bCMS->auditLog("INSERT", "projectsQuoteGroups", $groupId, $AUTH->data['users_userid'], null, $projectId);
$DBLIB->commit();
finish(true, null, ["projectsQuoteGroups_id" => $groupId]);

/**
 *  @OA\Post(
 *      path="/projects/builder/newGroup.php",
 *      summary="Add a Group of Quote Headings",
 *      description="Add a group of quote headings to a project, at the end of its quote, with the headings of a template if one is given. With copy it goes after that group instead, and gets empty headings with the same names. Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:QUOTE_SECTIONS_AND_LINES. Part of the Quote Builder beta, and refused to anyone who doesn't have it",
 *      operationId="projectQuoteBuilderNewGroup",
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
 *          name="projectsQuoteGroups_name",
 *          in="query",
 *          description="Name",
 *          required="true",
 *          @OA\Schema(
 *              type="string",
 *          ),
 *      ),
 *      @OA\Parameter(
 *          name="projectsQuoteGroupTemplates_id",
 *          in="query",
 *          description="Template ID",
 *          required="false",
 *          @OA\Schema(
 *              type="number",
 *          ),
 *      ),
 *      @OA\Parameter(
 *          name="copy",
 *          in="query",
 *          description="ID of a group of the project's to copy the headings of",
 *          required="false",
 *          @OA\Schema(
 *              type="number",
 *          ),
 *      ),
 *  )
 */
