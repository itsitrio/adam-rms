<?php
/*
 * The width and height of stored pictures the user may reprocess, for the business's "Reprocess Images" page. They
 * aren't recorded when a file is uploaded, so the start of each file is read from the bucket, which is enough to find
 * them in almost every image. Pictures that can't be read, or that the user may not reprocess, are left out.
 *  Parameters
 *      s3files_ids (required) - up to 50 file ids
 */
require_once __DIR__ . '/../apiHeadSecure.php';

if ($CONFIG['FILES_ENABLED'] !== "Enabled") finish(false, ["code" => null, "message" => "File uploads are disabled"]);
if (!$bCMS->s3ReprocessTypes()) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$ids = $_POST['s3files_ids'] ?? null;
if (!is_array($ids) or count($ids) > 50) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);

$client = $bCMS->s3ServerClient();
$dimensions = [];
foreach ($ids as $id) {
    $file = $bCMS->s3ReprocessableFile($id);
    if (!$file) continue;
    if (FileStorage::forFile($file)->name() !== "S3") {
        //Kept by the Local storage driver, so read from disk
        $size = @getimagesizefromstring((string) FileStorage::forFile($file)->get(FileStorage::key($file)));
        if ($size) $dimensions[$file['s3files_id']] = ["width" => $size[0], "height" => $size[1]];
        continue;
    }
    $request = ['Bucket' => $CONFIGCLASS->get('AWS_S3_BUCKET'), 'Key' => $bCMS->s3ObjectKey($file)];
    try {
        $size = @getimagesizefromstring((string) $client->getObject($request + ['Range' => 'bytes=0-262143'])['Body']);
        // The size is usually near the start, but can follow a large block of camera data in a JPEG
        if (!$size and $file['s3files_meta_size'] > 262144 and $file['s3files_meta_size'] <= bCMS::S3_SERVER_UPLOAD_MAX_BYTES) $size = @getimagesizefromstring((string) $client->getObject($request)['Body']);
    } catch (Exception $e) {
        continue;
    }
    if ($size) $dimensions[$file['s3files_id']] = ["width" => $size[0], "height" => $size[1]];
}
finish(true, null, ["dimensions" => (object) $dimensions]);

/** @OA\Post(
 *     path="/file/dimensions.php",
 *     summary="Picture Dimensions",
 *     description="The width and height of stored asset and asset type pictures the user may reprocess  
Requires Instance Permission ASSETS:FILE_ATTACHMENTS:DELETE, and ASSETS:ASSET_TYPE_FILE_ATTACHMENTS:CREATE or ASSETS:ASSET_FILE_ATTACHMENTS:CREATE
",
 *     operationId="fileDimensions",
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
 *                     description="dimensions: each file id's width and height",
 *                 ),
 *             ),
 *         ),
 *     ),
 *     @OA\Parameter(
 *         name="s3files_ids",
 *         in="query",
 *         description="Up to 50 file ids",
 *         required="true",
 *         @OA\Schema(
 *             type="array",
 *             @OA\Items(type="integer")),
 *         ),
 * )
 */
