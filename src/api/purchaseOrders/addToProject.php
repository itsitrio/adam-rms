<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/purchaseOrderToProject.php';

if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:EDIT")) die("404");

$purchaseOrder = purchaseOrderById($_POST['purchaseOrders_id'] ?? null);
if (!$purchaseOrder) die("404");
$refused = purchaseOrderToProjectRefuse($purchaseOrder);
if ($refused !== null) finish(false, ["code" => "AUTH-ERROR", "message" => $refused]);

$invalid = function ($message) { finish(false, ["code" => "PARAM-ERROR", "message" => $message]); };
$kind = $_POST['type'] ?? null;
if (!is_string($kind) or !isset(PURCHASE_LINE_KINDS[$kind])) $invalid("Choose what to add the lines as");
projectTypeRefuse($purchaseOrder['projects_id'], "purchasing");
projectTypeRefuse($purchaseOrder['projects_id'], PROJECT_TYPE_PAYMENTS[PURCHASE_LINE_KINDS[$kind]['type']]);

$heading = null;
if (($_POST['projectsQuoteSections_id'] ?? "") !== "") {
    if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:QUOTE_SECTIONS_AND_LINES")) finish(false, ["code" => "AUTH-ERROR", "message" => "You can't put lines under the headings of this project's quote"]);
    if (!is_scalar($_POST['projectsQuoteSections_id']) or !ctype_digit((string) $_POST['projectsQuoteSections_id'])) $invalid("Heading not found");
    $heading = intval($_POST['projectsQuoteSections_id']);
}

$lines = is_string($_POST['lines'] ?? null) ? json_decode($_POST['lines'], true) : ($_POST['lines'] ?? null);
if (!is_array($lines) or count($lines) == 0) $invalid("Choose at least one line");
if (count($lines) > PURCHASE_ORDER_LINE_LIMIT) $invalid("Those lines aren't valid");
$wanted = [];
foreach ($lines as $line) {
    if (!is_array($line) or !is_scalar($line['id'] ?? null) or !ctype_digit((string) $line['id']) or isset($wanted[intval($line['id'])])) $invalid("Those lines aren't valid");
    $price = moneyInputParse($line['price'] ?? null, $AUTH->data['instance']['instances_config_currency']);
    if ($price === false) $invalid("The price must be an amount, like 250.00");
    $markup = crewDecimalParse($line['markup'] ?? null, 10000);
    if ($markup === false) $invalid("The markup must be a percentage between 0 and 10,000");
    if ($price !== null and $markup !== null) $invalid("Enter a price or a markup, not both");
    $wanted[intval($line['id'])] = ["price" => $price === null ? null : intval($price), "markup" => $markup];
}

$added = purchaseOrderAddToProject($purchaseOrder['purchaseOrders_id'], $kind, $wanted, $heading);
if (is_string($added)) $invalid($added);
finish(true, null, ["payments" => $added]);

/** @OA\Post(
 *     path="/purchaseOrders/addToProject.php",
 *     summary="Add a Purchase Order's Lines to Its Project",
 *     description="Make a finance line on the purchase order's project for lines that were typed onto the purchase order, at what they cost, and link them to it: from then on the purchase order's lines follow the project's, as if it had been made from them. All of the lines are added or none
Requires Instance Permissions PURCHASE_ORDERS:EDIT (and PURCHASE_ORDERS:ISSUE once it has been issued), PROJECTS:VIEW, PROJECTS:PROJECT_PAYMENTS:VIEW, PROJECTS:PROJECT_PAYMENTS:CREATE and FINANCE:PAYMENTS_LEDGER:VIEW, and PROJECTS:PROJECT_ASSETS:EDIT:QUOTE_SECTIONS_AND_LINES to choose a heading
",
 *     operationId="addPurchaseOrderLinesToProject",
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
 *                     description="payments: the ID of the project's line made for each line of the purchase order, by its ID",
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
 *         description="Purchase order ID",
 *         required="true",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="type",
 *         in="query",
 *         description="What to add them as: subrental, sale or labor (a staff line)",
 *         required="true",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="lines",
 *         in="query",
 *         description="A JSON list of {id, price, markup}: the line's ID, and either what the client pays for one or a percentage to add to its cost. Without either, the client pays nothing for it",
 *         required="true",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="projectsQuoteSections_id",
 *         in="query",
 *         description="A quote heading of the project to print them under",
 *         required="false",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 * )
 */
