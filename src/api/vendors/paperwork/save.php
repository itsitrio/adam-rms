<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/vendorPaperwork.php';

if (!$AUTH->instancePermissionCheck("VENDORS:PAPERWORK:EDIT") or !vendorPaperworkOn()) die("404");
$invalid = function ($message) { finish(false, ["code" => "PARAM-ERROR", "message" => $message]); };

//Changes a record if vendorPaperwork_id is sent, and otherwise adds one to the vendor
$record = null;
if (($_POST['vendorPaperwork_id'] ?? "") !== "") {
    $record = vendorPaperworkById($_POST['vendorPaperwork_id']);
    if (!$record) die("404");
}
$vendor = vendorById($record ? $record['vendors_id'] : ($_POST['vendors_id'] ?? null));
if (!$vendor) die("404");

$type = $_POST['vendorPaperwork_type'] ?? "";
if (!is_string($type) or !isset(VENDOR_PAPERWORK_TYPES[$type])) $invalid("Choose what the paperwork is");
foreach (["vendorPaperwork_label", "vendorPaperwork_notes"] as $field) if (!is_string($_POST[$field] ?? "")) $invalid("Those details aren't valid");
$label = $type == "other" ? trim($_POST['vendorPaperwork_label'] ?? "") : null;
if ($label === "") $invalid("Say what the paperwork is");
if ($label !== null and mb_strlen($label) > 100) $invalid("What the paperwork is can't be longer than 100 characters");
$notes = trim($_POST['vendorPaperwork_notes'] ?? "");
if (strlen($notes) > 65535) $invalid("The notes are too long");
$save = ["vendorPaperwork_type" => $type, "vendorPaperwork_label" => $label, "vendorPaperwork_notes" => $notes === "" ? null : $notes];
foreach (["vendorPaperwork_received" => "received", "vendorPaperwork_expires" => "expiry"] as $field => $name) {
    $save[$field] = vendorPaperworkDate($_POST[$field] ?? null);
    if ($save[$field] === false) $invalid("The " . $name . " date isn't a date");
}

$upload = $_FILES['file'] ?? null;
if (is_array($upload) and ($upload['error'] ?? null) === UPLOAD_ERR_NO_FILE) $upload = null;
//PHP drops the whole request body when it's over post_max_size, which ends as a 404 above
if ($upload !== null) {
    if (!vendorPaperworkFilesOn()) $invalid("File storage is turned off");
    if (!is_string($upload['tmp_name'] ?? null) or $upload['error'] !== UPLOAD_ERR_OK or !is_uploaded_file($upload['tmp_name'])) $invalid("The file didn't arrive, or is too large");
    if (!in_array(strtolower(pathinfo((string) $upload['name'], PATHINFO_EXTENSION)), VENDOR_PAPERWORK_EXTENSIONS, true)) $invalid("The file has to be a PDF, a picture or a Word document");
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $capacity = $DBLIB->getValue("instances", "instances_storageLimit");
    if ($capacity > 0 and $capacity < $bCMS->s3StorageUsed($AUTH->data['instance']['instances_id']) + $upload['size']) $invalid("Storage limit reached");
}

if ($record) $id = $record['vendorPaperwork_id'];
else {
    $id = $DBLIB->insert("vendorPaperwork", $save + ["vendors_id" => $vendor['vendors_id'], "users_userid" => $AUTH->data['users_userid'], "vendorPaperwork_created" => date("Y-m-d H:i:s"), "vendorPaperwork_deleted" => $upload ? 1 : 0]);
    if (!$id) finish(false);
}
$name = $label ?? VENDOR_PAPERWORK_TYPES[$type][0];
//A new record isn't there until its file has been stored, so one whose file fails can simply be sent again
if ($upload) $save = ["s3files_id" => vendorPaperworkStoreFile($upload, $id, $name . " - " . $vendor['vendors_name']), "vendorPaperwork_deleted" => 0] + $save;
if ($record or $upload) {
    $DBLIB->where("vendorPaperwork_id", $id);
    if (!$DBLIB->update("vendorPaperwork", $save)) finish(false);
}
if ($record and $upload) vendorPaperworkDeleteFile($record['s3files_id']);

$bCMS->auditLog($record ? "EDIT-PAPERWORK" : "ADD-PAPERWORK", "vendors", ($record ? "Changed " : "Added ") . $name . ($save['vendorPaperwork_expires'] ? ", expires " . $save['vendorPaperwork_expires'] : "") . ($upload ? ", with a file" : ""), $AUTH->data['users_userid'], null, null, $vendor['vendors_id']);
finish(true, null, ["vendorPaperwork_id" => $id]);

/** @OA\Post(
 *     path="/vendors/paperwork/save.php",
 *     summary="Save Vendor Paperwork",
 *     description="Add a form or certificate to a vendor, or change one. Only for businesses that keep vendor paperwork. A file can be sent as multipart/form-data in the field file; it takes the place of the one there was. Don't put tax ID numbers in the notes
Requires Instance Permission VENDORS:PAPERWORK:EDIT",
 *     operationId="saveVendorPaperwork",
 *     tags={"vendors"},
 *     @OA\Response(
 *         response="200",
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
 *         ),
 *     ),
 *     @OA\Response(
 *         response="404",
 *         description="Permission Error",
 *     ),
 *     @OA\Parameter(
 *         name="vendors_id",
 *         in="query",
 *         description="The vendor to add it to",
 *         required="false",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="vendorPaperwork_id",
 *         in="query",
 *         description="The record to change, instead of adding one",
 *         required="false",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="vendorPaperwork_type",
 *         in="query",
 *         description="What it is",
 *         required="true",
 *         @OA\Schema(
 *             type="string",
 *             enum={"w9", "insurance", "contract", "other"}),
 *         ),
 *     @OA\Parameter(
 *         name="vendorPaperwork_label",
 *         in="query",
 *         description="What an other one is",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="vendorPaperwork_received",
 *         in="query",
 *         description="When it was received, as YYYY-MM-DD",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="vendorPaperwork_expires",
 *         in="query",
 *         description="The last day it is valid, as YYYY-MM-DD, if it expires",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="vendorPaperwork_notes",
 *         in="query",
 *         description="Notes",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 * )
 */
