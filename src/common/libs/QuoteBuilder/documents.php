<?php
/**
 * The Quote Builder's documents (project/builderPdf.php). What a document says, its number and where it is kept are worked
 * out by classic's own page (project/projectInvoice.php), so the two can't differ. This only changes which template draws
 * it, and adds what only the builder has: groups, each holding some of the project's headings (sections).
 */
use Money\Currency;
use Money\Money;

//The documents that can print one group by itself. An invoice says itself what it bills
const QUOTE_BUILDER_ONE_GROUP_TYPES = ["quote", "deliveryNote"];

/**
 * The project's groups in order, as [{id, name, sections: [projectsQuoteSections_id]}], or [] if it has none.
 * This is the one place that knows where groups come from: quoteBuilderGroups($projectId) in groups.php, once there is one.
 */
function quoteDocumentGroups(int $projectId): array
{
    $groupsFile = __DIR__ . "/groups.php";
    if (is_file($groupsFile)) require_once $groupsFile;
    return function_exists("quoteBuilderGroups") ? quoteBuilderGroups($projectId) : [];
}

/** Stands in for Twig in projectInvoice.php: draws documents with the builder's templates, and everything else as it is */
final class quoteBuilderDocumentTwig
{
    public function __construct(private \Twig\Environment $twig, private int $onlyGroup = 0)
    {
    }

    public function render($name, array $context = []): string
    {
        if ($name !== "project/pdf.twig") return $this->twig->render($name, $context);
        return $this->twig->render("project/twigIncludes/quoteBuilder/documents/pdf.twig", quoteDocumentWithGroups($context, $this->onlyGroup));
    }

    public function __call($method, $arguments)
    {
        return $this->twig->$method(...$arguments);
    }
}

/** What classic's page gives its template, with the groups of the project and its sub-projects added. Unchanged if they have none */
function quoteDocumentWithGroups(array $data, int $onlyGroup = 0): array
{
    if (!in_array($data['documentType'], ["quote", "invoice", "deliveryNote"], true) or empty($data['GET']['assets']) or $data['project']['projectsTypes_config_assets'] != 1) return $data; //No headings are printed
    if ($onlyGroup > 0) {
        //Part of the project: nothing that is about all of it, and no other project
        $data['CHILDREN'] = [];
        $data['GET'] = array_replace($data['GET'], ["finance" => false, "totalmass" => false, "totalvalue" => false, "groupSummary" => false, "groupSubtotals" => "on"]);
        if ($data['documentType'] == "quote") {
            $data['DOCUMENTNUMBER'] = ["documents_prefix" => DocumentNumbers::prefix("quote"), "documents_number" => "DRAFT", "documents_revision" => 1];
            $data['DOCUMENTNUMBERPRINTED'] = DocumentNumbers::printed($data['DOCUMENTNUMBER']);
        }
    }
    $grouped = fn(array $project, array $financials) => quoteDocumentGrouped($financials, quoteDocumentGroups((int) $project['projects_id']), $project['projectsTypes_config_finance'] == 1 ? $data['GET'] : array_diff_key($data['GET'], array_flip(QUOTE_LINE_OPTIONS)), $onlyGroup);
    $data['FINANCIALS'] = $grouped($data['project'], $data['FINANCIALS']);
    if ($onlyGroup > 0) $data['SUPERSEDES'] = $data['FINANCIALS']['quote']['onlyGroup'] . " only";
    foreach ($data['CHILDREN'] as $key => $child) $data['CHILDREN'][$key]['FINANCIALS'] = $grouped($child['project'], $child['FINANCIALS']);
    return $data;
}

/**
 * A document's financials (quoteDocumentFinancials()) with its headings put under their groups. A group is printed where
 * the first of its headings is. Adds:
 *  - quote.sections[].group: {name (or null), starts, newPage, total (what the group comes to, on its last heading), subtotal (whether the heading prints its own)}
 *  - quote.groupSummary: [{name (null for everything outside a group), quantity, price, discountPrice}]
 *  - quote.onlyGroup: the name of the one group printed, if $onlyGroup asks for one. Everything outside it is left out
 */
function quoteDocumentGrouped(array $financials, array $groups, array $options, int $onlyGroup = 0): array
{
    global $AUTH;
    if ($onlyGroup > 0) $groups = array_values(array_filter($groups, fn($group) => $group['id'] == $onlyGroup));
    if (!$groups) return $financials;
    $quote = $financials['quote'];
    $zero = new Money(0, new Currency($AUTH->data['instance']['instances_config_currency']));

    //The headings with anything under them, which are those printed, each group's together
    $sections = array_column(array_filter($quote['sections'], fn($section) => count($section['rows']) > 0), null, "projectsQuoteSections_id");
    $runs = []; //[group or null, its headings]
    $groupOf = [];
    foreach ($groups as $index => $group) foreach ($group['sections'] as $id) $groupOf[$id] = $index;
    foreach ($sections as $id => $section) {
        $index = $groupOf[$id] ?? null;
        if ($index !== null) $runs["group" . $index] ??= ["group" => $groups[$index], "sections" => array_values(array_filter(array_map(fn($id) => $sections[$id] ?? null, $groups[$index]['sections'])))];
        elseif ($onlyGroup === 0) $runs["section" . $id] = ["group" => null, "sections" => [$section]];
    }

    $printed = [];
    $summary = [];
    $outside = ["name" => null, "quantity" => 0, "price" => $zero, "discountPrice" => $zero];
    $wasGrouped = false;
    foreach ($runs as $run) {
        $total = ["name" => $run['group']['name'] ?? null, "quantity" => 0, "price" => $zero, "discountPrice" => $zero];
        foreach ($run['sections'] as $section) $total = quoteDocumentTotal($total, quoteDocumentUnits($section['rows']), $section['totals']['price'], $section['totals']['discountPrice']);
        if ($run['group']) $summary[] = $total;
        else $outside = quoteDocumentTotal($outside, $total['quantity'], $total['price'], $total['discountPrice']);
        foreach ($run['sections'] as $index => $section) {
            $printed[] = ["group" => [
                "name" => $total['name'], "starts" => ($run['group'] and $index === 0),
                "newPage" => (!empty($options['groupPageBreaks']) and $index === 0 and $printed and ($run['group'] or $wasGrouped)),
                "total" => ($run['group'] and !empty($options['groupSubtotals']) and $index === count($run['sections']) - 1) ? $total : null,
                "subtotal" => !empty($options['sectionSubtotals']),
            ]] + $section;
        }
        $wasGrouped = (bool) $run['group'];
    }
    $quote['sections'] = $printed;

    if ($onlyGroup > 0) {
        $quote = array_replace($quote, ["onlyGroup" => $groups[0]['name'], "unsectioned" => [], "unsectionedSUB" => [], "lines" => []]);
        $rows = array_merge(...array_column($printed, "rows"));
        $quote['typeCount'] = count(array_unique(array_merge(...array_map(fn($row) => array_column($row['type']['assets'] ?? [], "assetTypes_id"), $rows))));
        foreach (array_keys(QUOTE_LINE_OPTIONS) as $kind) $financials['payments'][$kind]['unplaced'] = [];
        if (!in_array("staff", array_column($rows, "kind"), true)) $financials['payments']['staff']['estimateNote'] = null;
        return array_replace($financials, ["quote" => $quote]);
    }

    //What is printed under no heading
    foreach (array_merge($quote['unsectioned'], ...array_column($quote['unsectionedSUB'], "assets")) as $type) $outside = quoteDocumentTotal($outside, $type['totals']['quantity'], $type['totals']['price'], $type['totals']['discountPrice']);
    foreach ($quote['lines'] as $line) $outside = quoteDocumentTotal($outside, $line['projectsQuoteLines_quantity'], $line['price'], $line['price']);
    foreach (QUOTE_LINE_OPTIONS as $kind => $option) {
        if (empty($options[$option])) continue;
        $unplaced = $financials['payments'][$kind];
        if ($unplaced['unplaced']) $outside = quoteDocumentTotal($outside, $kind == "staff" ? 0 : array_sum(array_column($unplaced['unplaced'], "payments_quantity")), $unplaced['unplacedTotal'], $unplaced['unplacedDiscountTotal']);
    }
    if ($outside['quantity'] > 0 or !$outside['price']->isZero()) $summary[] = $outside;
    $quote['groupSummary'] = (!empty($options['groupSummary']) and array_filter($summary, fn($row) => $row['name'] !== null)) ? $summary : [];
    return array_replace($financials, ["quote" => $quote]);
}

function quoteDocumentTotal(array $total, $quantity, Money $price, Money $discountPrice): array
{
    return array_replace($total, ["quantity" => $total['quantity'] + $quantity, "price" => $total['price']->add($price), "discountPrice" => $total['discountPrice']->add($discountPrice)]);
}

/** How many things a heading's rows are, as a delivery note counts them: not the staff */
function quoteDocumentUnits(array $rows): int
{
    return (int) array_sum(array_map(fn($row) => isset($row['type']) ? $row['type']['totals']['quantity'] : (isset($row['payment']) ? ($row['kind'] == "staff" ? 0 : $row['payment']['payments_quantity']) : $row['line']['projectsQuoteLines_quantity']), $rows));
}
