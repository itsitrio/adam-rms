<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/purchaseOrders.php';

if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:DELETE")) die("404");

$purchaseOrder = purchaseOrderById($_POST['purchaseOrders_id'] ?? null);
if (!$purchaseOrder) die("404");

$error = purchaseOrderDelete($purchaseOrder['purchaseOrders_id']);
if ($error !== null) finish(false, ["code" => "PARAM-ERROR", "message" => $error]);
finish(true);

/** @OA\Post(
 *     path="/purchaseOrders/delete.php",
 *     summary="Delete Purchase Order",
 *     description="Delete a purchase order that was never issued, or has been cancelled
Requires Instance Permission PURCHASE_ORDERS:DELETE",
 *     operationId="deletePurchaseOrder",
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
 * )
 */
