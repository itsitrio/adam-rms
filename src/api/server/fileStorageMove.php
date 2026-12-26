<?php
/**
 * Moves stored files from one storage location to another, a few at a time, for the File storage page of the server
 * admin (server/fileStorage.php). The page calls this until nothing remains, passing back "after" each time so a file
 * that couldn't be moved isn't tried again in the same run.
 *
 * "to" is the location to move files to (S3 or Local for the built-in ones, or its id) from everywhere else, optionally
 * only those of a business, of a kind, or of a size; or "rules", to move every file that isn't where the storage rules
 * (FileStorage::forUpload) would now put it.
 */
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->serverPermissionCheck("CONFIG:SET")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$to = $_POST['to'] ?? null;
if ($to !== "rules") $to = FileStorage::find($to);
if ($to === null) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
if ($to !== "rules" and $to->isReadOnly()) finish(false, ["code" => "STATUS-ERROR", "message" => $to->name() . " is read-only, so no files can be moved to it"]);
if ($to !== "rules" and $to->isBackup()) finish(false, ["code" => "STATUS-ERROR", "message" => $to->whyNoNewFiles()]);
//With only the two built-in locations both are needed. With more, a file that is in one that isn't set up is reported when it can't be read
$needed = FileStorage::locations();
if (count($needed) > 2) $needed = $to === "rules" ? [] : [$to];
foreach ($needed as $location) {
    $problem = $location->problem();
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
if ($to !== "rules" and isset($filter['kind']) and !$to->accepts($filter['kind'])) finish(false, ["code" => "STATUS-ERROR", "message" => $to->name() . " has public links, so it can't hold files of a kind that needs a login"]);
$deleteSource = (isset($_POST['deleteSource']) and $_POST['deleteSource'] === "1");
$after = (isset($_POST['after']) and is_numeric($_POST['after'])) ? (int) $_POST['after'] : 0;

//Each request moves files for a few seconds, so none runs into the web server's time limit however large the files are
$stopAt = microtime(true) + 5;
session_write_close(); //Other pages this user has open aren't held up meanwhile
$belongs = FileStorage::belongsSql();
FileStorage::whereToMove($to, $filter);
$DBLIB->where("s3files.s3files_id", $after, ">");
$DBLIB->orderBy("s3files.s3files_id", "ASC");
$files = $DBLIB->get("s3files", 50, ["s3files.s3files_id", "s3files.s3files_path", "s3files.s3files_filename", "s3files.s3files_extension", "s3files.s3files_storage", "s3files.storageLocations_id", "s3files.s3files_name", "s3files.s3files_meta_type", $belongs . " AS belongs"]);

$moved = []; //How many went "from X to Y"
$failed = [];
$notDeleted = [];
//Only "preview" is asked how many files a move would take
if (isset($_POST['preview'])) $files = [];
foreach ($files as $file) {
    $target = $to === "rules" ? FileStorage::byId((int) $file['belongs']) : $to;
    $source = FileStorage::forFile($file);
    $result = FileStorage::move($file, $target, $deleteSource);
    $after = (int) $file['s3files_id'];
    $name = $file['s3files_name'] . "." . $file['s3files_extension'];
    if ($result['moved']) {
        $journey = "from " . $source->shortName() . " to " . $target->shortName();
        $moved[$journey] = ($moved[$journey] ?? 0) + 1;
        if ($deleteSource and !$result['sourceDeleted']) $notDeleted[] = ["id" => $after, "name" => $name, "reason" => $source->isReadOnly() ? $source->shortName() . " is read-only" : "Couldn't be deleted from " . $source->shortName()];
    } else $failed[] = ["id" => $after, "name" => $name, "reason" => match ($result['error']) {
        "read" => "Couldn't be read from " . $source->shortName(),
        "readonly" => $target->shortName() . " is read-only",
        "kind" => "Needs a login, so can't be kept in " . $target->shortName(),
        default => "Couldn't be stored in " . $target->shortName(),
    }];
    if (microtime(true) >= $stopAt) break;
}

FileStorage::whereToMove($to, $filter);
$DBLIB->where("s3files.s3files_id", $after, ">");
$remaining = (int) $DBLIB->getValue("s3files", "COUNT(*)");

foreach ($moved as $journey => $count) {
    $bCMS->auditLog("MOVE-FILES", "s3files", $count . " files moved " . $journey . ($deleteSource ? ", deleting the originals" : ""), $AUTH->data['users_userid']);
}

finish(true, null, ["moved" => array_sum($moved), "failed" => $failed, "notDeleted" => $notDeleted, "remaining" => $remaining, "after" => $after]);

/** @OA\Post(
 *     path="/server/fileStorageMove.php",
 *     summary="Move Stored Files",
 *     description="Move stored files from one storage location to another: all of them, those of a business, a kind or a size, or those that aren't where the storage rules put them. A public location only takes the kinds of file that are shown without a login. A read-only location takes none, and its files can only be copied elsewhere: the originals are never deleted. Each call moves files for a few seconds: call again with the returned after until remaining is 0
Requires Server Permission CONFIG:SET
",
 *     operationId="moveStoredFiles",
 *     tags={"server"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful"), @OA\Property(property="response", type="object", description="moved: how many files this call moved. failed: the files that couldn't be moved. notDeleted: the files moved whose originals couldn't be deleted, each with a reason. remaining: how many files are left to try. after: the last file tried")))),
 *     @OA\Parameter(name="to", in="query", description="The storage location to move files to: S3 or Local for the built-in ones, or its ID. Or rules, to move each file to the location the storage rules give it", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="business", in="query", description="Only move this business's files (not with rules)", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="kind", in="query", description="Only move files of this file type ID (not with rules)", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="minSize", in="query", description="Only move files of at least this many megabytes (not with rules)", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="maxSize", in="query", description="Only move files smaller than this many megabytes (not with rules)", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="deleteSource", in="query", description="1 to delete each file from the location it came from once it has been copied", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="preview", in="query", description="Move nothing, and only say how many files remain", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="after", in="query", description="Only move files with an ID above this: the after from the previous call", required="false", @OA\Schema(type="number")),
 * )
 */
