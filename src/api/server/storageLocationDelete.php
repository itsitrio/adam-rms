<?php
/**
 * Deletes a storage location that holds no files and that nothing sends files to, for the File storage page of the
 * server admin (server/fileStorage.php). The bucket or folder itself is left alone.
 */
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->serverPermissionCheck("CONFIG:SET")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$id = $_POST['storageLocations_id'] ?? null;
$location = ($_SERVER['REQUEST_METHOD'] === "POST" and (is_int($id) or (is_string($id) and ctype_digit($id)))) ? FileStorage::find($id) : null;
if ($location === null) finish(false, ["code" => "PARAM-ERROR", "message" => "Storage location not found"]);
if ($location->isBuiltIn()) finish(false, ["code" => "STATUS-ERROR", "message" => "The built-in locations can't be deleted"]);
if ($location->isBackup()) finish(false, ["code" => "STATUS-ERROR", "message" => $location->name() . " can't be deleted. " . FileStorage::IS_BACKUP]);
$files = $location->filesHeld();
if ($files > 0) finish(false, ["code" => "STATUS-ERROR", "message" => $location->name() . " holds " . number_format($files) . ($files === 1 ? " file" : " files") . ". Move " . ($files === 1 ? "it" : "them") . " somewhere else first, under Move files"]);
$uses = $location->uses();
if (count($uses) > 0) finish(false, ["code" => "STATUS-ERROR", "message" => $location->name() . " is used for " . implode(", ", $uses) . ". Send those somewhere else first, under Where new files go"]);

$DBLIB->where("storageLocations_id", $location->id());
$DBLIB->where("storageLocations_builtIn", 0);
if (!$DBLIB->update("storageLocations", ["storageLocations_deleted" => 1], 1)) finish(false, ["code" => null, "message" => "The location couldn't be deleted"]);
$bCMS->auditLog("DELETE-STORAGE-LOCATION", "storageLocations", $location->name(), $AUTH->data['users_userid'], null, null, $location->id());
finish(true);

/** @OA\Post(
 *     path="/server/storageLocationDelete.php",
 *     summary="Delete Storage Location",
 *     description="Delete a storage location that holds no files and that no rule sends files to. The bucket or folder itself is left alone
Requires Server Permission CONFIG:SET
",
 *     operationId="deleteStorageLocation",
 *     tags={"server"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="storageLocations_id", in="query", description="Storage location ID", required="true", @OA\Schema(type="number")),
 * )
 */
