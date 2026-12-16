<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

//An administrator viewing the site as this user mustn't be able to change how they log in
if ($AUTH->data['viewSiteAs']) finish(false, ["code" => "AUTH-ERROR", "message" => "You can't change another user's sign-in settings"]);

//Forgets one of the current user's remembered devices, or all of them, so they're asked for a code there again
$deviceId = (isset($_POST['usersMfaDevices_id']) and $_POST['usersMfaDevices_id'] !== "") ? $_POST['usersMfaDevices_id'] : null;
$forgotten = mfa::forgetDevices($AUTH->data['users_userid'], $deviceId);
if ($deviceId !== null and $forgotten < 1) finish(false, ["code" => "PARAM-ERROR", "message" => "Device not found"]);
$bCMS->auditLog("DELETE", "usersMfaDevices", $deviceId === null ? "All remembered devices forgotten" : "Remembered device forgotten", $AUTH->data['users_userid'], $AUTH->data['users_userid'], null, $deviceId);
finish(true, null, ["forgotten" => $forgotten]);

/** @OA\Post(
 *     path="/account/mfa/forgetDevices.php",
 *     summary="Forget Remembered Devices",
 *     description="Forget one of the current user's remembered devices, or all of them if no ID is given, so they're asked for a two-step verification code there again",
 *     operationId="mfaForgetDevices",
 *     tags={"account"},
 *     @OA\Response(response="200", description="OK or Error", @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/SimpleResponse"))),
 *     @OA\Parameter(name="usersMfaDevices_id", in="query", description="The device to forget. Leave out to forget them all.", required="false", @OA\Schema(type="integer")),
 * )
 */
