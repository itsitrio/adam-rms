<?php
/**
 * Saves what somebody entered about an imported document that isn't locked yet
 */
require_once __DIR__ . '/../../apiHeadSecure.php';

$document = documentImportById($_POST['documents_id'] ?? null);
if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW") or ($document and !documentImportMayEdit($document['documents_type'], $document['finance']))) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
if (!$document) finish(false, ["code" => "PARAM-ERROR", "message" => "Document not found"]);
if (!DocumentNumbers::isUnlocked($document)) finish(false, ["code" => "STATUS-ERROR", "message" => DocumentNumbers::printed($document) . " is locked, so it can't be changed"]);

$now = null;
if (($_POST['lines'] ?? null) === "project" and $document['documents_type'] != "deliveryNote") {
    $input = $_POST;
    unset($_POST['id'], $_POST['formData']); //data.php reads these for itself
    $_GET['id'] = $document['projects_id'];
    $PAGEDATA['USE_TWIG_404'] = false;
    require_once __DIR__ . '/../data.php';
    $now = projectSnapshotNow($PAGEDATA['project'], $PAGEDATA['FINANCIALS'], !empty($_POST['subProjects']), null, $document['documents_type']);
}
$error = documentImportSave($document, $input ?? $_POST, $now);
if ($error !== null) finish(false, ["code" => "PARAM-ERROR", "message" => $error]);
finish(true);

/** @OA\Post(
 *     path="/projects/documents/saveImported.php",
 *     summary="Edit Imported Document",
 *     description="Save what is known of a document that was imported from an old PDF and isn't locked yet. Anything but its date can be blank
Requires Instance Permission PROJECTS:VIEW, and for a quote or invoice PROJECTS:PROJECT_PAYMENTS:VIEW and PROJECTS:PROJECT_PAYMENTS:CREATE, with PROJECTS:QUOTES:VIEW and PROJECTS:QUOTES:ACCEPT for a quote. Making an invoice void requires PROJECTS:PROJECT_PAYMENTS:DELETE too
",
 *     operationId="saveImportedDocument",
 *     tags={"projects"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="documents_id", in="query", description="Document ID", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="date", in="query", description="When it was made: YYYY-MM-DD", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="total", in="query", description="Its total, like 250.00. Ignored if it has lines, which it is the total of", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="status", in="query", description="sent, accepted or declined for a quote, or draft, sent or void for an invoice", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="acceptedDate", in="query", description="For an accepted quote: YYYY-MM-DD", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="acceptedName", in="query", description="For an accepted quote, who accepted it", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="acceptedNote", in="query", description="For an accepted quote", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="revisions", in="query", description="For a quote, the documents_id of the imported quotes that are other revisions of it, separated by commas. Left as they are if it isn't given", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="kind", in="query", description="For an invoice: full, partial, deposit or final", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="billed", in="query", description="For an invoice, how much it billed, like 250.00. The total for a full one", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="due", in="query", description="For an invoice: YYYY-MM-DD", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="voidReason", in="query", description="For a void invoice", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="lines", in="query", description="project to copy the project's lines, none to remove its lines. Otherwise they are left as they are", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="hash", in="query", description="For lines from the project, from imported.php", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="subProjects", in="query", description="1 if those have its sub-projects' lines", required="false", @OA\Schema(type="number")),
 * )
 */
