<?php
require_once __DIR__ . '/projectFinance.php';
require_once __DIR__ . '/../reports/moneyInput.php';

use Money\Currencies\ISOCurrencies;
use Money\Currency;
use Money\Formatter\IntlMoneyFormatter;
use Money\Money;

/**
 * The times, cost and client price of a crew assignment. Amounts are for one rate unit (an hour, a day, or the whole job
 * for a flat rate, which always has a quantity of 1), in minor units of the business's currency.
 *
 * An assignment with a price owns a Staff line on the project's Finance tab (crewAssignments.payments_id), which is what
 * charges the client. crewPaymentSync() keeps the line and the project's running totals in step with the assignment.
 */
const CREW_RATE_UNITS = ["hour", "day", "flat"];
const CREW_PRICE_MODES = ["direct", "percent", "amount"];
//Anyone who can edit crew can change these, unless it would change what the client is charged
const CREW_TIME_FIELDS = ["crewAssignments_start", "crewAssignments_end", "crewAssignments_quantity", "crewAssignments_rateUnit"];
const CREW_PRICE_FIELDS = ["crewAssignments_price", "crewAssignments_priceMode"];
//A markup and a price together give the cost away, so the markup is as private as the cost
const CREW_COST_FIELDS = ["crewAssignments_cost", "crewAssignments_markupPercent", "crewAssignments_markupAmount"];
const CREW_AMOUNT_LIMIT = 100000000000; //Keeps an amount times a quantity or markup well inside a 64-bit integer

/** What the user can see and change of the crew's money, on a project whose type has finance switched on or not */
function crewMoneyAccess($financeEnabled)
{
    global $AUTH;
    $seePrice = ($financeEnabled and $AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:VIEW"));
    $setPrice = ($seePrice and $AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:CREATE"));
    $ledger = $AUTH->instancePermissionCheck("FINANCE:PAYMENTS_LEDGER:VIEW");
    return ["seePrice" => $seePrice, "setPrice" => $setPrice, "seeCost" => ($seePrice and $ledger), "setCost" => ($setPrice and $ledger)];
}

/** An assignment's row without the amounts the user can't see */
function crewHideMoney($assignment, $access)
{
    if (!$access['seePrice']) $assignment = array_diff_key($assignment, array_flip(CREW_PRICE_FIELDS));
    if (!$access['seeCost']) $assignment = array_diff_key($assignment, array_flip([...CREW_COST_FIELDS, "crewAssignments_priceMode"]));
    return $assignment;
}

/** An amount for one unit times the quantity ("7.50"), rounded to a whole minor unit. Null if there isn't an amount */
function crewLineTotal($amount, $quantity)
{
    if ($amount === null) return null;
    return intdiv(intval($amount) * intval(round(floatval($quantity ?? 1) * 100)) + 50, 100);
}

/** A percentage or quantity as typed, as a string with two decimal places. Null if nothing was typed, false if it isn't one */
function crewDecimalParse($value, $maximum)
{
    $decimal = moneyInputNormalise($value);
    if ($decimal === "") return null;
    if ($decimal === false or floatval($decimal) > $maximum) return false;
    return number_format(round(floatval($decimal), 2), 2, ".", "");
}

/**
 * Works out an assignment's columns from the fields someone sent. Only the fields sent are changed, though changing one
 * can change the price: a marked-up price follows its cost.
 *
 * $current is the assignment's row, or an empty array for a new one. Returns ["update" => columns to save] or ["error" => message].
 */
function crewPricingFromInput($input, $current, $access)
{
    global $AUTH;
    $currency = $AUTH->data['instance']['instances_config_currency'];
    $error = function ($message, $code = "PARAM-ERROR") { return ["error" => ["code" => $code, "message" => $message]]; };
    $columns = [...CREW_TIME_FIELDS, ...CREW_PRICE_FIELDS, ...CREW_COST_FIELDS];
    $input = array_intersect_key($input, array_flip($columns));
    foreach ($input as $value) if ($value !== null and !is_scalar($value)) return $error("Those crew details aren't valid");
    if (count($input) < 1) return ["update" => []];

    if (array_intersect_key($input, array_flip(CREW_PRICE_FIELDS)) and !$access['setPrice']) return $error("You can't set crew prices on this project", "AUTH-ERROR");
    if (array_intersect_key($input, array_flip(CREW_COST_FIELDS)) and !$access['setCost']) return $error("You can't set crew costs on this project", "AUTH-ERROR");

    $current = array_intersect_key($current, array_flip($columns)) + array_fill_keys($columns, null);
    foreach (["crewAssignments_cost", "crewAssignments_price", "crewAssignments_markupAmount"] as $field) if ($current[$field] !== null) $current[$field] = intval($current[$field]);
    $new = $current;

    foreach (["crewAssignments_start", "crewAssignments_end"] as $field) {
        if (!array_key_exists($field, $input)) continue;
        $typed = trim((string) $input[$field]);
        $time = $typed === "" ? null : strtotime($typed);
        if ($time === false or ($time !== null and ($time < strtotime("1971-01-01") or $time >= strtotime("2038-01-01")))) return $error("The start and end must be dates and times"); //The Staff line's date column ends in 2038
        $new[$field] = $time === null ? null : date("Y-m-d H:i:s", $time);
    }
    if ($new['crewAssignments_start'] !== null and $new['crewAssignments_end'] !== null and $new['crewAssignments_end'] < $new['crewAssignments_start']) return $error("The end can't be before the start");

    if (array_key_exists("crewAssignments_quantity", $input)) {
        $new['crewAssignments_quantity'] = crewDecimalParse($input['crewAssignments_quantity'], 99999);
        if ($new['crewAssignments_quantity'] === false or $new['crewAssignments_quantity'] === "0.00") return $error("The number of hours or days must be a number above 0, like 8 or 7.5");
    }
    if (array_key_exists("crewAssignments_rateUnit", $input)) {
        $new['crewAssignments_rateUnit'] = $input['crewAssignments_rateUnit'] == "" ? null : (string) $input['crewAssignments_rateUnit'];
        if ($new['crewAssignments_rateUnit'] !== null and !in_array($new['crewAssignments_rateUnit'], CREW_RATE_UNITS, true)) return $error("Crew are charged by the hour, by the day or at a flat rate");
    }

    foreach (["crewAssignments_cost" => "cost", "crewAssignments_price" => "price", "crewAssignments_markupAmount" => "markup"] as $field => $name) {
        if (!array_key_exists($field, $input)) continue;
        $amount = moneyInputParse($input[$field], $currency);
        if ($amount === false or strlen((string) $amount) > 12 or intval($amount) > CREW_AMOUNT_LIMIT) return $error("The " . $name . " must be an amount, like 250.00");
        $new[$field] = $amount === null ? null : intval($amount);
    }
    if (array_key_exists("crewAssignments_markupPercent", $input)) {
        $new['crewAssignments_markupPercent'] = crewDecimalParse($input['crewAssignments_markupPercent'], 10000);
        if ($new['crewAssignments_markupPercent'] === false) return $error("The markup must be a percentage between 0 and 10,000");
    }

    //How the price is set: as asked, or from what was sent, or as it was
    if (!empty($input['crewAssignments_priceMode'])) {
        if (!in_array($input['crewAssignments_priceMode'], CREW_PRICE_MODES, true)) return $error("A crew price is set directly, or as a percentage or an amount over the cost");
        if ($input['crewAssignments_priceMode'] != "direct" and !$access['setCost']) return $error("You can't set crew costs on this project", "AUTH-ERROR");
        $new['crewAssignments_priceMode'] = $input['crewAssignments_priceMode'];
        //Someone who can't see the markup saves the price as they found it: it stays marked up
        if (!$access['seeCost'] and $new['crewAssignments_price'] === $current['crewAssignments_price'] and $current['crewAssignments_priceMode'] !== null) $new['crewAssignments_priceMode'] = $current['crewAssignments_priceMode'];
    } elseif (array_key_exists("crewAssignments_price", $input)) {
        if ($new['crewAssignments_price'] !== $current['crewAssignments_price'] or $new['crewAssignments_priceMode'] === null) $new['crewAssignments_priceMode'] = "direct";
    } elseif (array_key_exists("crewAssignments_markupPercent", $input)) $new['crewAssignments_priceMode'] = "percent";
    elseif (array_key_exists("crewAssignments_markupAmount", $input)) $new['crewAssignments_priceMode'] = "amount";

    if ($new['crewAssignments_priceMode'] != "percent") $new['crewAssignments_markupPercent'] = null;
    if ($new['crewAssignments_priceMode'] != "amount") $new['crewAssignments_markupAmount'] = null;
    //A markup needs both a cost and a markup to make a price: without either, there isn't one
    if ($new['crewAssignments_priceMode'] == "percent") {
        if ($new['crewAssignments_cost'] === null or $new['crewAssignments_markupPercent'] === null) $new['crewAssignments_price'] = null;
        else $new['crewAssignments_price'] = intdiv(intval($new['crewAssignments_cost']) * (10000 + intval(round(floatval($new['crewAssignments_markupPercent']) * 100))) + 5000, 10000);
    } elseif ($new['crewAssignments_priceMode'] == "amount") {
        if ($new['crewAssignments_cost'] === null or $new['crewAssignments_markupAmount'] === null) $new['crewAssignments_price'] = null;
        else $new['crewAssignments_price'] = intval($new['crewAssignments_cost']) + intval($new['crewAssignments_markupAmount']);
    }
    if ($new['crewAssignments_price'] === null) {
        $new['crewAssignments_priceMode'] = null;
        $new['crewAssignments_markupPercent'] = null;
        $new['crewAssignments_markupAmount'] = null;
    } elseif ($new['crewAssignments_price'] > CREW_AMOUNT_LIMIT) return $error("The price is too high");

    //What the rate is for
    $hasMoney = ($new['crewAssignments_price'] !== null or $new['crewAssignments_cost'] !== null);
    if ($new['crewAssignments_rateUnit'] === null and ($hasMoney or $new['crewAssignments_quantity'] !== null)) $new['crewAssignments_rateUnit'] = $new['crewAssignments_quantity'] === null ? "flat" : "hour";
    if ($new['crewAssignments_rateUnit'] == "flat") $new['crewAssignments_quantity'] = "1.00";
    elseif ($new['crewAssignments_rateUnit'] !== null and $new['crewAssignments_quantity'] === null) {
        if ($hasMoney) return $error("Enter how many " . $new['crewAssignments_rateUnit'] . "s the rate is for");
        $new['crewAssignments_rateUnit'] = null;
    }
    foreach (["cost", "price"] as $amount) {
        if (crewLineTotal($new['crewAssignments_' . $amount], $new['crewAssignments_quantity']) > CREW_AMOUNT_LIMIT) return $error("The total " . $amount . " is too high");
    }

    $update = [];
    foreach ($new as $field => $value) if ((string) $value !== (string) $current[$field] or ($value === null) !== ($current[$field] === null)) $update[$field] = $value;
    //The hours or days of someone with a price are part of what the client is charged
    if ($current['crewAssignments_price'] !== null and !$access['setPrice'] and (array_key_exists("crewAssignments_quantity", $update) or array_key_exists("crewAssignments_rateUnit", $update))) return $error("This crew member is priced on the quote, so changing their hours or days would change what the client is charged. Ask someone who can add project payments", "AUTH-ERROR");
    return ["update" => $update];
}

/** The fields to price new crew with: a cost sent without saying how it's priced gets the business's default markup */
function crewWithDefaultMarkup($input)
{
    global $AUTH;
    $default = $AUTH->data['instance']['instances_config_laborMarkupPercent'];
    if ($default === null or trim((string) ($input['crewAssignments_cost'] ?? "")) === "") return $input;
    foreach ([...CREW_PRICE_FIELDS, "crewAssignments_markupPercent", "crewAssignments_markupAmount"] as $field) if (array_key_exists($field, $input)) return $input;
    return $input + ["crewAssignments_priceMode" => "percent", "crewAssignments_markupPercent" => $default];
}

/** What the time and rate come to in words, for the client to read: "8 hours @ $35.00", "2 days @ $280.00" or "flat rate" */
function crewRateSummary($assignment)
{
    global $AUTH;
    if ($assignment['crewAssignments_rateUnit'] == "flat") return "flat rate";
    $quantity = floatval($assignment['crewAssignments_quantity']);
    $price = new Money($assignment['crewAssignments_price'], new Currency($AUTH->data['instance']['instances_config_currency']));
    $formatter = new IntlMoneyFormatter(new NumberFormatter(moneyLocale(), NumberFormatter::CURRENCY), new ISOCurrencies());
    return (new NumberFormatter(moneyLocale(), NumberFormatter::DECIMAL))->format($quantity) . " " . $assignment['crewAssignments_rateUnit'] . ($quantity == 1 ? "" : "s") . " @ " . $formatter->format($price);
}

/**
 * Makes the Staff line an assignment owns match it: added when the assignment gets a price, updated while it has one, and
 * deleted when the price or the assignment goes ($remove). Adjusts $cacher, which the caller saves.
 *
 * Quantities are whole numbers in payments, so the line is a single unit whose amount is the total. The person's name is
 * never put on the line, as it's printed on the client's documents. Returns whether it worked.
 */
function crewPaymentSync($assignmentId, $cacher, $remove = false)
{
    global $DBLIB, $AUTH, $bCMS;
    $DBLIB->where("crewAssignments_id", $assignmentId);
    $assignment = $DBLIB->getOne("crewAssignments");
    if (!$assignment) return false;
    $line = null;
    if ($assignment['payments_id'] !== null) {
        $DBLIB->where("payments_id", $assignment['payments_id']);
        $DBLIB->where("payments_deleted", 0);
        $line = $DBLIB->getOne("payments", ["payments_id", "payments_amount", "payments_cost", "payments_quantity", "payments_comment", "payments_date"]);
    }
    $currency = new Currency($AUTH->data['instance']['instances_config_currency']);

    if ($remove or $assignment['crewAssignments_price'] === null) {
        if ($line) {
            $DBLIB->where("payments_id", $line['payments_id']);
            if (!$DBLIB->update("payments", ["payments_deleted" => 1])) return false;
            $cacher->adjustPayment(4, (new Money($line['payments_amount'], $currency))->multiply($line['payments_quantity']), true);
            $bCMS->auditLog("DELETE", "payments", $line['payments_id'], $AUTH->data['users_userid'], null, $assignment['projects_id'], $line['payments_id']);
        }
        if ($assignment['payments_id'] !== null) {
            $DBLIB->where("crewAssignments_id", $assignmentId);
            if (!$DBLIB->update("crewAssignments", ["payments_id" => null])) return false;
        }
        return true;
    }

    $summary = " - " . crewRateSummary($assignment);
    $data = [
        "payments_amount" => crewLineTotal($assignment['crewAssignments_price'], $assignment['crewAssignments_quantity']),
        "payments_cost" => crewLineTotal($assignment['crewAssignments_cost'], $assignment['crewAssignments_quantity']),
        "payments_quantity" => 1,
        "payments_comment" => mb_substr(trim((string) $assignment['crewAssignments_role']) ?: "Crew", 0, 500 - mb_strlen($summary)) . $summary, //The column fits 500 characters
        "payments_date" => $assignment['crewAssignments_start'] ?? ($line ? $line['payments_date'] : date("Y-m-d H:i:s")),
    ];
    if ($line) {
        $changes = array_filter($data, function ($value, $column) use ($line) { return (string) $value !== (string) $line[$column] or ($value === null) !== ($line[$column] === null); }, ARRAY_FILTER_USE_BOTH);
        if (count($changes) < 1) return true;
        $DBLIB->where("payments_id", $line['payments_id']);
        if (!$DBLIB->update("payments", $changes)) return false;
        $cacher->adjustPayment(4, (new Money($line['payments_amount'], $currency))->multiply($line['payments_quantity']), true);
        $bCMS->auditLog("UPDATE", "payments", json_encode($changes), $AUTH->data['users_userid'], null, $assignment['projects_id'], $line['payments_id']);
    } else {
        $paymentId = $DBLIB->insert("payments", $data + ["payments_type" => 4, "projects_id" => $assignment['projects_id']]);
        if (!$paymentId) return false;
        $DBLIB->where("crewAssignments_id", $assignmentId);
        if (!$DBLIB->update("crewAssignments", ["payments_id" => $paymentId])) return false;
        $bCMS->auditLog("INSERT", "payments", $paymentId, $AUTH->data['users_userid'], null, $assignment['projects_id'], $paymentId);
    }
    $cacher->adjustPayment(4, new Money($data['payments_amount'], $currency), false);
    return true;
}

/** Refuses to change a finance line that a crew assignment owns, for the endpoints that change lines */
function crewRefuseOwnedPayment($paymentId)
{
    global $DBLIB;
    $DBLIB->where("payments_id", $paymentId);
    $DBLIB->where("crewAssignments_deleted", 0);
    if ($DBLIB->getOne("crewAssignments", ["crewAssignments_id"])) finish(false, ["code" => "CREW-LINE", "message" => "This line comes from the project's crew. Edit or remove the crew member on the Crew tab instead"]);
}
