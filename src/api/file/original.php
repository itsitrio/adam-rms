<?php
/*
 * Sends a stored picture to AnthroRMS's own pages, so the browser can resize it or remove its background and upload
 * the result in its place (src/assets/templates/imageReprocess.twig). A page's script can't read a picture from the
 * bucket itself (the bucket needn't allow it, and the page's Content Security Policy only allows this site), so it is
 * read here. Only pictures the user may reprocess (see bCMS::s3ReprocessableFile) are sent.
 *  Parameters
 *      s3files_id (required) - the file id
 */
require_once __DIR__ . '/../apiHeadSecure.php';

if ($CONFIG['FILES_ENABLED'] !== "Enabled") finish(false, ["code" => null, "message" => "File uploads are disabled"]);
$file = $bCMS->s3ReprocessableFile($_POST['s3files_id'] ?? null);
if (!$file) {
    http_response_code(404);
    finish(false, ["code" => null, "message" => "File not found"]);
}
if (FileStorage::forFile($file)->name() !== "S3") {
    //Kept by the Local storage driver
    $data = FileStorage::forFile($file)->get(FileStorage::key($file));
    if ($data === false) {
        http_response_code(502);
        finish(false, ["code" => null, "message" => "Couldn't fetch the file from storage"]);
    }
    $object = ['ContentLength' => strlen($data), 'Body' => GuzzleHttp\Psr7\Utils::streamFor($data)];
} else try {
    $object = $bCMS->s3ServerClient()->getObject([
        'Bucket' => $CONFIGCLASS->get('AWS_S3_BUCKET'),
        'Key' => $bCMS->s3ObjectKey($file),
        '@http' => ['stream' => true],
    ]);
} catch (Exception $e) {
    http_response_code(502);
    finish(false, ["code" => null, "message" => "Couldn't fetch the file from storage"]);
}

// For this site's own pages only, and never run as a page itself
header_remove("Access-Control-Allow-Origin");
header_remove("Access-Control-Allow-Methods");
header_remove("Access-Control-Allow-Headers");
header("Content-Type: " . $bCMS->s3ContentType($file['s3files_extension'])['type']);
header("Content-Disposition: attachment");
header("X-Content-Type-Options: nosniff");
header("Content-Security-Policy: sandbox; default-src 'none'");
if (isset($object['ContentLength'])) header("Content-Length: " . $object['ContentLength']);
while (ob_get_level() > 0) ob_end_clean();
$body = $object['Body'];
while (!$body->eof()) {
    echo $body->read(1048576);
    flush();
}
die();

/** @OA\Get(
 *     path="/file/original.php",
 *     summary="Stored Picture",
 *     description="Send a stored asset or asset type picture, for the browser to reprocess (resize or remove its background) and upload in its place. Only pictures the user may replace.  
Requires Instance Permission ASSETS:FILE_ATTACHMENTS:DELETE, and ASSETS:ASSET_TYPE_FILE_ATTACHMENTS:CREATE or ASSETS:ASSET_FILE_ATTACHMENTS:CREATE for the file's type
",
 *     operationId="originalFile",
 *     tags={"file_uploads"},
 *     @OA\Response(
 *         response="200",
 *         description="The picture",
 *     ),
 *     @OA\Response(
 *         response="404",
 *         description="The picture doesn't exist, or can't be reprocessed by this user",
 *     ),
 *     @OA\Parameter(
 *         name="s3files_id",
 *         in="query",
 *         description="File ID",
 *         required="true",
 *         @OA\Schema(
 *             type="integer"),
 *         ),
 * )
 */
