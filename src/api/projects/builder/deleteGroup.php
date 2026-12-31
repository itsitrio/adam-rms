<?php
/**
 * API
 * \projects\builder\deleteGroup.php
 * Deletes a group of quote headings. Its headings stay where they are, outside any group, unless they are to be deleted too
 */
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/QuoteBuilder/endpoint.php';
require_once __DIR__ . '/../../../common/libs/QuoteBuilder/groups.php';

if (!$AUTH->instancePermissionCheck(QUOTE_GROUP_PERMISSION)) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
quoteBuilderRefuse();
$group = quoteGroupAsked($_POST['projectsQuoteGroups_id'] ?? null);
$projectId = (int) $group['projects_id'];

quoteGroupsStart($projectId);
$items = [];
foreach (quoteGroupIds($projectId) as $item) {
    if ($item['id'] != $group['projectsQuoteGroups_id']) $items[] = $item;
    elseif (($_POST['deleteSections'] ?? 0) == 1) foreach ($item['sections'] as $section) {
        //As projects/quote/deleteSection.php: what was under it isn't under any heading any more
        $DBLIB->where("projectsQuoteSections_id", $section);
        if (!$DBLIB->update("projectsQuoteSections", ["projectsQuoteSections_deleted" => 1])) finish(false, ["message" => "Could not delete section"]);
        $DBLIB->where("projectsQuoteSections_id", $section);
        $DBLIB->update("projectsQuoteLines", ["projectsQuoteSections_id" => null, "projectsQuoteLines_position" => null]);
        $DBLIB->where("projectsQuoteSections_id", $section);
        $DBLIB->update("projectsQuotePlacements", ["projectsQuoteSections_id" => null, "projectsQuotePlacements_position" => null]);
        $bCMS->auditLog("DELETE", "projectsQuoteSections", $section, $AUTH->data['users_userid'], null, $projectId);
    }
    else foreach ($item['sections'] as $section) $items[] = ["id" => 0, "sections" => [$section]];
}
$DBLIB->where("projectsQuoteGroups_id", $group['projectsQuoteGroups_id']);
if (!$DBLIB->update("projectsQuoteGroups", ["projectsQuoteGroups_deleted" => 1])) finish(false, ["message" => "Could not delete group"]);
quoteGroupsSave($projectId, $items);
$bCMS->auditLog("DELETE", "projectsQuoteGroups", $group['projectsQuoteGroups_id'], $AUTH->data['users_userid'], null, $projectId);
$DBLIB->commit();
finish(true);

/**
 *  @OA\Post(
 *      path="/projects/builder/deleteGroup.php",
 *      summary="Delete a Group of Quote Headings",
 *      description="Delete a group of quote headings. Its headings are kept, outside any group, unless deleteSections is 1. Lines under those that are deleted stay on the project, under no heading. Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:QUOTE_SECTIONS_AND_LINES. Part of the Quote Builder beta, and refused to anyone who doesn't have it",
 *      operationId="projectQuoteBuilderDeleteGroup",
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
 *          name="deleteSections",
 *          in="query",
 *          description="1 to delete its headings too",
 *          required="false",
 *          @OA\Schema(
 *              type="number",
 *          ),
 *      ),
 *  )
 */
