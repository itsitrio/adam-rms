<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/purchaseOrders.php';

if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:EDIT")) die("404");

$purchaseOrder = purchaseOrderById($_POST['purchaseOrders_id'] ?? null);
if (!$purchaseOrder) die("404");

$sources = isset($_POST['sources']) ? purchaseOrderSourcesFromPost() : null;
$quotes = array_keys(purchaseOrderLinesBySource(purchaseOrderLines($purchaseOrder['purchaseOrders_id']), false));
if ($sources !== null) $quotes = array_intersect($quotes, $sources);
//It changes what the project's lines cost
if ($quotes and !purchaseOrderCostAccess(intval($purchaseOrder['projects_id']))['setCost']) finish(false, ["code" => "AUTH-ERROR", "message" => "You can't change what this project's lines cost"]);
if (array_filter($quotes, fn($source) => str_starts_with($source, "crew:")) and !$AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "You can't change this project's crew"]);

$result = purchaseOrderChooseQuote($purchaseOrder['purchaseOrders_id'], $sources, ($_POST['cancelOthers'] ?? "") === "1");
if (is_string($result)) finish(false, ["code" => "PARAM-ERROR", "message" => $result]);
finish(true, null, $result);

/** @OA\Post(
 *     path="/purchaseOrders/chooseQuote.php",
 *     summary="Choose Quote",
 *     description="Choose a vendor's quote for the project's lines. What they quoted and who they are is copied to the lines, and the other quotes stay as alternatives, or are cancelled with cancelOthers. It can be called again to cancel them later.
Requires Instance Permissions PURCHASE_ORDERS:EDIT, PROJECTS:PROJECT_PAYMENTS:CREATE and FINANCE:PAYMENTS_LEDGER:VIEW, and PROJECTS:PROJECT_CREW:EDIT for crew",
 *     operationId="choosePurchaseOrderQuote",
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
 *                     @OA\Property(property="chosen", type="integer", description="How many lines it was chosen for"),
 *                     @OA\Property(property="cancelled", type="array", description="Numbers of the purchase orders that were cancelled", @OA\Items(type="string")),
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
 *         description="The ID of the purchase order with the quote",
 *         required="true",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="sources",
 *         in="query",
 *         description="A JSON list of the project lines to choose it for, as in createFromLines.php. All of its quotes if it isn't sent",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="cancelOthers",
 *         in="query",
 *         description="1 to cancel the purchase orders that are now only alternative quotes",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 * )
 */
