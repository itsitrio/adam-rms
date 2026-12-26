<?php
/**
 * Does something to the files already stored, a few at a time, for the File storage page of the server admin
 * (server/fileStorage.php). The page calls this until nothing remains, passing back "after" each time so a file that
 * failed isn't tried again in the same run. Moving files is in fileStorageMove.php.
 *
 * "task" is "thumbnails", to make the smaller copies of pictures that don't have them yet; "backup", to copy the
 * files that have no backup copy to the location chosen for those; or "check", to look for every file where it should be.
 */
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->serverPermissionCheck("CONFIG:SET")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$tasks = [
    "thumbnails" => [
        "where" => fn() => Thumbnails::whereMissing(),
        //Null if it worked, or else why it didn't
        "do" => fn($file) => Thumbnails::make($file) === null ? "Couldn't be read from " . FileStorage::forFile($file)->shortName() . ", or its thumbnails couldn't be stored there" : null,
        "log" => "pictures given thumbnails",
    ],
    "backup" => [
        "where" => fn() => FileBackup::whereNeeded(),
        "do" => fn($file) => FileBackup::make($file),
        "log" => "files backed up",
    ],
    "check" => [
        "where" => fn() => FileBackup::whereWanted(),
        "do" => fn($file) => match (FileBackup::check($file)) {
            "there" => null,
            "missing" => "Isn't in " . FileStorage::forFile($file)->shortName() . ($file['s3files_backupTime'] === null ? ", and has no backup copy" : ", but has a backup copy"),
            "unknown" => FileStorage::forFile($file)->shortName() . " couldn't be reached",
        },
        "log" => "files checked",
    ],
];
$task = is_string($_POST['task'] ?? null) ? ($tasks[$_POST['task']] ?? null) : null;
if ($task === null) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
if ($_POST['task'] === "backup" and FileBackup::location() === null) finish(false, ["code" => "STATUS-ERROR", "message" => "No location has been chosen for backup copies"]);
$after = (isset($_POST['after']) and is_numeric($_POST['after'])) ? (int) $_POST['after'] : 0;

//Each request works for a few seconds, so none runs into the web server's time limit however many files there are
$stopAt = microtime(true) + 5;
session_write_close(); //Other pages this user has open aren't held up meanwhile
$task['where']();
$DBLIB->where("s3files.s3files_id", $after, ">");
$DBLIB->orderBy("s3files.s3files_id", "ASC");
$files = $DBLIB->get("s3files", 100, ["s3files.*"]);
$done = 0;
$failed = [];
foreach ($files as $file) {
    $after = (int) $file['s3files_id'];
    $problem = $task['do']($file);
    if ($problem === null) $done++;
    else $failed[] = ["id" => $after, "name" => $file['s3files_name'] . "." . $file['s3files_extension'], "reason" => $problem];
    if (microtime(true) >= $stopAt) break;
}
$task['where']();
$DBLIB->where("s3files.s3files_id", $after, ">");
$remaining = (int) $DBLIB->getValue("s3files", "COUNT(*)");
if ($done > 0) $bCMS->auditLog("FILE-STORAGE-TASK", "s3files", $done . " " . $task['log'], $AUTH->data['users_userid']);

finish(true, null, ["done" => $done, "failed" => $failed, "remaining" => $remaining, "after" => $after]);

/** @OA\Post(
 *     path="/server/fileStorageTask.php",
 *     summary="Look After Stored Files",
 *     description="Do something to the files already stored. Each call works for a few seconds: call again with the returned after until remaining is 0
Requires Server Permission CONFIG:SET
",
 *     operationId="fileStorageTask",
 *     tags={"server"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful"), @OA\Property(property="response", type="object", description="done: how many files this call dealt with. failed: the files it couldn't, each with a reason. remaining: how many files are left to try. after: the last file tried")))),
 *     @OA\Parameter(name="task", in="query", description="thumbnails, to make the smaller copies of pictures that don't have them, backup, to copy the files that have no backup copy, or check, to look for every file where it should be", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="after", in="query", description="Only files with an ID above this: the after from the previous call", required="false", @OA\Schema(type="number")),
 * )
 */
