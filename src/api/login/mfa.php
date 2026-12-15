<?php
require_once 'loginAjaxHead.php';

//Second step of a password login for a user with multi-factor authentication (see api/login/login.php)
$pending = mfa::pendingChallenge();
if (!$pending) finish(false, ["code" => "MFA-EXPIRED", "message" => "Please log in again", "redirect" => $CONFIG['ROOTURL'] . "/login/"]);
if (!isset($_POST['code']) or !is_string($_POST['code']) or trim($_POST['code']) == "") finish(false, ["code" => "PARAM-ERROR", "message" => "Please enter a code"]);

if (mfa::lockedOut($pending)) {
    mfa::endChallenge();
    finish(false, ["code" => "MFA-LOCKED", "message" => "Sorry - you've tried too many times to login - please try again in 5 minutes", "redirect" => $CONFIG['ROOTURL'] . "/login/"]);
}
if (!mfa::pendingUserActive($pending)) {
    mfa::endChallenge();
    finish(false, ["code" => "MFA-EXPIRED", "message" => "Please log in again", "redirect" => $CONFIG['ROOTURL'] . "/login/"]);
}

if (!mfa::verifyCode($pending['users_userid'], $_POST['code'])) {
    mfa::recordFailure($pending);
    finish(false, ["code" => "MFA-WRONG", "message" => "That code isn't right - please try again"]);
}

if (($_POST['remember'] ?? null) == "1") mfa::rememberDevice($pending['users_userid']);
mfa::completeLogin($pending['users_userid']);
finish(true, null, ["redirect" => (isset($_SESSION['return']) && $_SESSION['return'] ? $_SESSION['return'] : $CONFIG['ROOTURL'])]);

/**
 *  @OA\Post(
 *      path="/login/mfa.php",
 *      summary="Login - Second Step",
 *      description="Finish a password login with a code from the user's authenticator app, or one of their recovery codes. Only needed when login.php responds with mfaRequired. See passkey.php for passkeys.",
 *      operationId="loginMfa",
 *      tags={"authentication"},
 *      @OA\Response(
 *          response="200",
 *          description="Success",
 *          @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
 *         ),
 *      ),
 *      @OA\Parameter(
 *          name="code",
 *          in="query",
 *          description="6 digit authenticator app code, or a recovery code",
 *          required="true",
 *          @OA\Schema(
 *              type="string",
 *          ),
 *      ),
 *      @OA\Parameter(name="remember", in="query", description="1 to not ask for a code on this device again for 30 days, in businesses that allow it", required="false", @OA\Schema(type="integer")),
 *  )
 */
