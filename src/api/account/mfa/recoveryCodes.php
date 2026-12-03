<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

//An administrator viewing the site as this user mustn't be able to change how they log in
if ($AUTH->data['viewSiteAs']) finish(false, ["code" => "AUTH-ERROR", "message" => "You can't change another user's sign-in settings"]);

//Replaces the current user's recovery codes - the old ones stop working
if (!$AUTH->data['users_password']) finish(false, ["code" => "MFA-NO-PASSWORD", "message" => "Two-step verification protects password logins - please set a password first"]);
if (!mfa::checkPassword($AUTH->data, $_POST['password'] ?? null)) finish(false, ["code" => "PASSWORD-INCORRECT", "message" => "Current Password Incorrect"]);
if (!mfa::enabled($AUTH->data['users_userid'])) finish(false, ["code" => "MFA-OFF", "message" => "Two-step verification isn't turned on"]);
$codes = mfa::generateRecoveryCodes($AUTH->data['users_userid']);
$bCMS->auditLog("INSERT", "usersMfaRecoveryCodes", "Recovery codes regenerated", $AUTH->data['users_userid'], $AUTH->data['users_userid']);
finish(true, null, ["recoveryCodes" => $codes]);

/** @OA\Post(
 *     path="/account/mfa/recoveryCodes.php",
 *     summary="Regenerate Recovery Codes",
 *     description="Replace the current user's recovery codes with new ones, which are returned and not shown again",
 *     operationId="mfaRecoveryCodes",
 *     tags={"account"},
 *     @OA\Response(response="200", description="OK or Error", @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/SimpleResponse"))),
 *     @OA\Parameter(name="password", in="query", description="The user's current password", required="true", @OA\Schema(type="string")),
 * )
 */
