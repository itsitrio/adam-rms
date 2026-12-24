<?php
/**
 * Imports a business's old quotes, invoices and delivery notes, for server administrators
 */
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->serverPermissionCheck("INSTANCES:DOCUMENTS:BACKFILL")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
if (!is_string($_POST['numbering'] ?? null) or !isset(DOCUMENT_IMPORT_NUMBERING[$_POST['numbering']])) finish(false, ["code" => "PARAM-ERROR", "message" => "Choose how to number them"]);
$business = documentImportBusiness($_POST['instances_id'] ?? null);
if (!$business) finish(false, ["code" => "PARAM-ERROR", "message" => "Business not found"]);
finish(true, null, documentImportRun($business, $_POST['numbering']));

/** @OA\Post(
 *     path="/server/importDocuments.php",
 *     summary="Import Old Documents",
 *     description="Give each of a business's PDFs of quotes, invoices and delivery notes from before documents were numbered a record, to be edited and locked by its users. Returns how many of each were imported. Running it again only imports what hasn't been
Requires Server Permission INSTANCES:DOCUMENTS:BACKFILL
",
 *     operationId="importOldDocuments",
 *     tags={"instances"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="instances_id", in="query", description="Business ID", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="numbering", in="query", description="next for the business's next numbers, oldest first, or none", required="true", @OA\Schema(type="string")),
 * )
 */
