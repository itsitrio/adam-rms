<?php
/*
 * Sends an image that was uploaded on the server's Branding page (server/branding.php). Branding is shown to
 * visitors who aren't logged in (the login page, emails), so this needs no session: the image's token is all it takes.
 *  Parameters
 *      i (required) - the image's token
 */
require_once __DIR__ . '/../apiHead.php';

function brandingImageNotFound()
{
    http_response_code(404);
    finish(false, ["code" => null, "message" => "Image not found"]);
}

$token = $_GET['i'] ?? null;
if (!is_string($token) or !preg_match('/^[a-f0-9]{32}$/', $token)) brandingImageNotFound();
$DBLIB->where("brandingImages_token", $token);
$DBLIB->where("brandingImages_deleted", 0);
$image = $DBLIB->getOne("brandingImages", ["brandingImages_type", "brandingImages_data"]);
// Only the kinds of image the upload stores are ever sent, whatever the row says
if (!$image or $image['brandingImages_data'] === null or !in_array($image['brandingImages_type'], ["image/png", "image/jpeg", "image/gif", "image/webp", "image/x-icon", "image/svg+xml"], true)) brandingImageNotFound();
$bytes = base64_decode($image['brandingImages_data'], true);
if ($bytes === false) brandingImageNotFound();

// A token's image never changes (each upload gets a new token), so browsers may keep it without checking
$etag = '"' . $token . '"';
header_remove("Pragma");
header_remove("Access-Control-Allow-Methods");
header_remove("Access-Control-Allow-Headers");
header("Cache-Control: public, max-age=31536000, immutable");
header("ETag: " . $etag);
if (isset($_SERVER['HTTP_IF_NONE_MATCH']) and in_array($etag, array_map(function ($tag) {
    return preg_replace('/^W\//', '', trim($tag));
}, explode(",", $_SERVER['HTTP_IF_NONE_MATCH'])), true)) {
    http_response_code(304);
    die();
}
header("Content-Type: " . $image['brandingImages_type']);
header("X-Content-Type-Options: nosniff");
// The image comes from this site's own origin, so nothing in it (an SVG can hold script) may run if it is opened on its own
header("Content-Security-Policy: sandbox; default-src 'none'; style-src 'unsafe-inline'");
header("Content-Length: " . strlen($bytes));
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') die();
while (ob_get_level() > 0) ob_end_clean();
echo $bytes;
die();

/** @OA\Get(
 *     path="/branding/image.php",
 *     summary="Branding Image",
 *     description="Send an image uploaded for the server's white-label branding. No session is needed: branding is shown on the login page and in emails.
",
 *     operationId="brandingImage",
 *     tags={"file_uploads"},
 *     @OA\Response(
 *         response="200",
 *         description="The image",
 *     ),
 *     @OA\Response(
 *         response="404",
 *         description="There is no such image, or it is no longer used",
 *     ),
 *     @OA\Parameter(
 *         name="i",
 *         in="query",
 *         description="The image's token, from the path /branding/upload.php returned",
 *         required="true",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 * )
 */
