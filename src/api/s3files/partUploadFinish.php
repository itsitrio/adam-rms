<?php
//Stores a file that partUpload.php has received all of, in the location that should hold it, and records it. Asked again, it gives the same answer
require_once __DIR__ . '/../apiHeadSecure.php';
if ($CONFIG['FILES_ENABLED'] !== "Enabled") finish(false, ["code" => null, "message" => "File uploads are disabled"]);
$upload = PartUpload::find($_POST['upload'] ?? null, $AUTH->data['users_userid'], $AUTH->data['instance']['instances_id']);
session_write_close(); //So that the user's other requests don't wait for this one
if ($upload === null) finish(false, ["code" => "UPLOAD-GONE", "message" => "Upload not recognized"]);
if ($upload === false) finish(true, null, ["busy" => true]); //Still being stored, for a request the browser gave up on
if ($upload->about("done") !== null) finish(true, null, $upload->about("done"));
if ($upload->received() !== $upload->about("size")) finish(true, null, ["received" => $upload->received()]);

//The record can have gone, or the business have run out of space, since the upload started
$typeId = $upload->about("typeid");
$subType = $upload->about("subtype") === "" ? null : $upload->about("subtype");
if (!$bCMS->s3SubTypeIsInInstance($typeId, $subType)) finish(false, ["code" => null, "message" => "Record not found"]);
projectTypeRefuseFile($typeId, $subType);
$size = $upload->received();
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$storageCapacity = $DBLIB->getvalue("instances", "instances_storageLimit");
if ($storageCapacity > 0 and $storageCapacity < $bCMS->s3StorageUsed($AUTH->data['instance']['instances_id']) + $size) finish(false, ["code" => null, "message" => "Storage limit reached"]);

//Storing a large file can take longer than the browser, or a proxy in front of the server, waits. It then asks again
set_time_limit(0);
ignore_user_abort(true);

//The name the file is stored under is made here, as in appUploader.php
$originalName = $upload->about("name");
$extension = substr(preg_replace('/[^a-z0-9]/', '', strtolower(pathinfo($originalName, PATHINFO_EXTENSION))), 0, 10);
if ($extension === "") $extension = "bin";
$folder = preg_replace('/[^A-Za-z0-9_\-]/', '', $upload->about("typename"));
$path = "uploads/" . ($folder === "" ? "FILES" : $folder);
$filename = time() . "-" . random_int(1000000000, 9999999999);
$storage = FileStorage::forUpload($typeId, $AUTH->data['instance']['instances_id'], $size);
$key = $path . "/" . $filename . "." . $extension;
if (!$storage->put($key, $upload->file(), $storage->type() === "S3" ? $bCMS->s3ContentType($extension)['type'] : LocalFileStorage::mimeType($extension))) finish(false, ["code" => "STORE-ERROR", "message" => "The file couldn't be stored"]);

$id = $DBLIB->insert("s3files", [
    "s3files_extension" => $extension,
    "s3files_path" => $path,
    "s3files_meta_size" => $size,
    "s3files_meta_type" => $bCMS->sanitizeString($typeId),
    "s3files_meta_subType" => is_numeric($subType) ? $bCMS->sanitizeString($subType) : null,
    "users_userid" => $AUTH->data['users_userid'],
    "s3files_original_name" => $bCMS->sanitizeString($originalName),
    "s3files_filename" => $filename,
    "s3files_name" => pathinfo($bCMS->sanitizeString($originalName), PATHINFO_FILENAME),
    "s3files_meta_public" => $upload->about("public") === "1" ? 1 : 0,
    "instances_id" => $AUTH->data['instance']['instances_id']
] + $storage->fileColumns());
if (!$id) {
    $storage->delete($key);
    finish(false, ["code" => null, "message" => "Error"]);
}
FileStorage::stored($id, $upload->file());
$response = ["id" => $id, "resize" => false, "url" => $CONFIG['ROOTURL'] . '/api/file/?f=' . $id];
$upload->finished($response);
finish(true, null, $response);

/** @OA\Post(
 *     path="/s3files/partUploadFinish.php",
 *     summary="Finish an upload in parts",
 *     description="Store and record a file whose parts have all been sent to partUpload.php. Answers with the file's id and link. If busy is returned, it is still being stored: ask again. If received is returned, the file isn't all there: send the rest",
 *     operationId="partUploadFinish",
 *     tags={"s3files"},
 *     @OA\Response(response="200", description="Success"),
 *     @OA\Parameter(name="upload", in="query", description="The upload's id", required="true", @OA\Schema(type="string")),
 * )
 */
