<?php
require_once __DIR__ . '/../../../apiHeadSecure.php';
require_once __DIR__ . '/../../../../common/libs/QuoteBuilder/crew.php';

if (!BetaFeatures::enabledFor("quote-builder")) finish(false, ["code" => "NOT-AVAILABLE", "message" => "The Quote Builder isn't turned on for you"]);
//It puts someone on the crew, and changes a line that is already there
if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:CREATE") or !$AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
if (!isset($_POST['crewAssignments_id'], $_POST['person']) or !is_scalar($_POST['crewAssignments_id']) or !is_string($_POST['person'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);

$DBLIB->join("projects", "crewAssignments.projects_id=projects.projects_id", "INNER");
$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("crewAssignments.crewAssignments_id", $_POST['crewAssignments_id']);
$DBLIB->where("crewAssignments.crewAssignments_deleted", 0);
$assignment = $DBLIB->getOne("crewAssignments", ["crewAssignments.crewAssignments_id", "crewAssignments.projects_id"]);
if (!$assignment) finish(false, ["code" => "PARAM-ERROR", "message" => "Role not found"]);
$project = quoteBuilderCrewProject($assignment['projects_id']);

//A user's ID, or the name of someone without an account, as api/projects/crew/assign.php takes them
$person = trim($_POST['person']);
$user = ctype_digit($person) ? intval($person) : null;
if ($user !== null and !$bCMS->userIsInInstance($user, $AUTH->data['instance']['instances_id'])) finish(false, ["code" => "PARAM-ERROR", "message" => "That person isn't in this business"]);
if ($person === "" or mb_strlen($person) > 500) finish(false, ["code" => "PARAM-ERROR", "message" => "Choose a person"]);

if (!crewWeeksBegin()) finish(false, ["code" => "BUSY", "message" => "Someone else is changing the crew. Please try again"]);
$DBLIB->where("crewAssignments_id", $assignment['crewAssignments_id']);
$DBLIB->where("crewAssignments_deleted", 0);
$current = $DBLIB->setQueryOption("FOR UPDATE")->getOne("crewAssignments");
if (!$current) finish(false, ["code" => "PARAM-ERROR", "message" => "Role not found"]);
if (crewWeekPerson($current) !== null) finish(false, ["code" => "FILLED", "message" => "Someone already has this role"]);
$update = ["users_userid" => $user, "crewAssignments_personName" => $user === null ? $person : null];
$DBLIB->where("crewAssignments_id", $current['crewAssignments_id']);
if (!$DBLIB->update("crewAssignments", $update)) finish(false, ["code" => "UPDATE-ERROR", "message" => "Could not assign them"]);
//Their other shifts that week can make some of this one weekly overtime
if (!crewWeeksSync([$update + $current], [$current['crewAssignments_id']])) finish(false, ["code" => "PRICE-FAIL", "message" => "Could not update their price on the project"]);
if ($current['crewAssignments_price'] !== null and !crewMoneyAccess($project['projectsTypes_config_finance'] == 1)['setPrice']) { //As in api/projects/crew/edit.php
    $DBLIB->where("crewAssignments_id", $current['crewAssignments_id']);
    if (crewAssignmentBreakdown($DBLIB->getOne("crewAssignments"))['priceTotal'] !== crewAssignmentBreakdown($current)['priceTotal']) finish(false, ["code" => "AUTH-ERROR", "message" => "This role is priced on the quote, and giving it to them would add weekly overtime, and so change what the client is charged. Ask someone who can add project payments"]);
}
$bCMS->auditLog("ASSIGN-CREW", "crewAssignments", $current['crewAssignments_id'], $AUTH->data['users_userid'], $user, $project['projects_id']);
crewWeeksCommit();

if ($user !== null and $user != $AUTH->data['users_userid']) notify(11, $user, $AUTH->data['instance']['instances_id'], $AUTH->data['users_name1'] . " " . $AUTH->data['users_name2'] . " added you as " . $bCMS->sanitizeString($current['crewAssignments_role']) . " for the project " . $project['projects_name'], false, "api/projects/crew/assign-EmailTemplate.twig", [
    "project" => $project,
    "clashes" => quoteBuilderCrewClashes($project, $user),
    "assignment" => $update + $current,
]);
finish(true);

/** @OA\Post(
 *     path="/projects/builder/crew/fill.php",
 *     summary="Fill a Crew Role",
 *     description="Give a role on a project's crew that nobody has yet to someone, for the Quote Builder. Its times, cost and price stay as they are, and they are emailed as if they had been added. Requires Instance Permissions PROJECTS:PROJECT_CREW:CREATE and PROJECTS:PROJECT_CREW:EDIT",
 *     operationId="builderFillCrewRole",
 *     tags={"projects"},
 *     @OA\Response(
 *         response="200",
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
 *         ),
 *     ),
 *     @OA\Parameter(name="crewAssignments_id", in="query", description="The role's crew assignment", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="person", in="query", description="The user's ID, or the name of someone who doesn't have an account", required="true", @OA\Schema(type="string")),
 * )
 */
