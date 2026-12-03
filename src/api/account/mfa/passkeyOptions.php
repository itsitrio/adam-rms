<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

//An administrator viewing the site as this user mustn't be able to change how they log in
if ($AUTH->data['viewSiteAs']) finish(false, ["code" => "AUTH-ERROR", "message" => "You can't change another user's sign-in settings"]);
if (!$AUTH->data['users_password']) finish(false, ["code" => "MFA-NO-PASSWORD", "message" => "Two-step verification protects password logins - please set a password first"]);
if (!mfa::checkPassword($AUTH->data, $_POST['password'] ?? null)) finish(false, ["code" => "PASSWORD-INCORRECT", "message" => "Current Password Incorrect"]);

//The options for navigator.credentials.create() to add a passkey (see passkeyAdd.php)
finish(true, null, ["publicKey" => webauthn::creationOptions($AUTH->data, $CONFIG['PROJECT_NAME'], array_column(mfa::getPasskeys($AUTH->data['users_userid']), "usersPasskeys_credentialId"))]);

/** @OA\Post(
 *     path="/account/mfa/passkeyOptions.php",
 *     summary="Start Adding a Passkey",
 *     description="The options for navigator.credentials.create() to add a passkey for the current user. Binary values are base64url.",
 *     operationId="mfaPasskeyOptions",
 *     tags={"account"},
 *     @OA\Response(response="200", description="OK or Error", @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/SimpleResponse"))),
 *     @OA\Parameter(name="password", in="query", description="The user's current password", required="true", @OA\Schema(type="string")),
 * )
 */
