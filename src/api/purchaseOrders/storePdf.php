<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/purchaseOrders.php';
require_once __DIR__ . '/../../common/libs/Documents/storeGeneratedPdf.php';

if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:EDIT") or $CONFIG['FILES_ENABLED'] !== "Enabled" or $AUTH->data['instance']['instances_storageEnabled'] != 1) die("404");

$purchaseOrder = purchaseOrderById($_POST['purchaseOrders_id'] ?? null);
if (!$purchaseOrder) die("404");

//The revision the PDF was made from, which may not be the current one if it has been changed since
$documentId = $_POST['documents_id'] ?? null;
$document = null;
foreach (purchaseOrderRevisions($purchaseOrder['purchaseOrders_id']) as $revision) if ((string) $revision['documents_id'] === (string) $documentId) $document = $revision;
if (!$document) finish(false, ["code" => "PARAM-ERROR", "message" => "Revision not found. Generate the document again"]);
if (!isset($_FILES['file']) or $_FILES['file']['error'] !== UPLOAD_ERR_OK) finish(false, ["code" => null, "message" => "HTTP Upload Error"]);

$id = storeGeneratedPdf($_FILES['file'], "uploads/PURCHASE_ORDERS", "purchase-order", PURCHASE_ORDER_FILE_TYPE, $purchaseOrder['purchaseOrders_id'], $document['numberPrinted']);
if (is_string($id)) finish(false, ["code" => null, "message" => $id]);
DocumentNumbers::setFile($document, $id);
$bCMS->auditLog("PDF", "purchaseOrders", "Generated " . $document['numberPrinted'], $AUTH->data['users_userid'], null, null, $purchaseOrder['purchaseOrders_id']);
finish(true, null, ["id" => $id, "url" => $CONFIG['ROOTURL'] . '/api/file/?r=true&f=' . $id]);

/** @OA\Post(
 *     path="/purchaseOrders/storePdf.php",
 *     summary="Store Purchase Order PDF",
 *     description="Store the PDF that purchaseOrderPdf.php made in the browser with the purchase order
Requires Instance Permission PURCHASE_ORDERS:EDIT",
 *     operationId="storePurchaseOrderPdf",
 *     tags={"purchaseOrders"},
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
 *                 @OA\Property(
 *                     property="response",
 *                     type="object",
 *                     @OA\Property(property="id", type="integer", description="The stored file's ID"),
 *                     @OA\Property(property="url", type="string", description="Where to download it"),
 *                 ),
 *             ),
 *         ),
 *     ),
 *     @OA\Response(
 *         response="404",
 *         description="Permission Error",
 *     ),
 *     @OA\Parameter(
 *         name="purchaseOrders_id",
 *         in="query",
 *         description="The purchase order's ID",
 *         required="true",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="documents_id",
 *         in="query",
 *         description="The revision it was made from",
 *         required="true",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="file",
 *         in="files",
 *         description="The PDF",
 *         required="true",
 *         ),
 * )
 */
