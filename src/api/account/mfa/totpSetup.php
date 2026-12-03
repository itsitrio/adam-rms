<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

//An administrator viewing the site as this user mustn't be able to change how they log in
if ($AUTH->data['viewSiteAs']) finish(false, ["code" => "AUTH-ERROR", "message" => "You can't change another user's sign-in settings"]);

use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

//Starts setting up an authenticator app. It isn't used to log in until totpConfirm.php has checked a code from the app.
if (!$AUTH->data['users_password']) finish(false, ["code" => "MFA-NO-PASSWORD", "message" => "Two-step verification protects password logins - please set a password first"]);
if (!mfa::checkPassword($AUTH->data, $_POST['password'] ?? null)) finish(false, ["code" => "PASSWORD-INCORRECT", "message" => "Current Password Incorrect"]);
if (mfa::getTotp($AUTH->data['users_userid'])) finish(false, ["code" => "MFA-EXISTS", "message" => "You already have an authenticator app set up - turn it off first to set up a new one"]);

$DBLIB->where("users_userid", $AUTH->data['users_userid']);
$DBLIB->where("usersMfaTotp_confirmed", 0);
$DBLIB->where("usersMfaTotp_deleted", 0);
$DBLIB->update("usersMfaTotp", ["usersMfaTotp_deleted" => 1]);

$secret = mfa::generateSecret();
if (!$DBLIB->insert("usersMfaTotp", [
    "users_userid" => $AUTH->data['users_userid'],
    "usersMfaTotp_secret" => $secret,
    "usersMfaTotp_created" => date('Y-m-d H:i:s'),
])) finish(false, ["code" => "MFA-SETUP-FAIL", "message" => "Could not start setting up your authenticator app"]);

$uri = mfa::provisioningUri($secret, $AUTH->data['users_email'] ?: $AUTH->data['users_username'], $CONFIG['PROJECT_NAME']);
$writer = new Writer(new ImageRenderer(new RendererStyle(200), new SvgImageBackEnd()));
finish(true, null, [
    "secret" => $secret,
    "uri" => $uri,
    "qr" => "data:image/svg+xml;base64," . base64_encode($writer->writeString($uri)),
]);

/** @OA\Post(
 *     path="/account/mfa/totpSetup.php",
 *     summary="Start Authenticator App Setup",
 *     description="Create a new authenticator app secret for the current user, returned with an otpauth:// URI and a QR code of it. It isn't used to log in until confirmed with totpConfirm.php.",
 *     operationId="mfaTotpSetup",
 *     tags={"account"},
 *     @OA\Response(response="200", description="OK or Error", @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/SimpleResponse"))),
 *     @OA\Parameter(name="password", in="query", description="The user's current password", required="true", @OA\Schema(type="string")),
 * )
 */
