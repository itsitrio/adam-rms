<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

//An administrator viewing the site as this user mustn't be able to change how they log in
if ($AUTH->data['viewSiteAs']) finish(false, ["code" => "AUTH-ERROR", "message" => "You can't change another user's sign-in settings"]);
if (!$AUTH->data['users_password']) finish(false, ["code" => "MFA-NO-PASSWORD", "message" => "Two-step verification protects password logins - please set a password first"]);
if (!mfa::checkPassword($AUTH->data, $_POST['password'] ?? null)) finish(false, ["code" => "PASSWORD-INCORRECT", "message" => "Current Password Incorrect"]);

//The options for navigator.credentials.create() to add a passkey (see passkeyAdd.php)
finish(true, null, ["publicKey" => [
    "challenge" => webauthn::newChallenge("register"),
    "rp" => ["name" => $CONFIG['PROJECT_NAME'], "id" => webauthn::rpId()],
    "user" => [
        "id" => webauthn::base64urlEncode((string) $AUTH->data['users_userid']),
        "name" => $AUTH->data['users_email'] ?: $AUTH->data['users_username'],
        "displayName" => trim($AUTH->data['users_name1'] . " " . $AUTH->data['users_name2']),
    ],
    "pubKeyCredParams" => [["type" => "public-key", "alg" => webauthn::ALG_ES256], ["type" => "public-key", "alg" => webauthn::ALG_RS256]],
    "timeout" => webauthn::TIMEOUT * 1000,
    "attestation" => "none",
    "authenticatorSelection" => ["residentKey" => "preferred", "userVerification" => "preferred"],
    "excludeCredentials" => array_map(fn($passkey) => ["type" => "public-key", "id" => $passkey['usersPasskeys_credentialId']], mfa::getPasskeys($AUTH->data['users_userid'])),
]]);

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
