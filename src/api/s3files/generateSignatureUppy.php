<?php
require_once __DIR__ . '/../apiHeadSecure.php';
if ($CONFIG['FILES_ENABLED'] !== "Enabled") {
    finish(false, ["code" => null, "message" => "File uploads are disabled"]);
}
// Files go through the server (api/s3files/upload.php) instead, and the browser is never told where the bucket is
if ($bCMS->s3ServerTransfer()) finish(false, ["code" => null, "message" => "Files are uploaded through the server on this installation"]);
//Browsers ask here only when files of this kind can go straight to the bucket. Otherwise they upload through appUploader.php, which records the file itself
$kind = $_POST['typeid'] ?? null;
if (FileStorage::uploadRoute($kind, $AUTH->data['instance']['instances_id']) !== "direct") {
    finish(false, ["code" => null, "message" => "Uploads go through appUploader.php with this storage driver"]);
}
//Where this file goes can depend on its size (FileStorage::nameFor), which the browser says here and uploadSuccess.php checks
$driver = FileStorage::nameFor($kind, $AUTH->data['instance']['instances_id'], is_numeric($_POST['size'] ?? null) ? (int) $_POST['size'] : null);

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$storageCapacity = $DBLIB->getvalue("instances", "instances_storageLimit");
$storageUsed = $bCMS->s3StorageUsed($AUTH->data['instance']['instances_id']);
if ($storageCapacity > 0 and $storageCapacity < $storageUsed) {
    finish(false, ["code" => null, "message" => "Storage limit reached"]);
}

$bucket = $CONFIGCLASS->get('AWS_S3_BUCKET');
// Directory to place uploaded files in.
use Aws\S3\S3Client;
// Create the S3 client.
$s3 = new Aws\S3\S3Client([
    'version' => 'latest',
    'region' => $CONFIGCLASS->get('AWS_S3_REGION'),
    'endpoint' => $CONFIGCLASS->get('AWS_S3_BROWSER_ENDPOINT'),
    'use_path_style_endpoint' => $CONFIGCLASS->get('AWS_S3_ENDPOINT_PATHSTYLE') === 'Enabled',
    'credentials' => array(
        'key' => $CONFIGCLASS->get('AWS_S3_KEY'),
        'secret' => $CONFIGCLASS->get('AWS_S3_SECRET'),
    )
]);

$contentType = $_POST['contentType'];

// The key is chosen here, not by the browser, so a signed URL can only write a new file. The browser's name only gives the folder and the extension
$requested = is_string($_POST['filename'] ?? null) ? $_POST['filename'] : '';
$folder = preg_replace('/[^A-Za-z0-9_-]/', '', basename(dirname($requested)));
$extension = strtolower(pathinfo($requested, PATHINFO_EXTENSION));
if ($folder === '' or !preg_match('/^[a-z0-9]{1,10}$/', $extension)) finish(false, ["code" => "PARAM-ERROR", "message" => "Invalid file name"]);
$filename = "uploads/" . $folder . "/" . time() . "-" . random_int(1000000000, PHP_INT_MAX) . "." . $extension;

// Remember the key for uploadSuccess.php, which only registers keys this user was given for this business
$_SESSION['s3UploadKeys'] = array_filter(is_array($_SESSION['s3UploadKeys'] ?? null) ? $_SESSION['s3UploadKeys'] : [], function ($pending) {
    return $pending['expires'] > time();
});
$_SESSION['s3UploadKeys'] = array_slice($_SESSION['s3UploadKeys'], -100, null, true);
$_SESSION['s3UploadKeys'][$filename] = ["users_userid" => $AUTH->data['users_userid'], "instances_id" => $AUTH->data['instance']['instances_id'], "expires" => time() + 3600, "driver" => $driver];

if ($driver === "Local") {
    //This one is kept on the server: the browser posts it to localUpload.php, which stores it under the key, and then calls uploadSuccess.php as for the bucket
    header('content-type: application/json');
    echo json_encode([
        'method' => 'POST',
        'url' => $CONFIG['ROOTURL'] . '/api/s3files/localUpload.php',
        'key' => $filename,
        'fields' => ['key' => $filename],
        'headers' => (object) [],
    ]);
    exit;
}

// Prepare a PutObject command.
$command = $s3->getCommand('putObject', [
    'Bucket' => $bucket,
    'Key' => $filename,
    'ContentType' => $contentType,
    'Body' => '',
]);

$request = $s3->createPresignedRequest($command, '+5 minutes');

header('content-type: application/json');
echo json_encode([
    'method' => $request->getMethod(),
    'url' => (string)$request->getUri(),
    'key' => $filename, // The key the file is stored under, to send to uploadSuccess.php as its name
    'fields' => ['name', 'typeid', 'subtype'],
    // Also set the content-type header on the request, to make sure that it is the same as the one we used to generate the signature.
    // Else, the browser picks a content-type as it sees fit.
    'headers' => [
        'content-type' => $contentType,
    ],
]);

/** @OA\Post(
 *     path="/s3files/generateSignatureUppy.php", 
 *     summary="Generate Signature Uppy", 
 *     description="Where to upload a file: a signed request to S3, or for a file that is kept on the server, a form to post to localUpload.php. Then call uploadSuccess.php with the key
", 
 *     operationId="generateSignatureUppy", 
 *     tags={"s3files"}, 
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
 *                     property="method", 
 *                     type="string", 
 *                     description="HTTP Method",
 *                 ),
 *                 @OA\Property(
 *                     property="url", 
 *                     type="string", 
 *                     description="File URL",
 *                 ),
 *                 @OA\Property(
 *                     property="key", 
 *                     type="string", 
 *                     description="The key the file will be stored under, to send to uploadSuccess.php as name",
 *                 ),
 *         ),
 *         ),
 *     ), 
 *     @OA\Parameter(
 *         name="filename",
 *         in="query",
 *         description="File Name",
 *         required="true", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="typeid",
 *         in="query",
 *         description="File Type ID, which can decide where the file is kept",
 *         required="false", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="size",
 *         in="query",
 *         description="The file's size in bytes, which can decide where the file is kept",
 *         required="false", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="contentType",
 *         in="query",
 *         description="Content Type",
 *         required="true", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 * )
 */
