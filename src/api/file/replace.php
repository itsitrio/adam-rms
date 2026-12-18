<?php
/*
 * Puts a reprocessed picture in the place of the original (src/assets/templates/imageReprocess.twig). The new picture
 * has been uploaded the usual way (api/s3files/uploadSuccess.php or upload.php), attached to the same record; here it
 * takes the original's name and upload time, which is what orders a record's pictures, and the original is deleted the
 * way api/file/delete.php deletes files. Nothing changes unless both files check out.
 *  Parameters
 *      s3files_id (required) - the original
 *      replacement (required) - the new upload
 */
require_once __DIR__ . '/../apiHeadSecure.php';

if ($CONFIG['FILES_ENABLED'] !== "Enabled") finish(false, ["code" => null, "message" => "File uploads are disabled"]);
$original = $bCMS->s3ReprocessableFile($_POST['s3files_id'] ?? null);
if (!$original) finish(false, ["code" => null, "message" => "File not found"]);
$replacementId = $_POST['replacement'] ?? null;
if (!is_scalar($replacementId) or !ctype_digit((string) $replacementId) or intval($replacementId) == $original['s3files_id']) finish(false, ["code" => "PARAM-ERROR", "message" => "No replacement given"]);

// The replacement is this user's own upload, to the same record, since the original
$DBLIB->where("s3files_id", intval($replacementId));
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("users_userid", $AUTH->data['users_userid']);
$DBLIB->where("s3files_meta_type", $original['s3files_meta_type']);
$DBLIB->where("s3files_meta_subType", $original['s3files_meta_subType']);
$DBLIB->where("s3files_extension", bCMS::S3_REPROCESS_EXTENSIONS, "IN");
$DBLIB->where("s3files_meta_deleteOn IS NULL");
$DBLIB->where("s3files_meta_physicallyStored", 1);
$DBLIB->where("s3files_meta_uploaded", $original['s3files_meta_uploaded'], ">=");
$replacement = $DBLIB->getOne("s3files", ["s3files_id"]);
if (!$replacement) finish(false, ["code" => null, "message" => "The new picture wasn't found"]);

$DBLIB->where("s3files_id", $replacement['s3files_id']);
if (!$DBLIB->update("s3files", [
    "s3files_meta_uploaded" => $original['s3files_meta_uploaded'],
    "s3files_name" => $original['s3files_name'],
    "s3files_meta_public" => $original['s3files_meta_public'],
], 1)) finish(false, ["code" => null, "message" => "The new picture couldn't be put in place"]);

$DBLIB->where("s3files_id", $original['s3files_id']);
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
if (!$DBLIB->update("s3files", ["s3files_meta_deleteOn" => date('Y-m-d H:i:s', strtotime('-5 minutes', time()))], 1)) finish(false, ["code" => null, "message" => "The original picture couldn't be removed"]);

$bCMS->auditLog("REPROCESS-FILE", "s3files", ["replacement" => $replacement['s3files_id']], $AUTH->data['users_userid'], null, null, $original['s3files_id']);
finish(true, null, ["s3files_id" => $replacement['s3files_id']]);

/** @OA\Post(
 *     path="/file/replace.php",
 *     summary="Replace Picture",
 *     description="Put a reprocessed picture, uploaded to the same record, in the place of the original, which is deleted  
Requires Instance Permission ASSETS:FILE_ATTACHMENTS:DELETE, and ASSETS:ASSET_TYPE_FILE_ATTACHMENTS:CREATE or ASSETS:ASSET_FILE_ATTACHMENTS:CREATE for the file's type
",
 *     operationId="replaceFile",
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
 *             ),
 *         ),
 *     ),
 *     @OA\Parameter(
 *         name="s3files_id",
 *         in="query",
 *         description="The original file's id",
 *         required="true",
 *         @OA\Schema(
 *             type="integer"),
 *         ),
 *     @OA\Parameter(
 *         name="replacement",
 *         in="query",
 *         description="The id of the new upload to put in its place",
 *         required="true",
 *         @OA\Schema(
 *             type="integer"),
 *         ),
 * )
 */
