<?php
require_once __DIR__ . '/purchaseOrders.php';
require_once __DIR__ . '/crewWeeks.php';
require_once __DIR__ . '/purchaseOrderReceiving.php';

use Money\Currencies\ISOCurrencies;
use Money\Currency;
use Money\Formatter\DecimalMoneyFormatter;
use Money\Money;

/**
 * Purchase orders made from a project's lines, so that nothing has to be typed twice: the project's line carries what it
 * costs and what the client pays, and the purchase order prints the cost.
 *
 * A source is a crew assignment or a finance line (sales, subrental or staff), written "crew:12" or "payment:34". A priced
 * crew assignment's Staff line stands for the assignment. Its lines on a purchase order are what purchaseOrderSourceLines()
 * makes of it: one for a finance line, and for crew one for each line of the cost side of its breakdown.
 *
 * It also works the other way round: a line typed onto a purchase order can be added to its project (purchaseOrderToProject.php),
 * and is then that finance line's as if it had been made from it. A finance line has no time, so where the purchase order's
 * line has one, what one unit costs on the project is the rate for that long (purchaseOrderFinanceRate()).
 *
 * On a purchase order, each source is one of two things (purchaseOrderLines_prevailing):
 *  - prevailing: this is the purchase order for it. A source has at most one, among those that aren't cancelled or deleted
 *  - a quote: one vendor's price for it, purchaseOrderLines_quotedRate. Any number of vendors can have one. They count for
 *    nothing on the project until one is chosen with purchaseOrderChooseQuote(), which copies its price and vendor there
 *
 * What follows what:
 *  - Until a purchase order is issued its lines follow their sources: whatever changes a source calls
 *    purchaseOrderSourcesSync() in the same transaction (crewWeeksSync() does for crew). Quotes follow all but the rate.
 *  - Once it is issued nothing changes it by itself. purchaseOrderDifferences() says which sources have moved on, and
 *    purchaseOrderUpdateFromSources() makes a revision that catches up.
 *  - What comes from a source can't be changed on the purchase order at all, except a quote's rate. Its notes, part
 *    numbers and the rows under its lines are its own, and are kept.
 *  - Who a purchase order is for is the vendor of the sources it prevails for, so changing it there changes them.
 */

//The types of finance line that can be purchased
const PURCHASE_SOURCE_PAYMENT_TYPES = [2 => "sales", 3 => "subrental", 4 => "staff"];
//The columns of a purchase order line that come from its source. The rest are the purchase order's own
const PURCHASE_SOURCE_COLUMNS = [
    "crew" => ["purchaseOrderLines_quantity", "purchaseOrderLines_description", "purchaseOrderLines_unit", "purchaseOrderLines_timeQuantity", "purchaseOrderLines_rate", "purchaseOrderLines_start", "purchaseOrderLines_end"],
    "payment" => ["purchaseOrderLines_quantity", "purchaseOrderLines_description", "purchaseOrderLines_timeQuantity", "purchaseOrderLines_rate"],
];
const PURCHASE_SOURCE_LIMIT = 200; //Sources, or vendors asked to quote, in one request

/** The source a purchase order line was made from, as "crew:12", or null */
function purchaseOrderLineSource(array $line): ?string
{
    return isset(PURCHASE_SOURCE_COLUMNS[$line['purchaseOrderLines_sourceType'] ?? ""]) ? $line['purchaseOrderLines_sourceType'] . ":" . $line['purchaseOrderLines_sourceId'] : null;
}

/** The IDs of each type in a list of sources: ["crew" => [...], "payment" => [...]] */
function purchaseOrderSourceIds(array $keys): array
{
    $ids = ["crew" => [], "payment" => []];
    foreach (array_unique($keys) as $key) {
        [$type, $id] = explode(":", $key, 2);
        $ids[$type][] = intval($id);
    }
    return $ids;
}

/**
 * The business's sources with these keys, by key. One that isn't the business's, or has been removed from its project, is
 * left out. Each has:
 *   type, id, projects_id, muted, vendors_id
 *   name     what it is, as the purchase order describes it
 *   who      the crew member's name, or null
 *   poType   the type of purchase order it goes on, or null for the user to choose
 *   payee    who a purchase order for it is for: ["vendor" => id], ["user" => id] or ["name" => "..."] with "label", or null
 *   cost     what one unit costs in minor units, or null
 *   row      its row
 */
function purchaseOrderSources(array $keys, ?int $instanceId = null): array
{
    global $DBLIB, $AUTH;
    $instanceId = $instanceId ?? $AUTH->data['instance']['instances_id'];
    $ids = purchaseOrderSourceIds($keys);
    $sources = [];
    foreach ([["crew", "crewAssignments"], ["payment", "payments"]] as [$type, $table]) {
        if (count($ids[$type]) == 0) continue;
        $DBLIB->join("projects", $table . ".projects_id=projects.projects_id", "INNER");
        $DBLIB->join("vendors", $table . ".vendors_id=vendors.vendors_id AND vendors.vendors_deleted=0 AND vendors.instances_id=projects.instances_id", "LEFT");
        if ($type == "crew") $DBLIB->join("users", "crewAssignments.users_userid=users.users_userid", "LEFT");
        else $DBLIB->where("payments.payments_type", array_keys(PURCHASE_SOURCE_PAYMENT_TYPES), "IN");
        $DBLIB->where("projects.instances_id", $instanceId);
        $DBLIB->where($table . "." . $table . "_deleted", 0);
        $DBLIB->where($table . "." . $table . "_id", $ids[$type], "IN");
        $rows = $DBLIB->get($table, null, [$table . ".*", "vendors.vendors_id AS vendorFound", "vendors.vendors_name", ...($type == "crew" ? ["users.users_name1", "users.users_name2"] : [])]);
        foreach ($rows as $row) {
            $source = ["type" => $type, "id" => intval($row[$table . '_id']), "projects_id" => intval($row['projects_id']), "muted" => $row[$table . '_muted'] == 1, "vendors_id" => $row['vendorFound'], "row" => $row, "payee" => null];
            $cost = $row[$table . '_cost'];
            $source['cost'] = $cost === null ? null : intval($cost);
            if ($type == "crew") {
                $who = $row['users_userid'] ? trim($row['users_name1'] . " " . $row['users_name2']) : trim((string) $row['crewAssignments_personName']);
                $source += ["name" => trim((string) $row['crewAssignments_role']) ?: "Crew", "who" => $who === "" ? null : $who, "poType" => "labor"];
                if ($row['users_userid']) $source['payee'] = ["user" => intval($row['users_userid']), "label" => $who];
                elseif ($who !== "") $source['payee'] = ["name" => $who, "label" => $who];
            } else {
                $supplier = trim((string) $row['payments_supplier']);
                $source += ["name" => trim((string) $row['payments_comment']) ?: ucfirst(PURCHASE_SOURCE_PAYMENT_TYPES[$row['payments_type']]), "who" => null, "poType" => $row['payments_type'] == 3 ? "subrental" : null];
                if ($supplier !== "") $source['payee'] = ["name" => $supplier, "label" => $supplier];
            }
            if ($source['vendors_id']) $source['payee'] = ["vendor" => intval($source['vendors_id']), "label" => $row['vendors_name']];
            $sources[$type . ":" . $source['id']] = $source;
        }
    }
    return $sources;
}

/**
 * The purchase order lines a source comes to, by part: columns to store. A finance line is one part, "line". Crew are
 * a part for each line of the cost side of crewBreakdown(), under its key, and the first has the shift's times.
 *
 * @param int|null $cost what one unit costs. The rates are empty if it's null
 */
function purchaseOrderSourceLines(array $source, ?int $cost): array
{
    $row = $source['row'];
    if ($source['type'] == "payment") {
        return ["line" => ["purchaseOrderLines_quantity" => $row['payments_quantity'], "purchaseOrderLines_description" => $source['name'], "purchaseOrderLines_rate" => $cost]];
    }
    //Without a cost, the lines are still those there would be with one
    $breakdown = crewBreakdownSide(crewAssignmentBreakdown(array_replace($row, ["crewAssignments_cost" => $cost ?? 0])), "cost");
    //Someone who didn't work after all costs nothing for the time, which isn't the same as having no time
    if (count($breakdown) == 0 and isset($row['crewAssignments_actualQuantity'])) $breakdown = [["key" => "regular", "label" => "", "unit" => $row['crewAssignments_rateUnit'], "quantity" => "0.00", "rate" => $cost]];
    elseif (count($breakdown) == 0) $breakdown = [["key" => "regular", "label" => "", "unit" => "flat", "quantity" => "1.00", "rate" => null]];
    $lines = [];
    foreach ($breakdown as $line) {
        $isTime = in_array($line['unit'], ["hour", "day", "week"]);
        $first = count($lines) == 0;
        $lines[$line['key']] = [
            "purchaseOrderLines_quantity" => $isTime ? "1" : $line['quantity'],
            "purchaseOrderLines_description" => $source['name'] . ($line['key'] == "regular" ? "" : " - " . $line['label']),
            "purchaseOrderLines_unit" => $line['unit'],
            "purchaseOrderLines_timeQuantity" => $isTime ? $line['quantity'] : null,
            "purchaseOrderLines_rate" => $cost === null ? null : $line['rate'],
            "purchaseOrderLines_start" => $first ? $row['crewAssignments_start'] : null,
            "purchaseOrderLines_end" => $first ? $row['crewAssignments_end'] : null,
        ];
    }
    return $lines;
}

/** The lines for a source that a purchase order hasn't got yet, ready for purchaseOrderCreate() */
function purchaseOrderNewSourceLines(array $source, bool $prevailing): array
{
    $lines = [];
    foreach (purchaseOrderSourceLines($source, $prevailing ? $source['cost'] : null) as $part => $columns) $lines[] = $columns + purchaseOrderSourceColumns($source, $part, $prevailing, null);
    return $lines;
}

/** The columns that say where a purchase order line came from */
function purchaseOrderSourceColumns(array $source, string $part, bool $prevailing, $quotedRate): array
{
    return [
        "purchaseOrderLines_sourceType" => $source['type'], "purchaseOrderLines_sourceId" => $source['id'], "purchaseOrderLines_sourcePart" => $part,
        "purchaseOrderLines_prevailing" => $prevailing ? 1 : 0, "purchaseOrderLines_quotedRate" => $quotedRate,
    ];
}

/** The sources in a purchase order's lines, each with its lines: ["crew:12" => [...]]. $prevailing true or false gives only those that are, or aren't */
function purchaseOrderLinesBySource(array $lines, ?bool $prevailing = null): array
{
    $sources = [];
    foreach ($lines as $line) {
        $key = purchaseOrderLineSource($line);
        if ($key !== null and ($prevailing === null or $prevailing === ($line['purchaseOrderLines_prevailing'] == 1))) $sources[$key][] = $line;
    }
    return $sources;
}

/** What one unit of a purchase order line costs: its rate, for its time if it has one. Null if it has no rate */
function purchaseOrderLineCost(array $line): ?int
{
    return ($line['purchaseOrderLines_rate'] ?? null) === null ? null : purchaseOrderTotals([$line])['lines'][0]['cost'];
}

/**
 * The rate of a purchase order line for a finance line that costs this much: the cost, or where the purchase order's line
 * has a time, the rate that comes to it for that long, or as near as a whole minor unit can
 */
function purchaseOrderFinanceRate(array $line, ?int $cost): ?int
{
    $time = floatval($line['purchaseOrderLines_timeQuantity'] ?? 0);
    if ($cost === null or $time <= 0) return $cost;
    return purchaseOrderLineCost($line) === $cost ? intval($line['purchaseOrderLines_rate']) : intval(round($cost / $time));
}

/** What a purchase order's lines for one source were charged at for one unit: the vendor's quote, or the plain rate */
function purchaseOrderBaseRate(array $lines): ?int
{
    foreach ($lines as $line) if ($line['purchaseOrderLines_quotedRate'] !== null) return intval($line['purchaseOrderLines_quotedRate']);
    foreach ($lines as $line) if (in_array($line['purchaseOrderLines_sourcePart'], ["line", "regular"]) and $line['purchaseOrderLines_rate'] !== null) return $line['purchaseOrderLines_sourcePart'] == "line" ? purchaseOrderLineCost($line) : intval($line['purchaseOrderLines_rate']);
    return null;
}

/**
 * A purchase order's lines with those of some sources made again from what the sources are now. Each source's stay
 * together where its first was, and a line that is still there keeps its ID, notes and the rows under it. A source that has
 * gone from its project loses its lines.
 *
 * @param array $sources from purchaseOrderSources(), for every one of $keys that still exists
 */
function purchaseOrderRebuildLines(array $lines, array $keys, array $sources): array
{
    $bySource = purchaseOrderLinesBySource($lines);
    $rebuilt = [];
    $done = [];
    foreach ($lines as $line) {
        $key = purchaseOrderLineSource($line);
        if ($key === null or !in_array($key, $keys, true)) {
            $rebuilt[] = $line;
            continue;
        }
        if (isset($done[$key])) continue;
        $done[$key] = true;
        if (!isset($sources[$key])) continue;
        $prevailing = $line['purchaseOrderLines_prevailing'] == 1;
        $quoted = $prevailing ? $line['purchaseOrderLines_quotedRate'] : purchaseOrderBaseRate($bySource[$key]);
        $current = array_column($bySource[$key], null, "purchaseOrderLines_sourcePart");
        foreach (purchaseOrderSourceLines($sources[$key], $prevailing ? $sources[$key]['cost'] : $quoted) as $part => $columns) {
            if ($sources[$key]['type'] == "payment") $columns['purchaseOrderLines_rate'] = purchaseOrderFinanceRate($current[$part] ?? [], $columns['purchaseOrderLines_rate']);
            $rebuilt[] = array_replace($current[$part] ?? [], $columns, purchaseOrderSourceColumns($sources[$key], $part, $prevailing, $quoted));
            unset($current[$part]);
        }
        //One that has been received can't go, so it stays with the time that turned out not to be worked: none
        foreach ($current as $gone) if (floatval($gone['purchaseOrderLines_receivedQuantity'] ?? 0) > 0) $rebuilt[] = $gone['purchaseOrderLines_timeQuantity'] === null ? $gone : array_replace($gone, ["purchaseOrderLines_timeQuantity" => "0"]);
    }
    return $rebuilt;
}

/** Whether a purchase order's line says anything these columns, as purchaseOrderSourceLines() makes them, don't */
function purchaseOrderLineDiffers(array $line, array $columns): bool
{
    if (!array_key_exists("purchaseOrderLines_timeQuantity", $columns)) $columns['purchaseOrderLines_rate'] = purchaseOrderFinanceRate($line, $columns['purchaseOrderLines_rate']); //A finance line's
    foreach (purchaseOrderTidy($columns) as $column => $value) {
        $is = $line[$column];
        if (($value === null) !== ($is === null)) return true;
        if (in_array($column, ["purchaseOrderLines_quantity", "purchaseOrderLines_timeQuantity"]) ? floatval($value) !== floatval($is) : (string) $value !== (string) $is) return true;
    }
    return false;
}

/** Whether a purchase order's lines for one source say anything the source no longer does. A source that has been made to match what was received doesn't differ */
function purchaseOrderSourceDiffers(array $lines, ?array $source): bool
{
    if ($source === null) return true;
    $expected = purchaseOrderSourceLines($source, $source['cost']);
    $same = count($expected) == count($lines);
    foreach ($lines as $line) if (!isset($expected[$line['purchaseOrderLines_sourcePart']]) or purchaseOrderLineDiffers($line, $expected[$line['purchaseOrderLines_sourcePart']])) $same = false;
    return !$same and !purchaseOrderSourceAsReceived($lines, $source);
}

/** The sources of an issued purchase order that have changed since it was: ["crew:12" => source, or null if it has been removed from the project] */
function purchaseOrderDifferences(array $purchaseOrder, array $lines): array
{
    if (!$purchaseOrder['status']['issued']) return [];
    $bySource = purchaseOrderLinesBySource($lines, true);
    $sources = purchaseOrderSources(array_keys($bySource), $purchaseOrder['instances_id']);
    $changed = array_filter($bySource, fn($sourceLines, $key) => purchaseOrderSourceDiffers($sourceLines, $sources[$key] ?? null), ARRAY_FILTER_USE_BOTH);
    return array_map(fn($key) => $sources[$key] ?? null, array_combine(array_keys($changed), array_keys($changed)));
}

/**
 * The lines sources have on purchase orders that are neither cancelled nor deleted: ["crew:12" => [["purchaseOrder" => its
 * row, as purchaseOrderById() gives, "lines" => [...], "prevailing" => bool], ...]], the newest purchase order first
 */
function purchaseOrdersOfSources(array $keys, ?int $instanceId = null): array
{
    global $DBLIB;
    $where = [];
    foreach (purchaseOrderSourceIds($keys) as $type => $ids) if (count($ids) > 0) $where[] = "(purchaseOrderLines_sourceType = '" . $type . "' AND purchaseOrderLines_sourceId IN (" . implode(",", $ids) . "))";
    if (count($where) == 0) return [];
    $DBLIB->where("(" . implode(" OR ", $where) . ")");
    $DBLIB->where("purchaseOrderLines_deleted", 0);
    $ids = array_values(array_unique(array_column($DBLIB->get("purchaseOrderLines", null, ["purchaseOrders_id"]), "purchaseOrders_id")));
    if (count($ids) == 0) return [];
    $purchaseOrders = purchaseOrderRows("purchaseOrders.purchaseOrders_status != 'cancelled' AND purchaseOrders.purchaseOrders_id IN (" . implode(",", $ids) . ")", [], null, $instanceId);
    $lines = purchaseOrderLinesOf(array_column($purchaseOrders, "purchaseOrders_id"));
    $found = [];
    foreach ($purchaseOrders as $purchaseOrder) {
        foreach (purchaseOrderLinesBySource($lines[$purchaseOrder['purchaseOrders_id']]) as $key => $sourceLines) {
            if (in_array($key, $keys, true)) $found[$key][] = ["purchaseOrder" => $purchaseOrder, "lines" => $sourceLines, "prevailing" => $sourceLines[0]['purchaseOrderLines_prevailing'] == 1];
        }
    }
    return $found;
}

/** Which of these sources are on a purchase order that hasn't been cancelled. A muted line's cost counts once it is, whatever its status */
function purchaseOrderSourcesPurchased(array $keys, ?int $instanceId = null): array
{
    global $DBLIB, $AUTH;
    $purchased = [];
    foreach (purchaseOrderSourceIds($keys) as $type => $ids) {
        if (count($ids) == 0) continue;
        $DBLIB->join("purchaseOrders", "purchaseOrderLines.purchaseOrders_id=purchaseOrders.purchaseOrders_id", "INNER");
        $DBLIB->where("purchaseOrders.instances_id", $instanceId ?? $AUTH->data['instance']['instances_id']);
        $DBLIB->where("purchaseOrders.purchaseOrders_deleted", 0);
        $DBLIB->where("purchaseOrders.purchaseOrders_status", "cancelled", "!=");
        $DBLIB->where("purchaseOrderLines.purchaseOrderLines_deleted", 0);
        $DBLIB->where("purchaseOrderLines.purchaseOrderLines_prevailing", 1);
        $DBLIB->where("purchaseOrderLines.purchaseOrderLines_sourceType", $type);
        $DBLIB->where("purchaseOrderLines.purchaseOrderLines_sourceId", $ids, "IN");
        foreach ($DBLIB->get("purchaseOrderLines", null, ["DISTINCT purchaseOrderLines.purchaseOrderLines_sourceId"]) as $row) $purchased[] = $type . ":" . $row['purchaseOrderLines_sourceId'];
    }
    return $purchased;
}

/** The crew assignments that finance lines belong to: [payments_id => crewAssignments_id] */
function purchaseOrderCrewOfPayments(array $paymentIds): array
{
    global $DBLIB;
    if (count($paymentIds) == 0) return [];
    $DBLIB->where("payments_id", array_map("intval", array_values($paymentIds)), "IN");
    $DBLIB->where("crewAssignments_deleted", 0);
    return array_column($DBLIB->get("crewAssignments", null, ["payments_id", "crewAssignments_id"]), "crewAssignments_id", "payments_id");
}

/** The purchase order a source is on, from what purchaseOrdersOfSources() gives for it, or null. $exceptId is one not to look at */
function purchaseOrderPrevailing(array $places, ?int $exceptId = null): ?array
{
    foreach ($places as $place) if ($place['prevailing'] and $place['purchaseOrder']['purchaseOrders_id'] != $exceptId) return $place['purchaseOrder'];
    return null;
}

/** The purchase order a source is on, or null */
function purchaseOrderOfSource(string $key): ?array
{
    return purchaseOrderPrevailing(purchaseOrdersOfSources([$key])[$key] ?? []);
}

/**
 * Brings the lines of purchase orders that haven't been issued up to date with sources that have changed, or been removed.
 * Call it after the change and inside its transaction. It doesn't touch issued ones: they show that they differ.
 */
function purchaseOrderSourcesSync(array $keys): void
{
    $ids = [];
    foreach (purchaseOrdersOfSources($keys) as $places) foreach ($places as $place) if (!$place['purchaseOrder']['status']['issued']) $ids[] = $place['purchaseOrder']['purchaseOrders_id'];
    if (count($ids) == 0) return;
    $sources = purchaseOrderSources($keys);
    $ids = array_unique($ids);
    sort($ids); //Locked in the same order by everyone
    foreach ($ids as $id) purchaseOrderFollowSources($id, $keys, $sources);
}

/** Makes one unissued purchase order's lines for these sources match them. Needs a transaction */
function purchaseOrderFollowSources(int $id, array $keys, array $sources, ?int $instanceId = null): void
{
    global $DBLIB, $AUTH, $bCMS;
    $DBLIB->rawQueryOne("SELECT purchaseOrders_id FROM purchaseOrders WHERE purchaseOrders_id = ? FOR UPDATE", [$id]);
    $purchaseOrder = purchaseOrderById($id, $instanceId);
    if (!$purchaseOrder or $purchaseOrder['status']['issued']) return;
    $lines = purchaseOrderLines($id);
    $before = purchaseOrderTotalsFor($purchaseOrder, $lines)['total'];
    $saved = purchaseOrderSaveLines($id, $purchaseOrder['purchaseOrders_type'], purchaseOrderRebuildLines($lines, $keys, $sources));
    if (is_string($saved)) throw new Exception($saved);
    if (!$saved) return;
    $after = purchaseOrderIndex($purchaseOrder)['total'];
    $bCMS->auditLog("EDIT", "purchaseOrders", "Lines updated from the project" . ($before !== $after ? ". Total was " . purchaseOrderAmount($before) . ", now " . purchaseOrderAmount($after) : ""), $AUTH->data['users_userid'], null, null, $id);
}

/** An amount in minor units of the business's currency, to show */
function purchaseOrderAmount(int $amount): string
{
    global $AUTH;
    //As apiMoney(), which pages don't have
    $money = new Money($amount, new Currency($AUTH->data['instance']['instances_config_currency']));
    return (new \Money\Formatter\IntlMoneyFormatter(new NumberFormatter(moneyLocale($money->getCurrency()->getCode()), NumberFormatter::CURRENCY), new \Money\Currencies\ISOCurrencies()))->format($money);
}

/**
 * The lines someone sent from the purchase order's page, with what comes from the sources put back as it was: only a
 * quote's rate, and what is the purchase order's own, can be changed there. Taking away one of a source's lines takes
 * away them all.
 */
function purchaseOrderKeepSources(array $purchaseOrder, array $sent): array
{
    $existing = purchaseOrderLines($purchaseOrder['purchaseOrders_id']);
    $bySource = purchaseOrderLinesBySource($existing);
    $existing = array_column($existing, null, "purchaseOrderLines_id");
    $sentIds = array_filter(array_map(fn($line) => $line['purchaseOrderLines_id'] ?? null, $sent));
    $whole = array_filter($bySource, fn($lines) => count(array_diff(array_column($lines, "purchaseOrderLines_id"), $sentIds)) == 0);

    $quotes = [];
    foreach ($sent as $line) {
        $current = $existing[$line['purchaseOrderLines_id'] ?? ""] ?? null;
        if ($current and purchaseOrderLineSource($current) !== null and array_key_exists("purchaseOrderLines_quotedRate", $line)) $quotes[purchaseOrderLineSource($current)] = $line['purchaseOrderLines_quotedRate'];
    }
    $kept = [];
    foreach ($sent as $line) {
        unset($line['purchaseOrderLines_quotedRate']);
        $current = $existing[$line['purchaseOrderLines_id'] ?? ""] ?? null;
        $key = $current ? purchaseOrderLineSource($current) : null;
        if ($key === null) {
            $kept[] = $line;
            continue;
        }
        if (!isset($whole[$key])) continue;
        $line = array_replace($line, array_intersect_key($current, array_flip([
            ...PURCHASE_SOURCE_COLUMNS[$current['purchaseOrderLines_sourceType']],
            "purchaseOrderLines_sourceType", "purchaseOrderLines_sourceId", "purchaseOrderLines_sourcePart", "purchaseOrderLines_prevailing", "purchaseOrderLines_quotedRate",
        ])));
        if ($current['purchaseOrderLines_prevailing'] != 1 and array_key_exists($key, $quotes)) {
            $line['purchaseOrderLines_quotedRate'] = $quotes[$key];
            $line['purchaseOrderLines_rate'] = null; //Made again from the quote
        }
        $kept[] = $line;
    }
    if ($purchaseOrder['status']['issued']) return $kept;
    return purchaseOrderRebuildLines($kept, array_keys($whole), purchaseOrderSources(array_keys($whole), $purchaseOrder['instances_id']));
}

/** Why a purchase order can't have its type or project changed to these while it has lines from a project, or null if it can */
function purchaseOrderSourcesRefuse(array $purchaseOrder, array $changes): ?string
{
    if (!array_intersect_key($changes, ["purchaseOrders_type" => 1, "projects_id" => 1])) return null;
    $lines = purchaseOrderLines($purchaseOrder['purchaseOrders_id']);
    $keys = array_keys(purchaseOrderLinesBySource($lines));
    if (count($keys) == 0) return null;
    if (array_key_exists("projects_id", $changes)) return "This purchase order has lines from its project, so it can't be moved to another. Remove them first";
    if ($changes['purchaseOrders_type'] != "labor" and count(array_filter($keys, fn($key) => str_starts_with($key, "crew:"))) > 0) return "A purchase order with lines from a project's crew has to be a labor one";
    if ($changes['purchaseOrders_type'] != "labor" and count(array_filter($lines, fn($line) => purchaseOrderLineSource($line) !== null and $line['purchaseOrderLines_timeQuantity'] !== null)) > 0) return "A purchase order with a time on a line from its project has to be a labor one";
    if ($changes['purchaseOrders_type'] == "labor" and count(array_filter($keys, fn($key) => str_starts_with($key, "payment:"))) > 0) return "A purchase order with lines from a project's finances can't be changed to a labor one";
    return null;
}

/**
 * Checks a change of status against the project's lines, and readies them for it. For purchaseOrderSetStatus(), in its
 * transaction. Cancelling needs nothing: a cancelled purchase order's lines are free for another.
 *
 * @return string|null what's wrong, or null if it can change
 */
function purchaseOrderSourcesStatus(array $purchaseOrder, string $status): ?string
{
    global $DBLIB;
    $issuing = PURCHASE_ORDER_STATUSES[$status]['issued'];
    if ($purchaseOrder['status']['issued'] or $status == "cancelled") return null;
    $id = $purchaseOrder['purchaseOrders_id'];
    $lines = purchaseOrderLines($id);
    if ($purchaseOrder['purchaseOrders_status'] == "cancelled") {
        //Another purchase order can have been made for its lines since. Then what it has are quotes
        $prevailing = purchaseOrderLinesBySource($lines, true);
        foreach (purchaseOrdersOfSources(array_keys($prevailing), $purchaseOrder['instances_id']) as $key => $places) {
            $other = purchaseOrderPrevailing($places, $id);
            if (!$other) continue;
            if ($issuing) return $other['number'] . " has been made for some of its lines since, so it can't be reopened. Cancel " . $other['number'] . " first";
            purchaseOrderDemote($prevailing[$key], purchaseOrderBaseRate($prevailing[$key]) ?? purchaseOrderSources([$key], $purchaseOrder['instances_id'])[$key]['cost'] ?? null);
        }
        if (!$issuing) {
            $keys = array_keys(purchaseOrderLinesBySource($lines));
            purchaseOrderFollowSources($id, $keys, purchaseOrderSources($keys, $purchaseOrder['instances_id']), $purchaseOrder['instances_id']);
        }
    }
    if ($issuing and count(purchaseOrderLinesBySource($lines, false)) > 0) return "Some of its lines are a quote that hasn't been chosen for the project. Choose the quote, or remove those lines, before issuing it";
    return null;
}

/** Makes a purchase order's lines for one source a quote, at this rate */
function purchaseOrderDemote(array $lines, ?int $rate): void
{
    global $DBLIB;
    $DBLIB->where("purchaseOrderLines_id", array_column($lines, "purchaseOrderLines_id"), "IN");
    if (!$DBLIB->update("purchaseOrderLines", ["purchaseOrderLines_prevailing" => 0, "purchaseOrderLines_quotedRate" => $rate])) throw new Exception("Could not change a line to a quote");
}

/** Makes who a purchase order is for the vendor of these sources. For the columns of someone who isn't a vendor, they have none */
function purchaseOrderSetVendor(array $purchaseOrder, array $sources): void
{
    global $DBLIB, $AUTH, $bCMS;
    foreach ($sources as $source) {
        $table = $source['type'] == "crew" ? "crewAssignments" : "payments";
        $update = ["vendors_id" => $purchaseOrder['vendors_id']];
        //Clients' documents print the supplier, so a vendor doesn't become one by itself. But one that's there mustn't be the wrong one
        if ($source['type'] == "payment" and (!$purchaseOrder['vendors_id'] or trim((string) $source['row']['payments_supplier']) !== "")) $update['payments_supplier'] = $purchaseOrder['purchaseOrders_payeeName'];
        $update = array_filter($update, fn($value, $column) => (string) $value !== (string) $source['row'][$column], ARRAY_FILTER_USE_BOTH);
        if (count($update) == 0) continue;
        $DBLIB->where($table . "_id", $source['id']);
        if (!$DBLIB->update($table, $update)) throw new Exception("Could not change a project line's vendor");
        $bCMS->auditLog("CHANGE-VENDOR", $table, json_encode($update), $AUTH->data['users_userid'], null, $source['projects_id'], $source['id']);
    }
}

/** After a purchase order was given to someone else: the project's lines it prevails for are theirs too */
function purchaseOrderPayeeChanged(array $purchaseOrder): void
{
    $keys = array_keys(purchaseOrderLinesBySource(purchaseOrderLines($purchaseOrder['purchaseOrders_id']), true));
    purchaseOrderSetVendor($purchaseOrder, purchaseOrderSources($keys, $purchaseOrder['instances_id']));
}

/**
 * Runs $change with the business's choice of which purchase order each line is on held, so that two people can't each put
 * the same line on one. Taken before crewWeeksBegin() where both are needed.
 */
function purchaseOrderSourcesLocked(callable $change)
{
    global $DBLIB, $AUTH;
    $lock = "purchaseSources:" . md5((string) $DBLIB->rawQueryOne("SELECT DATABASE() AS name")['name']) . ":" . $AUTH->data['instance']['instances_id'];
    if ($DBLIB->rawQueryOne("SELECT GET_LOCK(?, 20) AS locked", [$lock])['locked'] != 1) return "Someone else is making purchase orders from project lines. Please try again";
    try {
        return $change();
    } finally {
        $DBLIB->rawQueryOne("SELECT RELEASE_LOCK(?) AS released", [$lock]);
    }
}

/**
 * Makes draft purchase orders from a project's lines: one for each combination of who they're for and type. The sources
 * must all be on the project, have a payee or be given one, and not be on a purchase order already.
 *
 * @param string $otherType the type for sales and staff lines: "service" or "goods"
 * @param array|null $payee who the sources without a payee are for, as purchaseOrderSources() gives one
 * @return array|string the new purchase orders' IDs, or what's wrong
 */
function purchaseOrderCreateFromSources(int $projectId, array $keys, string $otherType, ?array $payee = null)
{
    return purchaseOrderSourcesLocked(function () use ($projectId, $keys, $otherType, $payee) {
        $sources = purchaseOrderSourcesOfProject($projectId, $keys);
        if (is_string($sources)) return $sources;
        foreach (purchaseOrdersOfSources($keys) as $key => $places) {
            $other = purchaseOrderPrevailing($places);
            if ($other) return $sources[$key]['name'] . " is already on " . $other['number'];
        }
        $groups = [];
        foreach ($sources as $source) {
            $for = $source['payee'] ?? $payee;
            if (!$for) return "Choose who " . $source['name'] . " is for";
            $type = $source['poType'] ?? $otherType;
            $who = isset($for['name']) ? "name:" . mb_strtolower($for['name']) : (isset($for['vendor']) ? "vendor:" . $for['vendor'] : "user:" . $for['user']);
            $groups[$type . ":" . $who] = ["type" => $type, "payee" => $for, "sources" => [...($groups[$type . ":" . $who]['sources'] ?? []), $source]];
        }
        return purchaseOrderCreateGroups($projectId, array_values($groups), true);
    });
}

/**
 * Asks several vendors to quote for the same project lines: a purchase order each, at Quote requested, whose lines have
 * no rates until the vendor's are typed in. They can be for lines that are on a purchase order.
 *
 * @param array $payees as purchaseOrderSources() gives a payee
 * @return array|string the new purchase orders' IDs, or what's wrong
 */
function purchaseOrderRequestQuotes(int $projectId, array $keys, array $payees, string $otherType)
{
    return purchaseOrderSourcesLocked(function () use ($projectId, $keys, $payees, $otherType) {
        $sources = purchaseOrderSourcesOfProject($projectId, $keys);
        if (is_string($sources)) return $sources;
        if (count($payees) == 0) return "Choose who to ask for a quote";
        $types = [];
        foreach ($sources as $source) $types[$source['poType'] ?? $otherType][] = $source;
        $groups = [];
        foreach ($payees as $payee) foreach ($types as $type => $ofType) $groups[] = ["type" => $type, "payee" => $payee, "sources" => $ofType];
        $made = purchaseOrderCreateGroups($projectId, $groups, false);
        if (is_string($made)) return $made;
        foreach ($made as $id) {
            $error = purchaseOrderSetStatus($id, "quoteRequested");
            if ($error !== null) return $error;
        }
        return $made;
    });
}

/** The sources with these keys, or what's wrong if any isn't on the project. A crew assignment's Staff line is the assignment */
function purchaseOrderSourcesOfProject(int $projectId, array &$keys)
{
    $crew = purchaseOrderCrewOfPayments(purchaseOrderSourceIds($keys)['payment']);
    if (count($crew) > 0) {
        $keys = array_map(function ($key) use ($crew) {
            [$type, $id] = explode(":", $key);
            return ($type == "payment" and isset($crew[$id])) ? "crew:" . $crew[$id] : $key;
        }, $keys);
    }
    $keys = array_values(array_unique($keys));
    if (count($keys) == 0) return "Choose at least one line";
    $found = purchaseOrderSources($keys);
    $sources = [];
    foreach ($keys as $key) {
        if (!isset($found[$key]) or $found[$key]['projects_id'] != $projectId) return "One of those lines isn't on the project any more. Reload the page and try again";
        $sources[$key] = $found[$key];
    }
    return $sources;
}

/** Makes a purchase order for each group: ["type", "payee", "sources"]. Everything that could be wrong with a payee is checked before any is made */
function purchaseOrderCreateGroups(int $projectId, array $groups, bool $prevailing)
{
    global $DBLIB, $AUTH, $bCMS;
    foreach ($groups as &$group) {
        $payee = $group['payee'];
        $columns = purchaseOrderPayee($payee['vendor'] ?? null, $payee['user'] ?? null, $payee['name'] ?? null);
        //Someone who has left the business is still who did the work
        if (is_string($columns) and isset($payee['user']) and ($payee['label'] ?? "") !== "") $columns = purchaseOrderPayee(null, null, $payee['label']);
        if (is_string($columns)) return $columns;
        $group['fields'] = $columns + ["purchaseOrders_type" => $group['type'], "projects_id" => $projectId] + purchaseOrderVenue($projectId);
    }
    unset($group);
    $DBLIB->where("projects_id", $projectId);
    $project = $DBLIB->getOne("projects", ["projects_dates_deliver_start", "projects_dates_deliver_end"]);
    $dates = ["purchaseOrderLines_start" => $project['projects_dates_deliver_start'], "purchaseOrderLines_end" => $project['projects_dates_deliver_end']];
    $made = [];
    foreach ($groups as $group) {
        $lines = [];
        foreach ($group['sources'] as $source) array_push($lines, ...purchaseOrderNewSourceLines($source, $prevailing));
        //Rented gear is due back when the project is over, until someone says otherwise
        if ($group['type'] == "subrental") $lines = array_map(fn($line) => $line + $dates, $lines);
        $id = purchaseOrderCreate($group['fields'], $lines);
        if (is_string($id)) return $id;
        $bCMS->auditLog("SOURCES", "purchaseOrders", ($prevailing ? "Made from " : "Quote requested for ") . count($group['sources']) . (count($group['sources']) == 1 ? " line" : " lines") . " of the project", $AUTH->data['users_userid'], null, null, $id);
        if ($prevailing) {
            $purchaseOrder = purchaseOrderById($id);
            //One that was given its payee here is supplied by them from now on
            purchaseOrderSetVendor($purchaseOrder, array_filter($group['sources'], fn($source) => $source['payee'] === null));
        }
        $made[] = $id;
    }
    return $made;
}

/** The ship-to columns for a project: its venue, as the purchase order page starts with */
function purchaseOrderVenue(int $projectId): array
{
    global $DBLIB, $AUTH;
    if (!$AUTH->instancePermissionCheck("LOCATIONS:VIEW") or projectTypeProblem($projectId, "venue") !== null) return [];
    $DBLIB->join("projects", "locations.locations_id=projects.locations_id", "INNER");
    $DBLIB->where("projects.projects_id", $projectId);
    $DBLIB->where("locations.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("locations.locations_deleted", 0);
    $venue = $DBLIB->getOne("locations", ["locations.locations_id", "locations.locations_name", "locations.locations_address"]);
    return $venue ? ["locations_id" => $venue['locations_id'], "purchaseOrders_shipToName" => $venue['locations_name'], "purchaseOrders_shipToAddress" => $venue['locations_address']] : [];
}

/**
 * Chooses a vendor's quote for the project's lines: it becomes the purchase order they are on, and what the vendor quoted
 * and the vendor are copied to them. Whatever they were on, if it hasn't been issued, becomes a quote. A crew price that is
 * a markup on the cost follows the cost, as it always does.
 *
 * @param array|null $keys the sources to choose it for, or null for all it has
 * @param bool $cancelOthers whether to cancel the purchase orders that are only quotes for lines that now have one
 * @return array|string ["chosen" => int, "cancelled" => their numbers], or what's wrong
 */
function purchaseOrderChooseQuote(int $id, ?array $keys, bool $cancelOthers)
{
    return purchaseOrderSourcesLocked(function () use ($id, $keys, $cancelOthers) {
        global $AUTH, $bCMS;
        if (!crewWeeksBegin()) return "Someone else is changing the crew. Please try again";
        try {
            $chosen = purchaseOrderChooseQuoteLines($id, $keys);
        } catch (Throwable $e) {
            crewWeeksCommit(false);
            throw $e;
        }
        if (is_string($chosen)) {
            crewWeeksCommit(false);
            return $chosen;
        }
        if (count($chosen) == 0 and !$cancelOthers) {
            crewWeeksCommit(false);
            return "This purchase order has no quotes left to choose";
        }
        if (count($chosen) > 0) $bCMS->auditLog("CHOOSE", "purchaseOrders", "Quote chosen for " . implode(", ", $chosen), $AUTH->data['users_userid'], null, null, $id);
        if (!crewWeeksCommit()) return "Could not choose the quote";

        $cancelled = [];
        if ($cancelOthers) {
            $number = purchaseOrderById($id)['number'];
            foreach (purchaseOrderAlternatives($id) as $other) {
                if (!$other['finished']) continue;
                $error = purchaseOrderSetStatus($other['purchaseOrder']['purchaseOrders_id'], "cancelled", $number . " was chosen instead");
                if ($error !== null) return $error;
                $cancelled[] = $other['purchaseOrder']['number'];
            }
        }
        return ["chosen" => count($chosen), "cancelled" => $cancelled];
    });
}

/** The part of purchaseOrderChooseQuote() that is one transaction. Returns the names of the lines it was chosen for, or what's wrong */
function purchaseOrderChooseQuoteLines(int $id, ?array $keys)
{
    global $DBLIB, $AUTH, $bCMS;
    $DBLIB->rawQueryOne("SELECT purchaseOrders_id FROM purchaseOrders WHERE purchaseOrders_id = ? FOR UPDATE", [$id]);
    $purchaseOrder = purchaseOrderById($id);
    if (!$purchaseOrder) return "Purchase order not found";
    if (!$purchaseOrder['status']['editable']) return "This purchase order is " . strtolower($purchaseOrder['status']['name']) . ". Reopen it first";
    $quotes = purchaseOrderLinesBySource(purchaseOrderLines($id), false);
    if ($keys !== null) $quotes = array_intersect_key($quotes, array_flip($keys));
    $sources = purchaseOrderSources(array_keys($quotes));
    $places = purchaseOrdersOfSources(array_keys($quotes));
    $crewChanges = $crewIds = $names = [];
    foreach ($sources as $key => $source) {
        $rate = purchaseOrderBaseRate($quotes[$key]);
        if ($rate === null) return "Enter what was quoted for " . $source['name'] . " first";
        $other = purchaseOrderPrevailing($places[$key] ?? [], $id);
        if ($other and $other['status']['issued']) return $source['name'] . " is on " . $other['number'] . ", which has been issued. Cancel it before choosing another quote";
        if ($other) {
            foreach ($places[$key] as $place) if ($place['purchaseOrder']['purchaseOrders_id'] == $other['purchaseOrders_id']) purchaseOrderDemote($place['lines'], $source['cost']);
            $bCMS->auditLog("CHOOSE", "purchaseOrders", $purchaseOrder['number'] . " was chosen instead for " . $source['name'], $AUTH->data['users_userid'], null, null, $other['purchaseOrders_id']);
        }
        $DBLIB->where("purchaseOrderLines_id", array_column($quotes[$key], "purchaseOrderLines_id"), "IN");
        if (!$DBLIB->update("purchaseOrderLines", ["purchaseOrderLines_prevailing" => 1])) throw new Exception("Could not choose the quote");

        if ($source['type'] == "crew") {
            $DBLIB->join("projectsTypes", "projects.projectsTypes_id=projectsTypes.projectsTypes_id", "LEFT");
            $DBLIB->where("projects_id", $source['projects_id']);
            $finance = $DBLIB->getOne("projects", ["projectsTypes_config_finance"])['projectsTypes_config_finance'] == 1;
            $DBLIB->where("crewAssignments_id", $source['id']);
            $current = $DBLIB->getOne("crewAssignments");
            $typed = (new DecimalMoneyFormatter(new ISOCurrencies()))->format(new Money($rate, new Currency($AUTH->data['instance']['instances_config_currency'])));
            $pricing = crewPricingFromInput(["crewAssignments_cost" => $typed], $current, crewMoneyAccess($finance));
            if (isset($pricing['error'])) return $pricing['error']['message'];
            if (count($pricing['update']) > 0) {
                $DBLIB->where("crewAssignments_id", $source['id']);
                if (!$DBLIB->update("crewAssignments", $pricing['update'])) throw new Exception("Could not change what the crew member costs");
                $bCMS->auditLog("EDIT-CREW-PRICE", "crewAssignments", json_encode($pricing['update']), $AUTH->data['users_userid'], null, $source['projects_id'], $source['id']);
            }
            array_push($crewChanges, $current, $pricing['update'] + $current);
            $crewIds[] = $source['id'];
        } else {
            $DBLIB->where("payments_id", $source['id']);
            if (!$DBLIB->update("payments", ["payments_cost" => $rate])) throw new Exception("Could not change what the line costs");
            $bCMS->auditLog("CHANGE-COST", "payments", "Set the cost of line " . $source['id'] . " to " . $rate . ", as quoted on " . $purchaseOrder['number'], $AUTH->data['users_userid'], null, $source['projects_id'], $source['id']);
        }
        $names[] = $source['name'];
    }
    purchaseOrderSetVendor($purchaseOrder, $sources);
    if (count($crewIds) > 0 and !crewWeeksSync($crewChanges, $crewIds)) throw new Exception("Could not update the crew's prices"); //This brings the purchase orders up to date with them too
    purchaseOrderSourcesSync(array_keys(array_filter($sources, fn($source) => $source['type'] == "payment")));
    return $names;
}

/**
 * The other live purchase orders with any of the same project lines as one: [["purchaseOrder" => row, "finished" => bool,
 * "rates" => ["crew:12" => what it quoted]], ...]. "finished" is whether it can be put away: it hasn't been issued, and
 * is nothing but quotes for lines that are all on a purchase order.
 */
function purchaseOrderAlternatives(int $id): array
{
    $keys = array_keys(purchaseOrderLinesBySource(purchaseOrderLines($id)));
    $others = [];
    foreach (purchaseOrdersOfSources($keys) as $key => $places) foreach ($places as $place) {
        $other = $place['purchaseOrder']['purchaseOrders_id'];
        if ($other == $id) continue;
        $others[$other]['purchaseOrder'] = $place['purchaseOrder'];
        $others[$other]['rates'][$key] = purchaseOrderBaseRate($place['lines']);
    }
    $lines = purchaseOrderLinesOf(array_keys($others));
    foreach ($others as $other => &$alternative) {
        $theirs = array_keys(purchaseOrderLinesBySource($lines[$other]));
        $places = purchaseOrdersOfSources($theirs);
        $alternative['finished'] = (!$alternative['purchaseOrder']['status']['issued'] and count(purchaseOrderLinesBySource($lines[$other], true)) == 0
            and count(array_filter($theirs, fn($key) => purchaseOrderPrevailing($places[$key] ?? []) === null)) == 0);
    }
    return array_values($others);
}

/**
 * Puts each purchase order's "quote" on it: "alternative" if it is only quotes and another was chosen for all of them,
 * "open" if some of them are still to be chosen between, and null if it isn't a quote (or is cancelled)
 */
function purchaseOrdersWithQuotes(array $purchaseOrders): array
{
    $lines = purchaseOrderLinesOf(array_column($purchaseOrders, "purchaseOrders_id"));
    $quotes = [];
    foreach ($purchaseOrders as $i => $purchaseOrder) {
        $ofThis = $lines[$purchaseOrder['purchaseOrders_id']];
        if ($purchaseOrder['purchaseOrders_status'] != "cancelled" and count(purchaseOrderLinesBySource($ofThis, true)) == 0) $quotes[$i] = array_keys(purchaseOrderLinesBySource($ofThis, false));
    }
    $places = purchaseOrdersOfSources(array_unique(array_merge(...array_values($quotes))));
    foreach ($purchaseOrders as $i => &$purchaseOrder) {
        $purchaseOrder['quote'] = null;
        if (empty($quotes[$i])) continue;
        $purchaseOrder['quote'] = count(array_filter($quotes[$i], fn($key) => purchaseOrderPrevailing($places[$key] ?? []) === null)) == 0 ? "alternative" : "open";
    }
    return $purchaseOrders;
}

/**
 * Brings an issued purchase order up to date with the project's lines, as a new revision
 *
 * @return array|string as purchaseOrderUpdate()
 */
function purchaseOrderUpdateFromSources(int $id)
{
    $purchaseOrder = purchaseOrderById($id);
    if (!$purchaseOrder) return "Purchase order not found";
    $lines = purchaseOrderLines($id);
    $keys = array_keys(purchaseOrderDifferences($purchaseOrder, $lines));
    if (count($keys) == 0) return "This purchase order already matches the project's lines";
    $lines = purchaseOrderRebuildLines($lines, $keys, purchaseOrderSources($keys));
    if (count($lines) == 0) return "All of its lines have been removed from the project. Cancel the purchase order instead";
    return purchaseOrderUpdate($id, [], $lines, true, true);
}

/**
 * A purchase order's lines as they are printed: crew with the same role, time, rate and rows under them are one line with
 * a quantity. The amounts still add up to the same.
 */
function purchaseOrderLinesPrinted(array $lines): array
{
    $printed = $groups = [];
    $bySource = purchaseOrderLinesBySource($lines);
    foreach ($lines as $line) {
        $key = purchaseOrderLineSource($line);
        if ($key === null or $line['purchaseOrderLines_sourceType'] != "crew") {
            $printed[] = $line;
            continue;
        }
        if (!isset($bySource[$key])) continue;
        $same = json_encode(array_map(fn($part) => [array_intersect_key($part, PURCHASE_ORDER_LINE_FIELDS), array_column($part['subrows'], "purchaseOrderLines_description")], $bySource[$key]));
        if (!isset($groups[$same])) {
            $groups[$same] = range(count($printed), count($printed) + count($bySource[$key]) - 1);
            array_push($printed, ...$bySource[$key]);
        } else foreach ($groups[$same] as $i => $at) $printed[$at]['purchaseOrderLines_quantity'] = number_format($printed[$at]['purchaseOrderLines_quantity'] + $bySource[$key][$i]['purchaseOrderLines_quantity'], 3, ".", "");
        unset($bySource[$key]);
    }
    return $printed;
}

/**
 * Everything on a project that can be purchased, by key, for its Crew and Finance tabs: the source without its row, its
 * "total" cost, the "purchaseOrder" it is on or null, whether it "differs" from that, and its "quotes": [["purchaseOrder",
 * "rate"], ...]. Without $seeCosts there are no amounts.
 */
function purchaseOrderProjectLines(int $projectId, bool $seeCosts): array
{
    global $DBLIB;
    $keys = [];
    $DBLIB->where("projects_id", $projectId);
    $DBLIB->where("crewAssignments_deleted", 0);
    $DBLIB->orderBy("crewAssignments_rank", "ASC");
    $DBLIB->orderBy("crewAssignments_id", "ASC");
    $crew = $DBLIB->get("crewAssignments", null, ["crewAssignments_id", "payments_id"]);
    foreach ($crew as $assignment) $keys[] = "crew:" . $assignment['crewAssignments_id'];
    $DBLIB->where("projects_id", $projectId);
    $DBLIB->where("payments_deleted", 0);
    $DBLIB->where("payments_type", array_keys(PURCHASE_SOURCE_PAYMENT_TYPES), "IN");
    $DBLIB->orderBy("payments_type", "DESC");
    $DBLIB->orderBy("payments_id", "ASC");
    foreach (array_diff(array_column($DBLIB->get("payments", null, ["payments_id"]), "payments_id"), array_column($crew, "payments_id")) as $payment) $keys[] = "payment:" . $payment;
    if (count($keys) == 0) return [];
    $sources = purchaseOrderSources($keys);
    $places = purchaseOrdersOfSources($keys);
    $lines = [];
    foreach ($keys as $key) {
        if (!isset($sources[$key])) continue;
        $source = $sources[$key];
        $line = array_diff_key($source, ["row" => 1, "cost" => 1]) + ["purchaseOrder" => null, "differs" => false, "quotes" => []];
        foreach ($places[$key] ?? [] as $place) {
            if (!$place['prevailing']) $line['quotes'][] = ["purchaseOrder" => $place['purchaseOrder'], "rate" => $seeCosts ? purchaseOrderBaseRate($place['lines']) : null];
            else {
                $line['purchaseOrder'] = $place['purchaseOrder'];
                $line['differs'] = ($place['purchaseOrder']['status']['issued'] and purchaseOrderSourceDiffers($place['lines'], $source));
            }
        }
        $line['total'] = ($seeCosts and $source['cost'] !== null) ? purchaseOrderTotals(purchaseOrderSourceLines($source, $source['cost']))['subtotal'] : null;
        $lines[$key] = $line;
    }
    return $lines;
}

/**
 * What a purchase order's page shows about the project's lines it was made from:
 *   quote         as purchaseOrdersWithQuotes()
 *   labels        by source, what it is and who, such as "Stagehand, Sam Smith"
 *   differences   the labels of those that have changed since it was issued
 *   alternatives  as purchaseOrderAlternatives(), each with its totals
 *   others        the numbers of those that can be cancelled
 */
function purchaseOrderSourcesForPage(array $purchaseOrder, array $lines): array
{
    $keys = array_keys(purchaseOrderLinesBySource($lines));
    if (count($keys) == 0) return ["quote" => null, "labels" => [], "differences" => [], "alternatives" => [], "others" => []];
    $sources = purchaseOrderSources($keys);
    $labels = [];
    foreach ($keys as $key) $labels[$key] = isset($sources[$key]) ? $sources[$key]['name'] . ($sources[$key]['who'] !== null ? ", " . $sources[$key]['who'] : "") : "";
    $differences = [];
    foreach (purchaseOrderDifferences($purchaseOrder, $lines) as $key => $source) $differences[] = $source ? $labels[$key] : purchaseOrderLinesBySource($lines)[$key][0]['purchaseOrderLines_description'] . " (removed from the project)";
    $alternatives = purchaseOrderAlternatives($purchaseOrder['purchaseOrders_id']);
    $theirLines = purchaseOrderLinesOf(array_map(fn($alternative) => $alternative['purchaseOrder']['purchaseOrders_id'], $alternatives));
    foreach ($alternatives as &$alternative) $alternative['totals'] = purchaseOrderTotalsFor($alternative['purchaseOrder'], $theirLines[$alternative['purchaseOrder']['purchaseOrders_id']]);
    unset($alternative);
    return ["quote" => purchaseOrdersWithQuotes([$purchaseOrder])[0]['quote'], "labels" => $labels, "differences" => $differences, "alternatives" => $alternatives,
        "others" => array_map(fn($alternative) => $alternative['purchaseOrder']['number'], array_values(array_filter($alternatives, fn($alternative) => $alternative['finished'])))];
}

/** Whether the user can change what a project's crew and finance lines cost, and see it */
function purchaseOrderCostAccess(int $projectId): array
{
    global $DBLIB, $AUTH;
    $DBLIB->join("projectsTypes", "projects.projectsTypes_id=projectsTypes.projectsTypes_id", "LEFT");
    $DBLIB->where("projects.projects_id", $projectId);
    $DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects.projects_deleted", 0);
    $project = $DBLIB->getOne("projects", ["projectsTypes.projectsTypes_config_finance"]);
    return crewMoneyAccess($project and $project['projectsTypes_config_finance'] == 1);
}

/** The sources in a request, sent as "sources": a list of "crew:12" and "payment:34", or that as JSON. Ends the request if it isn't valid */
function purchaseOrderSourcesFromPost(): array
{
    $keys = $_POST['sources'] ?? null;
    if (is_string($keys)) $keys = json_decode($keys, true);
    if (!is_array($keys) or count($keys) == 0) finish(false, ["code" => "PARAM-ERROR", "message" => "Choose at least one line"]);
    foreach ($keys as $key) if (!is_string($key) or !preg_match('/^(crew|payment):[1-9]\d{0,9}$/D', $key)) finish(false, ["code" => "PARAM-ERROR", "message" => "Those lines aren't valid"]);
    if (count($keys) > PURCHASE_SOURCE_LIMIT) finish(false, ["code" => "PARAM-ERROR", "message" => "Choose up to " . PURCHASE_SOURCE_LIMIT . " lines at a time"]);
    return array_values(array_unique($keys));
}

/** Someone chosen in a request, as "vendor:12", or a name that was typed in: a payee as purchaseOrderSources() gives one. Ends the request if it isn't valid */
function purchaseOrderPayeeFromInput($value): array
{
    if (!is_string($value) or trim($value) === "" or mb_strlen(trim($value)) > 500) finish(false, ["code" => "PARAM-ERROR", "message" => "Choose a vendor or type a name"]);
    if (!preg_match('/^vendor:(\d+)$/D', trim($value), $match)) return ["name" => trim($value), "label" => trim($value)];
    return ["vendor" => purchaseSourceVendor($match[1], null), "label" => ""];
}

/**
 * The vendor to save on a crew assignment or finance line, from a request: an ID, or null for none. Ends the request if it
 * isn't one the user can choose. One it already has can be kept by anyone.
 *
 * @param string|null $key the line, if it already exists: its vendor can't be changed under a purchase order for it
 */
function purchaseSourceVendor($value, $current, ?string $key = null): ?int
{
    global $AUTH;
    if (!is_scalar($value)) finish(false, ["code" => "PARAM-ERROR", "message" => "Vendor not found"]);
    if ((string) $value === (string) $current) return $current === null ? null : intval($current);
    if ($value !== "" and !$AUTH->instancePermissionCheck("VENDORS:VIEW")) finish(false, ["code" => "AUTH-ERROR", "message" => "You don't have permission to see vendors"]);
    if ($value !== "" and !vendorById($value)) finish(false, ["code" => "PARAM-ERROR", "message" => "Vendor not found"]);
    $purchaseOrder = $key === null ? null : purchaseOrderOfSource($key);
    if ($purchaseOrder) finish(false, ["code" => "ON-PURCHASE-ORDER", "message" => "This line is on " . $purchaseOrder['number'] . " for " . $purchaseOrder['purchaseOrders_payeeName'] . ". To change its vendor, change who the purchase order is for"]);
    return $value === "" ? null : intval($value);
}

/** Whether a new line starts muted: as the request says, or else as the business chose */
function purchaseSourceStartsMuted($value): int
{
    if ($value === null) return documentSettingsStored()['startMuted'] ? 1 : 0;
    return ($value === "1" or $value === "true" or $value === 1 or $value === true) ? 1 : 0;
}
