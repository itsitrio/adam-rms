<?php
/**
 * API
 * \projects\builder\arrange.php
 * Puts a project's quote headings in an order and in groups
 */
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/QuoteBuilder/endpoint.php';
require_once __DIR__ . '/../../../common/libs/QuoteBuilder/groups.php';

if (!$AUTH->instancePermissionCheck(QUOTE_GROUP_PERMISSION)) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
quoteBuilderRefuse();
if (!isset($_POST['order']) or !is_string($_POST['order']) or !preg_match('/^\d{1,9}:(\d{1,9}(,\d{1,9})*)?(\|\d{1,9}:(\d{1,9}(,\d{1,9})*)?)*$/D', $_POST['order'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
$projectId = quoteBuilderProject($_POST['projects_id'] ?? null);

quoteGroupsStart($projectId);
$now = quoteGroupIds($projectId);
$groups = array_filter(array_column($now, "id"));
$sections = array_merge([], ...array_column($now, "sections"));
$items = $placed = [];
foreach (explode("|", $_POST['order']) as $item) {
    [$id, $ids] = explode(":", $item);
    $id = (int) $id;
    $ids = $ids === "" ? [] : array_map("intval", explode(",", $ids));
    if (($id and !in_array($id, $groups)) or array_diff($ids, $sections)) finish(false, ["message" => "Cannot find section"]);
    if (($id and isset($items["group" . $id])) or count($ids) != count(array_unique($ids)) or array_intersect($ids, $placed)) finish(false, ["code" => "PARAM-ERROR", "message" => "Each group and heading can only be in one place"]);
    $placed = array_merge($placed, $ids);
    if ($id) $items["group" . $id] = ["id" => $id, "sections" => $ids];
    else foreach ($ids as $section) $items["section" . $section] = ["id" => 0, "sections" => [$section]];
}
//Any that aren't listed, such as one somebody else has just added, go at the end of what they are in
foreach ($now as $item) {
    $left = array_values(array_diff($item['sections'], $placed));
    if ($item['id']) {
        $items["group" . $item['id']] ??= ["id" => $item['id'], "sections" => []];
        array_push($items["group" . $item['id']]['sections'], ...$left);
    } elseif ($left) $items["section" . $left[0]] = ["id" => 0, "sections" => $left];
}
quoteGroupsSave($projectId, array_values($items));
$bCMS->auditLog("UPDATE", "projectsQuoteGroups", json_encode(["order" => $_POST['order']]), $AUTH->data['users_userid'], null, $projectId);
$DBLIB->commit();
finish(true);

/**
 *  @OA\Post(
 *      path="/projects/builder/arrange.php",
 *      summary="Arrange Quote Headings in Groups",
 *      description="Set the order of a project's groups and quote headings, and which headings are in which group. The headings' own order, which its documents are printed in, is the same read from top to bottom. Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:QUOTE_SECTIONS_AND_LINES. Part of the Quote Builder beta, and refused to anyone who doesn't have it",
 *      operationId="projectQuoteBuilderArrange",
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
 *          name="order",
 *          in="query",
 *          description="The groups in order, separated by |, each as its ID, a colon and the IDs of its headings in order. 0 is headings outside a group: 12:34,35|0:36|13:",
 *          required="true",
 *          @OA\Schema(
 *              type="string",
 *          ),
 *      ),
 *  )
 */
