<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/purchaseOrderEmails.php';
require_once __DIR__ . '/../../common/libs/Documents/storeGeneratedPdf.php';

if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:ISSUE")) die("404");

$purchaseOrder = purchaseOrderById($_POST['purchaseOrders_id'] ?? null);
if (!$purchaseOrder) die("404");

$unavailable = EmailHandler::unavailable();
if ($unavailable !== null) finish(false, ["code" => "EMAIL-UNAVAILABLE", "message" => $unavailable]);
if (purchaseOrderSendableAs($purchaseOrder) === null) finish(false, ["code" => "PARAM-ERROR", "message" => "Issue the purchase order, or mark it as Quote requested, before sending it"]);
if ((string) ($_POST['documents_id'] ?? "") !== (string) $purchaseOrder['documents_id']) finish(false, ["code" => "PARAM-ERROR", "message" => "The purchase order has been changed since you opened it. Reload the page and check it first"]);

$email = ["to" => purchaseOrderAddresses($_POST['to'] ?? null), "cc" => purchaseOrderAddresses($_POST['cc'] ?? null)];
foreach ($email as $addresses) if (is_string($addresses)) finish(false, ["code" => "PARAM-ERROR", "message" => $addresses]);
$email['cc'] = array_values(array_udiff($email['cc'], $email['to'], "strcasecmp")); //Some providers refuse an address that is in both
if (count($email['to']) == 0) finish(false, ["code" => "PARAM-ERROR", "message" => "Enter an email address to send it to"]);
if (count($email['to']) + count($email['cc']) > PURCHASE_ORDER_EMAIL_ADDRESSES) finish(false, ["code" => "PARAM-ERROR", "message" => "It can go to up to " . PURCHASE_ORDER_EMAIL_ADDRESSES . " addresses at once"]);
$email['subject'] = is_string($_POST['subject'] ?? null) ? trim(preg_replace('/[\x00-\x1F\x7F]+/', " ", $_POST['subject'])) : "";
$email['message'] = is_string($_POST['message'] ?? null) ? trim(str_replace("\r", "", $_POST['message'])) : "";
if ($email['subject'] === "" or $email['message'] === "") finish(false, ["code" => "PARAM-ERROR", "message" => "Enter a subject and a message"]);
if (mb_strlen($email['subject']) > 200) finish(false, ["code" => "PARAM-ERROR", "message" => "The subject is too long"]);
if (mb_strlen($email['message']) > 10000) finish(false, ["code" => "PARAM-ERROR", "message" => "The message is too long"]);

$fileId = null;
if (isset($_FILES['file'])) {
    //Made by the browser just now, as there was no PDF of it as it is
    $problem = purchaseOrderPdfProblem($_FILES['file']);
    if ($problem !== null) finish(false, ["code" => "PARAM-ERROR", "message" => $problem]);
    $pdf = file_get_contents($_FILES['file']['tmp_name']);
    if ($CONFIG['FILES_ENABLED'] === "Enabled" and $AUTH->data['instance']['instances_storageEnabled'] == 1) {
        $fileId = storeGeneratedPdf($_FILES['file'], "uploads/PURCHASE_ORDERS", "purchase-order", PURCHASE_ORDER_FILE_TYPE, $purchaseOrder['purchaseOrders_id'], $purchaseOrder['numberPrinted']);
        if (is_string($fileId)) finish(false, ["code" => null, "message" => $fileId]);
        DocumentNumbers::setFile($purchaseOrder, $fileId);
        $bCMS->auditLog("PDF", "purchaseOrders", "Generated " . $purchaseOrder['numberPrinted'], $AUTH->data['users_userid'], null, null, $purchaseOrder['purchaseOrders_id']);
    }
} else {
    $file = purchaseOrderStoredPdf($purchaseOrder);
    $pdf = $file ? FileStorage::forFile($file)->get(FileStorage::key($file)) : false;
    if (!$pdf or strlen($pdf) > PURCHASE_ORDER_PDF_BYTES) finish(false, ["code" => "PDF-NEEDED", "message" => "There is no PDF of the purchase order as it is now. Send one as file"]);
    $fileId = intval($file['s3files_id']);
}

$error = purchaseOrderSend($purchaseOrder, $email, $pdf, $fileId);
if ($error !== null) finish(false, ["code" => "EMAIL-FAILED", "message" => $error]);
finish(true);

/** @OA\Post(
 *     path="/purchaseOrders/send.php",
 *     summary="Email Purchase Order",
 *     description="Email a purchase order, with its PDF attached, once it has been issued or a quote has been requested. The stored PDF is sent if it is still right; otherwise this answers PDF-NEEDED, and the PDF that purchaseOrderPdf.php makes has to be sent as file.
Requires Instance Permission PURCHASE_ORDERS:ISSUE",
 *     operationId="sendPurchaseOrder",
 *     tags={"purchaseOrders"},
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
 *         description="Its current revision, which is refused if it has been revised since",
 *         required="true",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="to",
 *         in="query",
 *         description="Email addresses, separated by commas",
 *         required="true",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="cc",
 *         in="query",
 *         description="Email addresses, separated by commas",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="subject",
 *         in="query",
 *         description="Subject",
 *         required="true",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="message",
 *         in="query",
 *         description="Message, as plain text",
 *         required="true",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="file",
 *         in="files",
 *         description="The PDF, if there is no stored one. It is stored with the purchase order where files are kept",
 *         required="false",
 *         ),
 * )
 */
