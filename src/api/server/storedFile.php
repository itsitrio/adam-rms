<?php
/**
 * Opens or downloads a stored file of any business, for the file browser of the server admin (server/files.php), by
 * sending the browser to a link that lasts a minute.
 *
 * bCMS::s3URL only gives someone the files of the business they are in, and some kinds only with a permission of that
 * business. This is the one way round that, on purpose: it needs CONFIG:SET, which already gives control of the places
 * the files are kept in, and each use is in the audit log. Deleted files can't be opened here either.
 */
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->serverPermissionCheck("CONFIG:SET")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$id = $_GET['s3files_id'] ?? null;
if (!is_string($id) or !ctype_digit($id)) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
$DBLIB->where("s3files_id", $id);
$DBLIB->where("s3files_meta_physicallyStored", 1);
$DBLIB->where("(s3files_meta_deleteOn IS NULL OR s3files_meta_deleteOn >= '" . date("Y-m-d H:i:s") . "')");
$file = $DBLIB->getOne("s3files");
if (!$file) finish(false, ["code" => "PARAM-ERROR", "message" => "File not found"]);
$download = ($_GET['download'] ?? null) === "1";
$url = FileStorage::forFile($file)->url($file, $download, "+1 minute");
if (!$url) finish(false, ["code" => null, "message" => "A link to the file couldn't be made"]);
$bCMS->auditLog($download ? "DOWNLOAD-STORED-FILE" : "VIEW-STORED-FILE", "s3files", $file['s3files_name'] . "." . $file['s3files_extension'] . ($file['instances_id'] === null ? "" : " (business " . $file['instances_id'] . ")"), $AUTH->data['users_userid'], null, null, $file['s3files_id']);
header_remove("Content-Type");
header("Cache-Control: no-store");
header("Referrer-Policy: no-referrer");
header("Location: " . $url, true, 302);
exit;

/** @OA\Get(
 *     path="/server/storedFile.php",
 *     summary="Open Any Stored File",
 *     description="Redirects to a link to a stored file of any business, which lasts a minute. Each use is recorded in the audit log
Requires Server Permission CONFIG:SET
",
 *     operationId="storedFile",
 *     tags={"server"},
 *     @OA\Response(response="302", description="The link"),
 *     @OA\Parameter(name="s3files_id", in="query", description="The file", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="download", in="query", description="1 to download the file rather than show it", required="false", @OA\Schema(type="number")),
 * )
 */
