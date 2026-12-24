<?php
/**
 * Confirms what an imported document says and locks it, so that it counts as one made here does
 */
require_once __DIR__ . '/../../apiHeadSecure.php';

$document = documentImportById($_POST['documents_id'] ?? null);
if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW") or ($document and !documentImportMayEdit($document['documents_type'], $document['finance']))) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
if (!$document) finish(false, ["code" => "PARAM-ERROR", "message" => "Document not found"]);

$now = null;
if ($document['documents_type'] == "invoice" and $document['documents_snapshot'] === null and DocumentNumbers::isUnlocked($document)) {
    unset($_POST['id'], $_POST['formData']); //data.php reads these for itself
    $_GET['id'] = $document['projects_id'];
    $PAGEDATA['USE_TWIG_404'] = false;
    require_once __DIR__ . '/../data.php';
    $now = projectSnapshotNow($PAGEDATA['project'], $PAGEDATA['FINANCIALS'], false, null, "invoice");
}
$error = documentImportLock($document, $now);
if ($error !== null) finish(false, ["code" => "STATUS-ERROR", "message" => $error]);
finish(true);

/** @OA\Post(
 *     path="/projects/documents/lockImported.php",
 *     summary="Lock Imported Document",
 *     description="Confirm what an imported document says. It can't be edited after that, and counts in the project's figures and in reports. A quote needs its total and status, and an invoice its total, kind, amount billed and status
Requires Instance Permission PROJECTS:VIEW, and for a quote or invoice PROJECTS:PROJECT_PAYMENTS:VIEW and PROJECTS:PROJECT_PAYMENTS:CREATE, with PROJECTS:QUOTES:VIEW and PROJECTS:QUOTES:ACCEPT for a quote
",
 *     operationId="lockImportedDocument",
 *     tags={"projects"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="documents_id", in="query", description="Document ID", required="true", @OA\Schema(type="number")),
 * )
 */
