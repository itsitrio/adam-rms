<?php
/**
 * Chooses the storage location that holds a backup copy of every file, or none, for the File storage page of the server
 * admin (server/fileStorage.php). Files already stored are copied there by fileStorageTask.php, or bin/file-storage.php.
 */
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->serverPermissionCheck("CONFIG:SET")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$id = $_POST['storageLocations_id'] ?? null;
if ($_SERVER['REQUEST_METHOD'] !== "POST" or !(is_int($id) or (is_string($id) and ($id === "" or ctype_digit($id))))) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
$location = $id === "" ? null : FileStorage::find($id);
if ($id !== "" and $location === null) finish(false, ["code" => "PARAM-ERROR", "message" => "Storage location not found"]);
if ($location !== null and !$location->isBackup()) {
    $problem = $location->whyNotBackup();
    if ($problem !== null) finish(false, ["code" => "STATUS-ERROR", "message" => $location->name() . " can't hold the backup copies. " . $problem]);
}

$DBLIB->startTransaction();
$DBLIB->where("storageLocations_backup", 1);
$cleared = $DBLIB->update("storageLocations", ["storageLocations_backup" => 0]);
if ($cleared and $location !== null) {
    $DBLIB->where("storageLocations_id", $location->id());
    $cleared = $DBLIB->update("storageLocations", ["storageLocations_backup" => 1], 1);
}
if (!$cleared) {
    $DBLIB->rollback();
    finish(false, ["code" => null, "message" => "The choice couldn't be saved"]);
}
$DBLIB->commit();
$bCMS->auditLog("SET-BACKUP-LOCATION", "storageLocations", $location === null ? "None" : $location->name(), $AUTH->data['users_userid'], null, null, $location?->id());
finish(true);

/** @OA\Post(
 *     path="/server/storageLocationBackup.php",
 *     summary="Choose Backup Location",
 *     description="Choose the storage location that holds a backup copy of every file. It must be private, writable, hold no files of its own and share its place with no other location. Copies already made elsewhere stay where they are
Requires Server Permission CONFIG:SET
",
 *     operationId="storageLocationBackup",
 *     tags={"server"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="storageLocations_id", in="query", description="The location, or empty for no backup copies", required="true", @OA\Schema(type="string")),
 * )
 */
