<?php
//Takes the next part of an upload that partUploadStart.php started. Whatever it says, "received" is where the next part must start
require_once __DIR__ . '/../apiHeadSecure.php';
if ($CONFIG['FILES_ENABLED'] !== "Enabled") finish(false, ["code" => null, "message" => "File uploads are disabled"]);
$upload = PartUpload::find($_POST['upload'] ?? null, $AUTH->data['users_userid'], $AUTH->data['instance']['instances_id']);
session_write_close(); //So that the user's other requests don't wait for this one
if ($upload === null or ($upload !== false and $upload->about("done") !== null)) finish(false, ["code" => "UPLOAD-GONE", "message" => "Upload not recognized"]);
if ($upload === false) finish(true, null, ["busy" => true]);

//A part that was sent twice, or after one that never arrived, isn't added: the answer says where to carry on from
if (!is_scalar($_POST['offset'] ?? null) or (string) $_POST['offset'] !== (string) $upload->received()) finish(true, null, ["received" => $upload->received()]);
$part = $_FILES['part'] ?? null;
if (!is_array($part) or !is_string($part['tmp_name'] ?? null) or $part['error'] !== UPLOAD_ERR_OK or !is_uploaded_file($part['tmp_name']) or $part['size'] < 1) finish(false, ["code" => "PART-ERROR", "message" => "Part of the file didn't arrive"]);
if ($part['size'] > PartUpload::partBytes()) finish(false, ["code" => "PARAM-ERROR", "message" => "Parts can't be larger than " . PartUpload::partBytes() . " bytes"]);
if ($upload->received() + $part['size'] > $upload->about("size")) finish(false, ["code" => "PARAM-ERROR", "message" => "The file is larger than it was said to be"]);
if (!$upload->add($part['tmp_name'])) finish(false, ["code" => "PART-ERROR", "message" => "The server couldn't keep part of the file"]);
finish(true, null, ["received" => $upload->received()]);

/** @OA\Post(
 *     path="/s3files/partUpload.php",
 *     summary="Upload a part",
 *     description="Send the next part of an upload partUploadStart.php started (multipart/form-data). Answers with how many bytes have been received, which is where the next part must start: a part that starts anywhere else is ignored",
 *     operationId="partUpload",
 *     tags={"s3files"},
 *     @OA\Response(response="200", description="Success"),
 *     @OA\Parameter(name="upload", in="query", description="The upload's id", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="offset", in="query", description="Where in the file the part starts, in bytes", required="true", @OA\Schema(type="integer")),
 *     @OA\Parameter(name="part", in="query", description="The part, no larger than partUploadStart.php said", required="true", @OA\Schema(type="string", format="binary")),
 * )
 */
