<?php
require_once __DIR__ . '/crewDocuments.php';

use Money\Currencies\ISOCurrencies;
use Money\Currency;
use Money\Formatter\DecimalMoneyFormatter;
use Money\Formatter\IntlMoneyFormatter;
use Money\Money;

/**
 * Where a project's lines are on its quote, invoice and delivery note: which of the project's own headings (quote sections)
 * each is under and in what order, or under none, when it is printed with others of its kind as it always was.
 *
 * Only where a line is printed. Its kind, and so every total, report and snapshot, is what it was: a subrental under
 * "Lighting" is still a subrental.
 *
 * A line is named by its key, as in a document's snapshot (Documents/contract.php): asset:(assetsAssignments_id),
 * note:(projectsQuoteLines_id), crew:(crewAssignments_id) for the Staff line of someone on the crew, and
 * payment:(payments_id) for any other subrental, sale or staff line. The units of an assignment can be in several places, so
 * asset:12:34 is those under heading 34, asset:12:0 those under none, and asset:12 all of them.
 *
 * Each of these has a position under its heading. Those without one come after the others, in the usual order: equipment by
 * category, subrentals, sales, staff, then note lines.
 */

//The kinds of line besides equipment and notes, and the option of a document that prints each
const QUOTE_LINE_OPTIONS = ["subHire" => "subHires", "sales" => "sales", "staff" => "staff"];
const QUOTE_LAYOUT_MAX_ITEMS = 20000;

/** Line keys from "asset:12:34,note:5" as [[kind, id, section or null]], or null if any isn't one */
function quoteItemsParse($text): ?array
{
    if (!is_string($text)) return null;
    $items = [];
    foreach (explode(",", $text) as $item) {
        if (!preg_match('/^(?:(asset):(\d{1,9})(?::(\d{1,9}))?|(note|payment|crew):(\d{1,9}))$/D', $item, $match)) return null;
        $items[$item] = $match[1] !== "" ? [$match[1], (int) $match[2], isset($match[3]) ? (int) $match[3] : null] : [$match[4], (int) $match[5], null];
    }
    return count($items) > QUOTE_LAYOUT_MAX_ITEMS ? null : array_values($items);
}

/** The key of a subrental, sale or staff line from projectFinancials() */
function quotePaymentKey(array $payment): string
{
    return $payment['crewAssignments_id'] !== null ? "crew:" . $payment['crewAssignments_id'] : "payment:" . $payment['payments_id'];
}

/**
 * A project's financials with each subrental, sale and staff line's quoteItems (its key), and the quoteSection and
 * quotePosition it is placed at, or null. This goes before crewDocumentFinancials(), which only puts crew together that are
 * in the same place
 */
function quotePlacedFinancials(array $project, array $financials): array
{
    global $DBLIB;
    $placed = [];
    $sections = array_column($financials['quote']['sections'], "projectsQuoteSections_id");
    if (count($sections) > 0) {
        $DBLIB->where("projects_id", $project['projects_id']);
        $DBLIB->where("projectsQuoteSections_id", $sections, "IN");
        foreach ($DBLIB->get("projectsQuotePlacements") ?: [] as $row) $placed[$row['crewAssignments_id'] !== null ? "crew:" . $row['crewAssignments_id'] : "payment:" . $row['payments_id']] = $row;
    }
    foreach (array_keys(QUOTE_LINE_OPTIONS) as $kind) foreach (["ledger", "muted"] as $list) foreach ($financials['payments'][$kind][$list] ?? [] as $index => $payment) {
        $key = quotePaymentKey($payment);
        $financials['payments'][$kind][$list][$index] += ["quoteItems" => [$key], "quoteSection" => $placed[$key]['projectsQuoteSections_id'] ?? null, "quotePosition" => $placed[$key]['projectsQuotePlacements_position'] ?? null];
    }
    return $financials;
}

/**
 * Puts a project's lines where a document prints them. Adds:
 *  - quote.sections[].rows: what is under each heading, in order: [kind, position, and type, line or payment], with the
 *    lines placed there counted in the heading's totals
 *  - payments.(kind).unplaced, .unplacedTotal and .unplacedDiscountTotal: the lines that aren't under a heading, and what they come to before and after discounts
 * $kinds are the kinds of line the document prints (keys of QUOTE_LINE_OPTIONS). The lines of any other are left out.
 */
function quoteLayoutArrange(array $financials, array $kinds): array
{
    global $AUTH;
    $payments = [];
    foreach (array_keys(QUOTE_LINE_OPTIONS) as $kind) {
        $lines = $financials['payments'][$kind][$kind == "staff" ? "printed" : "ledger"];
        $unplaced = [];
        foreach ($lines as $line) {
            if (($line['quoteSection'] ?? null) === null) $unplaced[] = $line;
            elseif (in_array($kind, $kinds, true)) $payments[$line['quoteSection']][] = ["kind" => $kind, "position" => $line['quotePosition'], "payment" => $line];
        }
        $financials['payments'][$kind]['unplaced'] = $unplaced;
        foreach (["unplacedTotal" => "payments_amountTotal", "unplacedDiscountTotal" => "payments_discountPrice"] as $total => $price) {
            $financials['payments'][$kind][$total] = array_reduce($unplaced, function ($sum, $line) use ($price) { return $sum->add($line[$price]); }, new Money(0, new Currency($AUTH->data['instance']['instances_config_currency'])));
        }
    }
    foreach ($financials['quote']['sections'] as $index => $section) {
        $id = $section['projectsQuoteSections_id'];
        $rows = [];
        foreach ($section['types'] as $type) {
            $position = null;
            foreach ($type['assets'] as $asset) foreach ($asset['quoteAllocations'] as $allocation) {
                if ($allocation['projectsQuoteSections_id'] == $id and $allocation['projectsQuoteAllocations_position'] !== null) $position = min($position ?? PHP_INT_MAX, $allocation['projectsQuoteAllocations_position']);
            }
            $rows[] = ["kind" => "equipment", "position" => $position, "type" => $type];
        }
        foreach ($payments[$id] ?? [] as $row) {
            $rows[] = $row;
            foreach (["price" => "payments_amountTotal", "discountPrice" => "payments_discountPrice"] as $total => $price) $section['totals'][$total] = $section['totals'][$total]->add($row['payment'][$price]);
        }
        foreach ($section['lines'] as $line) $rows[] = ["kind" => "note", "position" => $line['projectsQuoteLines_position'], "line" => $line];
        usort($rows, function ($a, $b) { return [$a['position'] === null, $a['position']] <=> [$b['position'] === null, $b['position']]; });
        $financials['quote']['sections'][$index] = ["rows" => $rows] + $section;
    }
    return $financials;
}

/** A project's financials without the lines its type doesn't include: sales, subrentals, and staff who are its crew. Its totals still count any it has */
function quoteTypeFinancials(array $project, array $financials): array
{
    $features = projectTypeFeatures($project);
    foreach (["subHire" => "subrentals", "sales" => "sales", "staff" => "finance"] as $kind => $feature) {
        if (!$features[$feature]) $financials['payments'][$kind] = ["ledger" => [], "muted" => []] + $financials['payments'][$kind];
        elseif ($kind == "staff" and !$features['crew']) foreach (["ledger", "muted"] as $list) {
            $financials['payments'][$kind][$list] = array_values(array_filter($financials['payments'][$kind][$list] ?? [], fn($line) => $line['crewAssignments_id'] === null));
        }
    }
    return $financials;
}

/**
 * A project's financials as a document prints them: crewDocumentFinancials(), with each line in its place. A document that
 * doesn't list the equipment has no headings, so everything is printed with its kind
 */
function quoteDocumentFinancials(array $project, array $financials, string $type, array $options, array $settings): array
{
    if (!empty($options['assets']) and $project['projectsTypes_config_assets'] == 1) $financials = quotePlacedFinancials($project, $financials);
    $kinds = $project['projectsTypes_config_finance'] == 1 ? array_keys(array_filter(QUOTE_LINE_OPTIONS, fn($option) => !empty($options[$option]))) : [];
    $financials = quoteLayoutArrange(crewDocumentFinancials($project, quoteTypeFinancials($project, $financials), $type, $options, $settings), $kinds);
    return empty($options['subHiresAsEquipment']) ? $financials : quoteSubrentalsAsEquipment($financials);
}

/**
 * A document's financials (quoteDocumentFinancials()) for a client who isn't to be told that anything was subrented: the
 * subrental lines have no supplier and are in date order, what they come to is in the equipment's totals (prices) in place
 * of their own, and payments.subHire.asEquipment tells the templates not to call them subrentals
 */
function quoteSubrentalsAsEquipment(array $financials): array
{
    $subHire = &$financials['payments']['subHire'];
    foreach (["ledger", "unplaced"] as $list) {
        foreach ($subHire[$list] as $key => $line) $subHire[$list][$key]['payments_supplier'] = "";
        usort($subHire[$list], function ($a, $b) { return [$a['payments_date'], $a['payments_id']] <=> [$b['payments_date'], $b['payments_id']]; });
    }
    $prices = &$financials['prices'];
    $prices['subTotal'] = $prices['subTotal']->add($subHire['total'], $subHire['discounts']);
    $prices['discounts'] = $prices['discounts']->add($subHire['discounts']);
    $prices['total'] = $prices['total']->add($subHire['total']);
    $subHire['total'] = $subHire['total']->multiply(0);
    $subHire['discounts'] = $subHire['discounts']->multiply(0);
    $subHire['asEquipment'] = true;
    return $financials;
}

/**
 * The Quote Layout tab: every line, grouped into rows as a quote with the user's usual options prints them.
 *   sections     [{id, name, rows, units, total}] The project's headings. The total is what is printed for it, less the lines the user can't see the price of (partTotal)
 *   unplaced     [{name, rows}] The lines under no heading, in the groups and order they are printed in
 *   rows         [{kind (equipment, subHire, sales, staff or note), tag, items (keys, with commas), units, quantity, name, detail, price (Money, or null if it has none
 *                or the user can't see it), hidden (why it isn't printed, or null), notes (what else to say of it: its discount and the like),
 *                edit (what the user can change of it, as the row's controls need it, or null)}]. A row with more than one unit can be split
 *   edits        Whether the user can change anything on the board
 *   published    Whether every asset is shown by its published name, or null if the project doesn't list any assets
 *   hiddenStaff  How many crew lines there are that the user can't see, as they give away their prices
 */
function quoteBoard(array $project, array $financials): array
{
    global $AUTH;
    $currency = new Currency($AUTH->data['instance']['instances_config_currency']);
    $formatter = new IntlMoneyFormatter(new NumberFormatter(moneyLocale(), NumberFormatter::CURRENCY), new ISOCurrencies());
    $settings = documentSettings();
    $hasFinance = $project['projectsTypes_config_finance'] == 1;
    $seePrice = crewMoneyAccess($hasFinance)['seePrice']; //As the Finance tab. Equipment and note lines have theirs wherever the project has finances, as on the Assets List
    $options = array_replace(["publishedNames" => true, "mergePublishedNames" => false, "groupCrew" => true], $settings['defaults']['quote'], documentUserDefaults()['quote']);
    //What the user can change, by the permissions of the endpoints that change it
    $canLayout = $AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:QUOTE_SECTIONS_AND_LINES");
    $canDiscount = ($hasFinance and $AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:DISCOUNT"));
    $canPrice = ($hasFinance and $AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:CUSTOM_PRICE"));
    $seeCrew = ($project['projectsTypes_config_crew'] == 1 and $AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:VIEW"));
    $canPayment = crewMoneyAccess($hasFinance)['setPrice'];
    $names = [
        "equipment" => "Equipment", "subHire" => subrentalLabel("Subrental"), "sales" => "Sale", "staff" => "Labor", "note" => "Note",
    ];

    //Lay the equipment out again: the project's own layout has what everything really is, and the hidden lines with the others
    $assets = [];
    if ($project['projectsTypes_config_assets'] == 1) foreach (array_merge([$financials['assetsAssigned']], array_column($financials['assetsAssignedSUB'], "assets")) as $types) {
        foreach ($types as $type) array_push($assets, ...$type['assets']);
    }
    usort($assets, function ($a, $b) { return [$a['assetCategories_rank'], $a['assetCategories_id'], $a['assetTypes_id']] <=> [$b['assetCategories_rank'], $b['assetCategories_id'], $b['assetTypes_id']]; });
    $sections = array_map(fn($section) => array_intersect_key($section, array_flip(["projectsQuoteSections_id", "projectsQuoteSections_name", "projectsQuoteSections_rank"])), $financials['quote']['sections']);
    $published = $options['publishedNames'] ? ($options['mergePublishedNames'] ? "merge" : "show") : false;
    $layout = fn($hidden) => projectQuoteLayout($project, $sections, [], array_filter($assets, fn($asset) => ($asset['assetsAssignments_hidden'] == 1) === $hidden), $financials['assetsAssignedSUB'], $formatter, false, $published);
    $hidden = $layout(true);
    $financials['quote'] = $layout(false);

    //The crew's lines say what they are charged at
    $hasAssets = $project['projectsTypes_config_assets'] == 1;
    $board = [
        "sections" => [], "unplaced" => [], "hiddenStaff" => 0, "edits" => ($canLayout or $canPayment or ($hasAssets and ($canDiscount or $canPrice))),
        "published" => $hasAssets ? ($project['projects_publishedNames'] ?? 0) == 1 : null,
    ];
    $financials = quoteTypeFinancials($project, $financials);
    if (!$seePrice) foreach (["ledger", "muted"] as $list) {
        $lines = $financials['payments']['staff'][$list] ?? [];
        $financials['payments']['staff'][$list] = array_values(array_filter($lines, fn($line) => $line['crewAssignments_id'] === null));
        $board['hiddenStaff'] += count($lines) - count($financials['payments']['staff'][$list]);
    }
    $type = $AUTH->instancePermissionCheck("PROJECTS:QUOTES:VIEW") ? "quote" : "invoice"; //Only as a quote's crew lines are left out for those who can't see quotes
    $financials = quoteLayoutArrange(crewDocumentFinancials($project, quotePlacedFinancials($project, $financials), $type, ["groupCrew" => $options['groupCrew']], $settings), array_keys(QUOTE_LINE_OPTIONS));

    $assignments = array_column($assets, null, "assetsAssignments_id"); //As they really are, not as this row prints them
    //The one value they all have, or false if they differ
    $shared = fn($values) => count(array_unique($values)) == 1 ? reset($values) : false;
    $percent = fn($discount) => str_replace(".", REGIONS[regionForBusiness()]['decimal'], (string) round((float) $discount, 2)) . "% off";
    $equipmentRow = function ($type, $section, $isHidden) use ($names, $hasFinance, $assignments, $shared, $percent, $formatter, $currency, $canLayout, $canDiscount, $canPrice) {
        $asset = $type['assets'][0];
        $rows = array_values(array_intersect_key($assignments, array_flip(array_column($type['assets'], "assetsAssignments_id"))));
        $identity = fn($row) => ($row['manufacturers_id'] != 1 ? $row['manufacturers_name'] . " - " : "") . $row['assetTypes_name'];
        $discount = $shared(array_map(fn($row) => (float) $row['assetsAssignments_discount'], $rows));
        $price = $shared(array_map(fn($row) => (int) $row['assetsAssignments_customPrice'], $rows)); //0 is none
        $uncharged = $shared(array_map(fn($row) => (int) $row['assetsAssignments_excludedFromTotals'], $rows));
        $publishedNames = array_values(array_unique(array_filter(array_map(fn($row) => trim((string) $row['assets_publishedName']), $rows), fn($name) => $name !== "")));
        $notes = [];
        if ($asset['publishedNameShown']) $notes[] = "Published name of " . implode(", ", array_unique(array_map($identity, $rows)));
        if ($hasFinance) {
            if ($uncharged !== 0) $notes[] = $uncharged ? "Not charged for" : "Some not charged for";
            if ($price !== 0) $notes[] = $price ? "Set price: " . $formatter->format(new Money($price, $currency)) . " each" : "Some have a set price";
            if ($discount !== 0.0) $notes[] = $discount ? $percent($discount) : "Some discounted";
        }
        $edit = [];
        if ($canDiscount) $edit['discount'] = $discount;
        if ($canPrice) $edit += ["price" => $price === false ? false : ($price ? (new DecimalMoneyFormatter(new ISOCurrencies()))->format(new Money($price, $currency)) : ""), "uncharged" => $uncharged];
        if ($canLayout) $edit += [
            "hidden" => $isHidden ? 1 : 0,
            "published" => $publishedNames ? implode(", ", $publishedNames) : null, "identity" => implode(", ", array_unique(array_map($identity, $rows))),
            "publishedUsed" => $shared(array_map(fn($row) => (int) $row['assetsAssignments_publishedName'], array_filter($rows, fn($row) => trim((string) $row['assets_publishedName']) !== ""))),
        ];
        //A control changes the whole of an assignment, wherever its units are printed
        if ($edit) $edit += ["assignments" => array_column($rows, "assetsAssignments_id"), "elsewhere" => array_sum(array_map(fn($row) => max(1, (int) $row['assetsAssignments_quantity']), $rows)) > $type['totals']['quantity']];
        return [
            "kind" => "equipment", "tag" => $names['equipment'], "items" => implode(",", array_map(fn($item) => "asset:" . $item['assetsAssignments_id'] . ":" . $section, $type['assets'])),
            "units" => $type['totals']['quantity'], "quantity" => $type['totals']['quantity'], "name" => $identity($asset), "detail" => "",
            "price" => $hasFinance ? $type['totals']['discountPrice'] : null, "hidden" => $isHidden ? "Left off quotes and invoices - still shown on delivery notes" : null, "notes" => $notes, "edit" => $edit ?: null,
        ];
    };
    $paymentRow = function ($kind, $payment, $isHidden) use ($names, $seePrice, $percent, $canPayment, $seeCrew) {
        $edit = null;
        //Who is on the crew has their line worked out from the Crew tab, and other staff lines are typed in on the Finance tab
        if ($kind == "staff") {
            if ($payment['crewAssignments_id'] === null) $edit = $seePrice ? ["tab" => "#payments-view", "tabName" => "Finance"] : null;
            elseif ($seeCrew) $edit = ["tab" => "#crew-view", "tabName" => "Crew"];
        }
        elseif ($canPayment) $edit = [
            "payment" => (int) $payment['payments_id'], "name" => (string) $payment['payments_comment'], "discount" => (float) $payment['payments_discount'],
            "unitPrice" => (new DecimalMoneyFormatter(new ISOCurrencies()))->format($payment['payments_amount']), "quantity" => (int) $payment['payments_quantity'],
        ];
        return [
            "kind" => $kind, "tag" => $names[$kind], "items" => implode(",", $payment['quoteItems']), "units" => count($payment['quoteItems']), "quantity" => (int) $payment['payments_quantity'], "name" => (string) $payment['payments_comment'],
            "detail" => implode(", ", $payment['printNames'] ?? []), "price" => $seePrice ? $payment['payments_discountPrice'] : null, "hidden" => $isHidden ? "Muted - not on documents or in what the client is charged" : null,
            "notes" => ($seePrice and $payment['payments_discount'] > 0) ? [$percent($payment['payments_discount'])] : [], "edit" => $edit,
        ];
    };
    $noteRow = fn($line) => [
        "kind" => "note", "tag" => $names['note'], "items" => "note:" . $line['projectsQuoteLines_id'], "units" => 1, "quantity" => $line['projectsQuoteLines_quantity'], "name" => $line['projectsQuoteLines_text'], "detail" => "",
        "price" => ($hasFinance and $line['price']->isPositive()) ? $line['price'] : null, "hidden" => null, "notes" => [],
        "edit" => $canLayout ? ["note" => (int) $line['projectsQuoteLines_id'], "name" => $line['projectsQuoteLines_text'], "quantity" => (int) $line['projectsQuoteLines_quantity']]
            + ($hasFinance ? ["unitPrice" => $line['unitPrice']->isPositive() ? (new DecimalMoneyFormatter(new ISOCurrencies()))->format($line['unitPrice']) : ""] : []) : null,
    ];

    foreach ($financials['quote']['sections'] as $index => $section) {
        $id = $section['projectsQuoteSections_id'];
        $total = $section['totals']['discountPrice'];
        $units = $section['totals']['quantity'];
        $part = false;
        $rows = []; //With where they go, as the lines that aren't printed have a position too
        foreach ($section['rows'] as $row) {
            if ($row['kind'] == "equipment") $rows[] = [$row['position'], $equipmentRow($row['type'], $id, false)];
            elseif ($row['kind'] == "note") $rows[] = [$row['position'], $noteRow($row['line'])];
            else {
                $rows[] = [$row['position'], $paymentRow($row['kind'], $row['payment'], false)];
                if ($row['kind'] != "staff") $units += $row['payment']['payments_quantity'];
                if (!$seePrice) {
                    $total = $total->subtract($row['payment']['payments_discountPrice']);
                    $part = true;
                }
            }
        }
        foreach (quoteLayoutArrange(["quote" => ["sections" => [$hidden['sections'][$index]]]] + $financials, [])['quote']['sections'][0]['rows'] as $row) {
            if ($row['kind'] == "equipment") $rows[] = [$row['position'], $equipmentRow($row['type'], $id, true)];
        }
        if ($hasFinance) foreach (array_keys(QUOTE_LINE_OPTIONS) as $kind) foreach ($financials['payments'][$kind]['muted'] ?? [] as $payment) {
            if ($payment['quoteSection'] == $id) $rows[] = [$payment['quotePosition'], $paymentRow($kind, $payment, true)];
        }
        usort($rows, fn($a, $b) => [$a[0] === null, $a[0]] <=> [$b[0] === null, $b[0]]);
        $board['sections'][] = ["id" => $id, "name" => $section['projectsQuoteSections_name'], "rows" => array_column($rows, 1), "units" => $units, "total" => $hasFinance ? $total : null, "partTotal" => $part];
    }

    //In the order documents print them: this business's equipment, other businesses', note lines, then the finance lines
    $groups = [];
    $category = function ($types, $prefix, $isHidden) use (&$groups, $equipmentRow) {
        foreach ($types as $type) $groups[$prefix . $type['assets'][0]['assetCategories_name']][] = $equipmentRow($type, 0, $isHidden);
    };
    foreach ([[$financials['quote'], false], [$hidden, true]] as [$quote, $isHidden]) $category($quote['unsectioned'], "", $isHidden);
    foreach ([[$financials['quote'], false], [$hidden, true]] as [$quote, $isHidden]) foreach ($quote['unsectionedSUB'] as $instance) $category($instance['assets'], $instance['instance']['instances_name'] . " Equipment: ", $isHidden);
    foreach ($groups as $name => $rows) $board['unplaced'][] = ["name" => (string) $name, "rows" => $rows];
    if ($financials['quote']['lines']) $board['unplaced'][] = ["name" => $settings['labels']['otherItems'], "rows" => array_map($noteRow, $financials['quote']['lines'])];
    if ($hasFinance) foreach (["subHire" => subrentalLabel("Subrentals"), "sales" => $settings['labels']['sales'], "staff" => $settings['labels']['staff']] as $kind => $name) {
        $rows = array_map(fn($payment) => $paymentRow($kind, $payment, false), $financials['payments'][$kind]['unplaced']);
        foreach ($financials['payments'][$kind]['muted'] ?? [] as $payment) if ($payment['quoteSection'] === null) $rows[] = $paymentRow($kind, $payment, true);
        if ($rows) $board['unplaced'][] = ["name" => $name, "rows" => $rows];
    }
    return $board;
}
