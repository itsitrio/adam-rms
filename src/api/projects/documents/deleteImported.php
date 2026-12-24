<?php
/**
 * Deletes a document that was imported from an old PDF, locked or not. Documents made here can't be: an invoice is voided instead
 */
require_once __DIR__ . '/../../apiHeadSecure.php';

$document = documentImportById($_POST['documents_id'] ?? null);
if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW") or !$AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:DELETE") or ($document and !documentImportMayDelete($document['documents_type'], $document['finance']))) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
if (!$document) finish(false, ["code" => "PARAM-ERROR", "message" => "Document not found"]);

$error = documentImportDelete($document);
if ($error !== null) finish(false, ["code" => "STATUS-ERROR", "message" => $error]);
finish(true);

/** @OA\Post(
 *     path="/projects/documents/deleteImported.php",
 *     summary="Delete Imported Document",
 *     description="Delete a quote, invoice or delivery note that was imported from an old PDF, whether or not it is locked. It counts nowhere after that, and what an invoice billed can be invoiced again. Its PDF stays on the project. It can't be undone, and is refused while payments are recorded for it, or a change order was accepted on top of it
Requires Instance Permission PROJECTS:VIEW and PROJECTS:PROJECT_PAYMENTS:DELETE, and for a quote or invoice PROJECTS:PROJECT_PAYMENTS:VIEW, with PROJECTS:QUOTES:VIEW for a quote
",
 *     operationId="deleteImportedDocument",
 *     tags={"projects"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="documents_id", in="query", description="Document ID", required="true", @OA\Schema(type="number")),
 * )
 */
