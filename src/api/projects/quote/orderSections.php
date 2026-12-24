<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:QUOTE_SECTIONS_AND_LINES")) die("404");
if (!isset($_POST['projects_id']) or !is_scalar($_POST['projects_id']) or !isset($_POST['order']) or !is_string($_POST['order']) or !preg_match('/^\d{1,9}(,\d{1,9})*$/D', $_POST['order'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);

$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("projects.projects_id", $_POST['projects_id']);
$project = $DBLIB->getone("projects", ["projects_id"]);
if (!$project) finish(false, ["message" => "Cannot find project"]);
projectTypeRefuse($project['projects_id'], ["finance", "assets"]);

$DBLIB->where("projects_id", $project['projects_id']);
$DBLIB->where("projectsQuoteSections_deleted", 0);
$DBLIB->orderBy("projectsQuoteSections_rank", "ASC");
$DBLIB->orderBy("projectsQuoteSections_id", "ASC");
$sections = array_column($DBLIB->get("projectsQuoteSections", null, ["projectsQuoteSections_id"]) ?: [], "projectsQuoteSections_id");
$order = array_values(array_unique(array_map("intval", explode(",", $_POST['order']))));
if (array_diff($order, $sections)) finish(false, ["message" => "Cannot find section"]);

//Any that aren't listed, such as one somebody else has just added, go after those that are
foreach (array_merge($order, array_values(array_diff($sections, $order))) as $rank => $sectionId) {
    $DBLIB->where("projectsQuoteSections_id", $sectionId);
    if (!$DBLIB->update("projectsQuoteSections", ["projectsQuoteSections_rank" => $rank])) finish(false, ["message" => "Could not move section"]);
}
$bCMS->auditLog("UPDATE", "projectsQuoteSections", json_encode(["order" => $order]), $AUTH->data['users_userid'], null, $project['projects_id']);
finish(true);

/** @OA\Post(
 *     path="/projects/quote/orderSections.php",
 *     summary="Order Quote Sections",
 *     description="Set the order of a project's quote sections
Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:QUOTE_SECTIONS_AND_LINES
",
 *     operationId="orderQuoteSections",
 *     tags={"project_quote"},
 *     @OA\Response(
 *         response="200",
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(
 *                 type="object",
 *                 @OA\Property(
 *                     property="result",
 *                     type="boolean",
 *                     description="Whether the request was successful",
 *                 ),
 *             ),
 *         ),
 *     ),
 *     @OA\Response(
 *         response="404",
 *         description="Permission Error",
 *     ),
 *     @OA\Parameter(
 *         name="projects_id",
 *         in="query",
 *         description="Project ID",
 *         required="true",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="order",
 *         in="query",
 *         description="Quote Section IDs in order, with commas between them",
 *         required="true",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 * )
 */
