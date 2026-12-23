<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/crewPricing.php';

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);

$rate = crewRateFind($_POST['crewRates_id'] ?? null);
if (!$rate) finish(false, ["code" => "PARAM-ERROR", "message" => "That role isn't on the rate card"]);

//Crew filled in from it keep their rates, and its overtime rules
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("crewRates_id", $rate['crewRates_id']);
if (!$DBLIB->update("crewRates", ["crewRates_deleted" => 1])) finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not delete the role"]);

$bCMS->auditLog("DELETE", "crewRates", "Deleted the role " . $rate['crewRates_name'], $AUTH->data['users_userid'], null, null, $rate['crewRates_id']);
finish(true);

/** @OA\Post(
 *     path="/instances/crewRates/delete.php",
 *     summary="Delete Rate Card Role",
 *     description="Take a role off the business's rate card. Crew already on projects don't change.
Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:EDIT",
 *     operationId="deleteCrewRate",
 *     tags={"crew"},
 *     @OA\Response(
 *         response="200",
 *         description="Success",
 *         @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/SimpleResponse")),
 *     ),
 *     @OA\Parameter(name="crewRates_id", in="query", description="The role to delete", required="true", @OA\Schema(type="number")),
 * )
 */
