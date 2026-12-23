<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/crewWeeks.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:CREATE") and !$AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
if (!isset($_POST['projects_id']) or !is_scalar($_POST['projects_id'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);

$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("projects.projects_id", $_POST['projects_id']);
$DBLIB->join("projectsTypes", "projects.projectsTypes_id=projectsTypes.projectsTypes_id", "LEFT");
$project = $DBLIB->getOne("projects", ["projects.projects_id", "projectsTypes.projectsTypes_config_finance"]);
if (!$project) finish(false, ["code" => "PARAM-ERROR", "message" => "Project not found"]);
//These hours can be from projects the user can't see, so they're only for people who can see what crew cost
if (!crewMoneyAccess($project['projectsTypes_config_finance'] == 1)['seeCost']) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);

$id = null;
if (!empty($_POST['crewAssignments_id'])) {
    $DBLIB->where("crewAssignments_id", $_POST['crewAssignments_id']);
    $DBLIB->where("projects_id", $project['projects_id']);
    $DBLIB->where("crewAssignments_deleted", 0);
    $assignment = $DBLIB->getOne("crewAssignments", ["crewAssignments_id", "users_userid", "crewAssignments_personName"]);
    if (!$assignment) finish(false, ["code" => "PARAM-ERROR", "message" => "Crew member not found"]);
    $id = intval($assignment['crewAssignments_id']);
} else {
    $who = $_POST['person'] ?? "";
    if (!is_string($who)) finish(false, ["code" => "PARAM-ERROR", "message" => "Choose a person"]);
    $assignment = is_numeric($who) ? ["users_userid" => $who] : ["crewAssignments_personName" => $who]; //As assign.php takes them
}
$typed = trim(is_string($_POST['crewAssignments_start'] ?? null) ? $_POST['crewAssignments_start'] : "");
$time = $typed === "" ? false : strtotime($typed);
if ($time === false) finish(false, ["code" => "PARAM-ERROR", "message" => "The start must be a date and time"]);
$start = date("Y-m-d H:i:s", $time);

$hours = $worked = $elsewhere = 0;
$person = crewWeekPerson($assignment);
if ($person !== null) foreach (crewWeekEntries($person, crewWeekOf($start)) as $entry) {
    //Only what's counted before this one. A new one comes after any that start at the same time
    if ($entry['crewAssignments_id'] == $id or $entry['crewAssignments_start'] > $start or ($id !== null and $entry['crewAssignments_start'] == $start and $entry['crewAssignments_id'] > $id)) continue;
    $hours += $entry['regular'];
    $worked += $entry['regularWorked'];
    if ($entry['projects_id'] != $project['projects_id']) $elsewhere += $entry['regular'];
}
finish(true, null, ["hours" => number_format($hours / 100, 2, ".", ""), "worked" => number_format($worked / 100, 2, ".", ""), "elsewhere" => number_format($elsewhere / 100, 2, ".", "")]);

/** @OA\Post(
 *     path="/projects/crew/weekHours.php",
 *     summary="Crew Hours That Week",
 *     description="The regular hours a person has worked in a week before a shift starts, on all of the business's projects, to show whether it's weekly overtime. Which projects they're on isn't given.
Requires Instance Permission PROJECTS:PROJECT_CREW:CREATE or PROJECTS:PROJECT_CREW:EDIT, with PROJECTS:PROJECT_PAYMENTS:VIEW and FINANCE:PAYMENTS_LEDGER:VIEW",
 *     operationId="crewWeekHours",
 *     tags={"crew"},
 *     @OA\Response(
 *         response="200",
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(
 *                 type="object",
 *                 @OA\Property(property="result", type="boolean", description="Whether the request was successful"),
 *                 @OA\Property(property="response", type="object",
 *                     @OA\Property(property="hours", type="string", description="Regular hours before this shift, as a decimal"),
 *                     @OA\Property(property="worked", type="string", description="The same, going by the time really worked where it has been recorded, which is what the cost goes by"),
 *                     @OA\Property(property="elsewhere", type="string", description="How many of them are on other projects"),
 *                 ),
 *             ),
 *         ),
 *     ),
 *     @OA\Parameter(name="projects_id", in="query", description="The project the shift is on", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="crewAssignments_start", in="query", description="When the shift starts", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewAssignments_id", in="query", description="The crew assignment, if it has been added already", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="person", in="query", description="Without an assignment, the user's ID, or the name of someone who doesn't have an account", required="false", @OA\Schema(type="string")),
 * )
 */
