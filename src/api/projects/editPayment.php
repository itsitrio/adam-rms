<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/projectFinance.php';
require_once __DIR__ . '/../../common/libs/bCMS/crewPricing.php';
require_once __DIR__ . '/../../common/libs/bCMS/purchaseOrderSources.php';
use Money\Currency;
use Money\Currencies\ISOCurrencies;
use Money\Parser\DecimalMoneyParser;

//Edit a line on a project's finance tab - a payment received, sales item, subrental or staff cost. Its type can't be changed
if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:CREATE")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
if (!isset($_POST['formData']) or !is_array($_POST['formData'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);

$array = [];
foreach ($_POST['formData'] as $item) {
    if (!is_array($item) or !isset($item['name']) or !is_string($item['name'])) continue;
    $array[$item['name']] = is_string($item['value'] ?? null) ? $item['value'] : "";
}
if (!isset($array['payments_id'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);

$DBLIB->join("projects", "payments.projects_id=projects.projects_id", "LEFT");
$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("payments.payments_deleted", 0);
$DBLIB->where("payments.payments_id", intval($array['payments_id']));
$payment = $DBLIB->getOne("payments", ["payments.payments_id", "payments.projects_id", "payments.payments_type", "payments.payments_amount", "payments.payments_discount", "payments.payments_quantity", "payments.payments_muted", "payments.payments_mass", "payments.vendors_id", "payments.payments_supplier", "payments.documents_id"]);
if (!$payment) finish(false, ["code" => "PARAM-ERROR", "message" => "Could not find the line"]);
crewRefuseOwnedPayment($payment['payments_id']);
projectTypeRefuse($payment['projects_id'], PROJECT_TYPE_PAYMENTS[$payment['payments_type']] ?? "finance");

$moneyParser = new DecimalMoneyParser(new ISOCurrencies());
$currency = $AUTH->data['instance']['instances_config_currency'];
$update = [];

if ($payment['payments_type'] == projectFinance::PROJECT_DISCOUNT_TYPE and trim($array['payments_amount'] ?? "") === "") $array['payments_amount'] = "0"; //A percentage has no amount
if (!isset($array['payments_amount']) or !preg_match('/^\d+(\.\d+)?$/', trim($array['payments_amount']))) finish(false, ["code" => "PARAM-ERROR", "message" => "The amount must be a number"]);
$update['payments_amount'] = $moneyParser->parse(trim($array['payments_amount']), $currency)->getAmount();
$update['payments_comment'] = $array['payments_comment'] ?? "";
if (isset($array['payments_discount'])) {
    $update['payments_discount'] = projectFinance::paymentDiscount($array['payments_discount'], $payment['payments_type']);
    if ($update['payments_discount'] === false) finish(false, ["code" => "PARAM-ERROR", "message" => PAYMENT_DISCOUNT_ERROR]);
}

if (isset($array['payments_mass'])) {
    //What one unit of a subrental line weighs
    $update['payments_mass'] = projectFinance::paymentMassInput($array['payments_mass'], $payment['payments_type'], $array['massUnit'] ?? null);
    if ($update['payments_mass'] === false) finish(false, ["code" => "PARAM-ERROR", "message" => PAYMENT_MASS_ERROR]);
}

if ($payment['payments_type'] == projectFinance::PROJECT_DISCOUNT_TYPE) {
    //A discount on the whole project: an amount, or a percentage of its total
    if (!array_key_exists('payments_discount', $update)) $update['payments_discount'] = null;
    if (($update['payments_amount'] > 0) == ($update['payments_discount'] !== null)) finish(false, ["code" => "PARAM-ERROR", "message" => PROJECT_DISCOUNT_ERROR]);
    if (isset($array['payments_date']) and strtotime($array['payments_date']) !== false) $update['payments_date'] = date("Y-m-d H:i:s", strtotime($array['payments_date']));
    $update['payments_quantity'] = 1;
} elseif ($payment['payments_type'] == 1) {
    //A payment received
    if (isset($array['payments_date']) and strtotime($array['payments_date']) !== false) $update['payments_date'] = date("Y-m-d H:i:s", strtotime($array['payments_date']));
    if (isset($array['payments_reference'])) $update['payments_reference'] = $array['payments_reference'];
    if (isset($array['payments_method'])) $update['payments_method'] = $array['payments_method'];
    //Which invoice it is for, or none
    if (array_key_exists('documents_id', $array)) {
        $update['documents_id'] = invoiceForPayment($array['documents_id'], (int) $payment['projects_id'], $payment['documents_id']);
        if ($update['documents_id'] === false) finish(false, ["code" => "PARAM-ERROR", "message" => "That invoice isn't one of this project's, or is void"]);
    }
    $update['payments_quantity'] = 1;
} else {
    //A sales item, subrental or staff cost
    $quantity = trim($array['payments_quantity'] ?? "");
    if ($quantity === "") $quantity = "1";
    if (!ctype_digit($quantity)) finish(false, ["code" => "PARAM-ERROR", "message" => "The quantity must be a whole number"]);
    $update['payments_quantity'] = intval($quantity);
    if (isset($array['payments_supplier'])) $update['payments_supplier'] = $array['payments_supplier'];
    if (isset($array['vendors_id'])) $update['vendors_id'] = purchaseSourceVendor($array['vendors_id'], $payment['vendors_id'], "payment:" . $payment['payments_id']);
    //A purchase order made out to the supplier's name is for them until it's changed there
    if ($payment['vendors_id'] === null and isset($update['payments_supplier']) and trim($update['payments_supplier']) !== trim((string) $payment['payments_supplier'])) {
        $purchaseOrder = purchaseOrderOfSource("payment:" . $payment['payments_id']);
        if ($purchaseOrder and !$purchaseOrder['vendors_id']) finish(false, ["code" => "ON-PURCHASE-ORDER", "message" => "This line is on " . $purchaseOrder['number'] . " for " . $purchaseOrder['purchaseOrders_payeeName'] . ". To change its supplier, change who the purchase order is for"]);
    }
    //What one unit costs the business - only changed by someone who can see it
    if (isset($array['payments_cost']) and $AUTH->instancePermissionCheck("FINANCE:PAYMENTS_LEDGER:VIEW")) {
        $cost = trim($array['payments_cost']);
        if ($cost === "") $update['payments_cost'] = null;
        else {
            if (!preg_match('/^\d+(\.\d+)?$/', $cost)) finish(false, ["code" => "PARAM-ERROR", "message" => "The cost must be a number"]);
            $update['payments_cost'] = $moneyParser->parse($cost, $currency)->getAmount();
        }
    }
}

$projectFinanceCacher = new projectFinanceCacher($payment['projects_id']);

//The line, the running totals and any purchase order for it are saved together or not at all. Ending the request before then undoes it
$DBLIB->startTransaction();
$DBLIB->where("payments_id", $payment['payments_id']);
if (!$DBLIB->update("payments", $update)) finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not save the line"]);

//Take the old total off the project's running totals and put the new one on
$oldTotal = projectFinance::paymentPrice($payment, new Currency($currency));
$newTotal = projectFinance::paymentPrice(array_replace($payment, $update), new Currency($currency));
if (!$payment['payments_muted']) {
    $projectFinanceCacher->adjustPayment($payment['payments_type'], $oldTotal, true);
    $projectFinanceCacher->adjustPayment($payment['payments_type'], $newTotal, false);
    $projectFinanceCacher->adjust('projectsFinanceCache_mass', projectFinance::paymentMass(array_replace($payment, $update)) - projectFinance::paymentMass($payment), false);
}

$bCMS->auditLog("UPDATE", "payments", json_encode($update), $AUTH->data['users_userid'], null, $payment['projects_id'], $payment['payments_id']);

if (!$projectFinanceCacher->save()) finish(false, ["message" => "Finance Cacher Save failed"]);
purchaseOrderSourcesSync(["payment:" . $payment['payments_id']]);
$DBLIB->commit();
finish(true);

/** @OA\Post(
 *     path="/projects/editPayment.php",
 *     summary="Edit Payment",
 *     description="Edit a payment received, sales item, subrental, staff cost or discount on a project. A discount on the project (type 5) has either payments_amount or payments_discount, a percentage of the project's total. payments_mass is what one unit of a subrental line weighs (send massUnit=lb if it is in pounds, otherwise it is kg). Its type can't be changed.
Requires Instance Permission PROJECTS:PROJECT_PAYMENTS:CREATE (and FINANCE:PAYMENTS_LEDGER:VIEW to change our cost)
",
 *     operationId="editPayment",
 *     tags={"projects"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object",
 *         @OA\Property(property="result", type="boolean", description="Whether the request was successful"),
 *     ))),
 *     @OA\Parameter(name="formData", in="query", description="Form data: payments_id, payments_amount, payments_comment, and payments_quantity, payments_supplier and payments_cost for sales, subrental and staff lines, payments_discount (a percentage from 0 to 100 off what the client is charged, left as it is if it isn't sent) for sales and subrental lines, or payments_date, payments_reference, payments_method and documents_id (the invoice it is for, or empty for the project as a whole) for payments received", required="true", @OA\Schema(type="object")),
 * )
 */
