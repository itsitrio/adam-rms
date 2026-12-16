<?php
require_once 'loginAjaxHead.php';

//Second step of a password login, answered with a passkey (see passkeyOptions.php)
$pending = mfa::pendingChallenge();
if (!$pending) finish(false, ["code" => "MFA-EXPIRED", "message" => "Please log in again", "redirect" => $CONFIG['ROOTURL'] . "/login/"]);
if (!isset($_POST['credential']) or !is_string($_POST['credential'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No passkey was given"]);

if (mfa::lockedOut($pending)) {
    mfa::endChallenge();
    finish(false, ["code" => "MFA-LOCKED", "message" => "Sorry - you've tried too many times to login - please try again in 5 minutes", "redirect" => $CONFIG['ROOTURL'] . "/login/"]);
}
if (!mfa::pendingUserActive($pending)) {
    mfa::endChallenge();
    finish(false, ["code" => "MFA-EXPIRED", "message" => "Please log in again", "redirect" => $CONFIG['ROOTURL'] . "/login/"]);
}

try {
    //Only one of this user's own passkeys will do
    $DBLIB->where("users_userid", $pending['users_userid']);
    $DBLIB->where("usersPasskeys_deleted", 0);
    $DBLIB->where("usersPasskeys_credentialId", webauthn::assertionCredentialId($_POST['credential']));
    $passkey = $DBLIB->getOne("usersPasskeys");
    if (!$passkey) throw new WebAuthnError("Unknown passkey");
    $record = webauthn::verifyAssertion("login", $passkey['usersPasskeys_record'], $pending['users_userid'], $_POST['credential']);
} catch (WebAuthnError $e) {
    mfa::recordFailure($pending);
    finish(false, ["code" => "MFA-WRONG", "message" => "That passkey couldn't be used - please try again"]);
}

$DBLIB->where("usersPasskeys_id", $passkey['usersPasskeys_id']);
$DBLIB->update("usersPasskeys", ["usersPasskeys_record" => $record, "usersPasskeys_lastUsed" => date('Y-m-d H:i:s')]);
if (($_POST['remember'] ?? null) == "1") mfa::rememberDevice($pending['users_userid']);
mfa::completeLogin($pending['users_userid']);
finish(true, null, ["redirect" => (isset($_SESSION['return']) && $_SESSION['return'] ? $_SESSION['return'] : $CONFIG['ROOTURL'])]);

/**
 *  @OA\Post(
 *      path="/login/passkey.php",
 *      summary="Login - Second Step with a Passkey",
 *      description="Finish a password login with the response to the challenge from passkeyOptions.php.",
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
 *      @OA\Parameter(name="credential", in="query", description="The JSON of the PublicKeyCredential from navigator.credentials.get(), as PublicKeyCredential.toJSON() makes it", required="true", @OA\Schema(type="string")),
 *      @OA\Parameter(name="remember", in="query", description="1 to not ask for a code on this device again for 30 days, in businesses that allow it", required="false", @OA\Schema(type="integer")),
 *  )
 */
