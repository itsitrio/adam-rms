<?php
/**
 * Moves stored files from one storage driver to the other, a few at a time, for the File storage page of the server
 * admin (server/fileStorage.php). The page calls this until nothing remains, passing back "after" each time so a file
 * that couldn't be moved isn't tried again in the same run.
 *
 * "to" is the driver to move files to, optionally only those of a business, of a kind, or of a size; or "rules", to
 * move every file that isn't where the storage rules (FileStorage::nameFor) would now put it.
 */
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->serverPermissionCheck("CONFIG:SET")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$to = $_POST['to'] ?? null;
if (!in_array($to, array_merge(FileStorage::DRIVERS, ["rules"]), true)) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
foreach (FileStorage::DRIVERS as $driver) {
    $problem = FileStorage::driver($driver)->problem();
    if ($problem !== null) finish(false, ["code" => "STATUS-ERROR", "message" => $problem]);
}

$filter = [];
if ($to !== "rules") {
    foreach (["business", "kind"] as $name) {
        if (!isset($_POST[$name]) or $_POST[$name] === "") continue;
        if (!is_string($_POST[$name]) or !ctype_digit($_POST[$name])) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
        $filter[$name] = (int) $_POST[$name];
    }
    //Sizes are in megabytes, as the storage rules are
    foreach (["minSize" => "minBytes", "maxSize" => "maxBytes"] as $name => $key) {
        if (!isset($_POST[$name]) or $_POST[$name] === "") continue;
        if (!is_numeric($_POST[$name]) or $_POST[$name] < 0 or $_POST[$name] > 1000000) finish(false, ["code" => "PARAM-ERROR", "message" => "Sizes must be a number of megabytes"]);
        $filter[$key] = (int) round($_POST[$name] * 1048576);
    }
}
$deleteSource = (isset($_POST['deleteSource']) and $_POST['deleteSource'] === "1");
$after = (isset($_POST['after']) and is_numeric($_POST['after'])) ? (int) $_POST['after'] : 0;

//Each request moves files for a few seconds, so none runs into the web server's time limit however large the files are
$stopAt = microtime(true) + 5;
session_write_close(); //Other pages this user has open aren't held up meanwhile
FileStorage::whereToMove($to, $filter);
$DBLIB->where("s3files.s3files_id", $after, ">");
$DBLIB->orderBy("s3files.s3files_id", "ASC");
$files = $DBLIB->get("s3files", 50, ["s3files.s3files_id", "s3files.s3files_path", "s3files.s3files_filename", "s3files.s3files_extension", "s3files.s3files_storage", "s3files.s3files_name", FileStorage::belongsSql() . " AS belongs"]);

$moved = ["S3" => 0, "Local" => 0];
$failed = [];
$notDeleted = [];
//Only "preview" is asked how many files a move would take
if (isset($_POST['preview'])) $files = [];
foreach ($files as $file) {
    $target = FileStorage::driver($to === "rules" ? $file['belongs'] : $to);
    $source = FileStorage::forFile($file);
    $result = FileStorage::move($file, $target, $deleteSource);
    $after = (int) $file['s3files_id'];
    $name = $file['s3files_name'] . "." . $file['s3files_extension'];
    if ($result['moved']) {
        $moved[$target->name()]++;
        if ($deleteSource and !$result['sourceDeleted']) $notDeleted[] = ["id" => $after, "name" => $name];
    } else $failed[] = ["id" => $after, "name" => $name, "reason" => $result['error'] === "read" ? "Couldn't be read from " . $source->name() : "Couldn't be stored in " . $target->name()];
    if (microtime(true) >= $stopAt) break;
}

FileStorage::whereToMove($to, $filter);
$DBLIB->where("s3files.s3files_id", $after, ">");
$remaining = (int) $DBLIB->getValue("s3files", "COUNT(*)");

foreach ($moved as $driver => $count) {
    if ($count > 0) $bCMS->auditLog("MOVE-FILES", "s3files", $count . " files moved from " . ($driver === "S3" ? "Local" : "S3") . " to " . $driver . ($deleteSource ? ", deleting the originals" : ""), $AUTH->data['users_userid']);
}

finish(true, null, ["moved" => array_sum($moved), "failed" => $failed, "notDeleted" => $notDeleted, "remaining" => $remaining, "after" => $after]);

/** @OA\Post(
 *     path="/server/fileStorageMove.php",
 *     summary="Move Stored Files",
 *     description="Move stored files from one storage driver (S3 or Local) to the other: all of them, those of a business, a kind or a size, or those that aren't where the storage rules put them. Each call moves files for a few seconds: call again with the returned after until remaining is 0
Requires Server Permission CONFIG:SET
",
 *     operationId="moveStoredFiles",
 *     tags={"server"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful"), @OA\Property(property="response", type="object", description="moved: how many files this call moved. failed: the files that couldn't be moved. notDeleted: the files moved whose originals couldn't be deleted. remaining: how many files are left to try. after: the last file tried")))),
 *     @OA\Parameter(name="to", in="query", description="The driver to move files to: S3 or Local. Or rules, to move each file to the driver the storage rules give it", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="business", in="query", description="Only move this business's files (not with rules)", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="kind", in="query", description="Only move files of this file type ID (not with rules)", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="minSize", in="query", description="Only move files of at least this many megabytes (not with rules)", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="maxSize", in="query", description="Only move files smaller than this many megabytes (not with rules)", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="deleteSource", in="query", description="1 to delete each file from the driver it came from once it has been copied", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="preview", in="query", description="Move nothing, and only say how many files remain", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="after", in="query", description="Only move files with an ID above this: the after from the previous call", required="false", @OA\Schema(type="number")),
 * )
 */
