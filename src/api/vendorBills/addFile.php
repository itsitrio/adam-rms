<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/vendorBills.php';

if (!$AUTH->instancePermissionCheck("VENDOR_BILLS:EDIT")) die("404");
$bill = vendorBillById($_POST['vendorBills_id'] ?? null);
if (!$bill) die("404");

$upload = purchaseOrderFileFromPost();
if (!$upload) finish(false, ["code" => "PARAM-ERROR", "message" => "Choose a file"]);
if (!purchaseOrderStoreFile($upload, VENDOR_BILL_FILE_TYPE, $bill['vendorBills_id'], "Bill " . $bill['vendorBills_number'])) finish(false, ["code" => "UPLOAD-FAIL", "message" => "The file couldn't be stored"]);
vendorBillLog($bill['vendorBills_id'], "ADD-FILE", "Added a file");
finish(true);

/** @OA\Post(
 *     path="/vendorBills/addFile.php",
 *     summary="Add a File to a Vendor Bill",
 *     description="Send the file as multipart/form-data in the field file: a PDF, a picture or a Word document
Requires Instance Permission VENDOR_BILLS:EDIT",
 *     operationId="addVendorBillFile",
 *     tags={"vendorBills"},
 *     @OA\Response(
 *         response="200",
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
 *         ),
 *     ),
 *     @OA\Response(response="404", description="Permission Error"),
 *     @OA\Parameter(name="vendorBills_id", in="query", description="The bill", required="true", @OA\Schema(type="number")),
 * )
 */
