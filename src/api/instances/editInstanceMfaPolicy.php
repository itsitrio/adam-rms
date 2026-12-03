<?php
require_once __DIR__ . '/../apiHeadSecure.php';

//Whether the business requires its users to set up two-step verification for password logins
if (!$AUTH->instancePermissionCheck("BUSINESS:SETTINGS:EDIT:REQUIRE_MFA")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
if (!isset($_POST['instances_mfaRequired']) or !in_array($_POST['instances_mfaRequired'], ["0", "1"], true)) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
if (!$DBLIB->update("instances", ["instances_mfaRequired" => (int) $_POST['instances_mfaRequired']])) finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not update business"]);
$bCMS->auditLog("EDIT-INSTANCE", "instances", json_encode(["instances_mfaRequired" => (int) $_POST['instances_mfaRequired']]), $AUTH->data['users_userid'], null, $AUTH->data['instance']['instances_id']);
finish(true);

/** @OA\Post(
 *     path="/instances/editInstanceMfaPolicy.php",
 *     summary="Require Two-Step Verification",
 *     description="Turn on or off the business's requirement for users who log in with a password to set up two-step verification. Requires the BUSINESS:SETTINGS:EDIT:REQUIRE_MFA instance permission.",
 *     operationId="editInstanceMfaPolicy",
 *     tags={"instances"},
 *     @OA\Response(response="200", description="OK or Error", @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/SimpleResponse"))),
 *     @OA\Parameter(name="instances_mfaRequired", in="query", description="1 to require it, 0 not to", required="true", @OA\Schema(type="integer")),
 * )
 */
