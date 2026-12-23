<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/crewPricing.php';

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);

$rate = null;
if (isset($_POST['crewRates_id']) and $_POST['crewRates_id'] !== "") {
    $rate = crewRateFind($_POST['crewRates_id']);
    if (!$rate) finish(false, ["code" => "PARAM-ERROR", "message" => "That role isn't on the rate card"]);
}
$setCost = $AUTH->instancePermissionCheck("FINANCE:PAYMENTS_LEDGER:VIEW");

$data = [];
if (isset($_POST['crewRates_name']) or !$rate) {
    $name = $_POST['crewRates_name'] ?? "";
    $data['crewRates_name'] = is_string($name) ? mb_substr(trim($name), 0, 200) : "";
    if ($data['crewRates_name'] === "") finish(false, ["code" => "PARAM-ERROR", "message" => "Please give the role a name"]);
}
foreach (["cost", "price"] as $side) {
    foreach (["Hour", "Day", "Week"] as $unit) {
        $field = "crewRates_" . $side . $unit;
        if (!isset($_POST[$field])) continue;
        if ($side == "cost" and !$setCost) finish(false, ["code" => "AUTH-ERROR", "message" => "You can't set what crew cost"]);
        $data[$field] = crewAmountParse($_POST[$field]);
        if ($data[$field] === false) finish(false, ["code" => "PARAM-ERROR", "message" => "The " . $side . " for " . ($unit == "Hour" ? "an hour" : "a " . strtolower($unit)) . " must be an amount, like 250.00"]);
    }
}
if (isset($_POST['crewRates_overtime'])) {
    $rules = crewRulesFromInput($_POST['crewRates_overtime'], crewRulesDecode($rate['crewRates_overtime'] ?? null), $setCost);
    if (isset($rules['error'])) finish(false, $rules['error']);
    $data['crewRates_overtime'] = crewRulesEncode($rules['rules']);
}

//Crew already on projects keep the rates and overtime rules they were saved with
if ($rate) {
    if (count($data) < 1) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("crewRates_id", $rate['crewRates_id']);
    if (!$DBLIB->update("crewRates", $data)) finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not save the role"]);
    $id = $rate['crewRates_id'];
} else {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $data += ["instances_id" => $AUTH->data['instance']['instances_id'], "crewRates_rank" => intval($DBLIB->getValue("crewRates", "MAX(crewRates_rank)")) + 1];
    $id = $DBLIB->insert("crewRates", $data);
    if (!$id) finish(false, ["code" => "INSERT-FAIL", "message" => "Could not add the role"]);
}
$bCMS->auditLog($rate ? "EDIT" : "INSERT", "crewRates", json_encode($data), $AUTH->data['users_userid'], null, null, $id);
finish(true, null, ["crewRates_id" => (int) $id]);

/** @OA\Post(
 *     path="/instances/crewRates/save.php",
 *     summary="Save Rate Card Role",
 *     description="Add a role to the business's rate card, or change one. Only the fields sent are changed, and an empty one is cleared. Crew already on projects keep the rates and overtime rules they have.
Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:EDIT (and FINANCE:PAYMENTS_LEDGER:VIEW to set what a role costs)",
 *     operationId="saveCrewRate",
 *     tags={"crew"},
 *     @OA\Response(
 *         response="200",
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(
 *                 type="object",
 *                 @OA\Property(property="result", type="boolean", description="Whether the request was successful"),
 *                 @OA\Property(property="response", type="object", @OA\Property(property="crewRates_id", type="number")),
 *             ),
 *         ),
 *     ),
 *     @OA\Parameter(name="crewRates_id", in="query", description="The role to change. Leave it out to add one", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="crewRates_name", in="query", description="The role's name", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewRates_costHour", in="query", description="What an hour costs the business, as a decimal", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewRates_priceHour", in="query", description="What the client is charged for an hour, as a decimal", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewRates_costDay", in="query", description="What a day costs", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewRates_priceDay", in="query", description="What the client is charged for a day", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewRates_costWeek", in="query", description="What a week costs", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewRates_priceWeek", in="query", description="What the client is charged for a week", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="crewRates_overtime", in="query", description="Empty to use the business's overtime rules, none for no overtime rules, or the role's own as JSON: dailyAfter, dailyMultiplier, doubleAfter, doubleMultiplier, weeklyAfter, weeklyMultiplier, weeklyCharge (whether the client pays for weekly overtime), minimumHours, mealCost and mealPrice, all optional", required="false", @OA\Schema(type="string")),
 * )
 */
