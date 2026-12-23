<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/crewPricing.php';

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:VIEW")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);

$seeCost = $AUTH->instancePermissionCheck("FINANCE:PAYMENTS_LEDGER:VIEW");
finish(true, null, [
    "crewRates" => array_map(function ($rate) use ($seeCost) { return crewRateHideCost($rate, $seeCost); }, crewRateCard()),
    "overtime" => crewRulesVisible(crewRulesDecode($AUTH->data['instance']['instances_config_overtime']), $seeCost),
    "weekStart" => intval($AUTH->data['instance']['instances_config_weekStart']),
]);

/** @OA\Post(
 *     path="/instances/crewRates/list.php",
 *     summary="Crew Rate Card",
 *     description="The roles on the business's rate card, in order, with their rates in minor units, and the business's default overtime rules. Overtime rules are null where there are none set, and empty for a choice of no rules.
Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:VIEW (and FINANCE:PAYMENTS_LEDGER:VIEW for what the roles cost)",
 *     operationId="listCrewRates",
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
 *                     @OA\Property(property="crewRates", type="array", @OA\Items(type="object")),
 *                     @OA\Property(property="overtime", type="object", description="The business's default overtime rules"),
 *                     @OA\Property(property="weekStart", type="number", description="The day weeks start on, to count weekly overtime: 0 for Sunday to 6 for Saturday"),
 *                 ),
 *             ),
 *         ),
 *     ),
 * )
 */
