<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/purchaseOrders.php';

if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:CREATE") or !$AUTH->instancePermissionCheck("PROJECTS:VIEW")) die("404");

$sources = purchaseOrderSourcesFromPost();
if (!isset($_POST['projects_id']) or !is_scalar($_POST['projects_id']) or !ctype_digit((string) $_POST['projects_id'])) finish(false, ["code" => "PARAM-ERROR", "message" => "Project not found"]);
$projectId = intval($_POST['projects_id']);
//The purchase order says what the lines cost, so it takes seeing that. This is also what checks the project is the business's
if (!purchaseOrderCostAccess($projectId)['seeCost']) finish(false, ["code" => "AUTH-ERROR", "message" => "You can't see what this project's lines cost"]);
projectTypeRefuse($projectId, "purchasing");
if (array_filter($sources, fn($source) => str_starts_with($source, "crew:")) and !$AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:VIEW")) finish(false, ["code" => "AUTH-ERROR", "message" => "You can't see this project's crew"]);
$type = $_POST['type'] ?? "goods";
if (!in_array($type, ["service", "goods"], true)) finish(false, ["code" => "PARAM-ERROR", "message" => "Choose whether the lines are for a service or goods"]);

if (isset($_POST['quoteFrom'])) {
    $payees = is_string($_POST['quoteFrom']) ? json_decode($_POST['quoteFrom'], true) : $_POST['quoteFrom'];
    if (!is_array($payees) or count($payees) == 0 or count($payees) > 20) finish(false, ["code" => "PARAM-ERROR", "message" => "Choose up to 20 vendors to ask for a quote"]);
    $made = purchaseOrderRequestQuotes($projectId, $sources, array_map("purchaseOrderPayeeFromInput", array_values(array_unique($payees, SORT_REGULAR))), $type);
} else $made = purchaseOrderCreateFromSources($projectId, $sources, $type, ($_POST['payee'] ?? "") === "" ? null : purchaseOrderPayeeFromInput($_POST['payee']));

if (is_string($made)) finish(false, ["code" => "PARAM-ERROR", "message" => $made]);
finish(true, null, ["purchaseOrders" => array_map(function ($id) {
    $purchaseOrder = purchaseOrderById($id);
    return ["purchaseOrders_id" => $id, "number" => $purchaseOrder['number'], "payee" => $purchaseOrder['purchaseOrders_payeeName'], "type" => $purchaseOrder['type']['name']];
}, $made)]);

/** @OA\Post(
 *     path="/purchaseOrders/createFromLines.php",
 *     summary="Create Purchase Orders From Project Lines",
 *     description="Make draft purchase orders from a project's crew and finance lines: one for each vendor or person and type. Or, with quoteFrom, ask several vendors to quote for the same lines.
Requires Instance Permissions PURCHASE_ORDERS:CREATE, PROJECTS:VIEW, PROJECTS:PROJECT_PAYMENTS:VIEW and FINANCE:PAYMENTS_LEDGER:VIEW, and PROJECTS:PROJECT_CREW:VIEW for crew",
 *     operationId="createPurchaseOrdersFromLines",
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
 *                     @OA\Property(property="purchaseOrders", type="array", description="Those made: purchaseOrders_id, number, payee and type of each", @OA\Items(type="object")),
 *                 ),
 *             ),
 *         ),
 *     ),
 *     @OA\Response(
 *         response="404",
 *         description="Permission Error",
 *     ),
 *     @OA\Parameter(
 *         name="projects_id",
 *         in="query",
 *         description="The project's ID",
 *         required="true",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="sources",
 *         in="query",
 *         description="A JSON list of project lines: crew:ID for a crew assignment and payment:ID for a sales, subrental or staff line. All on this project",
 *         required="true",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="type",
 *         in="query",
 *         description="service or goods, for sales and staff lines. Crew are always on a labor purchase order and subrentals on a subrental one",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="payee",
 *         in="query",
 *         description="Who the lines that don't say who supplies them are for: vendor:ID, or a name",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="quoteFrom",
 *         in="query",
 *         description="A JSON list of who to ask for a quote, each vendor:ID or a name",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 * )
 */
