<?php
require_once __DIR__ . '/projectFinance.php';
require_once __DIR__ . '/../reports/moneyInput.php';

use Money\Currencies\ISOCurrencies;
use Money\Currency;
use Money\Formatter\DecimalMoneyFormatter;
use Money\Formatter\IntlMoneyFormatter;
use Money\Money;

/**
 * The times, cost and client price of a crew assignment. Amounts are for one rate unit (an hour, a day, a week, or the
 * whole job for a flat rate, which always has a quantity of 1), in minor units of the business's currency.
 *
 * What an assignment comes to is worked out in one place, crewBreakdown(), which adds overtime, a minimum call and meal
 * penalties to hourly crew under the business's own rules. crewAssignmentBreakdown() is the same for a saved assignment.
 * Weekly overtime also depends on the person's other assignments: crewWeeks.php works out how many hours are, and saves it.
 *
 * An assignment with a price owns a Staff line on the project's Finance tab (crewAssignments.payments_id), which is what
 * charges the client. crewPaymentSync() keeps the line and the project's running totals in step with the assignment.
 */
const CREW_RATE_UNITS = ["hour", "day", "week", "flat"];
const CREW_PRICE_MODES = ["direct", "percent", "amount"];
//Anyone who can edit crew can change these, unless it would change what the client is charged
const CREW_TIME_FIELDS = ["crewAssignments_start", "crewAssignments_end", "crewAssignments_quantity", "crewAssignments_rateUnit", "crewAssignments_mealPenalties", "crewRates_id"];
const CREW_PRICE_FIELDS = ["crewAssignments_price", "crewAssignments_priceMode"];
//A markup and a price together give the cost away, so the markup is as private as the cost
//The time really worked only changes what they cost, as the client pays for crewAssignments_quantity
const CREW_COST_FIELDS = ["crewAssignments_cost", "crewAssignments_markupPercent", "crewAssignments_markupAmount", "crewAssignments_actualQuantity"];
//The overtime rules the user can set, and those in force, which are only ever worked out here
const CREW_DISCOUNT_FIELD = "crewAssignments_discount"; //A percentage off the price, which only someone who can set prices can give
const CREW_RULE_FIELDS = ["crewAssignments_overtimeOverride", "crewAssignments_overtime"];
//Worked out from the person's other shifts that week (crewWeeks.php), which can be on projects the user can't see
const CREW_WEEKLY_FIELD = "crewAssignments_weeklyOvertime";
const CREW_ACTUAL_WEEKLY_FIELD = "crewAssignments_actualWeeklyOvertime"; //The same for the cost, where the time really worked that week makes it different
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

/** An assignment's row without the amounts the user can't see. Its overtime rules come back as arrays */
function crewHideMoney($assignment, $access)
{
    if (!$access['seePrice']) $assignment = array_diff_key($assignment, array_flip([...CREW_PRICE_FIELDS, ...CREW_RULE_FIELDS, CREW_DISCOUNT_FIELD]));
    if (!$access['seeCost']) $assignment = array_diff_key($assignment, array_flip([...CREW_COST_FIELDS, "crewAssignments_priceMode", CREW_WEEKLY_FIELD, CREW_ACTUAL_WEEKLY_FIELD]));
    foreach (CREW_RULE_FIELDS as $field) if (isset($assignment[$field])) $assignment[$field] = crewRulesVisible(crewRulesDecode($assignment[$field]), $access['seeCost']);
    return $assignment;
}

/** An amount for one unit times the quantity ("7.50"), rounded to a whole minor unit. Null if there isn't an amount */
function crewLineTotal($amount, $quantity)
{
    if ($amount === null) return null;
    return intdiv(intval($amount) * crewHundredths($quantity ?? 1) + 50, 100);
}

/** A number with up to two decimal places ("7.50") as a whole number of hundredths, for exact sums */
function crewHundredths($number)
{
    return intval(round(floatval($number) * 100));
}

/** How many of an hourly shift's hours are at the plain rate under its daily rules, in hundredths */
function crewRegularHundredths($quantity, ?array $rules): int
{
    $hours = crewHundredths($quantity ?? 1);
    foreach (["dailyAfter", "doubleAfter"] as $tier) if (isset($rules[$tier])) $hours = min($hours, crewHundredths($rules[$tier]));
    return $hours;
}

/**
 * What an assignment comes to, line by line. Pure: it reads nothing but its arguments.
 *
 * $assignment is a crewAssignments row, of which it uses crewAssignments_quantity, _rateUnit, _cost, _price,
 * _mealPenalties and _weeklyOvertime (how many of its regular hours are weekly overtime). $rules are overtime rules as
 * crewRulesFromInput() makes them, or null or [] for none. They only apply to hourly assignments, each of which is one
 * shift. Use crewAssignmentBreakdown() for a saved assignment.
 *
 * With crewAssignments_actualQuantity or _actualWeeklyOvertime, the cost is for that time, and the price for the time quoted.
 * A line whose quantity is different on each side is then two lines with the same key: the client's, then the cost's.
 *
 * Returns ["lines" => [...], "costTotal" => int|null, "priceTotal" => int|null, "extras" => bool]. Each line has:
 *   key         regular, overtime, doubletime, weeklyovertime, minimum (hours paid but not worked, to reach the minimum call) or meal.
 *               Lines come in that order, and one that would be for nothing is left out
 *   label       in words the client or a supplier can read, such as "Overtime (1.5x)"
 *   unit        what the quantity counts: hour, day, week, flat or penalty
 *   quantity    a string with two decimal places
 *   costRate, costTotal, priceRate, priceTotal    minor units. A line that isn't charged on one side (a meal penalty with
 *               no price, or anything on an assignment with no cost) has null for both of that side's.
 *               Weekly overtime that isn't charged to the client is one of those, and then there are two regular lines: the
 *               client's, with all the regular hours, and the cost's, without the weekly overtime
 * The totals are the sums of the lines', or null where the assignment has no cost or price. "extras" is whether there is
 * anything but the regular line. crewBreakdownSide() picks one side's lines out, to print.
 *
 * Rounding: a line's rate is the assignment's rate times the multiplier, rounded to a whole minor unit (halves up). Its
 * total is that rounded rate times the quantity, rounded the same way. So each printed line multiplies out, and the
 * lines add up to the total.
 */
function crewBreakdown(array $assignment, ?array $rules): array
{
    $unit = $assignment['crewAssignments_rateUnit'] ?? null;
    $rates = [];
    foreach (["cost", "price"] as $side) $rates[$side] = isset($assignment['crewAssignments_' . $side]) ? intval($assignment['crewAssignments_' . $side]) : null;
    $breakdown = ["lines" => [], "costTotal" => $rates['cost'] === null ? null : 0, "priceTotal" => $rates['price'] === null ? null : 0, "extras" => false];
    if ($unit === null) return $breakdown;
    if ($unit != "flat" and (isset($assignment['crewAssignments_actualQuantity']) or isset($assignment[CREW_ACTUAL_WEEKLY_FIELD]))) return crewBreakdownActual($assignment, $rules);

    $add = function ($key, $label, $unit, $hundredths, $lineRates) use (&$breakdown) {
        if ($hundredths <= 0) return;
        $line = ["key" => $key, "label" => $label, "unit" => $unit, "quantity" => number_format($hundredths / 100, 2, ".", "")];
        foreach ($lineRates as $side => $rate) {
            $line[$side . 'Rate'] = $rate;
            $line[$side . 'Total'] = crewLineTotal($rate, $line['quantity']);
            if ($rate !== null) $breakdown[$side . 'Total'] += $line[$side . 'Total'];
        }
        $breakdown['lines'][] = $line;
        if ($key != "regular") $breakdown['extras'] = true;
    };
    $quantity = crewHundredths($assignment['crewAssignments_quantity'] ?? 1);
    if ($unit != "hour" or !$rules) {
        $add("regular", ["hour" => "Regular hours", "day" => "Days", "week" => "Weeks", "flat" => "Flat rate"][$unit] ?? "", $unit, $quantity, $rates);
        return $breakdown;
    }

    $multiplied = function ($multiplier) use ($rates) {
        return array_map(function ($rate) use ($multiplier) { return $rate === null ? null : crewLineTotal($rate, $multiplier); }, $rates);
    };
    $first = isset($rules['dailyAfter']) ? crewHundredths($rules['dailyAfter']) : null;
    $second = isset($rules['doubleAfter']) ? crewHundredths($rules['doubleAfter']) : null;
    $regular = crewRegularHundredths($assignment['crewAssignments_quantity'] ?? 1, $rules);
    $weekly = isset($rules['weeklyAfter']) ? min($regular, crewHundredths($assignment[CREW_WEEKLY_FIELD] ?? 0)) : 0;
    $weeklyRates = $weekly > 0 ? $multiplied($rules['weeklyMultiplier']) : [];
    if ($weekly > 0 and empty($rules['weeklyCharge']) and $rates['price'] !== null) {
        $add("regular", "Regular hours", "hour", $regular, ["cost" => null, "price" => $rates['price']]);
        if ($rates['cost'] !== null) $add("regular", "Regular hours", "hour", $regular - $weekly, ["cost" => $rates['cost'], "price" => null]);
        else $weekly = 0;
        $weeklyRates['price'] = null;
    } else $add("regular", "Regular hours", "hour", $regular - $weekly, $rates);
    if ($first !== null) $add("overtime", "Overtime (" . floatval($rules['dailyMultiplier']) . "x)", "hour", min($quantity, $second ?? $quantity) - $first, $multiplied($rules['dailyMultiplier']));
    if ($second !== null) $add("doubletime", (floatval($rules['doubleMultiplier']) == 2 ? "Double time" : "Overtime") . " (" . floatval($rules['doubleMultiplier']) . "x)", "hour", $quantity - $second, $multiplied($rules['doubleMultiplier']));
    if ($weekly > 0) $add("weeklyovertime", "Weekly overtime (" . floatval($rules['weeklyMultiplier']) . "x)", "hour", $weekly, $weeklyRates);
    //Hours that weren't worked are at the plain rate, even if the minimum is more than the hours overtime starts after
    if (isset($rules['minimumHours'])) $add("minimum", "Minimum call (" . floatval($rules['minimumHours']) . " hours)", "hour", crewHundredths($rules['minimumHours']) - $quantity, $rates);
    $meal = ["cost" => $rates['cost'] === null ? null : ($rules['mealCost'] ?? null), "price" => $rates['price'] === null ? null : ($rules['mealPrice'] ?? null)];
    if ($meal['cost'] !== null or $meal['price'] !== null) $add("meal", "Meal penalties", "penalty", intval($assignment['crewAssignments_mealPenalties'] ?? 0) * 100, $meal);
    return $breakdown;
}

/** The hours, days or weeks that what an assignment costs goes by: those really worked if they've been recorded, or else those quoted */
function crewCostQuantity(array $assignment)
{
    return $assignment['crewAssignments_actualQuantity'] ?? $assignment['crewAssignments_quantity'];
}

/** crewBreakdown() for an assignment whose actual time is different: each side worked out by itself, then put together */
function crewBreakdownActual(array $assignment, ?array $rules): array
{
    $quoted = array_replace($assignment, ["crewAssignments_actualQuantity" => null, CREW_ACTUAL_WEEKLY_FIELD => null]);
    $worked = array_replace($quoted, ["crewAssignments_quantity" => crewCostQuantity($assignment), CREW_WEEKLY_FIELD => $assignment[CREW_ACTUAL_WEEKLY_FIELD] ?? $assignment[CREW_WEEKLY_FIELD] ?? null]);
    if (!isset($assignment['crewAssignments_cost'])) return crewBreakdown($quoted, $rules);
    $cost = crewBreakdown(array_replace($worked, ["crewAssignments_price" => null]), $rules);
    if (!isset($assignment['crewAssignments_price'])) return $cost;
    $price = crewBreakdown(array_replace($quoted, ["crewAssignments_cost" => null]), $rules);
    $lines = [];
    foreach (["regular", "overtime", "doubletime", "weeklyovertime", "minimum", "meal"] as $key) {
        $sides = array_map(fn($side) => array_column($side['lines'], null, "key")[$key] ?? null, ["price" => $price, "cost" => $cost]);
        if ($sides['price'] and $sides['cost'] and $sides['price']['quantity'] === $sides['cost']['quantity']) $lines[] = array_replace($sides['price'], ["costRate" => $sides['cost']['costRate'], "costTotal" => $sides['cost']['costTotal']]);
        else array_push($lines, ...array_values(array_filter($sides)));
    }
    return ["lines" => $lines, "costTotal" => $cost['costTotal'], "priceTotal" => $price['priceTotal'], "extras" => $price['extras'] or $cost['extras']];
}

/** What a saved assignment comes to: crewBreakdown() under the overtime rules it was last saved with */
function crewAssignmentBreakdown(array $assignment): array
{
    return crewBreakdown($assignment, crewRulesDecode($assignment['crewAssignments_overtime'] ?? null));
}

/** One side of a breakdown, "cost" or "price": its lines as [key, label, unit, quantity, rate, total], without any the other side alone has */
function crewBreakdownSide(array $breakdown, string $side): array
{
    $lines = [];
    foreach ($breakdown['lines'] as $line) {
        if ($line[$side . 'Rate'] === null) continue;
        $lines[] = ["key" => $line['key'], "label" => $line['label'], "unit" => $line['unit'], "quantity" => $line['quantity'], "rate" => $line[$side . 'Rate'], "total" => $line[$side . 'Total']];
    }
    return $lines;
}

/** Stored overtime rules as an array: null if nothing was set there, [] for "no overtime rules" */
function crewRulesDecode($json): ?array
{
    if ($json === null or $json === "") return null;
    $rules = json_decode($json, true);
    return is_array($rules) ? $rules : null;
}

/** Overtime rules to store: null for nothing set */
function crewRulesEncode(?array $rules): ?string
{
    return $rules === null ? null : json_encode((object) $rules);
}

/** Overtime rules without what a meal penalty costs the business, for people who can't see costs */
function crewRulesVisible(?array $rules, $seeCost): ?array
{
    if ($rules !== null and !$seeCost) unset($rules['mealCost']);
    return $rules;
}

/** Overtime rules as a form shows them ("1.5", "25.00"), and crewRulesFromInput() reads them back */
function crewRulesForForm(?array $rules, $seeCost)
{
    global $AUTH;
    if ($rules === null) return null;
    $formatter = new DecimalMoneyFormatter(new ISOCurrencies());
    foreach (crewRulesVisible($rules, $seeCost) as $key => $value) {
        $form[$key] = in_array($key, ["mealCost", "mealPrice"]) ? $formatter->format(new Money($value, new Currency($AUTH->data['instance']['instances_config_currency']))) : (string) floatval($value);
    }
    return (object) ($form ?? []); //An object in JSON even when there are no rules
}

/**
 * Overtime rules from a form: "" for nothing set here, "none" for no overtime rules, or the rules as JSON or an array.
 * Every rule is optional:
 *   dailyAfter, dailyMultiplier      hours after this many in a shift are paid at this multiple of the rate
 *   doubleAfter, doubleMultiplier    the same for a second tier, which starts later
 *   weeklyAfter, weeklyMultiplier    regular hours after this many in the person's week are too (crewWeeks.php)
 *   weeklyCharge                     whether the client pays for weekly overtime as well. Without it, only the cost goes up
 *   minimumHours                     a shorter shift is paid as this many hours
 *   mealCost, mealPrice              what each meal penalty costs the business, and is charged to the client at
 * Hours and multipliers are kept as strings with two decimal places, meal penalties in minor units, and weeklyCharge as true
 * or not at all.
 *
 * $stored are the rules being replaced: someone who can't see costs keeps their mealCost. Returns ["rules" => null, [] or
 * the rules that are set] or ["error" => message].
 */
function crewRulesFromInput($value, ?array $stored, $setCost)
{
    $error = function ($message, $code = "PARAM-ERROR") { return ["error" => ["code" => $code, "message" => $message]]; };
    if ($value === null or $value === "") return ["rules" => null];
    if ($value === "none") return ["rules" => []];
    if (is_string($value)) $value = json_decode($value, true);
    if (!is_array($value)) return $error("Those overtime rules aren't valid");
    foreach ($value as $entry) if ($entry !== null and !is_scalar($entry)) return $error("Those overtime rules aren't valid");

    $rules = [];
    foreach (["daily" => "Overtime", "double" => "The second overtime rate", "weekly" => "Weekly overtime"] as $tier => $name) {
        $after = crewDecimalParse($value[$tier . 'After'] ?? null, 999);
        $multiplier = crewDecimalParse($value[$tier . 'Multiplier'] ?? null, 10);
        if ($after === false) return $error($name . " must start after a number of hours, like " . ($tier == "weekly" ? "40" : "10"));
        if ($multiplier === false or ($multiplier !== null and $multiplier < 1)) return $error($name . " must be between 1 and 10 times the hourly rate, like 1.5");
        if (($after === null) !== ($multiplier === null)) return $error($name . " needs both the hours it starts after and how many times the rate it is. Leave both empty to switch it off");
        if ($after !== null) $rules += [$tier . 'After' => $after, $tier . 'Multiplier' => $multiplier];
    }
    if (isset($rules['dailyAfter'], $rules['doubleAfter']) and floatval($rules['doubleAfter']) <= floatval($rules['dailyAfter'])) return $error("The second overtime rate must start after more hours than the first");
    $charge = filter_var($value['weeklyCharge'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    if ($charge === null) return $error("Whether weekly overtime is charged to the client must be yes or no");
    if ($charge and isset($rules['weeklyAfter'])) $rules['weeklyCharge'] = true;
    $minimum = crewDecimalParse($value['minimumHours'] ?? null, 999);
    if ($minimum === false) return $error("The minimum call must be a number of hours, like 4");
    if ($minimum !== null and $minimum > 0) $rules['minimumHours'] = $minimum;
    foreach (["mealCost", "mealPrice"] as $key) {
        if ($key == "mealCost" and !$setCost) {
            if (trim((string) ($value[$key] ?? "")) !== "") return $error("You can't set what crew cost", "AUTH-ERROR");
            if (isset($stored[$key])) $rules[$key] = $stored[$key];
            continue;
        }
        $amount = crewAmountParse($value[$key] ?? null);
        if ($amount === false) return $error("A meal penalty must be an amount, like 25.00");
        if ($amount) $rules[$key] = $amount;
    }
    return ["rules" => $rules];
}

/** The overtime rules that apply: the assignment's own, else its rate card role's, else the business's. [] is a choice of none, and null falls through */
function crewRulesResolve(?array $own, ?array $role, ?array $business): array
{
    return $own ?? $role ?? $business ?? [];
}

/** A role on the business's rate card, or null. A deleted one is only found if it's asked for */
function crewRateFind($id, $includeDeleted = false)
{
    global $DBLIB, $AUTH;
    if (!is_scalar($id) or !ctype_digit((string) $id)) return null;
    $DBLIB->where("crewRates_id", $id);
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    if (!$includeDeleted) $DBLIB->where("crewRates_deleted", 0);
    return $DBLIB->getOne("crewRates") ?: null;
}

/** The roles on the business's rate card, in order, and with those of $alsoIds that have been deleted */
function crewRateCard(array $alsoIds = [])
{
    global $DBLIB, $AUTH;
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $alsoIds = array_map("intval", array_filter($alsoIds));
    if ($alsoIds) $DBLIB->where("(crewRates_deleted = 0 OR crewRates_id IN (" . implode(",", $alsoIds) . "))");
    else $DBLIB->where("crewRates_deleted", 0);
    $DBLIB->orderBy("crewRates_rank", "ASC");
    $DBLIB->orderBy("crewRates_id", "ASC");
    return $DBLIB->get("crewRates") ?: [];
}

/** A rate card role's cost and price for a unit, in minor units. Both are null for a flat rate, which the card doesn't have */
function crewRateFor($rate, $unit)
{
    return array_map(function ($side) use ($rate, $unit) {
        $amount = $rate['crewRates_' . $side . ucfirst((string) $unit)] ?? null;
        return $amount === null ? null : intval($amount);
    }, ["cost" => "cost", "price" => "price"]);
}

/** A rate card role's row without what it costs, for people who can't see costs. Its overtime rules come back as an array */
function crewRateHideCost($rate, $seeCost)
{
    if (!$seeCost) $rate = array_diff_key($rate, array_flip(["crewRates_costHour", "crewRates_costDay", "crewRates_costWeek"]));
    $rate['crewRates_overtime'] = crewRulesVisible(crewRulesDecode($rate['crewRates_overtime']), $seeCost);
    return $rate;
}

/** An amount as typed, in minor units. Null if nothing was typed, false if it isn't one or is too big */
function crewAmountParse($value)
{
    global $AUTH;
    $amount = moneyInputParse($value, $AUTH->data['instance']['instances_config_currency']);
    if ($amount === null) return null;
    if ($amount === false or strlen((string) $amount) > 12 or intval($amount) > CREW_AMOUNT_LIMIT) return false;
    return intval($amount);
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
 * can change others:
 *  - a marked-up price follows its cost
 *  - choosing another rate card role, or another unit for one, fills in a cost and price that weren't sent from the card.
 *    After a change of unit, that's only if they were still what the card says for the old one
 *  - the overtime rules in force (crewAssignments_overtime) are worked out again. So a later change to the business's or
 *    role's rules reaches a saved assignment when someone next saves it, and not before. If it has a price, that has to
 *    be someone who can set prices: a save by anyone else leaves the rules, and so the price, alone
 *
 * $current is the assignment's row, or an empty array for a new one. Returns ["update" => columns to save] or ["error" => message].
 */
function crewPricingFromInput($input, $current, $access)
{
    global $AUTH;
    $error = function ($message, $code = "PARAM-ERROR") { return ["error" => ["code" => $code, "message" => $message]]; };
    $columns = [...CREW_TIME_FIELDS, ...CREW_PRICE_FIELDS, ...CREW_COST_FIELDS, ...CREW_RULE_FIELDS, CREW_WEEKLY_FIELD, CREW_ACTUAL_WEEKLY_FIELD, CREW_DISCOUNT_FIELD];
    $input = array_intersect_key($input, array_flip(array_diff($columns, ["crewAssignments_overtime", CREW_WEEKLY_FIELD, CREW_ACTUAL_WEEKLY_FIELD])));
    foreach ($input as $field => $value) if ($field != "crewAssignments_overtimeOverride" and $value !== null and !is_scalar($value)) return $error("Those crew details aren't valid");
    if (count($input) < 1) return ["update" => []];

    if (array_intersect_key($input, array_flip([...CREW_PRICE_FIELDS, "crewAssignments_overtimeOverride"])) and !$access['setPrice']) return $error("You can't set crew prices on this project", "AUTH-ERROR");
    if (array_intersect_key($input, array_flip(CREW_COST_FIELDS)) and !$access['setCost']) return $error("You can't set crew costs on this project", "AUTH-ERROR");

    $isNew = count($current) < 1;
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

    //Without a start it isn't in anyone's week. Otherwise crewWeeksSync() works this out once it's saved
    if ($new['crewAssignments_start'] === null and $new[CREW_WEEKLY_FIELD] !== null) $new[CREW_WEEKLY_FIELD] = "0.00";
    if ($new['crewAssignments_start'] === null) $new[CREW_ACTUAL_WEEKLY_FIELD] = null;

    if (array_key_exists("crewAssignments_quantity", $input)) {
        $new['crewAssignments_quantity'] = crewDecimalParse($input['crewAssignments_quantity'], 99999);
        if ($new['crewAssignments_quantity'] === false or $new['crewAssignments_quantity'] === "0.00") return $error("The number of hours, days or weeks must be a number above 0, like 8 or 7.5");
    }
    if (array_key_exists("crewAssignments_rateUnit", $input)) {
        $new['crewAssignments_rateUnit'] = $input['crewAssignments_rateUnit'] == "" ? null : (string) $input['crewAssignments_rateUnit'];
        if ($new['crewAssignments_rateUnit'] !== null and !in_array($new['crewAssignments_rateUnit'], CREW_RATE_UNITS, true)) return $error("Crew are charged by the hour, day or week, or at a flat rate");
    }

    foreach (["crewAssignments_cost" => "cost", "crewAssignments_price" => "price", "crewAssignments_markupAmount" => "markup"] as $field => $name) {
        if (!array_key_exists($field, $input)) continue;
        $new[$field] = crewAmountParse($input[$field]);
        if ($new[$field] === false) return $error("The " . $name . " must be an amount, like 250.00");
    }
    if (array_key_exists("crewAssignments_markupPercent", $input)) {
        $new['crewAssignments_markupPercent'] = crewDecimalParse($input['crewAssignments_markupPercent'], 10000);
        if ($new['crewAssignments_markupPercent'] === false) return $error("The markup must be a percentage between 0 and 10,000");
    }

    $new['crewAssignments_mealPenalties'] = intval($current['crewAssignments_mealPenalties']);
    if (array_key_exists("crewAssignments_mealPenalties", $input)) {
        $typed = trim((string) $input['crewAssignments_mealPenalties']);
        if (!preg_match('/^\d{0,2}$/', $typed)) return $error("The number of meal penalties must be a whole number, up to 99");
        $new['crewAssignments_mealPenalties'] = intval($typed);
    }

    if (array_key_exists("crewRates_id", $input) and (string) $input['crewRates_id'] !== (string) $current['crewRates_id']) {
        $new['crewRates_id'] = $input['crewRates_id'] == "" ? null : (crewRateFind($input['crewRates_id'])['crewRates_id'] ?? false);
        if ($new['crewRates_id'] === false) return $error("That role isn't on the rate card");
    }
    $rate = $new['crewRates_id'] === null ? null : crewRateFind($new['crewRates_id'], true);
    if ($rate and $access['setPrice']) {
        $default = $AUTH->data['instance']['instances_config_laborMarkupPercent'];
        $unit = $new['crewAssignments_rateUnit'] ?? ($new['crewAssignments_quantity'] === null ? null : "hour");
        $onCard = crewRateFor($rate, $unit);
        $fill = ["cost" => false, "price" => false];
        if ($new['crewRates_id'] != $current['crewRates_id']) $fill = array_fill_keys(["cost", "price"], $isNew or $onCard != ["cost" => null, "price" => null]);
        elseif ($unit !== $current['crewAssignments_rateUnit']) {
            $before = crewRateFor($rate, $current['crewAssignments_rateUnit']);
            $fill['cost'] = $current['crewAssignments_cost'] === $before['cost'];
            $fill['price'] = $current['crewAssignments_price'] === $before['price'];
            //Without a price on the card, it was the cost with the default markup
            if ($before['price'] === null and $fill['cost'] and $current['crewAssignments_priceMode'] == "percent" and $default !== null) $fill['price'] = floatval($current['crewAssignments_markupPercent']) == floatval($default);
        }
        if ($fill['cost'] and !array_key_exists("crewAssignments_cost", $input)) $new['crewAssignments_cost'] = $onCard['cost'];
        if ($fill['price'] and !array_intersect_key($input, array_flip([...CREW_PRICE_FIELDS, "crewAssignments_markupPercent", "crewAssignments_markupAmount"]))) {
            $new['crewAssignments_price'] = $onCard['price'];
            $input['crewAssignments_priceMode'] = "direct";
            if ($onCard['price'] === null and $new['crewAssignments_cost'] !== null and $default !== null and $access['setCost']) {
                $input['crewAssignments_priceMode'] = "percent";
                $new['crewAssignments_markupPercent'] = $default;
            }
        }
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

    //The time really worked is in the same unit, and is only kept where it's different
    if (array_key_exists("crewAssignments_actualQuantity", $input)) {
        $new['crewAssignments_actualQuantity'] = crewDecimalParse($input['crewAssignments_actualQuantity'], 99999);
        if ($new['crewAssignments_actualQuantity'] === false) return $error("The actual time must be a number of hours, days or weeks, like 8 or 7.5");
    } elseif ($new['crewAssignments_rateUnit'] !== $current['crewAssignments_rateUnit']) $new['crewAssignments_actualQuantity'] = null;
    if (in_array($new['crewAssignments_rateUnit'], [null, "flat"], true) or ($new['crewAssignments_actualQuantity'] !== null and floatval($new['crewAssignments_actualQuantity']) == floatval($new['crewAssignments_quantity']))) $new['crewAssignments_actualQuantity'] = null;

    //The overtime rules it's saved under
    if (array_key_exists("crewAssignments_overtimeOverride", $input)) {
        $own = crewRulesFromInput($input['crewAssignments_overtimeOverride'], crewRulesDecode($current['crewAssignments_overtimeOverride']), $access['setCost']);
        if (isset($own['error'])) return $own;
        $new['crewAssignments_overtimeOverride'] = crewRulesEncode($own['rules']);
    }
    if ($access['setPrice'] or $current['crewAssignments_price'] === null) {
        $rules = crewRulesResolve(crewRulesDecode($new['crewAssignments_overtimeOverride']), crewRulesDecode($rate['crewRates_overtime'] ?? null), crewRulesDecode($AUTH->data['instance']['instances_config_overtime']));
        $new['crewAssignments_overtime'] = crewRulesEncode($rules ?: null);
    }

    //A percentage off what the client is charged. Nothing else follows it, so it is only looked at if it was sent
    if (array_key_exists(CREW_DISCOUNT_FIELD, $input)) {
        $discount = projectFinance::paymentDiscount($input[CREW_DISCOUNT_FIELD], 4);
        if ($discount === false) return $error("The discount must be a percentage from 0 to 100");
        if (floatval($discount) != floatval($current[CREW_DISCOUNT_FIELD]) and !$access['setPrice']) return $error("You can't set crew prices on this project", "AUTH-ERROR");
        $new[CREW_DISCOUNT_FIELD] = $discount === null ? null : number_format(floatval($discount), 2, ".", "");
    }

    //The plain totals first, as overtime on one that's too high could be too big to work out
    foreach (["cost", "price"] as $amount) if (crewLineTotal($new['crewAssignments_' . $amount], max($new['crewAssignments_quantity'], $new['crewAssignments_actualQuantity'])) > CREW_AMOUNT_LIMIT) return $error("The total " . $amount . " is too high");
    $breakdown = crewAssignmentBreakdown($new);
    foreach (["cost", "price"] as $amount) if ($breakdown[$amount . 'Total'] > CREW_AMOUNT_LIMIT) return $error("The total " . $amount . " is too high");

    $update = [];
    foreach ($new as $field => $value) if ((string) $value !== (string) $current[$field] or ($value === null) !== ($current[$field] === null)) $update[$field] = $value;
    //The time and meal penalties of someone with a price are part of what the client is charged, and their role's rules can be
    if ($current['crewAssignments_price'] !== null and !$access['setPrice'] and array_intersect_key($update, array_flip(["crewAssignments_quantity", "crewAssignments_rateUnit", "crewAssignments_mealPenalties", "crewRates_id"]))) return $error("This crew member is priced on the quote, so changing their time, meal penalties or rate card role would change what the client is charged. Ask someone who can add project payments", "AUTH-ERROR");
    return ["update" => $update];
}

/** The fields to price new crew with: a cost sent without saying how it's priced gets the business's default markup, unless the rate card says */
function crewWithDefaultMarkup($input)
{
    global $AUTH;
    $default = $AUTH->data['instance']['instances_config_laborMarkupPercent'];
    if (!empty($input['crewRates_id'])) return $input; //crewPricingFromInput() looks at the card first, and then uses the markup itself
    if ($default === null or trim((string) ($input['crewAssignments_cost'] ?? "")) === "") return $input;
    foreach ([...CREW_PRICE_FIELDS, "crewAssignments_markupPercent", "crewAssignments_markupAmount"] as $field) if (array_key_exists($field, $input)) return $input;
    return $input + ["crewAssignments_priceMode" => "percent", "crewAssignments_markupPercent" => $default];
}

/** What the time and rate come to in words, for the client to read: "8 hours @ $35.00", "2 days @ $280.00", "flat rate" or "12 hours @ $35.00 with overtime" */
function crewRateSummary($assignment)
{
    global $AUTH;
    if ($assignment['crewAssignments_rateUnit'] == "flat") return "flat rate";
    $extras = [];
    foreach (crewBreakdownSide(crewAssignmentBreakdown($assignment), "price") as $line) if ($line['key'] != "regular") $extras[] = ["minimum" => "a minimum call", "meal" => "meal penalties"][$line['key']] ?? "overtime";
    $extras = array_unique($extras);
    $quantity = floatval($assignment['crewAssignments_quantity']);
    $price = new Money($assignment['crewAssignments_price'], new Currency($AUTH->data['instance']['instances_config_currency']));
    $formatter = new IntlMoneyFormatter(new NumberFormatter(moneyLocale(), NumberFormatter::CURRENCY), new ISOCurrencies());
    return (new NumberFormatter(moneyLocale(), NumberFormatter::DECIMAL))->format($quantity) . " " . $assignment['crewAssignments_rateUnit'] . ($quantity == 1 ? "" : "s") . " @ " . $formatter->format($price) . ($extras ? " with " . implode(" and ", $extras) : "");
}

/**
 * Makes the Staff line an assignment owns match it: added when the assignment gets a price, updated while it has one, and
 * deleted when the price or the assignment goes ($remove). Adjusts $cacher, which the caller saves.
 *
 * Quantities are whole numbers in payments, so the line is a single unit whose amount is the total. The person's name is
 * never put on the line, as it's printed on the client's documents. It has the assignment's discount. It is muted if the assignment is, and then isn't in
 * the running totals. Returns whether it worked.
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
        $line = $DBLIB->getOne("payments", ["payments_id", "payments_amount", "payments_discount", "payments_cost", "payments_quantity", "payments_comment", "payments_date", "payments_muted"]);
    }
    $currency = new Currency($AUTH->data['instance']['instances_config_currency']);

    if ($remove or $assignment['crewAssignments_price'] === null) {
        if ($line) {
            $DBLIB->where("payments_id", $line['payments_id']);
            if (!$DBLIB->update("payments", ["payments_deleted" => 1])) return false;
            if (!$line['payments_muted']) $cacher->adjustPayment(4, projectFinance::paymentPrice($line, $currency), true);
            $bCMS->auditLog("DELETE", "payments", $line['payments_id'], $AUTH->data['users_userid'], null, $assignment['projects_id'], $line['payments_id']);
        }
        if ($assignment['payments_id'] !== null) {
            $DBLIB->where("crewAssignments_id", $assignmentId);
            if (!$DBLIB->update("crewAssignments", ["payments_id" => null])) return false;
        }
        return true;
    }

    $summary = " - " . crewRateSummary($assignment);
    $breakdown = crewAssignmentBreakdown($assignment);
    $data = [
        "payments_amount" => $breakdown['priceTotal'],
        "payments_discount" => $assignment['crewAssignments_discount'] > 0 ? $assignment['crewAssignments_discount'] : null,
        "payments_cost" => $breakdown['costTotal'],
        "payments_quantity" => 1,
        "payments_muted" => $assignment['crewAssignments_muted'],
        "payments_comment" => mb_substr(trim((string) $assignment['crewAssignments_role']) ?: "Crew", 0, 500 - mb_strlen($summary)) . $summary, //The column fits 500 characters
        "payments_date" => $assignment['crewAssignments_start'] ?? ($line ? $line['payments_date'] : date("Y-m-d H:i:s")),
    ];
    if ($line) {
        $changes = array_filter($data, function ($value, $column) use ($line) { return (string) $value !== (string) $line[$column] or ($value === null) !== ($line[$column] === null); }, ARRAY_FILTER_USE_BOTH);
        if (count($changes) < 1) return true;
        $DBLIB->where("payments_id", $line['payments_id']);
        if (!$DBLIB->update("payments", $changes)) return false;
        if (!$line['payments_muted']) $cacher->adjustPayment(4, projectFinance::paymentPrice($line, $currency), true);
        $bCMS->auditLog("UPDATE", "payments", json_encode($changes), $AUTH->data['users_userid'], null, $assignment['projects_id'], $line['payments_id']);
    } else {
        $paymentId = $DBLIB->insert("payments", $data + ["payments_type" => 4, "projects_id" => $assignment['projects_id']]);
        if (!$paymentId) return false;
        $DBLIB->where("crewAssignments_id", $assignmentId);
        if (!$DBLIB->update("crewAssignments", ["payments_id" => $paymentId])) return false;
        $bCMS->auditLog("INSERT", "payments", $paymentId, $AUTH->data['users_userid'], null, $assignment['projects_id'], $paymentId);
    }
    if (!$data['payments_muted']) $cacher->adjustPayment(4, projectFinance::paymentPrice($data, $currency), false);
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
