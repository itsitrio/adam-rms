<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

//An administrator viewing the site as this user mustn't be able to change how they log in
if ($AUTH->data['viewSiteAs']) finish(false, ["code" => "AUTH-ERROR", "message" => "You can't change another user's sign-in settings"]);
if (!$AUTH->data['users_password']) finish(false, ["code" => "MFA-NO-PASSWORD", "message" => "Two-step verification protects password logins - please set a password first"]);
if (!mfa::checkPassword($AUTH->data, $_POST['password'] ?? null)) finish(false, ["code" => "PASSWORD-INCORRECT", "message" => "Current Password Incorrect"]);
if (!isset($_POST['usersPasskeys_id'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);

//Only the user's own passkeys
$DBLIB->where("usersPasskeys_id", $_POST['usersPasskeys_id']);
$DBLIB->where("users_userid", $AUTH->data['users_userid']);
$DBLIB->where("usersPasskeys_deleted", 0);
$passkey = $DBLIB->getOne("usersPasskeys", ["usersPasskeys_id", "usersPasskeys_name"]);
if (!$passkey) finish(false, ["code" => "PARAM-ERROR", "message" => "Passkey not found"]);

$DBLIB->where("usersPasskeys_id", $passkey['usersPasskeys_id']);
if (!$DBLIB->update("usersPasskeys", ["usersPasskeys_deleted" => 1])) finish(false);
if (!mfa::enabled($AUTH->data['users_userid'])) mfa::deleteRecoveryCodes($AUTH->data['users_userid']);
$bCMS->auditLog("DELETE", "usersPasskeys", "Passkey removed: " . $passkey['usersPasskeys_name'], $AUTH->data['users_userid'], $AUTH->data['users_userid'], null, $passkey['usersPasskeys_id']);
finish(true);

/** @OA\Post(
 *     path="/account/mfa/passkeyDelete.php",
 *     summary="Remove a Passkey",
 *     description="Remove one of the current user's passkeys",
 *     operationId="mfaPasskeyDelete",
 *     tags={"account"},
 *     @OA\Response(response="200", description="OK or Error", @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/SimpleResponse"))),
 *     @OA\Parameter(name="password", in="query", description="The user's current password", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="usersPasskeys_id", in="query", description="The passkey to remove", required="true", @OA\Schema(type="integer")),
 * )
 */
