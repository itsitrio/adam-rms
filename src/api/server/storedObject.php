<?php
/**
 * Downloads (GET) or deletes (POST) an object in a storage location that AnthroRMS has no record of, found by
 * storageLocationScan.php, for the file browser of the server admin (server/files.php). One that belongs to a file is
 * refused, whatever the page showed when it was looked for, and nothing is deleted from a read-only location.
 */
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->serverPermissionCheck("CONFIG:SET")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$delete = $_SERVER['REQUEST_METHOD'] === "POST"; //So that a link can't delete anything
$input = $delete ? $_POST : $_GET;
$id = $input['storageLocations_id'] ?? null;
$key = $input['key'] ?? null;
$location = (is_int($id) or (is_string($id) and ctype_digit($id))) ? FileStorage::find($id) : null;
if ($location === null or !StoredFiles::isKey($key)) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
if ($delete and $location->isReadOnly()) finish(false, ["code" => "STATUS-ERROR", "message" => $location->name() . " is read-only, so nothing can be deleted from it"]);
if (!$location->takesKey($key)) finish(false, ["code" => "STATUS-ERROR", "message" => "Its name has characters AnthroRMS doesn't use in a file's name, so it can only be opened or deleted where it is kept"]);
if (!StoredFiles::isUnlinked($location, $key)) finish(false, ["code" => "STATUS-ERROR", "message" => "That belongs to a file in AnthroRMS"]);

if ($delete) {
    if (!$location->delete($key)) finish(false, ["code" => "STATUS-ERROR", "message" => $location->failure() ?? "It couldn't be deleted"]);
    //A picture's thumbnails, if it had any, went by its name
    $picture = ["s3files_path" => dirname($key), "s3files_filename" => pathinfo($key, PATHINFO_FILENAME), "s3files_extension" => pathinfo($key, PATHINFO_EXTENSION)];
    if (Thumbnails::extension($picture) !== null) foreach (array_keys(Thumbnails::SIZES) as $size) $location->delete(Thumbnails::key($picture, $size));
    $bCMS->auditLog("DELETE-STORED-OBJECT", "storageLocations", $location->name() . ": " . $key, $AUTH->data['users_userid'], null, null, $location->id());
    finish(true);
}

$contents = $location->open($key);
if (!$contents) finish(false, ["code" => "STATUS-ERROR", "message" => $location->failure() ?? "It isn't there"]);
$bCMS->auditLog("DOWNLOAD-STORED-OBJECT", "storageLocations", $location->name() . ": " . $key, $AUTH->data['users_userid'], null, null, $location->id());
session_write_close();
//Nobody knows what it is, so it is only ever a download
header("Content-Type: application/octet-stream");
header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', "_", basename("/" . $key)) . '"');
header("X-Content-Type-Options: nosniff");
header("Content-Security-Policy: default-src 'none'; sandbox");
header("Cache-Control: no-store");
if ($contents['size'] !== null) header("Content-Length: " . $contents['size']);
while (ob_get_level() > 0) ob_end_clean();
set_time_limit(0);
try {
    while (!$contents['body']->eof()) {
        echo $contents['body']->read(65536);
        flush();
    }
} catch (Exception $e) {
    //It stopped answering partway: the browser can tell from the length
}
exit;

/** @OA\Get(
 *     path="/server/storedObject.php",
 *     summary="Download An Unlinked File",
 *     description="Download something in a storage location that AnthroRMS has no record of. Each use is recorded in the audit log
Requires Server Permission CONFIG:SET
",
 *     operationId="getStoredObject",
 *     tags={"server"},
 *     @OA\Response(response="200", description="The file"),
 *     @OA\Parameter(name="storageLocations_id", in="query", description="The location", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="key", in="query", description="What it is stored under", required="true", @OA\Schema(type="string")),
 * )
 */

/** @OA\Post(
 *     path="/server/storedObject.php",
 *     summary="Delete An Unlinked File",
 *     description="Delete something from a storage location that AnthroRMS has no record of. This can't be undone. Refused for a read-only location, and for anything that belongs to a file
Requires Server Permission CONFIG:SET
",
 *     operationId="deleteStoredObject",
 *     tags={"server"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="storageLocations_id", in="query", description="The location", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="key", in="query", description="What it is stored under", required="true", @OA\Schema(type="string")),
 * )
 */
