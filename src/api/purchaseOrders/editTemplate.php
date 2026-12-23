<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/purchaseOrderTemplates.php';

if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:EDIT")) die("404");

$template = purchaseOrderTemplateById($_POST['purchaseOrderTemplates_id'] ?? null);
if (!$template) die("404");

$name = purchaseOrderTemplateName($_POST['name'] ?? null, $template['purchaseOrderTemplates_id']);
if (is_array($name)) finish(false, ["code" => "PARAM-ERROR", "message" => $name['error']]);
$DBLIB->where("purchaseOrderTemplates_id", $template['purchaseOrderTemplates_id']);
if (!$DBLIB->update("purchaseOrderTemplates", ["purchaseOrderTemplates_name" => $name])) finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not rename the template"]);
$bCMS->auditLog("EDIT", "purchaseOrderTemplates", "Renamed " . $template['purchaseOrderTemplates_name'] . " to " . $name, $AUTH->data['users_userid'], null, null, $template['purchaseOrderTemplates_id']);
finish(true);

/** @OA\Post(
 *     path="/purchaseOrders/editTemplate.php",
 *     summary="Rename Purchase Order Template",
 *     description="Rename a purchase order template
Requires Instance Permission PURCHASE_ORDERS:EDIT",
 *     operationId="editPurchaseOrderTemplate",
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
 *     @OA\Parameter(
 *         name="name",
 *         in="query",
 *         description="Its new name",
 *         required="true",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 * )
 */
