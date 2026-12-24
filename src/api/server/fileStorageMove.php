<?php
/**
 * Moves stored files from one storage driver to the other, a few at a time, for the File storage page of the server
 * admin (server/fileStorage.php). The page calls this until nothing remains, passing back "after" each time so a file
 * that couldn't be moved isn't tried again in the same run.
 */
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->serverPermissionCheck("CONFIG:SET")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
if (!isset($_POST['to']) or !in_array($_POST['to'], FileStorage::DRIVERS, true)) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);

$to = FileStorage::driver($_POST['to']);
$from = FileStorage::driver($to->name() === "S3" ? "Local" : "S3");
foreach ([$to, $from] as $driver) {
    if ($driver->problem() !== null) finish(false, ["code" => "STATUS-ERROR", "message" => $driver->problem()]);
}
$deleteSource = (isset($_POST['deleteSource']) and $_POST['deleteSource'] === "1");
$after = (isset($_POST['after']) and is_numeric($_POST['after'])) ? (int) $_POST['after'] : 0;

//Each request moves files for a few seconds, so none runs into the web server's time limit however large the files are
$stopAt = microtime(true) + 5;
session_write_close(); //Other pages this user has open aren't held up meanwhile
FileStorage::whereHeldBy($from->name());
$DBLIB->where("s3files_id", $after, ">");
$DBLIB->orderBy("s3files_id", "ASC");
$files = $DBLIB->get("s3files", 50, ["s3files_id", "s3files_path", "s3files_filename", "s3files_extension", "s3files_storage", "s3files_name"]);

$moved = 0;
$failed = [];
$notDeleted = [];
foreach ($files as $file) {
    $result = FileStorage::move($file, $to, $deleteSource);
    $after = (int) $file['s3files_id'];
    $name = $file['s3files_name'] . "." . $file['s3files_extension'];
    if ($result['moved']) {
        $moved++;
        if ($deleteSource and !$result['sourceDeleted']) $notDeleted[] = ["id" => $after, "name" => $name];
    } else $failed[] = ["id" => $after, "name" => $name, "reason" => $result['error'] === "read" ? "Couldn't be read from " . $from->name() : "Couldn't be stored in " . $to->name()];
    if (microtime(true) >= $stopAt) break;
}

FileStorage::whereHeldBy($from->name());
$DBLIB->where("s3files_id", $after, ">");
$remaining = (int) $DBLIB->getValue("s3files", "COUNT(*)");

if ($moved > 0) $bCMS->auditLog("MOVE-FILES", "s3files", $moved . " files moved from " . $from->name() . " to " . $to->name() . ($deleteSource ? ", deleting the originals" : ""), $AUTH->data['users_userid']);

finish(true, null, ["moved" => $moved, "failed" => $failed, "notDeleted" => $notDeleted, "remaining" => $remaining, "after" => $after]);

/** @OA\Post(
 *     path="/server/fileStorageMove.php",
 *     summary="Move Stored Files",
 *     description="Move stored files from one storage driver (S3 or Local) to the other. Each call moves files for a few seconds: call again with the returned after until remaining is 0
Requires Server Permission CONFIG:SET
",
 *     operationId="moveStoredFiles",
 *     tags={"server"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful"), @OA\Property(property="response", type="object", description="moved: how many files this call moved. failed: the files that couldn't be moved. notDeleted: the files moved whose originals couldn't be deleted. remaining: how many files are left to try. after: the last file tried")))),
 *     @OA\Parameter(name="to", in="query", description="The driver to move files to: S3 or Local", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="deleteSource", in="query", description="1 to delete each file from the driver it came from once it has been copied", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="after", in="query", description="Only move files with an ID above this: the after from the previous call", required="false", @OA\Schema(type="number")),
 * )
 */
