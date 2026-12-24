<?php
require_once __DIR__ . '/crewDocuments.php';

use Money\Currencies\ISOCurrencies;
use Money\Currency;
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
 *  - payments.(kind).unplaced and .unplacedTotal: the lines that aren't under a heading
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
        $financials['payments'][$kind]['unplacedTotal'] = array_reduce($unplaced, function ($total, $line) { return $total->add($line['payments_amountTotal']); }, new Money(0, new Currency($AUTH->data['instance']['instances_config_currency'])));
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
            foreach (["price", "discountPrice"] as $total) $section['totals'][$total] = $section['totals'][$total]->add($row['payment']['payments_amountTotal']);
        }
        foreach ($section['lines'] as $line) $rows[] = ["kind" => "note", "position" => $line['projectsQuoteLines_position'], "line" => $line];
        usort($rows, function ($a, $b) { return [$a['position'] === null, $a['position']] <=> [$b['position'] === null, $b['position']]; });
        $financials['quote']['sections'][$index] = ["rows" => $rows] + $section;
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
    return quoteLayoutArrange(crewDocumentFinancials($project, $financials, $type, $options, $settings), $kinds);
}

/**
 * The Quote Layout tab: every line, grouped into rows as a quote with the user's usual options prints them.
 *   sections     [{id, name, rows, units, total}] The project's headings. The total is what is printed for it, less the lines the user can't see the price of (partTotal)
 *   unplaced     [{name, rows}] The lines under no heading, in the groups and order they are printed in
 *   rows         [{kind (equipment, subHire, sales, staff or note), tag, items (keys, with commas), units, quantity, name, detail, price (Money, or null if it has none
 *                or the user can't see it), hidden (why it isn't printed, or null), line (a note line's row)}]. A row with more than one unit can be split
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
    $board = ["sections" => [], "unplaced" => [], "hiddenStaff" => 0];
    if (!$hasFinance) foreach (array_keys(QUOTE_LINE_OPTIONS) as $kind) $financials['payments'][$kind] = ["ledger" => []] + $financials['payments'][$kind];
    if (!$seePrice) foreach (["ledger", "muted"] as $list) {
        $lines = $financials['payments']['staff'][$list] ?? [];
        $financials['payments']['staff'][$list] = array_values(array_filter($lines, fn($line) => $line['crewAssignments_id'] === null));
        $board['hiddenStaff'] += count($lines) - count($financials['payments']['staff'][$list]);
    }
    $type = $AUTH->instancePermissionCheck("PROJECTS:QUOTES:VIEW") ? "quote" : "invoice"; //Only as a quote's crew lines are left out for those who can't see quotes
    $financials = quoteLayoutArrange(crewDocumentFinancials($project, quotePlacedFinancials($project, $financials), $type, ["groupCrew" => $options['groupCrew']], $settings), array_keys(QUOTE_LINE_OPTIONS));

    $equipmentRow = function ($type, $section, $isHidden) use ($names, $hasFinance) {
        $asset = $type['assets'][0];
        return [
            "kind" => "equipment", "tag" => $names['equipment'], "items" => implode(",", array_map(fn($item) => "asset:" . $item['assetsAssignments_id'] . ":" . $section, $type['assets'])),
            "units" => $type['totals']['quantity'], "quantity" => $type['totals']['quantity'], "name" => ($asset['manufacturers_id'] != 1 ? $asset['manufacturers_name'] . " - " : "") . $asset['assetTypes_name'], "detail" => "",
            "price" => $hasFinance ? $type['totals']['discountPrice'] : null, "hidden" => $isHidden ? "Left off quotes and invoices - still shown on delivery notes" : null, "line" => null,
        ];
    };
    $paymentRow = fn($kind, $payment, $isHidden) => [
        "kind" => $kind, "tag" => $names[$kind], "items" => implode(",", $payment['quoteItems']), "units" => count($payment['quoteItems']), "quantity" => (int) $payment['payments_quantity'], "name" => (string) $payment['payments_comment'],
        "detail" => implode(", ", $payment['printNames'] ?? []), "price" => $seePrice ? $payment['payments_amountTotal'] : null, "hidden" => $isHidden ? "Muted - not on documents or in what the client is charged" : null, "line" => null,
    ];
    $noteRow = fn($line) => [
        "kind" => "note", "tag" => $names['note'], "items" => "note:" . $line['projectsQuoteLines_id'], "units" => 1, "quantity" => $line['projectsQuoteLines_quantity'], "name" => $line['projectsQuoteLines_text'], "detail" => "",
        "price" => ($hasFinance and $line['price']->isPositive()) ? $line['price'] : null, "hidden" => null, "line" => $line,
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
                    $total = $total->subtract($row['payment']['payments_amountTotal']);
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
