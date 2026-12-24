<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/crewWeeks.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:EDIT")) finish(false, ["error" => "PERMISSION_ERROR", "message" => "No Code to update"]);
if (!isset($_POST['crewAssignments_id'])) finish(false, ["error" => "NO_ASSIGNMENT_ID", "message" => "No assignment ID provided"]);
require_once __DIR__ . '/../../../common/libs/bCMS/crewDocuments.php';

$DBLIB->where("crewAssignments_id", $_POST['crewAssignments_id']);
$DBLIB->where("crewAssignments_deleted", 0);
$DBLIB->join("projects", "crewAssignments.projects_id=projects.projects_id", "LEFT");
$DBLIB->join("projectsTypes", "projects.projectsTypes_id=projectsTypes.projectsTypes_id", "LEFT");
$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$assignment = $DBLIB->getone("crewAssignments", ["crewAssignments.crewAssignments_id", "crewAssignments.users_userid", "crewAssignments.crewAssignments_role", "projects.projects_id", "projects.projects_name", "projectsTypes.projectsTypes_config_finance"]);
if (!$assignment) finish(false, ["error" => "NO_ASSIGNMENT", "message" => "No assignment found with that ID"]);
else {
    projectTypeRefuse($assignment['projects_id'], "crew");
    //The assignment, its Staff line and the project's running totals are saved together or not at all. Locking the row stops two people's changes both adjusting the totals from the same starting point
    if (!crewWeeksBegin()) finish(false, ["code" => "BUSY", "message" => "Someone else is changing the crew. Please try again"]);
    $DBLIB->where("crewAssignments_id", $assignment['crewAssignments_id']);
    $DBLIB->where("crewAssignments_deleted", 0);
    $current = $DBLIB->setQueryOption("FOR UPDATE")->getOne("crewAssignments");
    if (!$current) finish(false, ["error" => "NO_ASSIGNMENT", "message" => "No assignment found with that ID"]);
    $access = crewMoneyAccess($assignment['projectsTypes_config_finance'] == 1);
    $pricing = crewPricingFromInput($_POST, $current, $access);
    if (isset($pricing['error'])) finish(false, $pricing['error']);
    $onDocuments = crewDocumentFieldsFromInput($_POST, $access);
    if (isset($onDocuments['error'])) finish(false, $onDocuments['error']);
    if (count($pricing['update']) > 0) {
        $DBLIB->where("crewAssignments_id", $assignment['crewAssignments_id']);
        if (!$DBLIB->update("crewAssignments", $pricing['update'])) finish(false, ["code" => "PRICE_UPDATE_FAIL", "message" => "Failed to update their times and price"]);
    }

    $bCMS->auditLog("EDIT-CREW", "crewAssignments", $assignment['crewAssignments_id'], $AUTH->data['users_userid'],null, $assignment['projects_id']);
    if (count($pricing['update']) > 0) $bCMS->auditLog("EDIT-CREW-PRICE", "crewAssignments", json_encode($pricing['update']), $AUTH->data['users_userid'], null, $assignment['projects_id'], $assignment['crewAssignments_id']);
    if (count($onDocuments['update']) > 0) {
        $DBLIB->where("crewAssignments_id", $assignment['crewAssignments_id']);
        if (!$DBLIB->update("crewAssignments", $onDocuments['update'])) finish(false, ["code" => "DOCUMENTS_UPDATE_FAIL", "message" => "Failed to update how they appear on the quote"]);
        $bCMS->auditLog("EDIT-CREW-DOCUMENTS", "crewAssignments", json_encode($onDocuments['update']), $AUTH->data['users_userid'], null, $assignment['projects_id'], $assignment['crewAssignments_id']);
    }
    if (isset($_POST['crewAssignments_role'])) {
        $DBLIB->where("crewAssignments_id", $assignment['crewAssignments_id']);
        if (!($DBLIB->update("crewAssignments", ["crewAssignments_role" => $_POST['crewAssignments_role']]))) finish(false, ["code"=> "ROLE_UPDATE_FAIL", "message" => "Failed to update role"]);
    }
    if (isset($_POST['vendors_id'])) {
        $vendor = purchaseSourceVendor($_POST['vendors_id'], $current['vendors_id'], "crew:" . $assignment['crewAssignments_id']);
        $DBLIB->where("crewAssignments_id", $assignment['crewAssignments_id']);
        if (!$DBLIB->update("crewAssignments", ["vendors_id" => $vendor])) finish(false, ["code" => "VENDOR_UPDATE_FAIL", "message" => "Failed to update who supplies them"]);
    }
    if (isset($_POST['crewAssignments_comment'])) {
        $DBLIB->where("crewAssignments_id", $assignment['crewAssignments_id']);
        if (!($DBLIB->update("crewAssignments", ["crewAssignments_comment" => $_POST['crewAssignments_comment']]))) finish(false, ["code"=> "COMMENT_UPDATE_FAIL", "message" => "Failed to update comment"]); 
    }
    //The Staff line's description has the role in it, so it's kept up to date whatever changed
    //Weekly overtime is worked out again for the week they were in and the one they're in now, when their overtime rules are brought up to date
    $recount = (count($pricing['update']) > 0 or ($access['setPrice'] and array_intersect_key($_POST, array_flip([...CREW_TIME_FIELDS, ...CREW_PRICE_FIELDS, ...CREW_COST_FIELDS, "crewAssignments_overtimeOverride"]))));
    if (!crewWeeksSync($recount ? [$current, $pricing['update'] + $current] : [], [$assignment['crewAssignments_id']])) finish(false, ["code" => "PRICE_UPDATE_FAIL", "message" => "Could not update their price on the project"]);
    if ($recount and !$access['setPrice'] and $current['crewAssignments_price'] !== null) {
        $DBLIB->where("crewAssignments_id", $assignment['crewAssignments_id']);
        if (crewAssignmentBreakdown($DBLIB->getOne("crewAssignments"))['priceTotal'] !== crewAssignmentBreakdown($current)['priceTotal']) finish(false, ["code" => "AUTH-ERROR", "message" => "This crew member is priced on the quote, and starting then would change their weekly overtime, and so what the client is charged. Ask someone who can add project payments"]);
    }
    crewWeeksCommit();

    if (isset($_POST['crewAssignments_role']) and $assignment["users_userid"] and $_POST['crewAssignments_role'] != $assignment['crewAssignments_role']) { //Only email if the role name has changed, not just role comments
        notify(20, $assignment["users_userid"], $AUTH->data['instance']['instances_id'], $AUTH->data['users_name1'] . " " . $AUTH->data['users_name2'] . " changed your role on the project " . $assignment['projects_name'] . " to be " . $bCMS->sanitizeString($_POST['crewAssignments_role']));
    }
    finish(true);
}

/** @OA\Post(
 *     path="/projects/crew/edit.php", 
 *     summary="Edit Crew Assignment", 
 *     description="Edit a crew assignment  
Requires Instance Permission PROJECTS:PROJECT_CREW:EDIT (and PROJECTS:PROJECT_PAYMENTS:CREATE to change a price, or the hours or days of someone with one, with FINANCE:PAYMENTS_LEDGER:VIEW to change a cost or markup).
Only the parameters sent are changed; an empty one is cleared. A price adds a Staff line to the project's finances, which follows the assignment. Changing anything about the time, rate or price also applies the current overtime rules, which are otherwise kept as they were when it was last saved. It also works weekly overtime out again for that person's week, including their crew entries on other projects.
", 
 *     operationId="editCrewAssignment", 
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
 *         name="crewAssignments_id",
 *         in="query",
 *         description="Crew Assignment ID",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="crewAssignments_role",
 *         in="query",
 *         description="Crew Assignment Role",
 *         required="false", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(name="vendors_id", in="query", description="The vendor who supplies them, if they aren't paid themselves. It can't be changed while they are on a purchase order", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="crewAssignments_comment", in="query", description="Comment", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewAssignments_start", in="query", description="When they start", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewAssignments_end", in="query", description="When they finish", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewAssignments_quantity", in="query", description="How many hours or days, e.g. 7.5", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewAssignments_rateUnit", in="query", description="What the cost and price are for: hour, day, week or flat", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewRates_id", in="query", description="A role on the business's rate card. A different one fills in the cost and price, unless they're sent", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="crewAssignments_mealPenalties", in="query", description="How many meal penalties, for hourly crew", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="crewAssignments_overtimeOverride", in="query", description="Overtime rules for them alone, as in instances/crewRates/save.php. Empty to use their rate card role's, or the business's", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewAssignments_cost", in="query", description="What one unit costs the business, as a decimal", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewAssignments_actualQuantity", in="query", description="How many hours or days they really worked, if the client pays for the time quoted: only the cost goes by it. Empty for the same as quoted", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewAssignments_priceMode", in="query", description="direct, percent or amount", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewAssignments_price", in="query", description="What the client is charged for one unit, as a decimal, when the mode is direct", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewAssignments_discount", in="query", description="A percentage from 0 to 100 off what the client is charged, for those who can set prices", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewAssignments_markupPercent", in="query", description="Percentage over the cost, when the mode is percent", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewAssignments_markupAmount", in="query", description="Amount over the cost of one unit, when the mode is amount", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewAssignments_showName", in="query", description="Whether quotes and invoices print their name: 1, 0, or empty for the business's default", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewAssignments_estimate", in="query", description="1 if quotes mark their line as an estimate, with the client paying for the actual time worked, or 0", required="false", @OA\Schema(type="number")),
 * )
 */