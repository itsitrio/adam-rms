<?php
/**
 * The reports on what projects and vendors cost: Budget vs actual, Vendor spend by year and 1099 candidates
 */

require_once __DIR__ . '/../bCMS/projectBudget.php';
require_once __DIR__ . '/vendorReport.php';

/**
 * Projects' plans next to what was ordered, received, billed and paid. How each figure is worked out is in bCMS/projectBudget.php.
 * Projects are those whose delivery ends in the period, or just the one chosen.
 * What was bought in the period without a project is added as overheads, unless only some of the projects were asked for.
 */
function reportBudgetVsActual(ReportContext $ctx)
{
    $only = $ctx->params['project'] ?? null;
    $projects = array_filter(reportProjects($ctx), function ($p) use ($ctx, $only) {
        if (!$p['hasFinance']) return false;
        if ($only) return $p['projects_id'] == $only['projects_id'];
        if (!$ctx->inPeriod($p['end'])) return false;
        if ($ctx->params['client'] and $p['clients_id'] != $ctx->params['client']['clients_id']) return false;
        if ($ctx->params['manager'] and $p['projects_manager'] != $ctx->params['manager']) return false;
        $status = $ctx->params['status'];
        return $status === null ? $p['isRevenue'] : ($status === "all" or $p['projectsStatuses_id'] == $status);
    });
    $calculated = array_filter($projects, fn($p) => $p['money'] !== null);
    $budgets = projectBudgets(array_map(fn($p) => intval($p['money']['billed']->getAmount()), $calculated));

    $costs = fn($figures) => array_map(fn($amount) => $ctx->money($amount), array_intersect_key($figures, array_flip([...BUDGET_FIGURES, "variance"])))
        + ["variancePercent" => $figures['variancePercent'], "flag" => $figures['over'] ? "Over plan" : "", "_style" => $figures['over'] ? "negative" : null];
    $columns = array_map(fn($name) => reportColumn(lcfirst($name), $name, "money", true), array_map("ucfirst", BUDGET_FIGURES));
    array_push($columns, reportColumn("variance", "Variance", "money", true), reportColumn("variancePercent", "Variance %", "percent"), reportColumn("flag", "Flag"));

    $areas = [];
    foreach (budgetAreaNames() as $area => $name) {
        $sums = [];
        foreach (BUDGET_FIGURES as $figure) $sums[$figure] = array_sum(array_map(fn($budget) => $budget['areas'][$area][$figure], $budgets));
        $areas[] = ["area" => $name] + $costs($sums + budgetVariance($sums['planned'], $sums['actual']));
    }
    $rows = $margins = [];
    $over = $uncosted = $withoutPlan = 0;
    foreach ($calculated as $id => $project) {
        $budget = $budgets[$id];
        if ($budget['costs']['over']) $over++;
        $uncosted += $budget['uncosted'];
        if (!$budget['costBasis']) $withoutPlan++;
        $rows[] = ["project" => reportProjectLink($project), "client" => reportClientName($project), "manager" => $project['managerName'], "end" => $project['end']] + $costs($budget['costs']);
        $revenue = $budget['revenue'];
        $margins[] = ["project" => reportProjectLink($project), "basis" => $budget['basis'] ?? "Project as it is now", "contract" => $ctx->money($revenue['contract']), "now" => $ctx->money($revenue['now']),
            "invoiced" => $ctx->money($revenue['invoiced']), "received" => $ctx->money($revenue['received']),
            "planned" => $ctx->money($budget['margin']['planned']), "plannedPercent" => ReportContext::ratio($budget['margin']['planned'], $revenue['contract']),
            "actual" => $ctx->money($budget['margin']['actual']), "actualPercent" => ReportContext::ratio($budget['margin']['actual'], $revenue['now']),
            "difference" => $ctx->money($budget['margin']['difference']), "_style" => $budget['margin']['actual'] < 0 ? "negative" : null];
    }
    $areaColumns = [reportColumn("area", "Cost area"), ...$columns];
    $costColumns = [reportColumn("project", "Project", "link"), reportColumn("client", "Client"), reportColumn("manager", "Project manager"), reportColumn("end", "Ends", "date"), ...$columns];
    $marginColumns = [reportColumn("project", "Project", "link"), reportColumn("basis", "Plan"), reportColumn("contract", "Contract", "money", true), reportColumn("now", "Project now", "money", true), reportColumn("invoiced", "Invoiced", "money", true),
        reportColumn("received", "Received", "money", true), reportColumn("planned", "Planned margin", "money", true), reportColumn("plannedPercent", "Planned %", "percent"), reportColumn("actual", "Actual margin", "money", true),
        reportColumn("actualPercent", "Actual %", "percent"), reportColumn("difference", "Difference", "money", true)];
    $total = function ($columns, $rows) use ($ctx) {
        $totals = reportSumColumns($ctx, $columns, $rows);
        $totals['variancePercent'] = isset($totals['variance']) ? ReportContext::ratio($totals['variance'], $totals['planned']) : null;
        return $totals;
    };
    $costTotals = $total($costColumns, $rows);
    $all = (!$only and !$ctx->params['client'] and !$ctx->params['manager'] and in_array($ctx->params['status'], [null, "all"], true));
    $overheads = $all ? overheadPurchases($ctx->start, $ctx->end) : [];
    $bought = [];
    foreach (array_diff(BUDGET_FIGURES, ["planned"]) as $figure) $bought[$figure] = $ctx->money(array_sum(array_column($overheads, $figure)));
    //A table with overheads after the projects' costs. They have no plan, so the total with them has none to compare with either
    $withOverheads = function ($key, $rows, $totals) use ($overheads, $bought) {
        if (!$overheads) return ["rows" => $rows, "totals" => $totals];
        $everything = array_map(fn($figure) => $totals[$figure]->add($bought[$figure]), array_combine(array_keys($bought), array_keys($bought)));
        if ($rows) $rows[] = [$key => "Project costs", "_style" => "subtotal"] + $totals;
        $rows[] = [$key => "Overheads (no project)"] + $bought;
        return ["rows" => $rows, "totals" => [$key => "Total"] + $everything];
    };
    $marginTotals = $total($marginColumns, $margins);
    $marginTotals['plannedPercent'] = ReportContext::ratio($marginTotals['planned'], $marginTotals['contract']);
    $marginTotals['actualPercent'] = ReportContext::ratio($marginTotals['actual'], $marginTotals['now']);
    $threshold = documentSettingsStored()['budgetAlertPercent'];
    $empty = "No projects to show.";
    return [
        "kpis" => [
            ["label" => "Planned cost", "value" => $costTotals['planned'], "type" => "money", "note" => count($rows) . " project" . (count($rows) == 1 ? "" : "s")],
            ["label" => "Actual cost", "value" => $costTotals['actual'], "type" => "money", "note" => $costTotals['variancePercent'] === null ? null : reportPercentText($costTotals['variancePercent']) . " from plan"],
            ["label" => "Planned margin", "value" => $marginTotals['planned'], "type" => "money", "note" => reportPercentText($marginTotals['plannedPercent'])],
            ["label" => "Actual margin", "value" => $marginTotals['actual'], "type" => "money", "note" => reportPercentText($marginTotals['actualPercent'])],
            ["label" => "Projects over plan", "value" => $over, "type" => "number"],
            ...($overheads ? [["label" => "Overheads", "value" => $bought['actual'], "type" => "money", "note" => "Not for any project"]] : []),
        ],
        "sections" => [
            ["id" => "areas", "title" => "Costs by area", "columns" => $areaColumns, "empty" => $empty] + $withOverheads("area", count($rows) > 0 ? $areas : [], $total($areaColumns, $areas)),
            ["id" => "projects", "title" => "Costs by project", "columns" => $costColumns, "empty" => $empty] + $withOverheads("project", $rows, $costTotals),
            ["id" => "margins", "title" => "Revenue and margin", "columns" => $marginColumns, "rows" => $margins, "totals" => $marginTotals, "empty" => $empty],
        ],
        "warnings" => $uncosted > 0 ? [$uncosted . " line" . ($uncosted == 1 ? " has" : "s have") . " no cost recorded, so " . ($uncosted == 1 ? "it counts" : "they count") . " as costing nothing."] : [],
        "notes" => array_values(array_filter([
            "Planned: what the project's lines were expected to cost when the accepted quote, or its latest accepted change order, was made. Crew are at the time quoted.",
            $withoutPlan > 0 ? "For " . $withoutPlan . " of these projects no accepted quote has that, so their planned costs are what their lines are expected to cost now." : null,
            "Committed: issued purchase orders, with sales tax and shipping. Received: what has come of them, with crew at the time they worked. Billed: vendors' bills that aren't drafts or void, for purchase orders and as expenses. Paid: what has been paid of those, with discounts taken.",
            "Actual: what the project's lines cost now, with crew at the time they worked, or what vendors have delivered or billed where that is more, and expenses on approved bills, less vendors' credits used on its bills. It isn't the sum of the columns before it.",
            $overheads ? "Overheads: purchase orders that aren't for a project, by order date, and expenses on vendor bills that aren't for one, by the bill's date. They aren't planned, shared out to projects or in any margin, and only what has been received or billed is in Actual. Goods that became your assets are included." : null,
            "Contract: what the client accepted, or what the project comes to if there is no accepted quote. Invoiced: by invoices that aren't void, without deposits. Planned margin is the contract less planned costs, and actual margin is what the project comes to now less actual costs.",
            "An area or project is flagged when its actual cost is over plan by more than " . floatval($threshold) . "%, which can be changed in the document settings.",
        ])),
        "uncalculated" => reportUncalculated($projects),
    ];
}

/**
 * What everyone the business buys from was paid and billed in the context's period. Someone who is a user as well as a vendor is one
 * payee. Names that were typed in stay apart from vendors with the same name.
 *
 * @return array by payee: name, kind (Vendor, Team member or Name only), vendors_id, users_userid, billed, orders (how many purchase orders
 *               were issued with an order date in the period), address (whether there is one), card (how much of what was paid was by card),
 *               and "paid" by what for: labor, subrental, service, goods, or other for what isn't on a purchase order. Amounts are in minor units
 */
function vendorSpend(ReportContext $ctx): array
{
    global $DBLIB;
    $DBLIB->where("instances_id", $ctx->instanceId);
    $DBLIB->where("vendors_deleted", 0);
    $DBLIB->orderBy("vendors_archived", "DESC"); //So that one that isn't archived is the one kept for a user
    $vendors = array_column($DBLIB->get("vendors", null, ["vendors_id", "vendors_name", "vendors_address", "users_userid"]) ?: [], null, "vendors_id");
    $vendorOfUser = array_column(array_filter($vendors, fn($vendor) => $vendor['users_userid'] !== null), "vendors_id", "users_userid");

    $payees = [];
    $payee = function (array $row, string $table) use (&$payees, $vendors, $vendorOfUser): string {
        $user = $row[$table . '_payeeUser'] ?? null;
        $vendor = $row['vendors_id'] ?? ($user ? $vendorOfUser[$user] ?? null : null);
        $key = $vendor ? "vendor:" . $vendor : vendorPayeeKey($row, $table);
        $payees[$key] ??= [
            "name" => $vendors[$vendor ?? 0]['vendors_name'] ?? $row[$table . '_payeeName'], "kind" => $vendor ? "Vendor" : ($user ? "Team member" : "Name only"), "vendors_id" => isset($vendors[$vendor ?? 0]) ? $vendor : null, "users_userid" => $user,
            "paid" => ["labor" => 0, "subrental" => 0, "service" => 0, "goods" => 0, "other" => 0], "card" => 0, "billed" => 0, "orders" => 0, "address" => trim((string) ($vendors[$vendor ?? 0]['vendors_address'] ?? "")) !== "",
        ];
        return $key;
    };

    $payments = vendorPaymentRows("vendorPayments_deleted = 0 AND vendorPayments_type = 'payment' AND vendorPayments_date BETWEEN ? AND ?", [$ctx->start, $ctx->end]);
    $bills = [];
    foreach ($payments as $payment) array_push($bills, ...array_column($payment['bills'], "vendorBills_id"));
    $billLines = vendorBillLinesOf(array_values(array_unique($bills)));
    foreach ($payments as $payment) {
        $key = $payee($payment, "vendorPayments");
        foreach ($payment['bills'] as $allocation) {
            $for = [];
            foreach ($billLines[$allocation['vendorBills_id']] as $line) $for[$line['purchaseOrders_type'] ?? "other"] = ($for[$line['purchaseOrders_type'] ?? "other"] ?? 0) + intval($line['vendorBillLines_total']);
            foreach (budgetShare(intval($allocation['vendorPaymentAllocations_amount']), $for ?: ["other" => 1]) as $type => $amount) $payees[$key]['paid'][$type] += $amount;
        }
        $payees[$key]['paid']['other'] += $payment['unapplied'];
        if (strcasecmp(trim((string) $payment['vendorPayments_method']), "Card") == 0) $payees[$key]['card'] += $payment['vendorPayments_amount'];
    }
    foreach (vendorBillRows("vendorBills_status NOT IN ('draft', 'void') AND vendorBills_date BETWEEN ? AND ?", [$ctx->start, $ctx->end]) as $bill) $payees[$payee($bill, "vendorBills")]['billed'] += $bill['vendorBills_amount'];
    $issued = implode("','", array_keys(array_filter(PURCHASE_ORDER_STATUSES, fn($status) => $status['issued'])));
    foreach (purchaseOrderRows("purchaseOrders.purchaseOrders_status IN ('$issued')", []) as $purchaseOrder) {
        $inPeriod = $ctx->inPeriod($purchaseOrder['purchaseOrders_orderDate']);
        //Those of other years are only looked at for an address
        if (!$inPeriod and !isset($payees[vendorPayeeKey($purchaseOrder, "purchaseOrders")])) continue;
        $key = $payee($purchaseOrder, "purchaseOrders");
        if ($inPeriod) $payees[$key]['orders']++;
        if (trim((string) $purchaseOrder['purchaseOrders_payeeAddress']) !== "") $payees[$key]['address'] = true;
    }
    uasort($payees, fn($a, $b) => array_sum($b['paid']) <=> array_sum($a['paid']) ?: $b['billed'] <=> $a['billed'] ?: strcasecmp($a['name'], $b['name']));
    return $payees;
}

/** A payee from vendorSpend(), as a link to the vendor for those who can see it */
function reportPayeeLink(array $payee)
{
    global $CONFIG, $AUTH;
    if (!$payee['vendors_id'] or !$AUTH->instancePermissionCheck("VENDORS:VIEW")) return $payee['name'];
    return ["text" => $payee['name'], "href" => $CONFIG['ROOTURL'] . "/vendor.php?id=" . $payee['vendors_id']];
}

function reportVendorSpend(ReportContext $ctx)
{
    $rows = [];
    foreach (vendorSpend($ctx) as $payee) $rows[] = ["payee" => reportPayeeLink($payee), "kind" => $payee['kind'], "paid" => $ctx->money(array_sum($payee['paid']))] + array_map(fn($amount) => $ctx->money($amount), $payee['paid'])
        + ["billed" => $ctx->money($payee['billed']), "orders" => $payee['orders']];
    $columns = [reportColumn("payee", "Paid to", "link"), reportColumn("kind", "Kind"), reportColumn("paid", "Total paid", "money", true), reportColumn("labor", "Labor", "money", true), reportColumn("subrental", subrentalLabel("Subrentals"), "money", true),
        reportColumn("service", "Services", "money", true), reportColumn("goods", "Goods", "money", true), reportColumn("other", "Not on a purchase order", "money", true), reportColumn("billed", "Total billed", "money", true), reportColumn("orders", "Purchase orders", "number", true)];
    $totals = reportSumColumns($ctx, $columns, $rows);
    return [
        "kpis" => [
            ["label" => "Paid", "value" => $totals['paid'], "type" => "money"], ["label" => "Billed", "value" => $totals['billed'], "type" => "money"],
            ["label" => "Payees paid", "value" => count(array_filter($rows, fn($row) => !$row['paid']->isZero())), "type" => "number"], ["label" => "Purchase orders", "value" => $totals['orders'], "type" => "number"],
        ],
        "sections" => [["id" => "vendors", "title" => "Vendors and others you paid", "columns" => $columns, "rows" => $rows, "totals" => $totals, "empty" => "Nobody was paid or billed you in this year."]],
        "notes" => [
            "Paid is by the date of the payment, and is what was really paid: discounts, vendor credits and voided payments aren't in it. The columns after it say what for, from the purchase orders on the bills each payment went to. A payment that hasn't been put to a bill is in Not on a purchase order.",
            "Billed is by the date of the bill, without drafts and void ones. Purchase orders are those issued with an order date in the year.",
            "Someone who is linked to a vendor is counted with that vendor. A name typed in without choosing a vendor is on its own, even if a vendor has the same name.",
        ],
    ];
}

/**
 * Who may need a 1099, or a form like it elsewhere: what they were paid for the types of purchase order the business counts (labor and services
 * unless it chose others), and things that aren't on a purchase order, as those could be any of them, comes to the threshold.
 * It never has tax IDs, which the app doesn't store: they are on the W-9 itself.
 */
function report1099Candidates(ReportContext $ctx)
{
    global $AUTH;
    $settings = vendorReportSettings($ctx->instance);
    $types = $settings['types'];
    $notCounted = array_values(array_diff(["labor", "service", "subrental", "goods"], $types));
    $counted = fn($payee) => array_sum(array_intersect_key($payee['paid'], array_flip($types)));
    $payees = array_filter(vendorSpend($ctx), fn($payee) => $counted($payee) + $payee['paid']['other'] >= max(1, intval($ctx->params['threshold']->getAmount())));
    $seePaperwork = ($AUTH->instancePermissionCheck("VENDORS:PAPERWORK:VIEW") and vendorPaperworkOn());
    $paperwork = $seePaperwork ? vendorPaperworkOf(array_values(array_filter(array_column($payees, "vendors_id")))) : [];
    $rows = [];
    $missing = 0;
    foreach ($payees as $payee) {
        $known = $counted($payee);
        $row = ["payee" => reportPayeeLink($payee), "kind" => $payee['kind'], "counted" => $ctx->money($known + $payee['paid']['other'])] + array_map(fn($amount) => $ctx->money($amount), $payee['paid'])
            + ["card" => $ctx->money($payee['card']), "address" => $payee['address'] ? "Yes" : "No", "check" => $known < intval($ctx->params['threshold']->getAmount()) ? "Check what it was for" : ""];
        if ($seePaperwork) {
            $w9 = array_values(array_filter($paperwork[$payee['vendors_id'] ?? 0] ?? [], fn($record) => $record['vendorPaperwork_type'] == "w9"))[0] ?? null;
            $row['w9'] = $w9 === null ? "Missing" : (($w9['days'] !== null and $w9['days'] < 0) ? "Expired" : "On file");
            $row['taxId'] = $w9 === null ? "Not on file" : "On the W-9";
            if ($row['w9'] !== "On file") {
                $missing++;
                $row['_style'] = "negative";
            }
        }
        $rows[] = $row;
    }
    $labels = ["labor" => "Labor", "service" => "Services", "subrental" => subrentalLabel("Subrentals"), "goods" => "Goods"];
    //Whether they can be reported comes first, as the table is wider than most screens
    $columns = [reportColumn("payee", "Paid to", "link"), reportColumn("kind", "Kind"), reportColumn("counted", "Paid, to look at", "money", true), ...($seePaperwork ? [reportColumn("w9", "W-9"), reportColumn("taxId", "Tax ID")] : []), reportColumn("address", "Address on file"),
        ...array_map(fn($type) => reportColumn($type, $labels[$type], "money", true), $types), reportColumn("other", "Not on a purchase order", "money", true), reportColumn("check", "Note"), reportColumn("card", "Paid by card", "money", true), ...array_map(fn($type) => reportColumn($type, $labels[$type] . " (not counted)", "money", true), array_values(array_diff($notCounted, ["goods"])))];
    $totals = reportSumColumns($ctx, $columns, $rows);
    $kpis = [["label" => "To look at", "value" => count($rows), "type" => "number"], ["label" => "Paid to them", "value" => $totals['counted'], "type" => "money"]];
    if ($seePaperwork) $kpis[] = ["label" => "W-9 missing or expired", "value" => $missing, "type" => "number"];
    return [
        "kpis" => $kpis,
        "sections" => [["id" => "candidates", "title" => "Paid at least the threshold", "columns" => $columns, "rows" => $rows, "totals" => $totals, "empty" => "Nobody was paid that much for " . vendorReportTypeNames($types, "or") . " in this year."]],
        "notes" => array_values(array_filter([
            "This is a list to start from, not tax advice. The amount that has to be reported has changed for recent years, so check the threshold for the year with your accountant or tax authority (the IRS in the US), and change it above. What it starts at, and what is counted, are in the finance settings.",
            "Counted: payments made in the " . ($settings['yearStart'] == 1 ? "calendar year" : "year") . " for " . vendorReportTypeNames($types) . ", and for anything that isn't on a purchase order, as that could be for " . (count($types) == 1 ? "that" : "any of them") . " too."
                . ($notCounted ? " Not counted: " . vendorReportTypeNames($notCounted) . "." : "") . (in_array("subrental", $notCounted) ? " Rent for equipment can have to be reported too." : ""),
            "In the US, payments by card are usually reported by the card company instead, and corporations often don't need a 1099, but the app doesn't know who is one: the W-9 says.",
            "Tax IDs are never kept or shown here. They are on the W-9.",
            $seePaperwork ? null : "Whether each W-9 is on file is shown to people who can see vendor paperwork, once the business tracks it.",
        ])),
    ];
}
