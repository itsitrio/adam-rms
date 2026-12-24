<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/crewWeeks.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:CREATE")) die("404");
require_once __DIR__ . '/../../../common/libs/bCMS/crewDocuments.php';

$array = [];
foreach ($_POST['formData'] as $item) {
    $array[$item['name']] = $item['value'];
}
//Duplicated in application section for vacancies
$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("projects.projects_id", $array['projects_id']);
$DBLIB->join("users", "projects.projects_manager=users.users_userid", "LEFT");
$DBLIB->join("projectsTypes", "projects.projectsTypes_id=projectsTypes.projectsTypes_id", "LEFT");
$personaColumns = $bCMS->projectManagerPersonaJoin();
$project = $DBLIB->getone("projects", [...$personaColumns, "projects_id","projects_name", "projectsTypes_config_finance", "projects_dates_use_start","projects_dates_use_end", "users.users_name1", "users.users_name2", "users.users_email"]);
if (!$project) finish(false);
projectTypeRefuse($project['projects_id'], "crew");

//Their times, cost and price - the same for everyone being added. Checked before anyone is added, so a mistake adds nobody
$pricing = crewPricingFromInput(crewWithDefaultMarkup($array), [], crewMoneyAccess($project['projectsTypes_config_finance'] == 1));
if (isset($pricing['error'])) finish(false, $pricing['error']);
$onDocuments = crewDocumentFieldsFromInput($array, crewMoneyAccess($project['projectsTypes_config_finance'] == 1));
if (isset($onDocuments['error'])) finish(false, $onDocuments['error']);

$extra = ["vendors_id" => purchaseSourceVendor($array['vendors_id'] ?? "", null), "crewAssignments_muted" => purchaseSourceStartsMuted(crewMoneyAccess($project['projectsTypes_config_finance'] == 1)['setPrice'] ? ($array['crewAssignments_muted'] ?? null) : null)];

$added = [];
foreach ($_POST['users'] as $user) {
    $data = [
        "projects_id" => $project["projects_id"],
        "crewAssignments_comment" => $array["crewAssignments_comment"],
        "crewAssignments_role" => $array["crewAssignments_role"]
    ] + $extra + $pricing['update'] + $onDocuments['update'];
    if (is_numeric($user)) {
        //Find the user
        $DBLIB->where("users.users_userid", $user);
        $DBLIB->join("userInstances", "users.users_userid=userInstances.users_userid","LEFT");
        $DBLIB->join("instancePositions", "userInstances.instancePositions_id=instancePositions.instancePositions_id","LEFT");
        $DBLIB->where("instancePositions.instances_id",  $AUTH->data['instance']['instances_id']);
        $DBLIB->where("userInstances.userInstances_deleted",  0);
        $DBLIB->where("instancePositions.instancePositions_deleted", 0);
        $DBLIB->where("users.users_deleted", 0); //Deleting an account leaves its memberships in place
        $DBLIB->where("(userInstances.userInstances_archived IS NULL OR userInstances.userInstances_archived >= '" . date('Y-m-d H:i:s') . "')");
        $usersql = $DBLIB->getone("users", ["users.users_userid", "users.users_name1"]);
        if (!$usersql) continue; //User not found - let's skip this for now
        else $data['users_userid'] = $usersql['users_userid'];
        //Search for clashes for that user - (duplicated in the clash checker system for the frontend)
        if ($project["projects_dates_use_start"] and $project["projects_dates_use_end"]) {
            $DBLIB->where("users_userid", $usersql['users_userid']);
            $DBLIB->where("crewAssignments.crewAssignments_deleted", 0);
            $DBLIB->join("projects", "crewAssignments.projects_id=projects.projects_id", "LEFT");
            $DBLIB->join("projectsStatuses", "projects.projectsStatuses_id=projectsStatuses.projectsStatuses_id", "LEFT");
            $DBLIB->where("projects.projects_deleted", 0);
            $DBLIB->where("(crewAssignments.projects_id != " . $project['projects_id'] . ")");
            $DBLIB->where("projectsStatuses.projectsStatuses_assetsReleased", 0);
            $DBLIB->where("((projects_dates_use_start >= '" . $project["projects_dates_use_start"] . "' AND projects_dates_use_start <= '" . $project["projects_dates_use_end"] . "') OR (projects_dates_use_end >= '" . $project["projects_dates_use_start"] . "' AND projects_dates_use_end <= '" . $project["projects_dates_use_end"] . "') OR (projects_dates_use_end >= '" . $project["projects_dates_use_end"] . "' AND projects_dates_use_start <= '" . $project["projects_dates_use_start"] . "'))");
            $existingAssignments = $DBLIB->get("crewAssignments", null, ["crewAssignments.projects_id", "projects.projects_name", "crewAssignments.crewAssignments_role"]);
        } else $existingAssignments = [];
        //Allow crew to be clashed - but it'll warn them in the notification.
    } else {
        $data['crewAssignments_personName'] = $user;
        $usersql = false;
    }
    if (!crewWeeksBegin()) finish(false, ["code" => "BUSY", "message" => "Someone else is changing the crew. Please try again"]); //The crew member, their Staff line and the project's running totals are saved together or not at all
    $insert = $DBLIB->insert("crewAssignments", $data);
    if (!$insert) finish(false);
    else {
        if (!crewWeeksSync([$data], [$insert])) finish(false, ["code" => "PRICE-FAIL", "message" => "Could not add their price to the project"]);
        $bCMS->auditLog("ASSIGN-CREW", "crewAssignments", $insert, $AUTH->data['users_userid'],null, $project['projects_id']);
        crewWeeksCommit();
        $added[] = $insert;
        if ($usersql and ($usersql['users_userid'] != $AUTH->data['users_userid'])) { //Email if it's a real user, but don't email if they assigned themselves
            $data =
                [
                    "project" => $project,
                    "clashes" => $existingAssignments,
                    "assignment" => $data
                ];
            notify(11, $usersql['users_userid'], $AUTH->data['instance']['instances_id'], $AUTH->data['users_name1'] . " " . $AUTH->data['users_name2'] . " added you as " . $bCMS->sanitizeString($array["crewAssignments_role"]) . " for the project " . $project['projects_name'],false, "api/projects/crew/assign-EmailTemplate.twig", $data);
        }
    }
}
finish(true, null, ["crewAssignments" => $added]);

/** @OA\Post(
 *     path="/projects/crew/assign.php", 
 *     summary="Assign Crew", 
 *     description="Assign crew to a project  
Requires Instance Permission PROJECTS:PROJECT_CREW:CREATE (and PROJECTS:PROJECT_PAYMENTS:CREATE to set a price, with FINANCE:PAYMENTS_LEDGER:VIEW to set a cost or markup).
Everyone added in one call gets the same details. Each person with a price gets their own Staff line on the project's finances. A cost sent without any price or markup fields is marked up by the business's default. Weekly overtime is worked out again for the week of anyone with a start, including their crew entries on other projects.
", 
 *     operationId="assignCrew", 
 *     tags={"crew"}, 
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
 *         name="formData",
 *         in="query",
 *         description="Form Data",
 *         required="true", 
 *         @OA\Schema(
 *             type="object", 
 *             @OA\Property(
 *                 property="projects_id", 
 *                 type="number", 
 *                 description="undefined",
 *             ),
 *             @OA\Property(
 *                 property="crewAssignments_comment", 
 *                 type="string", 
 *                 description="undefined",
 *             ),
 *             @OA\Property(
 *                 property="crewAssignments_role", 
 *                 type="string", 
 *                 description="undefined",
 *             ),
 *             @OA\Property(property="vendors_id", type="number", description="The vendor who supplies them, if they aren't paid themselves"),
 *             @OA\Property(property="crewAssignments_muted", type="string", description="1 to leave them off the client's documents and totals for now, 0 not to. The business's document settings decide if it isn't sent"),
 *             @OA\Property(property="crewAssignments_start", type="string", description="When they start (optional)"),
 *             @OA\Property(property="crewAssignments_end", type="string", description="When they finish (optional)"),
 *             @OA\Property(property="crewAssignments_quantity", type="string", description="How many hours or days, e.g. 7.5"),
 *             @OA\Property(property="crewAssignments_rateUnit", type="string", description="What the cost and price are for: hour, day, week or flat"),
 *             @OA\Property(property="crewRates_id", type="number", description="A role on the business's rate card, which gives the cost and price for the unit unless they're sent"),
 *             @OA\Property(property="crewAssignments_mealPenalties", type="number", description="How many meal penalties, for hourly crew"),
 *             @OA\Property(property="crewAssignments_overtimeOverride", type="string", description="Overtime rules for them alone, as in instances/crewRates/save.php. Empty to use their rate card role's, or the business's"),
 *             @OA\Property(property="crewAssignments_cost", type="string", description="What one unit costs the business, as a decimal"),
 *             @OA\Property(property="crewAssignments_discount", type="string", description="A percentage from 0 to 100 off what the client is charged, for those who can set prices"),
 *             @OA\Property(property="crewAssignments_priceMode", type="string", description="direct, percent or amount"),
 *             @OA\Property(property="crewAssignments_price", type="string", description="What the client is charged for one unit, as a decimal, when the mode is direct"),
 *             @OA\Property(property="crewAssignments_markupPercent", type="string", description="Percentage over the cost, when the mode is percent"),
 *             @OA\Property(property="crewAssignments_markupAmount", type="string", description="Amount over the cost of one unit, when the mode is amount"),
 *             @OA\Property(property="crewAssignments_showName", type="string", description="Whether quotes and invoices print their name: 1, 0, or empty for the business's default"),
 *             @OA\Property(property="crewAssignments_estimate", type="number", description="1 if quotes mark their line as an estimate, with the client paying for the actual time worked, or 0"),
 *         ),
 *     ), 
 *     @OA\Parameter(
 *         name="users",
 *         in="query",
 *         description="Users",
 *         required="true", 
 *         @OA\Schema(
 *             type="array"), 
 *         ), 
 * )
 */