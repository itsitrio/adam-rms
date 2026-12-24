<?php
require_once __DIR__ . '/crewPricing.php';

use Money\Currency;
use Money\Money;

/**
 * How crew, and the other lines of a project's finances, are printed on the client's quotes and invoices: identical crew
 * grouped into one line, whose names are printed, and which lines are estimates.
 *
 * These two columns of a crew assignment only affect documents, never what is charged:
 *   crewAssignments_showName   1 prints the person's name, 0 doesn't, NULL does as the business's showCrewNames setting says
 *   crewAssignments_estimate   1 if the client is told that the time is an estimate and that they'll pay for the actual time
 */

/** The two columns from what someone sent. Returns ["update" => columns to save] or ["error" => message]. $access is from crewMoneyAccess() */
function crewDocumentFieldsFromInput($input, $access)
{
    $allowed = ["crewAssignments_showName" => ["" => null, "1" => 1, "0" => 0], "crewAssignments_estimate" => ["" => 0, "1" => 1, "0" => 0]];
    $input = array_intersect_key($input, $allowed);
    if (count($input) > 0 and !$access['setPrice']) return ["error" => ["code" => "AUTH-ERROR", "message" => "You can't change how crew appear on this project's quote"]];
    $update = [];
    foreach ($input as $field => $value) {
        if (!is_scalar($value) or !array_key_exists((string) $value, $allowed[$field])) return ["error" => ["code" => "PARAM-ERROR", "message" => "Those crew details aren't valid"]];
        $update[$field] = $allowed[$field][(string) $value];
    }
    return ["update" => $update];
}

/**
 * A project's financials with its lines as a document prints them:
 *  - payments.staff.printed: the Staff lines in date order, never with who supplies them. On a quote or invoice, those from
 *    crew can have printNames (the names to print under the line) and have identical ones grouped together (see below)
 *  - payments.staff.estimateNote: what to print under them if any is marked as an estimate, or ""
 *  - payments.sales and .subHire: on a quote or invoice that isn't to name suppliers, without them and in date order
 * Someone who can't see crew prices doesn't get the lines crew are charged by, as in api/projects/data.php. On a quote, those
 * who can see quotes do.
 *
 * $options is the request: groupCrew, and crewNames and supplierNames, which are "show" or "hide" for this document alone.
 * $settings are the business's document settings (documentSettings()).
 *
 * Crew lines are grouped if everything printed for them is the same: the description (which has the role, the time, its
 * unit and the rate), the total, how overtime and the like make it up, whether they're marked as an estimate, and which of
 * the project's headings they're under (quotePlacedFinancials() in quoteLayout.php, if it's been called first). Dates
 * aren't printed, so they can differ. Those printed with a name are grouped apart from those without, and have their names
 * listed under the line. The totals are added up, never multiplied out again. Lines typed in by hand are left as they are.
 */
function crewDocumentFinancials($project, $financials, $type, $options, $settings)
{
    global $DBLIB, $AUTH;
    $byDate = function ($a, $b) { return [$a['payments_date'], $a['payments_id']] <=> [$b['payments_date'], $b['payments_id']]; };
    $staff = &$financials['payments']['staff'];
    $hasFinance = $project['projectsTypes_config_finance'] == 1;
    if (!($type == "quote" ? ($hasFinance and $AUTH->instancePermissionCheck("PROJECTS:QUOTES:VIEW")) : crewMoneyAccess($hasFinance)['seePrice'])) {
        $staff['ledger'] = array_values(array_filter($staff['ledger'], function ($line) { return $line['crewAssignments_id'] === null; }));
        $staff['total'] = array_reduce($staff['ledger'], function ($total, $line) { return $total->add($line['payments_discountPrice']); }, new Money(0, new Currency($AUTH->data['instance']['instances_config_currency'])));
    }
    $staff['printed'] = $staff['ledger'];
    $staff['estimateNote'] = "";
    usort($staff['printed'], $byDate);
    if ($type == "deliveryNote") return $financials;

    //"show" or "hide" for this document, or null to go by the settings
    $choice = function ($option) use ($options) { return ["show" => true, "hide" => false][is_string($options[$option] ?? null) ? $options[$option] : ""] ?? null; };
    if (!($choice("supplierNames") ?? $settings['showSupplierNames'])) {
        foreach (["sales", "subHire"] as $ledger) {
            foreach ($financials['payments'][$ledger]['ledger'] as $key => $line) $financials['payments'][$ledger]['ledger'][$key]['payments_supplier'] = "";
            usort($financials['payments'][$ledger]['ledger'], $byDate);
        }
    }

    $ids = array_filter(array_column($staff['printed'], "crewAssignments_id"));
    if (count($ids) < 1) return $financials;
    $DBLIB->where("crewAssignments_id", array_values($ids), "IN");
    $DBLIB->join("users", "crewAssignments.users_userid=users.users_userid", "LEFT");
    $crew = array_column($DBLIB->get("crewAssignments", null, ["crewAssignments_id", "crewAssignments_personName", "crewAssignments_showName", "crewAssignments_estimate", "users_name1", "users_name2"]), null, "crewAssignments_id");
    $printed = [];
    foreach ($staff['printed'] as $line) {
        if ($line['crewAssignments_id'] === null) {
            $printed[] = $line;
            continue;
        }
        $person = $crew[$line['crewAssignments_id']];
        $showName = $choice("crewNames") ?? ($person['crewAssignments_showName'] === null ? $settings['showCrewNames'] : $person['crewAssignments_showName'] == 1);
        $name = $showName ? trim($person['users_name1'] !== null ? $person['users_name1'] . " " . $person['users_name2'] : (string) $person['crewAssignments_personName']) : ""; //Nobody, if it's vacant
        $estimate = ($type == "quote" and $person['crewAssignments_estimate'] == 1); //An invoice bills what it says
        if ($estimate) {
            $line['payments_comment'] .= " (" . $settings['labels']['estimate'] . ")";
            $staff['estimateNote'] = $settings['labels']['estimateNote'];
            //The usual note says what the lines are marked with, which the business can have its own word for
            if ($staff['estimateNote'] === DOCUMENT_LABELS['estimateNote']) $staff['estimateNote'] = str_replace("marked " . DOCUMENT_LABELS['estimate'], "marked " . $settings['labels']['estimate'], $staff['estimateNote']);
        }
        $line['printNames'] = $name === "" ? [] : [$name];
        $key = empty($options['groupCrew']) ? "line" . $line['payments_id'] : "crew" . json_encode([$line['payments_comment'], $line['payments_amountTotal']->getAmount(), $line['payments_discountPrice']->getAmount(), $line['crewBreakdown'], $estimate, $name !== "", $line['quoteSection'] ?? null]);
        if (!isset($printed[$key])) {
            $printed[$key] = $line;
            continue;
        }
        $group = &$printed[$key];
        $group['payments_quantity'] += $line['payments_quantity'];
        foreach (['payments_amountTotal', 'payments_discountPrice'] as $sum) $group[$sum] = $group[$sum]->add($line[$sum]);
        foreach ($line['crewBreakdown'] as $index => $part) $group['crewBreakdown'][$index]['total'] += $part['total'];
        $group['printNames'] = [...$group['printNames'], ...$line['printNames']];
        $group['quoteItems'] = [...($group['quoteItems'] ?? []), ...($line['quoteItems'] ?? [])];
        if (isset($line['quotePosition'])) $group['quotePosition'] = min($group['quotePosition'] ?? PHP_INT_MAX, $line['quotePosition']);
        unset($group);
    }
    //Someone in a group more than once, such as for two shifts, is named once with how many
    foreach ($printed as $key => $line) if (!empty($line['printNames'])) {
        $names = array_count_values($line['printNames']);
        $printed[$key]['printNames'] = array_map(function ($name, $times) { return $name . ($times > 1 ? " (x" . $times . ")" : ""); }, array_keys($names), $names);
    }
    $staff['printed'] = array_values($printed);
    return $financials;
}
