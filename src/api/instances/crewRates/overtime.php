<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/crewPricing.php';

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
if (!isset($_POST['overtime'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);

$rules = crewRulesFromInput($_POST['overtime'], crewRulesDecode($AUTH->data['instance']['instances_config_overtime']), $AUTH->instancePermissionCheck("FINANCE:PAYMENTS_LEDGER:VIEW"));
if (isset($rules['error'])) finish(false, $rules['error']);
$stored = crewRulesEncode($rules['rules'] ?: null); //There's nothing for the business to fall back on, so none is the same as nothing set

//Crew already on projects keep the rules they were saved with
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
if (!$DBLIB->update("instances", ["instances_config_overtime" => $stored])) finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not save the overtime rules"]);
$bCMS->auditLog("EDIT-OVERTIME", "instances", $stored ?? "No overtime rules", $AUTH->data['users_userid'], null, null, $AUTH->data['instance']['instances_id']);
finish(true);

/** @OA\Post(
 *     path="/instances/crewRates/overtime.php",
 *     summary="Set Overtime Rules",
 *     description="Set the business's default overtime rules, for hourly crew whose rate card role and own row don't say otherwise. Crew already on projects keep the rules they were last saved with.
Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:EDIT (and FINANCE:PAYMENTS_LEDGER:VIEW to set mealCost)",
 *     operationId="setCrewOvertime",
 *     tags={"crew"},
 *     @OA\Response(
 *         response="200",
 *         description="Success",
 *         @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/SimpleResponse")),
 *     ),
 *     @OA\Parameter(name="overtime", in="query", description="The rules as JSON: dailyAfter, dailyMultiplier, doubleAfter, doubleMultiplier, minimumHours, mealCost and mealPrice, all optional. Empty for none", required="true", @OA\Schema(type="string")),
 * )
 */
