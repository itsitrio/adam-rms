<?php
require_once __DIR__ . '/../apiHeadSecure.php';

//The business's two-step verification policy: whether its users must set it up for password logins, and how long
//it accepts a device they've asked to be remembered (see mfa::sessionAcceptedBy())
if (!$AUTH->instancePermissionCheck("BUSINESS:SETTINGS:EDIT:REQUIRE_MFA")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$data = [];
if (isset($_POST['instances_mfaRequired'])) {
    if (!in_array($_POST['instances_mfaRequired'], ["0", "1"], true)) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
    $data['instances_mfaRequired'] = (int) $_POST['instances_mfaRequired'];
}
if (isset($_POST['instances_mfaRememberDays'])) {
    if (!in_array($_POST['instances_mfaRememberDays'], array_map("strval", mfa::REMEMBER_DAY_OPTIONS), true)) finish(false, ["code" => "PARAM-ERROR", "message" => "Remembered devices can be accepted for " . implode(", ", mfa::REMEMBER_DAY_OPTIONS) . " days"]);
    $data['instances_mfaRememberDays'] = (int) $_POST['instances_mfaRememberDays'];
}
if (count($data) < 1) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
if (!$DBLIB->update("instances", $data)) finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not update business"]);
$bCMS->auditLog("EDIT-INSTANCE", "instances", json_encode($data), $AUTH->data['users_userid'], null, $AUTH->data['instance']['instances_id']);
finish(true);

/** @OA\Post(
 *     path="/instances/editInstanceMfaPolicy.php",
 *     summary="Two-Step Verification Policy",
 *     description="Set whether users who log in with a password must set up two-step verification, and how long the business accepts a remembered device. Send either or both. Requires the BUSINESS:SETTINGS:EDIT:REQUIRE_MFA instance permission.",
 *     operationId="editInstanceMfaPolicy",
 *     tags={"instances"},
 *     @OA\Response(response="200", description="OK or Error", @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/SimpleResponse"))),
 *     @OA\Parameter(name="instances_mfaRequired", in="query", description="1 to require it, 0 not to", required="false", @OA\Schema(type="integer")),
 *     @OA\Parameter(name="instances_mfaRememberDays", in="query", description="Days a remembered device is accepted for: 30, 7, or 0 to always ask for a code", required="false", @OA\Schema(type="integer")),
 * )
 */
