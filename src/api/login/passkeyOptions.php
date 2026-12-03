<?php
require_once 'loginAjaxHead.php';

//The challenge for the second step of a password login with a passkey (see passkey.php)
$pending = mfa::pendingChallenge();
if (!$pending) finish(false, ["code" => "MFA-EXPIRED", "message" => "Please log in again", "redirect" => $CONFIG['ROOTURL'] . "/login/"]);
$passkeys = mfa::getPasskeys($pending['users_userid']);
if (count($passkeys) < 1) finish(false, ["code" => "MFA-NO-PASSKEY", "message" => "You haven't set up a passkey - please use a code instead"]);

finish(true, null, ["publicKey" => [
    "challenge" => webauthn::newChallenge("login"),
    "rpId" => webauthn::rpId(),
    "timeout" => webauthn::TIMEOUT * 1000,
    "userVerification" => "preferred",
    "allowCredentials" => array_map(fn($passkey) => ["type" => "public-key", "id" => $passkey['usersPasskeys_credentialId']], $passkeys),
]]);

/**
 *  @OA\Post(
 *      path="/login/passkeyOptions.php",
 *      summary="Login - Passkey Challenge",
 *      description="The options for navigator.credentials.get() to finish a password login with a passkey. Binary values are base64url. Only available when login.php responds with mfaRequired.",
 *      operationId="loginPasskeyOptions",
 *      tags={"authentication"},
 *      @OA\Response(
 *          response="200",
 *          description="Success",
 *          @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
 *         ),
 *      ),
 *  )
 */
