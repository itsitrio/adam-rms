<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/purchaseOrderTemplates.php';

if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:VIEW") or !$AUTH->instancePermissionCheck("PURCHASE_ORDERS:CREATE")) die("404");

$purchaseOrder = purchaseOrderById($_POST['purchaseOrders_id'] ?? null);
if (!$purchaseOrder) die("404");

$name = purchaseOrderTemplateName($_POST['name'] ?? null);
if (is_array($name)) finish(false, ["code" => "PARAM-ERROR", "message" => $name['error']]);
finish(true, null, ["purchaseOrderTemplates_id" => purchaseOrderTemplateSave($purchaseOrder, $name, in_array($_POST['keepPayee'] ?? "", ["1", "true"], true))]);

/** @OA\Post(
 *     path="/purchaseOrders/newTemplate.php",
 *     summary="Save Purchase Order as Template",
 *     description="Save what a purchase order says as a template to start new ones from. Its dates, project, internal notes, receipts and bills aren't kept
Requires Instance Permissions PURCHASE_ORDERS:VIEW and PURCHASE_ORDERS:CREATE",
 *     operationId="newPurchaseOrderTemplate",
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
 *                     @OA\Property(property="purchaseOrderTemplates_id", type="integer", description="The template's ID"),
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
 *         name="name",
 *         in="query",
 *         description="What to call the template, up to 200 characters. No other template can have the same name",
 *         required="true",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="keepPayee",
 *         in="query",
 *         description="Whether to keep who it is for. If not, that is chosen for each new purchase order",
 *         required="false",
 *         @OA\Schema(
 *             type="boolean"),
 *         ),
 * )
 */
