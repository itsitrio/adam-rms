<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/purchaseOrders.php';

if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:VIEW")) die("404");

$page = (isset($_POST['page']) and is_scalar($_POST['page'])) ? max(1, min(1000000, intval($_POST['page']))) : 1;
$list = purchaseOrdersList($_POST, $page);
finish(true, null, ["purchaseOrders" => $list['purchaseOrders'], "pagination" => ["page" => $page, "total" => $list['pages']]]);

/** @OA\Post(
 *     path="/purchaseOrders/list.php",
 *     summary="List Purchase Orders",
 *     description="The business's purchase orders with their totals, newest first, 20 to a page. Amounts are in minor units of the business's currency
Requires Instance Permission PURCHASE_ORDERS:VIEW",
 *     operationId="listPurchaseOrders",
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
 *                     @OA\Property(property="purchaseOrders", type="array", description="The purchase orders, each with a number, status, type and totals", @OA\Items(type="object")),
 *                     @OA\Property(property="pagination", type="object", description="The page, and the total number of pages"),
 *                 ),
 *             ),
 *         ),
 *     ),
 *     @OA\Response(
 *         response="404",
 *         description="Permission Error",
 *     ),
 *     @OA\Parameter(
 *         name="q",
 *         in="query",
 *         description="Part of the number, or of the name of who it is for or their contact",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="id",
 *         in="query",
 *         description="Only the one with this ID",
 *         required="false",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="status",
 *         in="query",
 *         description="Only those with this status",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="type",
 *         in="query",
 *         description="labor, subrental, service or goods",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="vendor",
 *         in="query",
 *         description="Only those for this vendor, by its ID",
 *         required="false",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="project",
 *         in="query",
 *         description="Only those for this project, by its ID",
 *         required="false",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="show",
 *         in="query",
 *         description="toReceive for those still waiting for something, toReturn for subrentals with gear to return, or overdue for those with gear that should be back",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="page",
 *         in="query",
 *         description="Which page",
 *         required="false",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 * )
 */
