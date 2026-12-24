<?php
require_once __DIR__ . '/vendorBills.php';

/**
 * What projects were planned to cost and bring in against what they really did, for the project's Finance tab and the
 * Budget vs actual report. Money is in minor units of the business's currency, and nothing here checks permissions.
 *
 * Costs are split into BUDGET_AREAS. A crew assignment, and a staff line that isn't a crew assignment's, is labor; subrental and
 * sales lines are their own areas. What is on a purchase order goes with the project line it was made from. A line typed onto one
 * goes by its type: labor, subrental, sales for goods and other for services. Expenses on vendor bills are other.
 *
 * For each area:
 *   planned    what the project's lines were expected to cost when the quote or change order in force was made
 *              (documents.documents_costs), or without one, what they are expected to cost now. Crew are at the time quoted
 *   committed  its purchase orders that have been issued, with their sales tax and shipping
 *   received   what has come of those, at their rates: for labor, the time really worked
 *   billed     vendors' bills that aren't drafts or void, for those purchase orders and as expenses
 *   paid       of those, with any discount for paying early
 *   actual     what it costs, as far as is known now:
 *              - each purchase order with project lines on it: what those lines cost now (crew at the time really worked), or
 *                what has been received or billed on it if that is more
 *              - lines that aren't on a purchase order: what they cost now. Purchase orders that no line was made into count only for
 *                what has been received or billed on them beyond that, as they may be for the same thing
 *              - expenses on approved bills, unless the bill says that one of the project's lines has them already
 *              - less credits from vendors that were used on its bills, shared out as each bill is. This can take an area below
 *                nothing, such as when what a credit is for is on a line in another area
 *
 * committed, received, billed and paid add up to what vendorBillsOfProject() says. actual is what the Finance tab says the
 * project's lines cost, unless vendors charged more than that.
 */
const BUDGET_AREAS = ["labor", "subrental", "sales", "other"];
const BUDGET_PURCHASE_AREAS = ["labor" => "labor", "subrental" => "subrental", "goods" => "sales", "service" => "other"];
const BUDGET_FIGURES = ["planned", "committed", "received", "billed", "paid", "actual"];

/** What the areas are called */
function budgetAreaNames(): array
{
    return ["labor" => "Crew & labor", "subrental" => subrentalLabel("Subrentals"), "sales" => "Sales & consumables", "other" => "Other expenses"];
}

/**
 * What each crew assignment, and each sales, subrental and staff line, of these projects costs. Muted ones only count once
 * they are on a purchase order, as everywhere else.
 *
 * @param bool $quoted crew at the time quoted, rather than the time really worked where that is known
 * @return array [projects_id => ["crew:12" => ["area", "cost" (null if none has been given)]]]
 */
function projectLineCosts(array $projectIds, bool $quoted): array
{
    global $DBLIB, $AUTH;
    $costs = array_fill_keys($projectIds, []);
    if (count($projectIds) == 0) return $costs;
    $muted = [];
    $crewPayments = [];
    foreach (["crewAssignments" => [], "payments" => [2, 3, 4]] as $table => $types) {
        $DBLIB->join("projects", $table . ".projects_id=projects.projects_id", "INNER");
        $DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->where($table . ".projects_id", $projectIds, "IN");
        $DBLIB->where($table . "." . $table . "_deleted", 0);
        if ($types) $DBLIB->where("payments.payments_type", $types, "IN");
        foreach ($DBLIB->get($table, null, [$table . ".*"]) ?: [] as $row) {
            if ($table == "crewAssignments") {
                $key = "crew:" . $row['crewAssignments_id'];
                if ($row['payments_id'] !== null) $crewPayments[$row['payments_id']] = true;
                if ($row['crewAssignments_cost'] === null and $row['crewAssignments_price'] === null) continue; //No money has been put on it
                if ($quoted) $row = array_replace($row, ["crewAssignments_actualQuantity" => null, CREW_ACTUAL_WEEKLY_FIELD => null]);
                $line = ["area" => "labor", "cost" => crewAssignmentBreakdown($row)['costTotal']];
            } else {
                if (isset($crewPayments[$row['payments_id']])) continue;
                $key = "payment:" . $row['payments_id'];
                $line = ["area" => [2 => "sales", 3 => "subrental", 4 => "labor"][$row['payments_type']], "cost" => $row['payments_cost'] === null ? null : intval($row['payments_cost']) * max(1, intval($row['payments_quantity']))];
            }
            if ($row[$table . '_muted'] == 1) $muted[] = $key;
            $costs[$row['projects_id']][$key] = $line;
        }
    }
    if ($muted) {
        $left = array_flip(array_diff($muted, purchaseOrderSourcesPurchased($muted)));
        foreach ($costs as $id => $lines) $costs[$id] = array_diff_key($lines, $left);
    }
    return $costs;
}

/** What these projects are expected to cost by area, to keep with a quote or change order: [projects_id => ["labor" => 1000, ...]] */
function projectPlannedCosts(array $projectIds): array
{
    $planned = [];
    foreach (projectLineCosts($projectIds, true) as $id => $lines) {
        $planned[$id] = array_fill_keys(BUDGET_AREAS, 0);
        foreach ($lines as $line) $planned[$id][$line['area']] += $line['cost'] ?? 0;
    }
    return $planned;
}

/** An amount shared out in proportion to $weights, by the same keys. It always adds up to the amount */
function budgetShare(int $amount, array $weights): array
{
    $total = array_sum($weights);
    if ($total <= 0) $weights = [array_key_first($weights) => $total = 1] + array_fill_keys(array_keys($weights), 0);
    $shares = [];
    $running = $given = 0;
    foreach ($weights as $key => $weight) {
        $running += $weight;
        $upTo = intval(round($amount * ($running / $total)));
        $shares[$key] = $upTo - $given;
        $given = $upTo;
    }
    return $shares;
}

/**
 * How projects compare with their budgets.
 *
 * @param array $totals what each project charges the client now, by projects_id. Only these projects are looked at, and they must be the business's
 * @return array by projects_id:
 *   areas      by BUDGET_AREAS, each with BUDGET_FIGURES and what budgetVariance() gives
 *   costs      the same for them all
 *   basis      the printed number of the quote or change order that is the plan, or null if the plan is the project as it is now
 *   costBasis  whether that has what the project was expected to cost
 *   uncosted   how many lines have no cost
 *   lineCredits what projectVendorCredits() gives
 *   revenue    [contract (what the client agreed to, or what the project comes to now), now, invoiced (by invoices that aren't void, without
 *              deposits), received]
 *   margin     [planned: contract less planned costs, actual: now less actual costs, difference]
 */
function projectBudgets(array $totals): array
{
    global $DBLIB, $AUTH;
    $ids = array_map("intval", array_keys($totals));
    if (count($ids) == 0) return [];
    $in = implode(",", $ids);
    $instanceId = $AUTH->data['instance']['instances_id'];
    $budgets = [];
    $planned = projectPlannedCosts($ids);
    $lines = projectLineCosts($ids, false);
    foreach ($ids as $id) {
        $budgets[$id] = [
            "areas" => array_map(fn($cost) => ["planned" => $cost] + array_fill_keys(BUDGET_FIGURES, 0), $planned[$id]), "basis" => null, "costBasis" => false,
            "uncosted" => count(array_filter($lines[$id], fn($line) => $line['cost'] === null)), "revenue" => ["contract" => intval($totals[$id]), "now" => intval($totals[$id]), "invoiced" => 0, "received" => 0], "lineCredits" => 0,
        ];
    }

    //The quotes and change orders in force. Only those with an accepted one are looked into
    foreach ($DBLIB->rawQuery("SELECT DISTINCT projects_id FROM documents WHERE instances_id = ? AND documents_type = 'quote' AND documents_status = 'accepted' AND documents_deleted = 0 AND projects_id IN ($in)", [$instanceId]) ?: [] as $row) {
        $id = intval($row['projects_id']);
        $tip = projectContract($id)['tip'];
        $snapshot = $tip ? documentSnapshotLoad(intval($tip['documents_id'])) : null;
        //An imported quote may have no lines on record, only what it came to
        if (!$snapshot and $tip and $tip['documents_imported'] !== null) {
            $budgets[$id]['basis'] = $tip['printed'];
            $budgets[$id]['revenue']['contract'] = intval($tip['documents_total']);
        }
        if (!$snapshot) continue;
        $budgets[$id]['basis'] = $tip['printed'];
        $budgets[$id]['revenue']['contract'] = array_sum(array_map(fn($line) => $line['project'] == $id ? $line['total'] : 0, $snapshot['lines']));
        $DBLIB->where("documents_id", $tip['documents_id']);
        $costs = json_decode((string) $DBLIB->getValue("documents", "documents_costs"), true)[$id] ?? null;
        if (!is_array($costs)) continue;
        $budgets[$id]['costBasis'] = true;
        foreach (BUDGET_AREAS as $area) $budgets[$id]['areas'][$area]['planned'] = intval($costs[$area] ?? 0);
    }

    budgetPurchases($budgets, $lines);

    //What has been invoiced of each project's lines, whichever project's invoice it is on
    foreach (invoicesBilled(invoicesOf($ids)) as $invoice) foreach ($invoice['billed'] as $bill) if (isset($budgets[$bill['line']['project']])) $budgets[$bill['line']['project']]['revenue']['invoiced'] += $bill['amount'];
    foreach ($DBLIB->rawQuery("SELECT projects_id, SUM(payments_amount * GREATEST(COALESCE(payments_quantity, 1), 1)) AS received FROM payments WHERE payments_type = 1 AND payments_deleted = 0 AND projects_id IN ($in) GROUP BY projects_id") ?: [] as $row) $budgets[$row['projects_id']]['revenue']['received'] = intval($row['received']);

    return array_map(fn($budget) => budgetWorkOut($budget), $budgets);
}

/**
 * How much credits from vendors take off what these projects' lines and expenses cost, by project ID, for those with any. A
 * credit for being charged more than a line costs only takes off what's left of it after that, as the line never had it
 */
function projectVendorCredits(array $projectIds): array
{
    global $DBLIB, $AUTH;
    if (count($projectIds) == 0) return [];
    $rows = $DBLIB->rawQuery("SELECT DISTINCT COALESCE(vendorBillLines.projects_id, purchaseOrders.projects_id) AS project FROM vendorPayments JOIN vendorPaymentAllocations USING (vendorPayments_id) JOIN vendorBillLines USING (vendorBills_id)
        LEFT JOIN purchaseOrders ON vendorBillLines.purchaseOrders_id = purchaseOrders.purchaseOrders_id
        WHERE vendorPayments.instances_id = ? AND vendorPayments_type = 'credit' AND vendorPaymentAllocations_deleted = 0 AND vendorBillLines_deleted = 0
        AND COALESCE(vendorBillLines.projects_id, purchaseOrders.projects_id) IN (" . implode(",", array_map("intval", $projectIds)) . ")", [$AUTH->data['instance']['instances_id']]) ?: [];
    if (count($rows) == 0) return [];
    $ids = array_map("intval", array_column($rows, "project"));
    $budgets = array_fill_keys($ids, ["areas" => array_fill_keys(BUDGET_AREAS, array_fill_keys(BUDGET_FIGURES, 0)), "lineCredits" => 0]);
    budgetPurchases($budgets, projectLineCosts($ids, false));
    return array_filter(array_map(fn($budget) => $budget['lineCredits'], $budgets));
}

/** Adds what has been bought for the projects, and what everything really costs, to their areas. $lines are from projectLineCosts() */
function budgetPurchases(array &$budgets, array $lines): void
{
    global $DBLIB, $AUTH;
    $in = implode(",", array_keys($budgets));
    $issued = implode("','", array_keys(array_filter(PURCHASE_ORDER_STATUSES, fn($status) => $status['issued'])));
    $purchaseOrders = purchaseOrderRows("purchaseOrders.projects_id IN ($in) AND purchaseOrders.purchaseOrders_status IN ('$issued')", []);
    $figures = vendorBillsOfOrders($purchaseOrders);
    $orderLines = purchaseOrderLinesOf(array_column($purchaseOrders, "purchaseOrders_id"));
    $receiptLines = [];
    foreach ($purchaseOrders ? $DBLIB->rawQuery("SELECT purchaseOrderReceiptLines_id, purchaseOrderLines_id FROM purchaseOrderReceiptLines JOIN purchaseOrderReceipts USING (purchaseOrderReceipts_id) WHERE purchaseOrders_id IN (" . implode(",", array_column($purchaseOrders, "purchaseOrders_id")) . ")") : [] as $row) $receiptLines[$row['purchaseOrderReceiptLines_id']] = $row['purchaseOrderLines_id'];

    $extra = $extraCredits = []; //What has come on purchase orders that no line was made into, and been credited on them, by project and area
    //Takes a credit off an area. $over is how much more vendors charged than the lines cost
    $credit = function ($project, $area, $amount, $over) use (&$budgets) {
        $budgets[$project]['areas'][$area]['actual'] -= $amount;
        $budgets[$project]['lineCredits'] += max(0, $amount - max(0, $over));
    };
    foreach ($purchaseOrders as $purchaseOrder) {
        $id = $purchaseOrder['purchaseOrders_id'];
        $project = $purchaseOrder['projects_id'];
        $areas = &$budgets[$project]['areas'];
        $default = BUDGET_PURCHASE_AREAS[$purchaseOrder['purchaseOrders_type']];
        $ordered = $received = $linked = $areaOf = [];
        foreach ($orderLines[$id] as $line) {
            $source = $line['purchaseOrderLines_prevailing'] == 1 ? purchaseOrderLineSource($line) : null;
            //Its last line can already have been counted, but still says which area this one is in
            $area = $areaOf[$source ?? ""] ?? $lines[$project][$source ?? ""]['area'] ?? $default;
            if ($source !== null) $areaOf[$source] = $area;
            $areaOf["line:" . $line['purchaseOrderLines_id']] = $area;
            $ordered[$area] = ($ordered[$area] ?? 0) + purchaseOrderTotals([$line])['subtotal'];
            if ($source === null or !isset($lines[$project][$source])) continue;
            $linked[$area] = ($linked[$area] ?? 0) + ($lines[$project][$source]['cost'] ?? 0);
            unset($lines[$project][$source]);
        }
        foreach ($figures[$id]['receiptLines'] as $receiptLine => $line) {
            $area = $areaOf["line:" . ($receiptLines[$receiptLine] ?? "")] ?? $default;
            $received[$area] = ($received[$area] ?? 0) + $line['amount'];
        }
        $ordered = $ordered ?: [$default => 0];
        $shares = [
            "committed" => budgetShare($figures[$id]['ordered']['total'], $ordered), "received" => budgetShare($figures[$id]['received']['total'], $received ?: $ordered),
            "billed" => budgetShare($figures[$id]['billed'], $ordered), "paid" => budgetShare($figures[$id]['paid'], $ordered),
        ];
        $credited = budgetShare($figures[$id]['credited'], $ordered);
        foreach ($shares as $figure => $share) foreach ($share as $area => $amount) $areas[$area][$figure] += $amount;
        foreach (array_keys($ordered + $received + $linked) as $area) {
            $came = max($shares['received'][$area] ?? 0, $shares['billed'][$area] ?? 0);
            if (isset($linked[$area])) {
                $areas[$area]['actual'] += max($linked[$area], $came);
                $credit($project, $area, $credited[$area] ?? 0, $came - $linked[$area]);
            } else {
                $extra[$project][$area] = ($extra[$project][$area] ?? 0) + $came;
                $extraCredits[$project][$area] = ($extraCredits[$project][$area] ?? 0) + ($credited[$area] ?? 0);
            }
        }
        unset($areas);
    }
    foreach ($lines as $project => $left) foreach (BUDGET_AREAS as $area) {
        $cost = array_sum(array_map(fn($line) => $line['area'] == $area ? $line['cost'] ?? 0 : 0, $left));
        $budgets[$project]['areas'][$area]['actual'] += max($cost, $extra[$project][$area] ?? 0);
        $credit($project, $area, $extraCredits[$project][$area] ?? 0, ($extra[$project][$area] ?? 0) - $cost);
    }

    //Expenses on bills
    $bills = array_column(vendorBillRows("vendorBills_status NOT IN ('draft', 'void') AND EXISTS (SELECT 1 FROM vendorBillLines WHERE vendorBillLines.vendorBills_id = vendorBills.vendorBills_id AND vendorBillLines_deleted = 0 AND purchaseOrders_id IS NULL AND projects_id IN ($in))"), null, "vendorBills_id");
    foreach (vendorBillLinesOf(array_keys($bills)) as $bill => $billLines) foreach (vendorBillSplit($billLines, $bills[$bill]['credited']) as $i => $share) {
        $line = $billLines[$i];
        if ($line['purchaseOrders_id'] or !isset($budgets[$line['projects_id']])) continue;
        $budgets[$line['projects_id']]['areas']['other']['billed'] += intval($line['vendorBillLines_total']);
        $budgets[$line['projects_id']]['areas']['other']['paid'] += vendorBillLinePaid($bills[$bill], $line);
        $credit($line['projects_id'], "other", $share, 0);
    }
    foreach (vendorBillsProjectCosts(array_keys($budgets)) as $project => $cost) $budgets[$project]['areas']['other']['actual'] += $cost;
}

/**
 * What the business bought in a period that isn't for any project, such as office supplies: purchase orders that have been
 * issued, by order date, and expenses on vendors' bills, by the bill's date. The figures mean what they do for projects,
 * though nothing is planned, and only what has come or been billed is in "actual".
 *
 * @return array of ["date", "kind" (the type of purchase order, or "Expense"), "payee", "description", "reference", "committed",
 *               "received", "billed", "paid", "actual", "assets" (how much of what came is the purchase cost of the business's assets)]
 */
function overheadPurchases(string $start, string $end): array
{
    global $DBLIB, $AUTH;
    $items = [];
    $issued = implode("','", array_keys(array_filter(PURCHASE_ORDER_STATUSES, fn($status) => $status['issued'])));
    $purchaseOrders = purchaseOrderRows("purchaseOrders.projects_id IS NULL AND purchaseOrders.purchaseOrders_status IN ('$issued') AND purchaseOrders.purchaseOrders_orderDate BETWEEN ? AND ?", [$start, $end]);
    $assets = [];
    if ($purchaseOrders) foreach ($DBLIB->rawQuery("SELECT purchaseOrderReceipts.purchaseOrders_id, SUM(COALESCE(batches.cost, IF(assets_purchaseDate IS NULL, 0, assets_purchaseCost), 0)) AS cost FROM assets
        JOIN purchaseOrderReceiptLines USING (purchaseOrderReceiptLines_id) JOIN purchaseOrderReceipts USING (purchaseOrderReceipts_id)
        LEFT JOIN (SELECT assets_id, SUM(assetsPurchaseBatches_quantity * assetsPurchaseBatches_unitCost) AS cost FROM assetsPurchaseBatches WHERE assetsPurchaseBatches_deleted = 0 GROUP BY assets_id) batches ON assets.assets_id = batches.assets_id AND assets_unserialized = 1
        WHERE assets.instances_id = ? AND assets_deleted = 0 AND purchaseOrderReceipts_deleted = 0 AND purchaseOrderReceipts.purchaseOrders_id IN (" . implode(",", array_column($purchaseOrders, "purchaseOrders_id")) . ") GROUP BY purchaseOrderReceipts.purchaseOrders_id", [$AUTH->data['instance']['instances_id']]) ?: [] as $row) $assets[$row['purchaseOrders_id']] = intval($row['cost']);
    $figures = vendorBillsOfOrders($purchaseOrders);
    foreach ($purchaseOrders as $purchaseOrder) {
        $id = $purchaseOrder['purchaseOrders_id'];
        $came = max($figures[$id]['received']['total'], $figures[$id]['billed']);
        $items[] = ["date" => $purchaseOrder['purchaseOrders_orderDate'], "kind" => $purchaseOrder['type']['name'], "payee" => $purchaseOrder['purchaseOrders_payeeName'], "description" => null, "reference" => $purchaseOrder['number'],
            "committed" => $figures[$id]['ordered']['total'], "received" => $figures[$id]['received']['total'], "billed" => $figures[$id]['billed'], "paid" => $figures[$id]['paid'],
            "actual" => $came - $figures[$id]['credited'], "assets" => min($came, $assets[$id] ?? 0)];
    }
    $bills = array_column(vendorBillRows("vendorBills_status NOT IN ('draft', 'void') AND vendorBills_date BETWEEN ? AND ? AND EXISTS (SELECT 1 FROM vendorBillLines WHERE vendorBillLines.vendorBills_id = vendorBills.vendorBills_id AND vendorBillLines_deleted = 0 AND purchaseOrders_id IS NULL AND projects_id IS NULL)", [$start, $end]), null, "vendorBills_id");
    foreach (vendorBillLinesOf(array_keys($bills)) as $id => $billLines) foreach (vendorBillSplit($billLines, $bills[$id]['credited']) as $i => $credited) {
        $line = $billLines[$i];
        if ($line['purchaseOrders_id'] or $line['projects_id']) continue;
        $total = intval($line['vendorBillLines_total']);
        $items[] = ["date" => $bills[$id]['vendorBills_date'], "kind" => "Expense", "payee" => $bills[$id]['vendorBills_payeeName'], "description" => $line['vendorBillLines_description'], "reference" => $bills[$id]['vendorBills_number'],
            "committed" => 0, "received" => 0, "billed" => $total, "paid" => vendorBillLinePaid($bills[$id], $line), "actual" => ($bills[$id]['vendorBills_approved'] === null ? 0 : $total) - $credited, "assets" => 0];
    }
    return $items;
}

/**
 * How far an actual cost is from the plan: "variance" (more than planned is positive), "variancePercent" as a fraction of the
 * plan (null if nothing was planned), and "over", whether it is more than the plan by over the business's budgetAlertPercent
 */
function budgetVariance(int $planned, int $actual): array
{
    static $percent = [];
    global $AUTH;
    $alert = $percent[$AUTH->data['instance']['instances_id']] ??= documentSettingsStored()['budgetAlertPercent'];
    $variance = $actual - $planned;
    return ["variance" => $variance, "variancePercent" => $planned == 0 ? null : $variance / $planned, "over" => ($variance > 0 and $variance > $planned * $alert / 100)];
}

/** Adds up a budget's areas and works out its variances and margins */
function budgetWorkOut(array $budget): array
{
    $budget['costs'] = [];
    foreach (BUDGET_FIGURES as $figure) $budget['costs'][$figure] = array_sum(array_column($budget['areas'], $figure));
    $budget['areas'] = array_map(fn($area) => $area + budgetVariance($area['planned'], $area['actual']), $budget['areas']);
    $budget['costs'] += budgetVariance($budget['costs']['planned'], $budget['costs']['actual']);
    $margin = ["planned" => $budget['revenue']['contract'] - $budget['costs']['planned'], "actual" => $budget['revenue']['now'] - $budget['costs']['actual']];
    return $budget + ["margin" => $margin + ["difference" => $margin['actual'] - $margin['planned']]];
}
