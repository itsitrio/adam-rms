<?php
/**
 * Tests a saved storage location by storing a small file there, reading it back and deleting it (or only reading, if it is read-only), for the File storage
 * page of the server admin (server/fileStorage.php)
 */
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->serverPermissionCheck("CONFIG:SET")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$id = $_POST['storageLocations_id'] ?? null;
$location = ($_SERVER['REQUEST_METHOD'] === "POST" and (is_int($id) or (is_string($id) and ctype_digit($id)))) ? FileStorage::find($id) : null;
if ($location === null) finish(false, ["code" => "PARAM-ERROR", "message" => "Storage location not found"]);
$problem = $location->problem();
if ($problem !== null) finish(false, ["code" => "STATUS-ERROR", "message" => $problem]);

session_write_close(); //A bucket that doesn't answer takes a while, and other pages this user has open aren't held up meanwhile
$steps = $location->test();
$working = !in_array(false, array_column($steps, "ok"), true);
$failed = array_values(array_filter($steps, fn($step) => !$step['ok']));
$location->recordHealth($working ? null : FileStorage::failureOf($failed[0]));
$bCMS->auditLog("TEST-STORAGE-LOCATION", "storageLocations", $location->name() . ($working ? ": working" : ": not working"), $AUTH->data['users_userid'], null, null, $location->id());
finish(true, null, ["working" => $working, "steps" => $steps]);

/** @OA\Post(
 *     path="/server/storageLocationTest.php",
 *     summary="Test Storage Location",
 *     description="Store a small file in a storage location, read it back and delete it. For a location with public links, also fetch the file by its public link. A read-only location is only read from
Requires Server Permission CONFIG:SET
",
 *     operationId="testStorageLocation",
 *     tags={"server"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the test ran"), @OA\Property(property="response", type="object", description="working: whether every step worked. steps: each step tried, with step (write, read, list, public or delete), ok, and message (what went wrong)")))),
 *     @OA\Parameter(name="storageLocations_id", in="query", description="Storage location ID", required="true", @OA\Schema(type="number")),
 * )
 */
