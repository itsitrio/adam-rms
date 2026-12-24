<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/projectFinance.php';
require_once __DIR__ . '/../../common/libs/bCMS/purchaseOrderSources.php';
require_once __DIR__ . '/../../common/libs/reports/moneyInput.php';
if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:CREATE")) die("404");

$array = [];
foreach ($_POST['formData'] as $item) {
    $array[$item['name']] = $item['value'];
}
if (strlen($array['projects_id']) <1) finish(false, ["code" => "PARAM-ERROR", "message"=> "No data for action"]);
$array['payments_date'] = date("Y-m-d H:i:s", strtotime($array['payments_date']));
if (!$array['payments_quantity']) $array['payments_quantity'] = 1;
use Money\Currencies\ISOCurrencies;
use Money\Parser\DecimalMoneyParser;
$currencies = new ISOCurrencies();
$moneyParser = new DecimalMoneyParser($currencies);
if (($array['payments_type'] ?? null) == projectFinance::PROJECT_DISCOUNT_TYPE and trim($array['payments_amount'] ?? "") === "") $array['payments_amount'] = "0"; //A percentage has no amount
$array['payments_amount'] = $moneyParser->parse($array['payments_amount'], $AUTH->data['instance']['instances_config_currency'])->getAmount();
//What one unit costs the business, for sales, subrental and staff lines - optional, and never for payments received
if (isset($array['payments_cost']) and $array['payments_type'] != 1) {
    $array['payments_cost'] = moneyInputParse($array['payments_cost'], $AUTH->data['instance']['instances_config_currency']);
    if ($array['payments_cost'] === false) finish(false, ["code" => "PARAM-ERROR", "message" => "The cost must be an amount, like 250.00"]);
} else $array['payments_cost'] = null;
//Who supplies it, and whether it's kept off the client's documents and totals for now. Neither is for payments received
$isLine = isset(PURCHASE_SOURCE_PAYMENT_TYPES[$array['payments_type'] ?? ""]);
$array['vendors_id'] = $isLine ? purchaseSourceVendor($array['vendors_id'] ?? "", null) : null;
$array['payments_muted'] = $isLine ? purchaseSourceStartsMuted($array['payments_muted'] ?? null) : 0;
//A percentage off what the client is charged, for sales and subrental lines
$array['payments_discount'] = projectFinance::paymentDiscount($array['payments_discount'] ?? null, $array['payments_type'] ?? null);
if ($array['payments_discount'] === false) finish(false, ["code" => "PARAM-ERROR", "message" => PAYMENT_DISCOUNT_ERROR]);
//What one unit of a subrental line weighs
$array['payments_mass'] = projectFinance::paymentMassInput($array['payments_mass'] ?? null, $array['payments_type'] ?? null, $array['massUnit'] ?? null);
if ($array['payments_mass'] === false) finish(false, ["code" => "PARAM-ERROR", "message" => PAYMENT_MASS_ERROR]);
unset($array['massUnit']);
//A discount on the whole project is an amount or a percentage of its total, and is never more than one of anything or muted
if (($array['payments_type'] ?? null) == projectFinance::PROJECT_DISCOUNT_TYPE) {
    if (($array['payments_amount'] > 0) == ($array['payments_discount'] !== null)) finish(false, ["code" => "PARAM-ERROR", "message" => PROJECT_DISCOUNT_ERROR]);
    $array = array_replace($array, ["payments_quantity" => 1, "payments_cost" => null]);
}



$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("projects.projects_id", $array['projects_id']);
$project = $DBLIB->getone("projects", ["projects_id"]);
if (!$project) finish(false);
projectTypeRefuse($project['projects_id'], PROJECT_TYPE_PAYMENTS[$array['payments_type'] ?? 0] ?? "finance");
//The invoice a payment received is for, if it is for one
$array['documents_id'] = $array['payments_type'] == 1 ? invoiceForPayment($array['documents_id'] ?? null, (int) $project['projects_id']) : null;
if ($array['documents_id'] === false) finish(false, ["code" => "PARAM-ERROR", "message" => "That invoice isn't one of this project's, or is void"]);
$projectFinanceCacher = new projectFinanceCacher($project['projects_id']);

if (!projectPaymentInsert($array, $projectFinanceCacher)) finish(false);

if ($projectFinanceCacher->save()) finish(true);
else finish(false,["message"=>"Finance Cacher Save failed"]);

/** @OA\Post(
 *     path="/projects/newPayment.php", 
 *     summary="New Payment", 
 *     description="Create a new project payment, sales, subrental or staff line, or a discount on the whole project (payments_type 5: either payments_amount or payments_discount, a percentage of the project's total, with payments_comment as what documents call it). payments_mass is what one unit of a subrental line weighs (send massUnit=lb if it is in pounds, otherwise it is kg)  
Requires Instance Permission PROJECTS:PROJECT_PAYMENTS:CREATE
", 
 *     operationId="newPayment", 
 *     tags={"projects"}, 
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
 *             ),
 *         ),
 *     ), 
 *     @OA\Response(
 *         response="404", 
 *         description="Permission Error",
 *     ), 
 *     @OA\Parameter(
 *         name="formData",
 *         in="query",
 *         description="Form Data",
 *         required="true", 
 *         @OA\Schema(
 *             type="object", 
 *             @OA\Property(
 *                 property="projects_id", 
 *                 type="number", 
 *                 description="Project ID",
 *             ),
 *             @OA\Property(
 *                 property="payments_quantity", 
 *                 type="number", 
 *                 description="Payment Quantity",
 *             ),
 *             @OA\Property(
 *                 property="payments_amount", 
 *                 type="string", 
 *                 description="Payment Amount",
 *             ),
 *             @OA\Property(
 *                 property="payments_discount", 
 *                 type="string", 
 *                 description="For a sales item or subrental, a percentage from 0 to 100 off what the client is charged",
 *             ),
 *             @OA\Property(
 *                 property="payments_type", 
 *                 type="string", 
 *                 description="Payment Type",
 *             ),
 *             @OA\Property(
 *                 property="documents_id", 
 *                 type="number", 
 *                 description="For a payment received, the invoice it is for. Leave out for the project as a whole",
 *             ),
 *             @OA\Property(
 *                 property="projectsPayments_notes", 
 *                 type="string", 
 *                 description="Payment Notes",
 *             ),
 *         ),
 *     ), 
 * )
 */