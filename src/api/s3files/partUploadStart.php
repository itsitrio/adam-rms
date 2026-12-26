<?php
//Starts an upload through this server in parts (PartUpload), for a file too large for one request, or finds the one this session had started for the same file.
//Then send each part to partUpload.php, and call partUploadFinish.php
require_once __DIR__ . '/../apiHeadSecure.php';
if ($CONFIG['FILES_ENABLED'] !== "Enabled") finish(false, ["code" => null, "message" => "File uploads are disabled"]);
foreach (["typeid", "subtype", "name", "size", "modified", "public", "typename"] as $field) {
    if (isset($_POST[$field]) and !is_scalar($_POST[$field])) finish(false, ["code" => "PARAM-ERROR", "message" => "Invalid " . $field]);
}
$size = filter_var($_POST['size'] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]]);
$name = (string) ($_POST['name'] ?? "");
if (!$size or $name === "" or strlen($name) > 1000) finish(false, ["code" => "PARAM-ERROR", "message" => "The file needs a name and a size"]);
if (!$bCMS->s3SubTypeIsInInstance($_POST['typeid'] ?? null, $_POST['subtype'] ?? null)) finish(false, ["code" => null, "message" => "Record not found"]);
projectTypeRefuseFile($_POST['typeid'] ?? null, $_POST['subtype'] ?? null);

//A bucket browsers upload straight to takes the file itself, as for a small one. partUploadFinish.php works out where it goes again
if (FileStorage::forUpload($_POST['typeid'], $AUTH->data['instance']['instances_id'], $size)->uploadMethod() === "direct") finish(true, null, ["direct" => true]);
if ($size > PartUpload::maxBytes()) finish(false, ["code" => null, "message" => "Files can't be larger than " . PartUpload::sizeName(PartUpload::maxBytes())]);

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$storageCapacity = $DBLIB->getvalue("instances", "instances_storageLimit");
if ($storageCapacity > 0 and $storageCapacity < $bCMS->s3StorageUsed($AUTH->data['instance']['instances_id']) + $size) finish(false, ["code" => null, "message" => "Storage limit reached"]);

$upload = PartUpload::start([
    "user" => (int) $AUTH->data['users_userid'],
    "business" => (int) $AUTH->data['instance']['instances_id'],
    "size" => $size,
    "name" => $name,
    "modified" => (string) ($_POST['modified'] ?? ""),
    "typeid" => (string) $_POST['typeid'],
    "subtype" => (string) ($_POST['subtype'] ?? ""),
    "public" => (string) ($_POST['public'] ?? ""),
    "typename" => (string) ($_POST['typename'] ?? ""),
]);
if (is_string($upload)) finish(false, ["code" => null, "message" => $upload]);
finish(true, null, ["direct" => false, "upload" => $upload->id(), "received" => $upload->received(), "part" => PartUpload::partBytes()]);

/** @OA\Post(
 *     path="/s3files/partUploadStart.php",
 *     summary="Start an upload in parts",
 *     description="Start uploading a file through the server in parts, for one too large for a single request, or carry on with one this session started. Answers with the upload's id, how many bytes have been received and the size of each part, or with direct if the file goes straight to a bucket (generateSignatureUppy.php). Then send the parts to partUpload.php, and call partUploadFinish.php",
 *     operationId="partUploadStart",
 *     tags={"s3files"},
 *     @OA\Response(response="200", description="Success"),
 *     @OA\Parameter(name="name", in="query", description="The file's name", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="size", in="query", description="The file's size in bytes", required="true", @OA\Schema(type="integer")),
 *     @OA\Parameter(name="modified", in="query", description="When the file was last changed, to tell it from another of the same name", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="typeid", in="query", description="File type ID", required="true", @OA\Schema(type="integer")),
 *     @OA\Parameter(name="subtype", in="query", description="ID of the record the file is attached to", required="false", @OA\Schema(type="integer")),
 *     @OA\Parameter(name="typename", in="query", description="Folder name for the file, e.g. ASSET-FILE", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="public", in="query", description="1 if the file is public", required="false", @OA\Schema(type="integer")),
 * )
 */
