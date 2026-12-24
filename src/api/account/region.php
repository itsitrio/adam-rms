<?php
require_once __DIR__ . '/../apiHeadSecure.php';

// The region the signed-in user sees their own screens in (src/common/libs/Regions/regions.php), or "" to follow
// their business's, and the clock ("12" or "24") they see times on, or "" for the usual one. Either or both can be
// given. Documents and emails always use the business's region and clock.
$update = [];
if (isset($_POST['region'])) {
    if (!is_string($_POST['region'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No region given"]);
    $update['users_region'] = $_POST['region'] === "" ? null : regionKey($_POST['region']);
    if ($_POST['region'] !== "" and $update['users_region'] === null) finish(false, ["code" => "PARAM-ERROR", "message" => "There's no region with that name"]);
}
if (isset($_POST['clock'])) {
    if (!is_string($_POST['clock'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No clock given"]);
    $update['users_clock'] = $_POST['clock'] === "" ? null : clockKey($_POST['clock']);
    if ($_POST['clock'] !== "" and $update['users_clock'] === null) finish(false, ["code" => "PARAM-ERROR", "message" => "The clock must be 12 or 24, or empty for the usual one"]);
}
if (!$update) finish(false, ["code" => "PARAM-ERROR", "message" => "No region given"]);

$DBLIB->where("users_userid", $AUTH->data['users_userid']);
if ($DBLIB->update('users', $update)) finish(true);
else finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not save your region"]);

/** @OA\Post(
 *     path="/account/region.php",
 *     summary="Region",
 *     description="Set the region the current user sees dates, times and numbers in on their own screens, instead of their business's, the clock they see times on, or both. Documents and emails always use the business's region and clock.",
 *     operationId="setRegion",
 *     tags={"account"},
 *     @OA\Response(
 *         response="200",
 *         description="OK",
 *         @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
 *         ),
 *     ),
 *     @OA\Parameter(
 *         name="region",
 *         in="query",
 *         description="A region: US, CA, GB, IE, AU, NZ, DE, FR, NL or ISO, or empty to follow the business's region",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="clock",
 *         in="query",
 *         description="12 or 24 for a 12-hour or 24-hour clock, or empty for the usual one (the user's own region's, or else the business's choice)",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 * )
 */
