<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

//An administrator viewing the site as this user mustn't be able to change how they log in
if ($AUTH->data['viewSiteAs']) finish(false, ["code" => "AUTH-ERROR", "message" => "You can't change another user's sign-in settings"]);

//Turns off two-step verification for the current user
if (!$AUTH->data['users_password']) finish(false, ["code" => "MFA-NO-PASSWORD", "message" => "Two-step verification protects password logins - please set a password first"]);
if (!mfa::checkPassword($AUTH->data, $_POST['password'] ?? null)) finish(false, ["code" => "PASSWORD-INCORRECT", "message" => "Current Password Incorrect"]);
if (($_POST['method'] ?? null) === "totp") {
    //Just the authenticator app, keeping any passkeys
    mfa::removeTotp($AUTH->data['users_userid']);
    $bCMS->auditLog("DELETE", "usersMfaTotp", "Authenticator app removed", $AUTH->data['users_userid'], $AUTH->data['users_userid']);
} else {
    mfa::disable($AUTH->data['users_userid']);
    $bCMS->auditLog("DELETE", "usersMfaTotp", "Two-step verification turned off", $AUTH->data['users_userid'], $AUTH->data['users_userid']);
}
finish(true);

/** @OA\Post(
 *     path="/account/mfa/disable.php",
 *     summary="Turn Off Two-Step Verification",
 *     description="Remove the current user's authenticator app, passkeys and recovery codes, or with method=totp just the authenticator app",
 *     operationId="mfaDisable",
 *     tags={"account"},
 *     @OA\Response(response="200", description="OK or Error", @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/SimpleResponse"))),
 *     @OA\Parameter(name="password", in="query", description="The user's current password", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="method", in="query", description="totp to remove just the authenticator app", required="false", @OA\Schema(type="string")),
 * )
 */
