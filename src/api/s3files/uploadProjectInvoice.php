<?php
require_once __DIR__ . '/../apiHeadSecure.php';
if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW") or !isset($_POST['id']) or $CONFIG['FILES_ENABLED'] !== "Enabled") finish(false);

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']); //Only this business's projects
$DBLIB->where("projects_deleted", 0);
$DBLIB->where("projects_id", $_POST['id']);
if (!$DBLIB->getOne("projects", ["projects_id"])) finish(false);
if (isset($_FILES['file'])) {
    $temp_file_location = $_FILES['file']['tmp_name'];
    $isQuote = $_POST['quote'] == "true";
    $filenamePrefix = "invoice";
    $s3Path = "uploads/PROJECT_INVOICES";
    $fileType = 20;
    $originalName = "invoice.pdf";

    switch ($_POST['type']) {
        case 'quote':
            $filenamePrefix = "quote";
            $s3Path = "uploads/PROJECT_QUOTES";
            $fileType = 21;
            $originalName = "quote.pdf";
            break;
        case 'deliveryNote':
            $filenamePrefix = "delivery-note";
            $s3Path = "uploads/PROJECT_DELIVERY_NOTES";
            $fileType = 22;
            $originalName = "delivery-note.pdf";
            break;
        default:
            break;
    }

    //The number the document was given when it was made (DocumentNumbers::take). Without one it is stored without a number
    $document = null;
    if (isset($_POST['documents_id']) and $_POST['documents_id'] !== "") {
        $documentType = [20 => "invoice", 21 => "quote", 22 => "deliveryNote"][$fileType];
        $document = ctype_digit((string) $_POST['documents_id']) ? DocumentNumbers::store($_POST['documents_id'], $documentType, $_POST['id']) : null;
        if (!$document) finish(false, ["code" => "PARAM-ERROR", "message" => "A copy with this document number has already been stored. Generate the document again"]);
    }
    $version = "v" . $bCMS->sanitizeString($_POST['fileNumber']);

    $filename = sprintf("%s-", $filenamePrefix) . time() . "-" . (floor(rand())) . "." . "pdf";
    $storage = FileStorage::configured();
    if ($storage->put($s3Path . "/" . $filename, $temp_file_location, "application/pdf")) {
        $fileData = [
            "s3files_extension" => "pdf",
            "s3files_path" => $s3Path,
            "s3files_storage" => $storage->name(),
            "s3files_meta_size" => $_FILES['file']['size'],
            "s3files_meta_type" => $fileType,
            "s3files_meta_subType" => $_POST['id'],
            "users_userid" => $AUTH->data['users_userid'],
            "s3files_original_name" => $originalName,
            "s3files_filename" => pathinfo($filename, PATHINFO_FILENAME),
            "s3files_name" => $document ? DocumentNumbers::printed($document) . " - " . $version : $version,
            "s3files_meta_public" => 0,
            "instances_id" => $AUTH->data['instance']['instances_id']
        ];
        $id = $DBLIB->insert("s3files", $fileData);
        echo $DBLIB->getLastError();
        if (!$id) {
            if ($document) DocumentNumbers::release($document);
            finish(false, ["code" => null, "message" => "Error"]);
        }
        if ($document) DocumentNumbers::setFile($document, $id);
        finish(true, null, ["id" => $id, "resize" => false, "url" => $CONFIG['ROOTURL'] . '/api/file/?r=true&f=' . $id]);
    } else {
        if ($document) DocumentNumbers::release($document);
        finish(false, ["code" => null, "message" => "Could not store the file"]);
    }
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
 *         description="What type of file is this - invoice, quote or delivery note?",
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
 *         name="fileNumber",
 *         in="query",
 *         description="File Version Number",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 * )
 */
