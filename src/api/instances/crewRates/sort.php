<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
if (!isset($_POST['order']) or !is_array($_POST['order'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);

foreach (array_values($_POST['order']) as $rank => $id) {
    if (!is_scalar($id) or !ctype_digit((string) $id)) continue;
    $DBLIB->where("crewRates_id", $id);
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    if (!$DBLIB->update("crewRates", ["crewRates_rank" => $rank], 1)) finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not save the order"]);
}
$bCMS->auditLog("RANK", "crewRates", "Set the order of the rate card", $AUTH->data['users_userid']);
finish(true);

/** @OA\Post(
 *     path="/instances/crewRates/sort.php",
 *     summary="Sort Rate Card",
 *     description="Set the order of the roles on the business's rate card.
Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:EDIT",
 *     operationId="sortCrewRates",
 *     tags={"crew"},
 *     @OA\Response(
 *         response="200",
 *         description="Success",
 *         @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/SimpleResponse")),
 *     ),
 *     @OA\Parameter(name="order", in="query", description="The roles' IDs, in order", required="true", @OA\Schema(type="array", @OA\Items(type="number"))),
 * )
 */
