<?php
/**
 * The Quote Builder's Quote lens (project/twigIncludes/quoteBuilder/quoteLens.twig): the classic Quote Layout tab's board,
 * which decides what each line is and where it is printed, with what else the lens shows and lets people change. The changes
 * themselves are made by the classic endpoints, so this asks for the same permissions as each of those.
 */
require_once __DIR__ . '/../bCMS/quoteLayout.php';
require_once __DIR__ . '/groups.php';
require_once __DIR__ . '/demand.php';

use Money\Currencies\ISOCurrencies;
use Money\Currency;
use Money\Formatter\DecimalMoneyFormatter;
use Money\Money;

/** How long the project's equipment is charged for, from projectFinance::durationMaths(): "1 week and 2 days" */
function quoteLensPeriod(array $priceMaths): string
{
    $parts = [];
    foreach (["weeks" => "week", "days" => "day"] as $key => $name) {
        $number = (int) $priceMaths[$key];
        if ($number > 0) $parts[] = "$number $name" . ($number == 1 ? "" : "s");
    }
    return $parts ? implode(" and ", $parts) : "No time";
}

/**
 * What the lens draws, from what projects/data.php works out for a project:
 *   board     quoteBoard(). Each row also has
 *                 charge     what it is charged for: how long, a set price, or nothing
 *                 discount   its discount as text ("10%"), or "" for none
 *                 comment    the comments of its assets
 *                 fields     what can be changed of it, and its value now (false if its units differ): any of quantity, price
 *                            (each), discount, charge, name, comment, hidden and publishedUsed
 *                 edit       what the endpoints need to change those: its kind and ids
 *                 remove     what the endpoint needs to take it off the project, or null if they can't
 *                 tab        where else it is changed, or null: [url, name] of a classic tab, or [lens, name] of another lens
 *             and each section its count of lines, and short, what is wanted under it that wasn't free (demand.php)
 *   items     The board's sections in their groups (quoteGroups()): [id, name, sections], and each group also has its lines and
 *             its total. grouped is whether there are any groups, and templates are what one can be started from
 *   can       What they can do: layout (headings, and where lines are), period (how long equipment is charged for), and
 *             discount, remove and select, if there are any lines to do that to. templates is saving and deleting them
 *   period    How long equipment is charged for, or null if that doesn't apply. periodDates is whether that is from the project's dates
 *   unplacedTotal, margin (Money, and marginPercent) if they can see what the project costs
 *   short     Everything the project is short of, whichever heading it is under, and unplacedShort those under none
 *   checks    What to look at before sending it: [id, text, detail, targets (the lines or headings it is about)]
 */
function quoteLens(array $project, array $financials, string $classicUrl): array
{
    global $AUTH;
    $currency = new Currency($AUTH->data['instance']['instances_config_currency']);
    $hasFinance = $project['features']['finance'];
    $board = quoteBoard($project, $financials);
    $canPayment = crewMoneyAccess($hasFinance)['setPrice'];
    $can = [
        "layout" => $AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:QUOTE_SECTIONS_AND_LINES"),
        "period" => ($project['features']['assets'] and $hasFinance and $AUTH->instancePermissionCheck("PROJECTS:EDIT:DATES")),
        "discount" => false, "remove" => false,
    ];
    $canAssign = $AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN");
    $canComment = $AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMNET_COMMENT");
    $canDeletePayment = ($hasFinance and $AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:DELETE"));

    //The records behind the lines
    $assignments = [];
    foreach (array_merge([$financials['assetsAssigned']], array_column($financials['assetsAssignedSUB'], "assets")) as $types) {
        foreach ($types as $type) foreach ($type['assets'] as $asset) $assignments[(int) $asset['assetsAssignments_id']] = $asset;
    }
    $payments = [];
    foreach (array_keys(QUOTE_LINE_OPTIONS) as $kind) foreach (["ledger", "muted"] as $list) {
        foreach ($financials['payments'][$kind][$list] ?? [] as $payment) $payments[quotePaymentKey($payment)] = $payment;
    }
    $percent = fn($discount) => str_replace(".", REGIONS[regionForBusiness()]['decimal'], (string) round((float) $discount, 2)) . "%";
    $shared = fn($values) => count(array_unique($values)) == 1 ? reset($values) : false;
    $period = quoteLensPeriod($financials['priceMaths']);

    $row = function ($row) use ($assignments, $payments, $percent, $shared, $period, $canPayment, $canAssign, $canComment, $canDeletePayment, $hasFinance, $classicUrl) {
        $edit = $row['edit'] ?? [];
        $row += ["charge" => "", "discount" => "", "comment" => "", "fields" => [], "remove" => null, "tab" => null];
        $row['edit'] = null;
        $items = quoteItemsParse($row['items']);
        if ($row['kind'] == "equipment") {
            $assets = array_values(array_intersect_key($assignments, array_flip(array_column($items, 1))));
            $ids = array_column($assets, "assetsAssignments_id");
            $first = $assets[0];
            $discount = $shared(array_map(fn($asset) => (float) $asset['assetsAssignments_discount'], $assets));
            $row['discount'] = $discount === false ? "Mixed" : ($discount > 0 ? $percent($discount) : "");
            $charge = $shared(array_map(fn($asset) => $asset['assetsAssignments_excludedFromTotals'] == 1 ? "Not charged" : ($asset['assetsAssignments_customPrice'] != null ? "Set price" : $period), $assets));
            $row['charge'] = $charge === false ? "Mixed" : $charge;
            //Only the notes that its columns don't say, such as a set price or whose published name it has
            $row['notes'] = array_values(array_filter($row['notes'], fn($note) => !preg_match('/ off$|^Some discounted$|^(Not|Some not) charged for$/', $note)));
            $comment = $shared(array_map(fn($asset) => trim((string) $asset['assetsAssignments_comment']), $assets));
            $row['comment'] = implode(" · ", array_unique(array_filter(array_map(fn($asset) => trim((string) $asset['assetsAssignments_comment']), $assets), fn($text) => $text !== "")));
            $whole = array_sum(array_column($assets, "assetsAssignments_quantity"));
            //Assets are booked one by one, except those that are only counted
            if ($canAssign and count($assets) == 1 and $first['assets_unserialized'] == 1 and $whole == $row['units']) $row['fields']['quantity'] = (int) $row['units'];
            foreach (["price" => "price", "discount" => "discount", "uncharged" => "charge", "hidden" => "hidden"] as $from => $to) if (isset($edit[$from])) $row['fields'][$to] = $edit[$from];
            if (!empty($edit['published'])) $row['fields']['publishedUsed'] = $edit['publishedUsed'];
            if ($canComment) $row['fields']['comment'] = $comment;
            if ($row['fields']) $row['edit'] = ["kind" => "equipment", "assignments" => $ids, "elsewhere" => $whole > $row['units'], "published" => $edit['published'] ?? null, "identity" => $edit['identity'] ?? null];
            if ($canAssign) $row['remove'] = ["kind" => "equipment", "ids" => $ids, "elsewhere" => $whole > $row['units']];
            return $row;
        }
        if ($row['kind'] == "note") {
            $id = $items[0][1];
            if ($hasFinance and $row['price'] !== null) $row['charge'] = "Fixed";
            if ($edit) {
                $row['edit'] = ["kind" => "note", "id" => $id];
                $row['fields'] = ["name" => $edit['name'], "quantity" => $edit['quantity']] + (isset($edit['unitPrice']) ? ["price" => $edit['unitPrice']] : []);
                $row['remove'] = ["kind" => "note", "ids" => [$id]];
            }
            return $row;
        }
        $payment = $payments[implode(":", array_slice($items[0], 0, 2))];
        if ($row['price'] !== null and $payment['payments_discount'] > 0) $row['discount'] = $percent($payment['payments_discount']);
        $row['notes'] = []; //Its discount, which has a column
        if ($payment['crewAssignments_id'] !== null) {
            //Worked out from the crew. Only here if they can see what crew are charged at
            if ($edit) $row['tab'] = $edit['tab'] == "#crew-view" ? ["lens" => "crew", "name" => "Crew"] : ["url" => $classicUrl . $edit['tab'], "name" => $edit['tabName']];
            return $row;
        }
        if ($row['price'] !== null) $row['charge'] = "Fixed";
        if ($canPayment) {
            $row['edit'] = ["kind" => "payment", "id" => (int) $payment['payments_id']];
            $amount = (new DecimalMoneyFormatter(new ISOCurrencies()))->format($payment['payments_amount']);
            $row['fields'] = ["name" => (string) $payment['payments_comment'], "quantity" => (int) $payment['payments_quantity'], "price" => $amount, "discount" => (float) $payment['payments_discount']];
        }
        if ($canDeletePayment) $row['remove'] = ["kind" => "payment", "ids" => [(int) $payment['payments_id']]];
        return $row;
    };

    $unplacedTotal = new Money(0, $currency);
    $checks = ["unplaced" => [], "unpriced" => [], "empty" => []];
    $check = function ($row) use (&$checks, &$can) {
        if (isset($row['fields']['discount'])) $can['discount'] = true;
        if ($row['remove']) $can['remove'] = true;
        //A line that isn't charged for, a note without a price and one that isn't printed are all meant to be like that
        if ($row['price'] !== null and $row['price']->isZero() and $row['hidden'] === null and $row['charge'] !== "Not charged" and $row['kind'] != "note") $checks['unpriced'][$row['items']] = $row['name'];
    };
    $short = quoteBuilderShort($project);
    $can['short'] = $short['can'];
    $can['subrent'] = ($project['features']['subrentals'] and $AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:CREATE")) ? $classicUrl . "#payments-view" : null;
    $shortUnder = [];
    foreach ($short['lines'] as $line) $shortUnder[in_array($line['section'], array_column($board['sections'], "id")) ? $line['section'] : 0][] = $line;
    foreach ($board['sections'] as $index => $section) {
        $section['short'] = $shortUnder[$section['id']] ?? [];
        $section['rows'] = array_map($row, $section['rows']);
        array_map($check, $section['rows']);
        $section['lines'] = count($section['rows']);
        if ($section['lines'] < 1) $checks['empty']["section:" . $section['id']] = $section['name'];
        $board['sections'][$index] = $section;
    }
    $board['unplacedLines'] = 0;
    foreach ($board['unplaced'] as $index => $group) {
        $group['rows'] = array_map($row, $group['rows']);
        array_map($check, $group['rows']);
        foreach ($group['rows'] as $line) {
            if ($line['hidden'] === null) $checks['unplaced'][$line['items']] = $line['name'];
            if ($line['price'] !== null and $line['hidden'] === null) $unplacedTotal = $unplacedTotal->add($line['price']);
        }
        $board['unplacedLines'] += count($group['rows']);
        $board['unplaced'][$index] = $group;
    }
    $items = quoteGroups((int) $project['projects_id'], $board['sections'], "id");
    foreach ($items as $index => $item) if ($item['id']) {
        $items[$index]['lines'] = array_sum(array_column($item['sections'], "lines"));
        $items[$index]['total'] = array_reduce($item['sections'], fn($total, $section) => $total->add($section['total']), new Money(0, $currency));
        $items[$index]['partTotal'] = in_array(true, array_column($item['sections'], "partTotal"));
    }
    $can['templates'] = ($can['layout'] and $AUTH->instancePermissionCheck(QUOTE_GROUP_TEMPLATE_PERMISSION));
    $can['select'] = ($can['layout'] or $can['discount'] or $can['remove']);
    //Every line is under no heading if there are none, which is how a quote without them is printed
    if (count($board['sections']) < 1) $checks['unplaced'] = [];
    $texts = [
        "unplaced" => ["line under no heading", "lines under no heading", "Printed after the headings, with others of their kind."],
        "unpriced" => ["line with no price", "lines with no price", null],
        "empty" => ["empty heading", "empty headings", null],
    ];
    $list = [];
    foreach (array_filter($checks) as $id => $found) {
        $names = array_slice(array_unique(array_values($found)), 0, 3);
        $list[] = [
            "id" => $id, "text" => count($found) . " " . $texts[$id][count($found) == 1 ? 0 : 1], "targets" => array_map("strval", array_keys($found)),
            "detail" => $texts[$id][2] ?? implode(", ", $names) . (count($found) > count($names) ? " and more" : "") . ($id == "empty" ? ". Not printed until there is a line under " . (count($found) == 1 ? "it." : "them.") : ""),
        ];
    }

    if ($short['lines']) array_unshift($list, [
        "id" => "short", "text" => array_sum(array_column($short['lines'], "quantity")) . " short", "targets" => array_map(fn($line) => "short:" . $line['id'], $short['lines']),
        "detail" => implode(", ", array_map(fn($line) => $line['quantity'] . " × " . $line['name'], array_slice($short['lines'], 0, 3))) . (count($short['lines']) > 3 ? " and more" : "") . ". Not priced or printed.",
    ]);

    $lens = ["short" => $short['lines'], "unplacedShort" => $shortUnder[0] ?? [], "board" => $board, "items" => $items, "grouped" => count(array_filter(array_column($items, "id"))) > 0, "templates" => $can['layout'] ? quoteGroupTemplates() : [], "can" => $can, "period" => ($project['features']['assets'] and $hasFinance) ? $period : null,
        "periodDates" => ($project['projects_dates_finances_days'] === null and $project['projects_dates_finances_weeks'] === null), "unplacedTotal" => $unplacedTotal, "checks" => $list];
    //What the Finance tab says the project costs, off what the client is charged
    if (isset($financials['costs'])) {
        $total = $financials['payments']['subTotal'];
        $lens['margin'] = $total->subtract($financials['costs']);
        $lens['marginPercent'] = $total->isPositive() ? $percent(round($lens['margin']->getAmount() / $total->getAmount() * 100, 1)) : null;
    }
    return $lens;
}
