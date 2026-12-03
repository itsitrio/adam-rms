<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

//An administrator viewing the site as this user mustn't be able to change how they log in
if ($AUTH->data['viewSiteAs']) finish(false, ["code" => "AUTH-ERROR", "message" => "You can't change another user's sign-in settings"]);

//Finishes setting up an authenticator app once the user has entered a code from it, and gives them their recovery codes
if (!isset($_POST['code']) or !is_string($_POST['code'])) finish(false, ["code" => "PARAM-ERROR", "message" => "Please enter the code from your authenticator app"]);
if (mfa::getTotp($AUTH->data['users_userid'])) finish(false, ["code" => "MFA-EXISTS", "message" => "You already have an authenticator app set up"]);

$DBLIB->where("users_userid", $AUTH->data['users_userid']);
$DBLIB->where("usersMfaTotp_confirmed", 0);
$DBLIB->where("usersMfaTotp_deleted", 0);
$DBLIB->where("usersMfaTotp_created >= ?", [date('Y-m-d H:i:s', strtotime('-1 hour'))]);
$DBLIB->orderBy("usersMfaTotp_id", "DESC");
$totp = $DBLIB->getOne("usersMfaTotp");
if (!$totp) finish(false, ["code" => "MFA-EXPIRED", "message" => "Please start setting up your authenticator app again"]);

$step = mfa::matchTotp($totp['usersMfaTotp_secret'], $_POST['code']);
if ($step === false) finish(false, ["code" => "MFA-WRONG", "message" => "That code isn't right - check your device's clock is correct and try again"]);

$DBLIB->where("usersMfaTotp_id", $totp['usersMfaTotp_id']);
if (!$DBLIB->update("usersMfaTotp", ["usersMfaTotp_confirmed" => 1, "usersMfaTotp_lastStep" => $step])) finish(false);
$codes = mfa::recoveryCodesForNewMethod($AUTH->data['users_userid']); //Empty if they already have some from a passkey
$bCMS->auditLog("INSERT", "usersMfaTotp", "Authenticator app set up", $AUTH->data['users_userid'], $AUTH->data['users_userid'], null, $totp['usersMfaTotp_id']);
finish(true, null, ["recoveryCodes" => $codes]);

/** @OA\Post(
 *     path="/account/mfa/totpConfirm.php",
 *     summary="Confirm Authenticator App",
 *     description="Turn on the authenticator app started with totpSetup.php, using a code from it. Returns the user's recovery codes if this is their first method, which are not shown again.",
 *     operationId="mfaTotpConfirm",
 *     tags={"account"},
 *     @OA\Response(response="200", description="OK or Error", @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/SimpleResponse"))),
 *     @OA\Parameter(name="code", in="query", description="6 digit code from the authenticator app", required="true", @OA\Schema(type="string")),
 * )
 */
