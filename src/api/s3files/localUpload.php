<?php
/**
 * Stores a file that generateSignatureUppy.php said goes through this server, under the key it gave. The browser's
 * uploader (assets/templates/uppy.twig) posts here in place of the bucket when some files of a kind go straight to
 * the bucket and this one doesn't, then calls uploadSuccess.php to record it, as it does for the bucket.
 * Answers with an HTTP error when the file isn't stored, as a bucket would, so the uploader shows it as failed.
 */
require_once __DIR__ . '/../apiHeadSecure.php';
function localUploadRefused($status, $message)
{
    http_response_code($status);
    finish(false, ["code" => null, "message" => $message]);
}
if ($CONFIG['FILES_ENABLED'] !== "Enabled") localUploadRefused(403, "File uploads are disabled");

// Only a key generateSignatureUppy.php gave this user, for this business, to send through this server
$key = is_string($_POST['key'] ?? null) ? $_POST['key'] : '';
$pending = $_SESSION['s3UploadKeys'][$key] ?? null;
$storage = is_array($pending) ? FileStorage::find($pending['location'] ?? $pending['driver'] ?? null) : null;
if ($storage === null or $storage->uploadMethod() !== "server" or $pending['users_userid'] != $AUTH->data['users_userid'] or $pending['instances_id'] != $AUTH->data['instance']['instances_id'] or $pending['expires'] < time()) {
    //PHP drops the whole request body when it's over post_max_size
    if (empty($_FILES) and (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0 and !isset($_POST['key'])) localUploadRefused(413, "The file is too large to upload");
    localUploadRefused(403, "Upload not recognised");
}
if (!isset($_FILES['file']) or !is_string($_FILES['file']['tmp_name'] ?? null) or $_FILES['file']['error'] !== UPLOAD_ERR_OK or !is_uploaded_file($_FILES['file']['tmp_name'])) localUploadRefused(400, "No file was uploaded, or it was too large");

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$storageCapacity = $DBLIB->getvalue("instances", "instances_storageLimit");
if ($storageCapacity > 0 and $bCMS->s3StorageUsed($AUTH->data['instance']['instances_id']) + $_FILES['file']['size'] > $storageCapacity) localUploadRefused(403, "Storage limit reached");

if ($storage->exists($key)) localUploadRefused(403, "Upload not recognised"); //A key is written once
if (!$storage->put($key, $_FILES['file']['tmp_name'], LocalFileStorage::mimeType(pathinfo($key, PATHINFO_EXTENSION)))) localUploadRefused(500, "Could not store the file");
finish(true);

/** @OA\Post(
 *     path="/s3files/localUpload.php",
 *     summary="Local Upload",
 *     description="Store a file that generateSignatureUppy.php said to post here, under the key it gave. Then call uploadSuccess.php with the key to record it
",
 *     operationId="localUpload",
 *     tags={"s3files"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="key", in="query", description="The key generateSignatureUppy.php returned", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="file", in="files", description="File", required="true"),
 * )
 */
