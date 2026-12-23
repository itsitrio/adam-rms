<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/purchaseOrderTemplates.php';

if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:EDIT")) die("404");

$template = purchaseOrderTemplateById($_POST['purchaseOrderTemplates_id'] ?? null);
if (!$template) die("404");

$DBLIB->where("purchaseOrderTemplates_id", $template['purchaseOrderTemplates_id']);
if (!$DBLIB->update("purchaseOrderTemplates", ["purchaseOrderTemplates_deleted" => 1])) finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not delete the template"]);
$bCMS->auditLog("DELETE", "purchaseOrderTemplates", "Deleted " . $template['purchaseOrderTemplates_name'], $AUTH->data['users_userid'], null, null, $template['purchaseOrderTemplates_id']);
finish(true);

/** @OA\Post(
 *     path="/purchaseOrders/deleteTemplate.php",
 *     summary="Delete Purchase Order Template",
 *     description="Delete a purchase order template. The purchase orders made from it stay
Requires Instance Permission PURCHASE_ORDERS:EDIT",
 *     operationId="deletePurchaseOrderTemplate",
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
 *         name="purchaseOrderTemplates_id",
 *         in="query",
 *         description="The template's ID",
 *         required="true",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 * )
 */
