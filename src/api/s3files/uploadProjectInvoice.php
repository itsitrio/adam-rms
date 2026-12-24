<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Documents/storeGeneratedPdf.php';
if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW") or !isset($_POST['id']) or $CONFIG['FILES_ENABLED'] !== "Enabled") finish(false);

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']); //Only this business's projects
$DBLIB->where("projects_deleted", 0);
$DBLIB->where("projects_id", $_POST['id']);
if (!$DBLIB->getOne("projects", ["projects_id"])) finish(false);
if (isset($_FILES['file'])) {
    $isQuote = $_POST['quote'] == "true";
    $filenamePrefix = "invoice";
    $s3Path = "uploads/PROJECT_INVOICES";
    $fileType = 20;

    switch ($_POST['type']) {
        case 'quote':
            $filenamePrefix = "quote";
            $s3Path = "uploads/PROJECT_QUOTES";
            $fileType = 21;
            break;
        case 'deliveryNote':
            $filenamePrefix = "delivery-note";
            $s3Path = "uploads/PROJECT_DELIVERY_NOTES";
            $fileType = 22;
            break;
        case 'changeOrder':
            if (!$AUTH->instancePermissionCheck("PROJECTS:QUOTES:VIEW")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
            if (empty($_POST['documents_id'])) finish(false, ["code" => "PARAM-ERROR", "message" => "A change order needs its number"]);
            $filenamePrefix = "change-order";
            $s3Path = "uploads/PROJECT_CHANGE_ORDERS";
            $fileType = CHANGE_ORDER_FILE_TYPE;
            break;
        case 'callSheet':
            if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:VIEW")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
            $filenamePrefix = "call-sheet";
            $s3Path = "uploads/PROJECT_CALL_SHEETS";
            $fileType = CALL_SHEET_FILE_TYPE;
            break;
        default:
            break;
    }

    $typeProblem = projectTypeDocumentProblem(projectTypeFeaturesOf($_POST['id']), ["quote" => "quote", "deliveryNote" => "deliveryNote", "changeOrder" => "changeOrder", "callSheet" => "callSheet"][$_POST['type']] ?? "invoice");
    if ($typeProblem !== null) finish(false, ["code" => "TYPE-ERROR", "message" => $typeProblem]);

    //The number the document was given when it was made (DocumentNumbers::take). Without one it is stored without a number
    $document = null;
    $sameRevision = false;
    if (isset($_POST['documents_id']) and $_POST['documents_id'] !== "" and $fileType !== CALL_SHEET_FILE_TYPE) {
        //What the PDF says must be what is on record for its number, which generating it again in another tab changes
        if (!empty($_POST['snapshot']) and ctype_digit((string) $_POST['documents_id']) and !hash_equals(documentSnapshotHash((int) $_POST['documents_id']), (string) $_POST['snapshot'])) finish(false, ["code" => "PARAM-ERROR", "message" => "This document has been generated again since. Generate it once more"]);
        $documentType = [20 => "invoice", 21 => "quote", 22 => "deliveryNote", CHANGE_ORDER_FILE_TYPE => "changeOrder"][$fileType];
        if (!empty($_POST['same']) and $documentType == "quote") {
            //A new copy of the newest revision, which says the same. The one the client accepted is kept
            $latest = projectContract((int) $_POST['id'])['latest'];
            if (!$latest or $latest['documents_id'] != $_POST['documents_id'] or $latest['documents_status'] == "accepted" or $latest['documents_imported'] !== null or empty($_POST['snapshot'])) finish(false, ["code" => "PARAM-ERROR", "message" => "This revision can't be generated again. Make a new revision instead"]);
            $document = $latest;
            $sameRevision = true;
        } elseif (!empty($_POST['same']) and $documentType == "invoice") {
            //A new copy of an invoice that is already stored, such as with what has been paid since
            $invoice = invoiceById($_POST['documents_id']);
            if (!$invoice or !$invoice['inForce'] or $invoice['documents_imported'] !== null or $invoice['projects_id'] != $_POST['id'] or $invoice['documents_id'] != $_POST['documents_id'] or empty($_POST['snapshot'])) finish(false, ["code" => "PARAM-ERROR", "message" => "This invoice can't be generated again"]);
            $document = $invoice;
            $sameRevision = true;
        } elseif ($documentType == "invoice" and ctype_digit((string) $_POST['documents_id'])) {
            $document = invoiceStore((int) $_POST['documents_id'], (int) $_POST['id']);
            if (is_string($document)) finish(false, ["code" => "PARAM-ERROR", "message" => $document]);
        } else $document = ctype_digit((string) $_POST['documents_id']) ? DocumentNumbers::store($_POST['documents_id'], $documentType, $_POST['id']) : null;
        if (!$document) finish(false, ["code" => "PARAM-ERROR", "message" => "A copy with this document number has already been stored. Generate the document again"]);
    }
    $version = "v" . $bCMS->sanitizeString($_POST['fileNumber']);

    $id = storeGeneratedPdf($_FILES['file'], $s3Path, $filenamePrefix, $fileType, $_POST['id'], $document ? DocumentNumbers::printed($document) . " - " . $version : $version);
    if (is_string($id)) {
        if ($document and !$sameRevision) DocumentNumbers::release($document);
        finish(false, ["code" => null, "message" => $id]);
    }
    if ($document) DocumentNumbers::setFile($document, $id);
    finish(true, null, ["id" => $id, "resize" => false, "url" => $CONFIG['ROOTURL'] . '/api/file/?r=true&f=' . $id]);
}
finish(false, ["code" => null, "message" => "HTTP Upload Error"]);
/** @OA\Post(
 *     path="/s3files/uploadProjectInvoice.php", 
 *     summary="Upload Project Invoice", 
 *     description="Upload a project invoice  
Requires Instance Permission PROJECTS:VIEW
", 
 *     operationId="uploadProjectInvoice", 
 *     tags={"s3files"}, 
 *     @OA\Response(
 *         response="200", 
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema( 
 *                 type="object", 
 *                 @OA\Property(
 *                     property="result", 
 *                     type="boolean", 
 *                     description="Whether the request was successful",
 *                 ),
 *             ),
 *         ),
 *     ), 
 *     @OA\Parameter(
 *         name="id",
 *         in="query",
 *         description="Project ID",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="type",
 *         in="query",
 *         description="What type of file is this - invoice, quote, deliveryNote, changeOrder (requires Instance Permission PROJECTS:QUOTES:VIEW) or callSheet (requires Instance Permission PROJECTS:PROJECT_CREW:VIEW)?",
 *         required="true", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="file",
 *         in="files",
 *         description="File",
 *         required="true", 
 *         ), 
 *     @OA\Parameter(
 *         name="documents_id",
 *         in="query",
 *         description="The reservation of the number printed on the document, made when project/projectInvoice.php built it. Leave out for a document without a number",
 *         required="false", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="snapshot",
 *         in="query",
 *         description="For an invoice, quote or change order, the hash of what it says, from project/projectInvoice.php. Refused if that isn't what is on record for its number",
 *         required="false", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="same",
 *         in="query",
 *         description="1 to replace the PDF of the project's newest quote revision, or of an invoice, rather than confirming a new number",
 *         required="false", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="fileNumber",
 *         in="query",
 *         description="File Version Number",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 * )
 */
