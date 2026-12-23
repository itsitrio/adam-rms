<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/purchaseOrders.php';

if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:EDIT") and !$AUTH->instancePermissionCheck("PURCHASE_ORDERS:ISSUE")) die("404");

$purchaseOrder = purchaseOrderById($_POST['purchaseOrders_id'] ?? null);
if (!$purchaseOrder) die("404");

$status = $_POST['status'] ?? null;
if (!is_string($status) or !isset(PURCHASE_ORDER_STATUSES[$status])) finish(false, ["code" => "PARAM-ERROR", "message" => "Status not recognized"]);
if (!$AUTH->instancePermissionCheck(purchaseOrderStatusPermission($purchaseOrder, $status))) finish(false, ["code" => "AUTH-ERROR", "message" => "You don't have permission to change the purchase order to this status"]);
$note = is_string($_POST['note'] ?? null) ? mb_substr($_POST['note'], 0, 500) : "";

$error = purchaseOrderSourcesLocked(fn() => purchaseOrderSetStatus($purchaseOrder['purchaseOrders_id'], $status, $note)); //Reopening one takes its project lines back
if ($error !== null) finish(false, ["code" => "PARAM-ERROR", "message" => $error]);
finish(true);

/** @OA\Post(
 *     path="/purchaseOrders/status.php",
 *     summary="Change Purchase Order Status",
 *     description="Move a purchase order to another status, if it can go there from the one it has. A closed or cancelled one can only go back to the status it had before.
Requires Instance Permission PURCHASE_ORDERS:ISSUE to issue it, or to reopen one that had been issued, and PURCHASE_ORDERS:EDIT for anything else",
 *     operationId="changePurchaseOrderStatus",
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
 *         name="status",
 *         in="query",
 *         description="draft, quoteRequested, tentative, issued, confirmed, partReceived, received, closed or cancelled",
 *         required="true",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="note",
 *         in="query",
 *         description="Added to the purchase order's history",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 * )
 */
