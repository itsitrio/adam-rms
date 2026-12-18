<?php
// Takes an image uploaded on the server's Branding page (server/branding.php) and keeps it in the brandingImages
// table. The answer is the site path to put in a branding setting; the image is used once the page is saved.
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->serverPermissionCheck("CONFIG:SET")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);

$upload = $_FILES['file'] ?? null;
if (!is_array($upload) or !is_string($upload['tmp_name'] ?? null)) finish(false, ["code" => "PARAM-ERROR", "message" => "No file was sent"]);
if (in_array($upload['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE]) or $upload['size'] > BRANDING_UPLOAD_MAX_BYTES) finish(false, ["code" => "TOO-LARGE", "message" => "Images can't be larger than 4MB"]);
if ($upload['error'] !== UPLOAD_ERR_OK or !is_uploaded_file($upload['tmp_name'])) finish(false, ["code" => "UPLOAD-ERROR", "message" => "The file didn't arrive - please try again"]);

$bytes = file_get_contents($upload['tmp_name']);
if ($bytes === false or strlen($bytes) < 1) finish(false, ["code" => "UPLOAD-ERROR", "message" => "The file didn't arrive - please try again"]);
// What the file is comes from its contents, not from its name or what the browser called it
$type = brandingUploadType($bytes);
if ($type === null) finish(false, ["code" => "NOT-AN-IMAGE", "message" => "Choose a PNG, JPEG, GIF, WebP, ICO or SVG image"]);

$token = bin2hex(random_bytes(16));
$id = $DBLIB->insert("brandingImages", [
    "brandingImages_token" => $token,
    "brandingImages_type" => $type,
    "brandingImages_size" => strlen($bytes),
    "brandingImages_name" => substr($bCMS->sanitizeString((string) $upload['name']), 0, 255),
    "brandingImages_data" => base64_encode($bytes),
    "users_userid" => $AUTH->data['users_userid'],
]);
if (!$id) finish(false, ["code" => "UPLOAD-ERROR", "message" => "The image couldn't be stored - please try again"]);

$bCMS->auditLog("UPLOAD", "brandingImages", $id . " - " . $type . ", " . strlen($bytes) . " bytes", $AUTH->data['users_userid']);
finish(true, null, ["path" => BRANDING_UPLOAD_PATH . $token, "url" => $CONFIG['ROOTURL'] . BRANDING_UPLOAD_PATH . $token, "type" => $type, "size" => strlen($bytes)]);

/** @OA\Post(
 *     path="/branding/upload.php",
 *     summary="Upload Branding Image",
 *     description="Upload an image for the server's white-label branding (a logo, an icon, the login page's background): a PNG, JPEG, GIF, WebP, ICO or SVG of up to 4MB, sent as the multipart field `file`. The answer's `path` is what to save in a branding setting.  
Requires Server Permission CONFIG:SET
",
 *     operationId="uploadBrandingImage",
 *     tags={"file_uploads"},
 *     @OA\Response(
 *         response="200",
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(
 *                 type="object",
 *                 @OA\Property(
 *                     property="result",
 *                     type="boolean",
 *                     description="Whether the request was successful",
 *                 ),
 *                 @OA\Property(
 *                     property="response",
 *                     type="object",
 *                     description="The stored image's path on this site, its full address, its content type and its size in bytes",
 *                 ),
 *             ),
 *         ),
 *     ),
 *     @OA\Response(
 *         response="default",
 *         description="Error",
 *         @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(
 *                 type="object",
 *                 @OA\Property(
 *                     property="result",
 *                     type="boolean",
 *                     description="Whether the request was successful",
 *                 ),
 *             ),
 *         ),
 *     ),
 * )
 */
