<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

//An administrator viewing the site as this user mustn't be able to change how they log in
if ($AUTH->data['viewSiteAs']) finish(false, ["code" => "AUTH-ERROR", "message" => "You can't change another user's sign-in settings"]);

//Saves the passkey made with the options from passkeyOptions.php, and gives the user recovery codes if it's their first method
$name = (isset($_POST['name']) and is_string($_POST['name'])) ? trim($_POST['name']) : "";
if ($name === "") $name = "Passkey";
if (mb_strlen($name) > 255) finish(false, ["code" => "PARAM-ERROR", "message" => "Please give the passkey a name of up to 255 characters"]);

try {
    $credential = webauthn::verifyRegistration($_POST['clientDataJSON'] ?? null, $_POST['attestationObject'] ?? null);
} catch (WebAuthnError $e) {
    finish(false, ["code" => "PASSKEY-INVALID", "message" => "That passkey couldn't be added: " . $e->getMessage()]);
}

$DBLIB->where("usersPasskeys_credentialId", $credential['credentialId']);
$DBLIB->where("usersPasskeys_deleted", 0);
if ($DBLIB->getValue("usersPasskeys", "COUNT(*)") > 0) finish(false, ["code" => "PASSKEY-EXISTS", "message" => "That passkey has already been added"]);

$passkeyId = $DBLIB->insert("usersPasskeys", [
    "users_userid" => $AUTH->data['users_userid'],
    "usersPasskeys_name" => $name,
    "usersPasskeys_credentialId" => $credential['credentialId'],
    "usersPasskeys_publicKey" => $credential['publicKey'],
    "usersPasskeys_signCount" => $credential['signCount'],
    "usersPasskeys_created" => date('Y-m-d H:i:s'),
]);
if (!$passkeyId) finish(false, ["code" => "PASSKEY-FAIL", "message" => "Could not save the passkey"]);
$bCMS->auditLog("INSERT", "usersPasskeys", "Passkey added: " . $name, $AUTH->data['users_userid'], $AUTH->data['users_userid'], null, $passkeyId);
finish(true, null, ["usersPasskeys_id" => $passkeyId, "recoveryCodes" => mfa::recoveryCodesForNewMethod($AUTH->data['users_userid'])]);

/** @OA\Post(
 *     path="/account/mfa/passkeyAdd.php",
 *     summary="Add a Passkey",
 *     description="Save the passkey made with the options from passkeyOptions.php. Returns recovery codes if this is the user's first method, which are not shown again. Binary values are base64url.",
 *     operationId="mfaPasskeyAdd",
 *     tags={"account"},
 *     @OA\Response(response="200", description="OK or Error", @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/SimpleResponse"))),
 *     @OA\Parameter(name="name", in="query", description="A name for the passkey, such as the device it's on", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="clientDataJSON", in="query", description="From the attestation response", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="attestationObject", in="query", description="From the attestation response", required="true", @OA\Schema(type="string")),
 * )
 */
