<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

//Lets a server administrator turn off two-step verification for a user who has lost their device and recovery codes
if (!$AUTH->serverPermissionCheck("USERS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
if (!isset($_POST['users_userid'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);

$DBLIB->where("users_userid", $_POST['users_userid']);
$DBLIB->where("users_deleted", 0);
$userid = $DBLIB->getValue("users", "users_userid");
if (!$userid) finish(false, ["code" => "PARAM-ERROR", "message" => "User not found"]);

mfa::disable($userid);
$bCMS->auditLog("DELETE", "usersMfaTotp", "Two-step verification reset by an administrator", $AUTH->data['users_userid'], $userid);
finish(true);

/** @OA\Post(
 *     path="/account/mfa/adminReset.php",
 *     summary="Reset a User's Two-Step Verification",
 *     description="Remove a user's authenticator app and recovery codes. Requires the USERS:EDIT server permission.",
 *     operationId="mfaAdminReset",
 *     tags={"account"},
 *     @OA\Response(response="200", description="OK or Error", @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/SimpleResponse"))),
 *     @OA\Parameter(name="users_userid", in="query", description="The user to reset", required="true", @OA\Schema(type="integer")),
 * )
 */
