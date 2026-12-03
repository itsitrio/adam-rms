<?php
require_once 'loginAjaxHead.php';

//Second step of a password login, answered with a passkey (see passkeyOptions.php)
$pending = mfa::pendingChallenge();
if (!$pending) finish(false, ["code" => "MFA-EXPIRED", "message" => "Please log in again", "redirect" => $CONFIG['ROOTURL'] . "/login/"]);
if (!isset($_POST['id']) or !is_string($_POST['id'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No passkey was given"]);

if (mfa::lockedOut($pending)) {
    mfa::endChallenge();
    finish(false, ["code" => "MFA-LOCKED", "message" => "Sorry - you've tried too many times to login - please try again in 5 minutes", "redirect" => $CONFIG['ROOTURL'] . "/login/"]);
}
if (!mfa::pendingUserActive($pending)) {
    mfa::endChallenge();
    finish(false, ["code" => "MFA-EXPIRED", "message" => "Please log in again", "redirect" => $CONFIG['ROOTURL'] . "/login/"]);
}

//Only one of this user's own passkeys will do
$DBLIB->where("users_userid", $pending['users_userid']);
$DBLIB->where("usersPasskeys_deleted", 0);
$DBLIB->where("usersPasskeys_credentialId", $_POST['id']);
$passkey = $DBLIB->getOne("usersPasskeys");
try {
    if (!$passkey) throw new WebAuthnError("Unknown passkey");
    $signCount = webauthn::verifyAssertion("login", $passkey['usersPasskeys_publicKey'], (int) $passkey['usersPasskeys_signCount'], $_POST['clientDataJSON'] ?? null, $_POST['authenticatorData'] ?? null, $_POST['signature'] ?? null);
} catch (WebAuthnError $e) {
    mfa::recordFailure($pending);
    finish(false, ["code" => "MFA-WRONG", "message" => "That passkey couldn't be used - please try again"]);
}

$DBLIB->where("usersPasskeys_id", $passkey['usersPasskeys_id']);
$DBLIB->update("usersPasskeys", ["usersPasskeys_signCount" => $signCount, "usersPasskeys_lastUsed" => date('Y-m-d H:i:s')]);
mfa::endChallenge();
$AUTH->generateToken($pending['users_userid'], false, "Web", "web-session");
finish(true, null, ["redirect" => (isset($_SESSION['return']) && $_SESSION['return'] ? $_SESSION['return'] : $CONFIG['ROOTURL'])]);

/**
 *  @OA\Post(
 *      path="/login/passkey.php",
 *      summary="Login - Second Step with a Passkey",
 *      description="Finish a password login with the response to the challenge from passkeyOptions.php. Binary values are base64url.",
 *      operationId="loginPasskey",
 *      tags={"authentication"},
 *      @OA\Response(
 *          response="200",
 *          description="Success",
 *          @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
 *         ),
 *      ),
 *      @OA\Parameter(name="id", in="query", description="Credential ID", required="true", @OA\Schema(type="string")),
 *      @OA\Parameter(name="clientDataJSON", in="query", description="From the assertion response", required="true", @OA\Schema(type="string")),
 *      @OA\Parameter(name="authenticatorData", in="query", description="From the assertion response", required="true", @OA\Schema(type="string")),
 *      @OA\Parameter(name="signature", in="query", description="From the assertion response", required="true", @OA\Schema(type="string")),
 *  )
 */
