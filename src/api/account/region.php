<?php
require_once __DIR__ . '/../apiHeadSecure.php';

// The region the signed-in user sees their own screens in (src/common/libs/Regions/regions.php), or "" to follow
// their business's. Documents and emails always use the business's region.
if (!isset($_POST['region']) or !is_string($_POST['region'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No region given"]);
$region = $_POST['region'] === "" ? null : regionKey($_POST['region']);
if ($_POST['region'] !== "" and $region === null) finish(false, ["code" => "PARAM-ERROR", "message" => "There's no region with that name"]);

$DBLIB->where("users_userid", $AUTH->data['users_userid']);
if ($DBLIB->update('users', ["users_region" => $region])) finish(true);
else finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not save your region"]);

/** @OA\Post(
 *     path="/account/region.php",
 *     summary="Region",
 *     description="Set the region the current user sees dates, times and numbers in on their own screens, instead of their business's. Documents and emails always use the business's region.",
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
 *         required="true",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 * )
 */
