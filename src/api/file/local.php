<?php
require_once __DIR__ . '/../apiHead.php';
session_write_close(); //Nothing here reads or changes the session, so let go of its lock now - otherwise the browser's other requests (the rest of a page's images, its API calls) wait until this file has finished being sent
/*
 * Serves a file kept in a folder on the server (see LocalFileStorage), or on another server that browsers never reach
 * (see RemoteFileStorage): anywhere but a bucket, whose files api/file/stream.php sends.
 *
 * Links to this come from bCMS::s3URL (usually through api/file/index.php), which checks the user may see the file and
 * signs the link. Like an S3 presigned URL, a link works for whoever has it until it expires, so this doesn't need a
 * session, and images in emails and generated PDFs load.
 *  Parameters
 *      f (required) - the file id
 *      expires (required) - unix time the link stops working
 *      d (required) - 1 to download the file, 0 to show it in the browser
 *      signature (required) - LocalFileStorage::signature of the above
 */
function localFileError($status)
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    die([403 => "This link has expired or is not valid", 502 => "Couldn't fetch the file from storage"][$status] ?? "File not found");
}

foreach (["f", "expires", "d", "signature"] as $parameter) {
    if (!isset($_POST[$parameter]) or !is_string($_POST[$parameter])) localFileError(404);
}
if (!LocalFileStorage::signatureIsValid($_POST['f'], $_POST['expires'], $_POST['d'], $_POST['signature'], $_POST['t'] ?? null)) localFileError(403);
if ((int) $_POST['expires'] < time()) localFileError(403);

$DBLIB->where("s3files_id", (int) $_POST['f']);
$DBLIB->where("(s3files_meta_deleteOn >= '" . date("Y-m-d H:i:s") . "' OR s3files_meta_deleteOn IS NULL)"); //Links made before a file was deleted stop working
$DBLIB->where("s3files_meta_physicallyStored", 1);
$file = $DBLIB->getOne("s3files", ["s3files_id", "s3files_path", "s3files_filename", "s3files_extension", "s3files_name", "s3files_storage", "storageLocations_id", "s3files_thumbnails"]);
if (!$file) localFileError(404);
if (isset($_POST['t'])) $file['thumbnail'] = Thumbnails::named($file, $_POST['t']); //Null, for the original, if it has gone since the link was made

$storage = FileStorage::forFile($file);
if ($storage instanceof S3FileStorage) localFileError(404);
$key = FileStorage::key($file);
$ranged = (isset($_SERVER['HTTP_RANGE']) and preg_match('/^bytes=(\d*)-(\d*)$/', trim($_SERVER['HTTP_RANGE']), $range) and ($range[1] !== "" or $range[2] !== ""));
$head = $_SERVER['REQUEST_METHOD'] === "HEAD";
$contents = null;
$size = false;
//Asking how big the file is takes another request to a server elsewhere, so it's only done when that has to be known first
if ($ranged or $head or $storage instanceof LocalFileStorage) $size = $storage->size($key);
if ($size === false) {
    //It isn't there, or how big it is only shows when it's opened, or not at all. Then the whole file is sent, whatever part was asked for
    $ranged = false;
    $contents = $storage->open($key);
    if (!$contents and isset($file['thumbnail']) and $storage->failure() === null) {
        //The original is shown when its thumbnail isn't there
        unset($file['thumbnail']);
        $key = FileStorage::key($file);
        $contents = $storage->open($key);
    }
    if (!$contents) localFileError($storage->failure() === null ? 404 : 502);
    $size = $contents['size'];
}

$mimeType = LocalFileStorage::mimeType(pathinfo($key, PATHINFO_EXTENSION));
$inline = ($_POST['d'] != "1" && in_array($mimeType, LocalFileStorage::INLINE_TYPES));
$downloadName = preg_replace('/[^A-Za-z0-9 _\-]/', '_', $file['s3files_name']) . '.' . preg_replace('/[^A-Za-z0-9]/', '', $file['s3files_extension']);

header_remove("Pragma");
header_remove("Expires");
header("Content-Type: " . $mimeType);
header("Content-Disposition: " . ($inline ? "inline" : "attachment") . '; filename="' . $downloadName . '"');
header("X-Content-Type-Options: nosniff");
//Files are served from AnthroRMS's own domain, so stop any script in them (an SVG or HTML file) from running there. Chrome won't show PDFs in a sandbox, and PDFs can't reach the page anyway.
if ($mimeType !== "application/pdf") header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; media-src 'self'; style-src 'unsafe-inline'; sandbox");
//Cached only briefly, so a file that has been deleted stops being shown soon after even where a long-lived link was used
header("Cache-Control: private, max-age=" . max(0, min(300, (int) $_POST['expires'] - time())));
header("Accept-Ranges: bytes");

// Support a single byte range, which browsers need to play and seek through audio and video
$start = 0;
$end = $size === null ? null : $size - 1;
if ($ranged) {
    if ($range[1] === "") $start = max(0, $size - (int) $range[2]); //The last n bytes
    else {
        $start = (int) $range[1];
        if ($range[2] !== "") $end = min((int) $range[2], $size - 1);
    }
    if ($start > $end or $start >= $size) {
        http_response_code(416);
        header("Content-Range: bytes */" . $size);
        header("Content-Length: 0");
        exit;
    }
}
if (!$head and $contents === null) {
    $contents = $ranged ? $storage->open($key, $start, $end - $start + 1) : $storage->open($key);
    if (!$contents) {
        foreach (["Content-Disposition", "Content-Security-Policy", "Cache-Control", "Accept-Ranges"] as $header) header_remove($header);
        localFileError($storage->failure() === null ? 404 : 502);
    }
}
if ($ranged) {
    http_response_code(206);
    header("Content-Range: bytes " . $start . "-" . $end . "/" . $size);
}
if ($size !== null) header("Content-Length: " . ($end - $start + 1));
if ($head) exit;

while (ob_get_level() > 0) ob_end_clean();
$body = $contents['body'];
$remaining = $size === null ? PHP_INT_MAX : $end - $start + 1;
try {
    while ($remaining > 0 and !$body->eof()) {
        $chunk = $body->read(min(65536, $remaining));
        if ($chunk === "") break; //Cut short, or a server that has stopped answering
        echo $chunk;
        flush();
        $remaining -= strlen($chunk);
    }
    $body->close();
} catch (Exception $e) {
    //The storage stopped answering partway. The browser can tell from the length it was promised, and an error can't be added to the file
}
exit;

/** @OA\Get(
 *     path="/file/local.php",
 *     summary="Download a locally stored file",
 *     description="Serves a file kept in a folder on the server, or in any other storage location but a bucket. Links are signed and expire, and come from /file/index.php rather than being built by clients.
",
 *     operationId="getLocalFile",
 *     tags={"file_uploads"},
 *     @OA\Response(
 *         response="200",
 *         description="The file",
 *     ),
 *     @OA\Response(
 *         response="206",
 *         description="Part of the file, when a Range header was sent",
 *     ),
 *     @OA\Response(
 *         response="403",
 *         description="The link has expired or its signature is wrong",
 *     ),
 *     @OA\Response(
 *         response="404",
 *         description="The file does not exist, has been deleted, or is kept in a bucket",
 *     ),
 *     @OA\Response(
 *         response="502",
 *         description="The server that keeps the file couldn't be reached, or refused",
 *     ),
 *     @OA\Parameter(
 *         name="f",
 *         in="query",
 *         description="The file id",
 *         required="true",
 *         @OA\Schema(
 *             type="integer"),
 *         ),
 *     @OA\Parameter(
 *         name="expires",
 *         in="query",
 *         description="Unix time the link expires",
 *         required="true",
 *         @OA\Schema(
 *             type="integer"),
 *         ),
 *     @OA\Parameter(
 *         name="d",
 *         in="query",
 *         description="1 to download the file, 0 to show it in the browser",
 *         required="true",
 *         @OA\Schema(
 *             type="integer"),
 *         ),
 *     @OA\Parameter(
 *         name="signature",
 *         in="query",
 *         description="The link's signature",
 *         required="true",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 * )
 */
