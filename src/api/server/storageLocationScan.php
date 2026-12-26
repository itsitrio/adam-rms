<?php
/**
 * Looks through a storage location for objects AnthroRMS has no record of, for the file browser of the server admin
 * (server/files.php). Each call looks for a few seconds: the page calls it until there is no cursor, passing back the one
 * it was given. Nothing is changed. See StoredFiles::scan.
 */
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->serverPermissionCheck("CONFIG:SET")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$id = $_POST['storageLocations_id'] ?? null;
$location = (is_int($id) or (is_string($id) and ctype_digit($id))) ? FileStorage::find($id) : null;
if ($location === null) finish(false, ["code" => "PARAM-ERROR", "message" => "Storage location not found"]);
$cursor = $_POST['cursor'] ?? "";
if (!is_string($cursor)) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
$problem = $location->problem();
if ($problem !== null) finish(false, ["code" => "STATUS-ERROR", "message" => $problem]);

session_write_close(); //Other pages this user has open aren't held up meanwhile
$found = StoredFiles::scan($location, $cursor === "" ? null : $cursor);
if ($found === null) finish(false, ["code" => "STATUS-ERROR", "message" => $location->failure() ?? "The location couldn't be listed"]);
if ($cursor === "") $bCMS->auditLog("SCAN-STORAGE-LOCATION", "storageLocations", $location->name(), $AUTH->data['users_userid'], null, null, $location->id());
finish(true, null, $found + ["readOnly" => $location->isReadOnly()]);

/** @OA\Post(
 *     path="/server/storageLocationScan.php",
 *     summary="Look For Unlinked Files",
 *     description="Look through a storage location for files AnthroRMS has no record of. Each call looks for a few seconds: call again with the returned cursor until it is null
Requires Server Permission CONFIG:SET
",
 *     operationId="storageLocationScan",
 *     tags={"server"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful"), @OA\Property(property="response", type="object", description="objects: those without a record, each with its key, size and modified time, and whether it is usable (can be downloaded and deleted here). looked: how many were looked at. copies: how many have a record that says the file is elsewhere or was removed. recent: how many were stored less than an hour ago, so may be about to get a record. cursor: null once everything has been looked at")))),
 *     @OA\Parameter(name="storageLocations_id", in="query", description="The location", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="cursor", in="query", description="The cursor from the previous call", required="false", @OA\Schema(type="string")),
 * )
 */
