<?php
/**
 * An imported document that isn't locked yet, as the dialog that edits it shows it. With fromProject, only the lines of its
 * project as they are now, for the user to check before they are saved with it
 */
require_once __DIR__ . '/../../apiHeadSecure.php';

$document = documentImportById($_POST['documents_id'] ?? null);
if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW") or ($document and !documentImportMayEdit($document['documents_type'], $document['finance']))) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
if (!$document) finish(false, ["code" => "PARAM-ERROR", "message" => "Document not found"]);
if (!DocumentNumbers::isUnlocked($document)) finish(false, ["code" => "STATUS-ERROR", "message" => DocumentNumbers::printed($document) . " is locked, so it can't be changed"]);
if (empty($_POST['fromProject'])) finish(true, null, documentImportForEditor($document));

if ($document['documents_type'] == "deliveryNote") finish(false, ["code" => "PARAM-ERROR", "message" => "Only quotes and invoices have lines"]);
unset($_POST['id'], $_POST['formData']); //data.php reads these for itself
$_GET['id'] = $document['projects_id'];
$PAGEDATA['USE_TWIG_404'] = false;
require_once __DIR__ . '/../data.php';
$now = projectSnapshotNow($PAGEDATA['project'], $PAGEDATA['FINANCIALS'], !empty($_POST['subProjects']), null, $document['documents_type']);
$formatter = new Money\Formatter\DecimalMoneyFormatter(new Money\Currencies\ISOCurrencies());
finish(true, null, documentImportLines($now) + ["hash" => documentImportHash($now), "totalTyped" => $formatter->format(new Money\Money($now['totals']['total'], new Money\Currency($now['currency'])))]);

/** @OA\Post(
 *     path="/projects/documents/imported.php",
 *     summary="Get Imported Document",
 *     description="What is known of a document that was imported from an old PDF and isn't locked yet, to edit it. With fromProject, the lines of its project as they are now, and the hash to save them with
Requires Instance Permission PROJECTS:VIEW, and for a quote or invoice PROJECTS:PROJECT_PAYMENTS:VIEW and PROJECTS:PROJECT_PAYMENTS:CREATE, with PROJECTS:QUOTES:VIEW and PROJECTS:QUOTES:ACCEPT for a quote
",
 *     operationId="getImportedDocument",
 *     tags={"projects"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="documents_id", in="query", description="Document ID", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="fromProject", in="query", description="1 for the project's lines", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="subProjects", in="query", description="1 to include its sub-projects' lines", required="false", @OA\Schema(type="number")),
 * )
 */
