<?php
require_once 'loginAjaxHead.php';

//Second step of a password login for a user with multi-factor authentication (see api/login/login.php)
$pending = mfa::pendingChallenge();
if (!$pending) finish(false, ["code" => "MFA-EXPIRED", "message" => "Please log in again", "redirect" => $CONFIG['ROOTURL'] . "/login/"]);
if (!isset($_POST['code']) or !is_string($_POST['code']) or trim($_POST['code']) == "") finish(false, ["code" => "PARAM-ERROR", "message" => "Please enter a code"]);

//Wrong codes count towards the same limit as wrong passwords, so the password step locks too
$DBLIB->where("loginAttempts_timestamp >= ?", [date('Y-m-d G:i:s', strtotime('-5 minutes'))]);
$DBLIB->where("loginAttempts_successful", 0);
$DBLIB->where("loginAttempts_textEntered", $pending['input']);
if ($DBLIB->getValue("loginAttempts", "count(*)") > 6) {
    mfa::endChallenge();
    finish(false, ["code" => "MFA-LOCKED", "message" => "Sorry - you've tried too many times to login - please try again in 5 minutes", "redirect" => $CONFIG['ROOTURL'] . "/login/"]);
}

$DBLIB->where("users_userid", $pending['users_userid']);
$DBLIB->where("users_deleted", 0);
$DBLIB->where("users_suspended", 0);
if (!$DBLIB->getValue("users", "users_userid")) {
    mfa::endChallenge();
    finish(false, ["code" => "MFA-EXPIRED", "message" => "Please log in again", "redirect" => $CONFIG['ROOTURL'] . "/login/"]);
}

if (!mfa::verifyCode($pending['users_userid'], $_POST['code'])) {
    if (isset($_SERVER["HTTP_CF_CONNECTING_IP"])) $ipAddress = $_SERVER["HTTP_CF_CONNECTING_IP"];
    elseif (isset($_SERVER["HTTP_X_FORWARDED_FOR"])) $ipAddress = explode(",", $_SERVER["HTTP_X_FORWARDED_FOR"])[0];
    else $ipAddress = $_SERVER["REMOTE_ADDR"];
    $DBLIB->insert('loginAttempts', [
        "loginAttempts_ip" => $ipAddress,
        "loginAttempts_textEntered" => $pending['input'],
        "loginAttempts_timestamp" => date('Y-m-d G:i:s'),
        "loginAttempts_blocked" => '0',
        "loginAttempts_successful" => '0'
    ]);
    finish(false, ["code" => "MFA-WRONG", "message" => "That code isn't right - please try again"]);
}

mfa::endChallenge();
$AUTH->generateToken($pending['users_userid'], false, "Web", "web-session");
finish(true, null, ["redirect" => (isset($_SESSION['return']) && $_SESSION['return'] ? $_SESSION['return'] : $CONFIG['ROOTURL'])]);

/**
 *  @OA\Post(
 *      path="/login/mfa.php",
 *      summary="Login - Second Step",
 *      description="Finish a password login with a code from the user's authenticator app, or one of their recovery codes. Only needed when login.php responds with mfaRequired.",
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
 *  )
 */
