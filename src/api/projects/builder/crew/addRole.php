<?php
require_once __DIR__ . '/../../../apiHeadSecure.php';
require_once __DIR__ . '/../../../../common/libs/QuoteBuilder/crew.php';

if (!BetaFeatures::enabledFor("quote-builder")) finish(false, ["code" => "NOT-AVAILABLE", "message" => "The Quote Builder isn't turned on for you"]);
if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:CREATE")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
if (!isset($_POST['formData']) or !is_array($_POST['formData'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
$array = [];
foreach ($_POST['formData'] as $item) if (is_string($item['name'] ?? null) and is_scalar($item['value'] ?? null)) $array[$item['name']] = $item['value'];
$project = quoteBuilderCrewProject($array['projects_id'] ?? null);

$role = trim((string) ($array['crewAssignments_role'] ?? ""));
if ($role === "" or mb_strlen($role) > 500) finish(false, ["code" => "PARAM-ERROR", "message" => "The role must be between 1 and 500 characters"]);
$comment = (string) ($array['crewAssignments_comment'] ?? "");
if (mb_strlen($comment) > 500) finish(false, ["code" => "PARAM-ERROR", "message" => "The comment is too long"]);
$count = $_POST['count'] ?? "1";
if (!is_string($count) or !ctype_digit($count) or intval($count) < 1 or intval($count) > QUOTE_BUILDER_ROLES_LIMIT) finish(false, ["code" => "PARAM-ERROR", "message" => "Add between 1 and " . QUOTE_BUILDER_ROLES_LIMIT . " places at a time"]);

//The same fields as adding someone (api/projects/crew/assign.php), under the same rules
$access = crewMoneyAccess($project['projectsTypes_config_finance'] == 1);
$pricing = crewPricingFromInput(crewWithDefaultMarkup($array), [], $access);
if (isset($pricing['error'])) finish(false, $pricing['error']);
$onDocuments = crewDocumentFieldsFromInput($array, $access);
if (isset($onDocuments['error'])) finish(false, $onDocuments['error']);
$data = [
    "projects_id" => $project['projects_id'],
    "crewAssignments_role" => $role,
    "crewAssignments_comment" => $comment,
    "vendors_id" => purchaseSourceVendor($array['vendors_id'] ?? "", null),
    "crewAssignments_muted" => purchaseSourceStartsMuted($access['setPrice'] ? ($array['crewAssignments_muted'] ?? null) : null),
] + $pricing['update'] + $onDocuments['update'];

if (!crewWeeksBegin()) finish(false, ["code" => "BUSY", "message" => "Someone else is changing the crew. Please try again"]); //The roles, their Staff lines and the project's running totals are saved together or not at all
$added = [];
for ($i = 0; $i < intval($count); $i++) {
    $insert = $DBLIB->insert("crewAssignments", $data);
    if (!$insert) finish(false, ["code" => "INSERT-ERROR", "message" => "Could not add the role"]);
    $bCMS->auditLog("ASSIGN-CREW", "crewAssignments", "Unfilled role " . $insert, $AUTH->data['users_userid'], null, $project['projects_id']);
    $added[] = $insert;
}
if (!crewWeeksSync([], $added)) finish(false, ["code" => "PRICE-FAIL", "message" => "Could not add their price to the project"]);
crewWeeksCommit();
finish(true, null, ["crewAssignments" => $added]);

/** @OA\Post(
 *     path="/projects/builder/crew/addRole.php",
 *     summary="Add Unfilled Crew Roles",
 *     description="Add a role to a project's crew that nobody has yet, for the Quote Builder. It can have times, a cost and a price as in projects/crew/assign.php, and is on the quote if it has a price. Requires Instance Permission PROJECTS:PROJECT_CREW:CREATE",
 *     operationId="builderAddCrewRole",
 *     tags={"projects"},
 *     @OA\Response(
 *         response="200",
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(
 *                 type="object",
 *                 @OA\Property(property="result", type="boolean", description="Whether the request was successful"),
 *                 @OA\Property(property="response", type="object",
 *                     @OA\Property(property="crewAssignments", type="array", @OA\Items(type="number"), description="The IDs of the roles added"),
 *                 ),
 *             ),
 *         ),
 *     ),
 *     @OA\Parameter(name="formData", in="query", description="The role, as a list of names and values: projects_id, crewAssignments_role and any of the others projects/crew/assign.php takes", required="true", @OA\Schema(type="object")),
 *     @OA\Parameter(name="count", in="query", description="How many people the role needs, each of which is a line. 1 unless given", required="false", @OA\Schema(type="number")),
 * )
 */
