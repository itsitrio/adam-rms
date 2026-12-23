<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/vendorBills.php';

if (!$AUTH->instancePermissionCheck("VENDOR_BILLS:EDIT")) die("404");
$bill = vendorBillById($_POST['vendorBills_id'] ?? null);
if (!$bill or !is_scalar($_POST['s3files_id'] ?? null)) die("404");
if ($bill['vendorBills_status'] == "void") finish(false, ["code" => "PARAM-ERROR", "message" => "This bill is void, so it can't be changed"]);

$file = array_values(array_filter($bCMS->s3List(VENDOR_BILL_FILE_TYPE, $bill['vendorBills_id']), fn($file) => (string) $file['s3files_id'] === (string) $_POST['s3files_id']))[0] ?? null;
if (!$file) die("404");
vendorPaperworkDeleteFile($file['s3files_id']);
vendorBillLog($bill['vendorBills_id'], "DELETE-FILE", "Deleted a file");
finish(true);

/** @OA\Post(
 *     path="/vendorBills/deleteFile.php",
 *     summary="Delete a File from a Vendor Bill",
 *     description="Delete one of a bill's files
Requires Instance Permission VENDOR_BILLS:EDIT",
 *     operationId="deleteVendorBillFile",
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
 *     @OA\Parameter(name="s3files_id", in="query", description="The file", required="true", @OA\Schema(type="number")),
 * )
 */
