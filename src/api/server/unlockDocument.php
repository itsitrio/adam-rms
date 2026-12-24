<?php
/**
 * Unlocks an imported document of a business so that its users can edit it again, for server administrators
 */
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->serverPermissionCheck("INSTANCES:DOCUMENTS:BACKFILL")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$business = documentImportBusiness($_POST['instances_id'] ?? null);
if (!$business) finish(false, ["code" => "PARAM-ERROR", "message" => "Business not found"]);
$error = documentImportUnlock((int) $business['instances_id'], $_POST['documents_id'] ?? null);
if ($error !== null) finish(false, ["code" => "STATUS-ERROR", "message" => $error]);
finish(true);

/** @OA\Post(
 *     path="/server/unlockDocument.php",
 *     summary="Unlock Imported Document",
 *     description="Let a business's users edit an imported document again. It counts nowhere until they lock it once more
Requires Server Permission INSTANCES:DOCUMENTS:BACKFILL
",
 *     operationId="unlockImportedDocument",
 *     tags={"instances"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="instances_id", in="query", description="Business ID", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="documents_id", in="query", description="Document ID", required="true", @OA\Schema(type="number")),
 * )
 */
