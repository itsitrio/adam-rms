<?php
/**
 * API
 * \projects\builder\newSection.php
 * Adds a heading to the end of a group. One outside any group is made by projects/quote/newSection.php
 */
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/QuoteBuilder/endpoint.php';
require_once __DIR__ . '/../../../common/libs/QuoteBuilder/groups.php';

if (!$AUTH->instancePermissionCheck(QUOTE_GROUP_PERMISSION)) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
quoteBuilderRefuse();
$name = quoteGroupName($_POST['projectsQuoteSections_name'] ?? null);
$group = quoteGroupAsked($_POST['projectsQuoteGroups_id'] ?? null);
$projectId = (int) $group['projects_id'];

quoteGroupsStart($projectId);
$items = quoteGroupIds($projectId);
$sectionId = quoteGroupNewSection($projectId, $name);
//It was made after the groups were read, so it isn't in any of them yet
foreach ($items as $index => $item) if ($item['id'] == $group['projectsQuoteGroups_id']) $items[$index]['sections'][] = $sectionId;
quoteGroupsSave($projectId, $items);
$DBLIB->commit();
finish(true, null, ["projectsQuoteSections_id" => $sectionId]);

/**
 *  @OA\Post(
 *      path="/projects/builder/newSection.php",
 *      summary="Add a Quote Heading to a Group",
 *      description="Add a quote heading to the end of a group. Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:QUOTE_SECTIONS_AND_LINES. Part of the Quote Builder beta, and refused to anyone who doesn't have it",
 *      operationId="projectQuoteBuilderNewSection",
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
 *          name="projectsQuoteSections_name",
 *          in="query",
 *          description="Name",
 *          required="true",
 *          @OA\Schema(
 *              type="string",
 *          ),
 *      ),
 *  )
 */
