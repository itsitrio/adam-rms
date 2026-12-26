<?php
require_once __DIR__ . '/purchaseOrders.php';
require_once __DIR__ . '/crewWeeks.php';
require_once __DIR__ . '/projectAssets.php';
require_once __DIR__ . '/vendorPaperwork.php';

/**
 * Receiving purchase orders: what has come, the time crew really worked, and rented gear going back.
 *
 * Each delivery, timesheet or return is a row of purchaseOrderReceipts with a line for each of the purchase order's lines
 * it is about. It is never changed, except to be reversed, which leaves it in the history. A line's received and returned
 * quantities are the sums of the receipts that haven't been, and purchaseOrderUpdateReceived() sets the status from them.
 *
 * Time: a labor line's receipt has the time that was really worked, for each of its quantity. A crew assignment's hours are
 * received together, as one number for the whole shift, and are split into regular time, overtime and so on by the same
 * rules as its cost (crewBreakdown()), at the purchase order's rate. A part of that which wasn't ordered, such as overtime,
 * is a receipt line with purchaseOrderReceiptLines_part, on the assignment's first line. It costs money but isn't a quantity
 * of that line. A part that was ordered but not worked is received with no time.
 *
 * The crew assignment itself can follow what was really worked: "cost" records it as crewAssignments_actualQuantity, so
 * that the client still pays for the time quoted, and "price" makes it the assignment's time, so that the client pays for it.
 *
 * What received lines come to (purchaseOrderReceivedTotals()) is what a vendor's bill should be for. Each receipt line has
 * its own row and ID, for bills to be matched to.
 */

const PURCHASE_ORDER_RECEIVABLE = ["issued", "confirmed", "partReceived", "received"]; //Statuses that receipts can be added to, and reversed
const PURCHASE_ORDER_TO_RECEIVE = ["issued", "confirmed", "partReceived"]; //Statuses that are still waiting for something
const PURCHASE_ORDER_RECEIPT_FILE_TYPE = 25; //s3files_meta_type of a packing slip or timesheet, whose subType is its receipt
const PURCHASE_ORDER_ASSET_LIMIT = 200; //Assets made from one line of a receipt
//The parts of a crew assignment that are time worked. A minimum call is time that is only paid
const PURCHASE_ORDER_WORKED_PARTS = ["regular", "overtime", "doubletime", "weeklyovertime"];

/** A quantity without needless zeros: "2.500" as "2.5" */
function purchaseOrderNumber($quantity): string
{
    return (string) floatval($quantity);
}

/** A time in words: "11.5 hours" */
function purchaseOrderTime($quantity, ?string $unit): string
{
    return purchaseOrderNumber($quantity) . " " . ($unit ?: "hour") . (floatval($quantity) == 1 ? "" : "s");
}

/**
 * The crew assignments whose time is received as one number, by source: [["source" => as purchaseOrderSources() gives,
 * "lines" => the purchase order's lines for its time, "ordered" => how many units of it were ordered, "worked" => as that,
 * really worked, or null if it hasn't been received], ...]. An assignment that has been removed from its project, or is no
 * longer by the same unit, isn't one: its lines are received like any others.
 *
 * @param array $receipts live ones, as purchaseOrderReceipts() gives
 */
function purchaseOrderCrewTimes(array $lines, array $sources, array $receipts = []): array
{
    $times = [];
    foreach (purchaseOrderLinesBySource($lines, true) as $key => $sourceLines) {
        if (!isset($sources[$key]) or $sources[$key]['type'] != "crew") continue;
        $unit = $sources[$key]['row']['crewAssignments_rateUnit'];
        $timed = array_values(array_filter($sourceLines, fn($line) => $line['purchaseOrderLines_timeQuantity'] !== null and $line['purchaseOrderLines_unit'] === $unit));
        if (count($timed) == 0) continue;
        $worked = array_filter($timed, fn($line) => in_array($line['purchaseOrderLines_sourcePart'], PURCHASE_ORDER_WORKED_PARTS, true));
        $time = ["source" => $sources[$key], "lines" => $timed, "unit" => $unit, "ordered" => array_sum(array_column($worked, "purchaseOrderLines_timeQuantity")), "worked" => null];
        if (count(array_filter($timed, fn($line) => floatval($line['purchaseOrderLines_receivedQuantity']) > 0)) > 0) {
            $parts = array_column($timed, "purchaseOrderLines_sourcePart", "purchaseOrderLines_id");
            $time['worked'] = 0;
            foreach ($receipts as $receipt) foreach ($receipt['lines'] as $line) {
                if (isset($parts[$line['purchaseOrderLines_id']]) and in_array($line['purchaseOrderReceiptLines_part'] ?? $parts[$line['purchaseOrderLines_id']], PURCHASE_ORDER_WORKED_PARTS, true)) $time['worked'] += floatval($line['purchaseOrderReceiptLines_timeQuantity']);
            }
        }
        $times[$key] = $time;
    }
    return $times;
}

/**
 * How a crew assignment's real time is split, by part: purchase order lines as purchaseOrderSourceLines() makes them. If it
 * isn't the time its cost goes by already, weekly overtime is worked out as if it were
 */
function purchaseOrderSplitTime(array $source, string $time, ?int $rate): array
{
    $row = $source['row'];
    if (floatval($time) != floatval(crewCostQuantity($row))) {
        $id = $row['crewAssignments_id'];
        $rules = crewRulesDecode($row['crewAssignments_overtime']);
        $person = crewWeekPerson($row);
        $week = crewWeekOf($row['crewAssignments_start']);
        $weekly = 0;
        if (isset($rules['weeklyAfter']) and $person !== null and $week !== null) {
            $entries = crewWeekEntries($person, $week);
            foreach ($entries as &$entry) if ($entry['crewAssignments_id'] == $id and $entry['counted']) $entry['regularWorked'] = crewRegularHundredths($time, $rules);
            unset($entry);
            $weekly = crewWeekOvertime($entries, "regularWorked")[$id] ?? 0;
        }
        $source['row'] = array_replace($row, ["crewAssignments_actualQuantity" => $time, CREW_ACTUAL_WEEKLY_FIELD => number_format($weekly / 100, 2, ".", "")]);
    }
    return array_filter(purchaseOrderSourceLines($source, $rate), fn($line) => $line['purchaseOrderLines_timeQuantity'] !== null);
}

/**
 * The receipts and returns of a purchase order, newest first, with those that have been reversed. Each has its "lines", its
 * "files", the "assets" made from it, and the names of who recorded and reversed it.
 *
 * @param bool $live only those that haven't been reversed, without their files and assets
 */
function purchaseOrderReceipts(int $id, bool $live = false): array
{
    global $DBLIB, $AUTH, $bCMS;
    $DBLIB->where("purchaseOrderReceipts.purchaseOrders_id", $id);
    if ($live) $DBLIB->where("purchaseOrderReceipts.purchaseOrderReceipts_deleted", 0);
    $DBLIB->join("users", "purchaseOrderReceipts.users_userid=users.users_userid", "LEFT");
    $DBLIB->join("users reverser", "purchaseOrderReceipts.purchaseOrderReceipts_reversedBy=reverser.users_userid", "LEFT");
    $DBLIB->orderBy("purchaseOrderReceipts.purchaseOrderReceipts_date", "DESC");
    $DBLIB->orderBy("purchaseOrderReceipts.purchaseOrderReceipts_id", "DESC");
    $receipts = [];
    foreach ($DBLIB->get("purchaseOrderReceipts", null, ["purchaseOrderReceipts.*", "TRIM(CONCAT(COALESCE(users.users_name1, ''), ' ', COALESCE(users.users_name2, ''))) AS receivedBy", "TRIM(CONCAT(COALESCE(reverser.users_name1, ''), ' ', COALESCE(reverser.users_name2, ''))) AS reversedBy"]) as $receipt) {
        $receipts[$receipt['purchaseOrderReceipts_id']] = $receipt + ["lines" => [], "files" => [], "assets" => []];
    }
    if (count($receipts) == 0) return [];
    $DBLIB->join("purchaseOrderLines", "purchaseOrderReceiptLines.purchaseOrderLines_id=purchaseOrderLines.purchaseOrderLines_id", "INNER");
    $DBLIB->where("purchaseOrderReceiptLines.purchaseOrderReceipts_id", array_keys($receipts), "IN");
    $DBLIB->orderBy("purchaseOrderLines.purchaseOrderLines_order", "ASC");
    $DBLIB->orderBy("purchaseOrderReceiptLines.purchaseOrderReceiptLines_id", "ASC");
    foreach ($DBLIB->get("purchaseOrderReceiptLines", null, ["purchaseOrderReceiptLines.*", "purchaseOrderLines.purchaseOrderLines_description", "purchaseOrderLines.purchaseOrderLines_unit", "purchaseOrderLines.purchaseOrderLines_rate", "purchaseOrderLines.purchaseOrderLines_timeQuantity", "purchaseOrderLines.purchaseOrderLines_sourceType", "purchaseOrderLines.purchaseOrderLines_sourceId", "purchaseOrderLines.purchaseOrderLines_sourcePart"]) as $line) {
        $receipts[$line['purchaseOrderReceipts_id']]['lines'][] = $line;
    }
    if ($live) return array_values($receipts);
    foreach ($receipts as $receiptId => &$receipt) $receipt['files'] = $bCMS->s3List(PURCHASE_ORDER_RECEIPT_FILE_TYPE, $receiptId);
    unset($receipt);
    foreach (purchaseOrderReceiptAssets(array_keys($receipts)) as $asset) $receipts[$asset['purchaseOrderReceipts_id']]['assets'][] = $asset;
    return array_values($receipts);
}

/** The business's assets that were added from these receipts and haven't been deleted */
function purchaseOrderReceiptAssets(array $receiptIds): array
{
    global $DBLIB, $AUTH;
    if (count($receiptIds) == 0) return [];
    $DBLIB->join("purchaseOrderReceiptLines", "assets.purchaseOrderReceiptLines_id=purchaseOrderReceiptLines.purchaseOrderReceiptLines_id", "INNER");
    $DBLIB->join("assetTypes", "assets.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
    $DBLIB->where("purchaseOrderReceiptLines.purchaseOrderReceipts_id", $receiptIds, "IN");
    $DBLIB->where("assets.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("assets.assets_deleted", 0);
    $DBLIB->orderBy("assets.assets_id", "ASC");
    return $DBLIB->get("assets", null, ["assets.assets_id", "assets.assets_tag", "assets.assets_unserialized", "assets.assets_quantity", "assets.assetTypes_id", "assetTypes.assetTypes_name", "purchaseOrderReceiptLines.purchaseOrderReceipts_id", "purchaseOrderReceiptLines.purchaseOrderLines_id"]);
}

/** One of the business's receipts, with its purchase order as "purchaseOrder", or null. The ID can be as it was sent in a request */
function purchaseOrderReceiptById($id): ?array
{
    global $DBLIB;
    if (!is_scalar($id) or !ctype_digit((string) $id)) return null;
    $DBLIB->where("purchaseOrderReceipts_id", $id);
    $receipt = $DBLIB->getOne("purchaseOrderReceipts");
    $purchaseOrder = $receipt ? purchaseOrderById($receipt['purchaseOrders_id']) : null;
    return $purchaseOrder ? $receipt + ["purchaseOrder" => $purchaseOrder] : null;
}

/** Receipt lines as lines for purchaseOrderTotals(), at the purchase order's rate now. A part that wasn't ordered has its own rate */
function purchaseOrderReceivedLines(array $receipts): array
{
    $lines = [];
    foreach ($receipts as $receipt) {
        if ($receipt['purchaseOrderReceipts_type'] != "receipt" or $receipt['purchaseOrderReceipts_deleted'] == 1) continue;
        foreach ($receipt['lines'] as $line) {
            $lines[$line['purchaseOrderReceiptLines_id']] = $line + [
                "purchaseOrderLines_quantity" => $line['purchaseOrderReceiptLines_quantity'],
            ];
            $lines[$line['purchaseOrderReceiptLines_id']]['purchaseOrderLines_rate'] = $line['purchaseOrderReceiptLines_part'] === null ? $line['purchaseOrderLines_rate'] : $line['purchaseOrderReceiptLines_rate'];
            $lines[$line['purchaseOrderReceiptLines_id']]['purchaseOrderLines_timeQuantity'] = $line['purchaseOrderReceiptLines_timeQuantity'];
        }
    }
    return $lines;
}

/**
 * What has been received comes to, as purchaseOrderTotals() gives it, with its "lines" by receipt line ID: for labor, the
 * time really worked. A sales tax percentage is of that; an amount that was typed in, and shipping, count in full as soon
 * as anything has come.
 */
function purchaseOrderReceivedTotals(array $purchaseOrder, array $receipts): array
{
    $lines = purchaseOrderReceivedLines($receipts);
    return count($lines) == 0 ? purchaseOrderTotals([]) : purchaseOrderTotalsFor($purchaseOrder, $lines);
}

/**
 * Whether what a purchase order's lines for one source don't say about it is only what was received: each part is either as
 * ordered or as it came. So making a source match the time really worked doesn't mean that the purchase order is wrong
 */
function purchaseOrderSourceAsReceived(array $lines, array $source): bool
{
    global $DBLIB;
    if (count(array_filter($lines, fn($line) => floatval($line['purchaseOrderLines_receivedQuantity']) > 0)) == 0) return false;
    $lineOf = array_column($lines, null, "purchaseOrderLines_sourcePart");
    $partOf = array_column($lines, "purchaseOrderLines_sourcePart", "purchaseOrderLines_id");
    $received = [];
    foreach (purchaseOrderReceipts($lines[0]['purchaseOrders_id'], true) as $receipt) {
        if ($receipt['purchaseOrderReceipts_type'] != "receipt") continue;
        foreach ($receipt['lines'] as $line) {
            if (!isset($partOf[$line['purchaseOrderLines_id']])) continue;
            $part = $line['purchaseOrderReceiptLines_part'] ?? $partOf[$line['purchaseOrderLines_id']];
            $received[$part]['quantity'] = ($received[$part]['quantity'] ?? 0) + floatval($line['purchaseOrderReceiptLines_quantity']);
            $received[$part]['time'] = $line['purchaseOrderReceiptLines_timeQuantity'];
            if ($line['purchaseOrderReceiptLines_part'] !== null) $received[$part]['line'] = ["purchaseOrderLines_rate" => $line['purchaseOrderReceiptLines_rate'], "purchaseOrderLines_description" => $line['purchaseOrderReceiptLines_description'], "purchaseOrderLines_unit" => $source['row']['crewAssignments_rateUnit'] ?? null];
        }
    }
    $expected = purchaseOrderSourceLines($source, $source['cost']);
    foreach (array_unique([...array_keys($expected), ...array_keys($lineOf), ...array_keys($received)]) as $part) {
        $actual = $received[$part] ?? null;
        if (!isset($expected[$part])) {
            if ($actual === null or $actual['time'] === null or floatval($actual['time']) != 0) return false;
            continue;
        }
        $columns = purchaseOrderTidy($expected[$part]);
        if (isset($lineOf[$part]) and !purchaseOrderLineDiffers($lineOf[$part], $columns)) continue;
        if ($actual === null) return false;
        $line = $lineOf[$part] ?? $actual['line'];
        if (!isset($lineOf[$part])) unset($columns['purchaseOrderLines_start'], $columns['purchaseOrderLines_end']);
        $line['purchaseOrderLines_quantity'] = $actual['quantity'];
        if (array_key_exists("purchaseOrderLines_timeQuantity", $columns)) $line['purchaseOrderLines_timeQuantity'] = $actual['time'];
        if (purchaseOrderLineDiffers($line, $columns)) return false;
    }
    return true;
}

/** Runs $change with everything held that receiving can touch: the project's lines, the crew's weeks and the purchase order. Undoes it all if that returns a string, which is what's wrong. Then sets the status */
function purchaseOrderReceiving(int $id, callable $change)
{
    return purchaseOrderSourcesLocked(function () use ($id, $change) {
        global $DBLIB;
        if (!crewWeeksBegin()) return "Someone else is changing the crew. Please try again";
        try {
            $DBLIB->rawQueryOne("SELECT purchaseOrders_id FROM purchaseOrders WHERE purchaseOrders_id = ? FOR UPDATE", [$id]);
            $purchaseOrder = purchaseOrderById($id);
            if (!$purchaseOrder) $result = "Purchase order not found";
            elseif (!in_array($purchaseOrder['purchaseOrders_status'], PURCHASE_ORDER_RECEIVABLE, true)) $result = $purchaseOrder['status']['editable'] ? "Issue the purchase order before receiving anything on it" : "This purchase order is " . strtolower($purchaseOrder['status']['name']) . ". Reopen it first";
            else $result = $change($purchaseOrder);
        } catch (Throwable $e) {
            crewWeeksCommit(false);
            throw $e;
        }
        if (is_string($result)) {
            crewWeeksCommit(false);
            return $result;
        }
        if (!crewWeeksCommit()) return "Could not save the receipt";
        $error = purchaseOrderUpdateReceived($id);
        if ($error !== null) throw new Exception($error);
        return $result;
    });
}

/**
 * Records that some or all of a purchase order has come
 *
 * @param array $receipt as purchaseOrderReceiptFromPost() gives it:
 *   date, note
 *   lines  [line ID => ["quantity" => "2.000", "time" => for each of them or null for as ordered, "assets" => null or as purchaseOrderAddAssets() takes]]
 *   crew   ["crew:12" => ["time" => the hours or days worked, "update" => "" to leave the crew assignment, "cost" or "price"]]
 * @return array|string ["id" => the receipt's, "warnings" => [...], "assets" => the IDs of those made, "assigned" and "notAssigned" => as purchaseOrderAssignAssets() gives], or what's wrong
 */
function purchaseOrderReceive(int $id, array $receipt)
{
    $toAssign = [];
    $received = purchaseOrderReceiving($id, function ($purchaseOrder) use ($id, $receipt, &$toAssign) {
        global $DBLIB, $AUTH, $bCMS;
        $lines = array_column(purchaseOrderLines($id), null, "purchaseOrderLines_id");
        $keys = array_keys(purchaseOrderLinesBySource($lines, true));
        $times = purchaseOrderCrewTimes($lines, purchaseOrderSources($keys));
        foreach ($receipt['crew'] as $key => $worked) {
            if (!isset($times[$key])) return "One of the crew has changed. Reload the page and try again";
            if ($times[$key]['worked'] !== null) return $times[$key]['source']['name'] . " has already been received. Reverse that receipt to change the time";
        }
        $timed = array_merge([], ...array_values(array_map(fn($time) => array_column($time['lines'], "purchaseOrderLines_id"), $times)));
        foreach (array_keys($receipt['lines']) as $lineId) {
            if (!isset($lines[$lineId])) return "One of the lines has been removed. Reload the page and try again";
            if (in_array($lineId, $timed)) return "Enter how long " . $lines[$lineId]['purchaseOrderLines_description'] . " really took";
        }
        if (count($receipt['lines']) + count($receipt['crew']) == 0) return "Enter how much has been received";

        //The crew first, as each shift's overtime can depend on the others
        $before = $changes = [];
        foreach ($receipt['crew'] as $key => $worked) {
            if ($worked['update'] === "") continue;
            $change = purchaseOrderCrewActual($times[$key]['source'], $worked['update'], $worked['time']);
            if (is_string($change)) return $change;
            if ($change === null) continue;
            $before[$key] = $change['kept'];
            array_push($changes, ...$change['rows']);
        }
        if (count($changes) > 0 and !crewWeeksSync($changes, purchaseOrderSourceIds(array_keys($before))['crew'])) throw new Exception("Could not update the crew's prices");

        $receiptId = purchaseOrderReceiptInsert($id, "receipt", $receipt);
        $said = $warnings = $assets = [];
        $sources = purchaseOrderSources(array_keys($receipt['crew']));
        foreach ($receipt['crew'] as $key => $worked) {
            $time = $times[$key];
            purchaseOrderReceiveCrew($receiptId, $time['lines'], purchaseOrderSplitTime($sources[$key], $worked['time'], purchaseOrderBaseRate($time['lines']) ?? $time['source']['cost']), $before[$key] ?? null);
            $said[] = $time['source']['name'] . ($time['source']['who'] !== null ? ", " . $time['source']['who'] : "") . ": " . purchaseOrderTime($worked['time'], $time['unit']) . (floatval($worked['time']) != $time['ordered'] ? " (ordered " . purchaseOrderNumber($time['ordered']) . ")" : "")
                . (isset($before[$key]) ? ", crew entry's " . ($worked['update'] == "price" ? "time" : "cost") . " updated" : "");
        }
        foreach ($receipt['lines'] as $lineId => $received) {
            $line = $lines[$lineId];
            $ordered = floatval($line['purchaseOrderLines_quantity']);
            $already = floatval($line['purchaseOrderLines_receivedQuantity']);
            $over = max(0, min(floatval($received['quantity']), round($already + floatval($received['quantity']) - $ordered, 3)));
            $time = $line['purchaseOrderLines_timeQuantity'] === null ? null : ($received['time'] ?? $line['purchaseOrderLines_timeQuantity']);
            $name = trim((string) $line['purchaseOrderLines_description']) ?: "Line " . ($line['purchaseOrderLines_order'] + 1);
            $receiptLine = purchaseOrderReceiptLineInsert(["purchaseOrderReceipts_id" => $receiptId, "purchaseOrderLines_id" => $lineId, "purchaseOrderReceiptLines_quantity" => $received['quantity'], "purchaseOrderReceiptLines_timeQuantity" => $time, "purchaseOrderReceiptLines_over" => $over]);
            $said[] = purchaseOrderNumber($received['quantity']) . " x " . $name . (($time !== null and floatval($time) != floatval($line['purchaseOrderLines_timeQuantity'])) ? " for " . purchaseOrderTime($time, $line['purchaseOrderLines_unit']) . " (ordered " . purchaseOrderNumber($line['purchaseOrderLines_timeQuantity']) . ")" : "") . ($over > 0 ? " (" . purchaseOrderNumber($over) . " more than ordered)" : "");
            if ($over > 0) $warnings[] = $name . ": " . purchaseOrderNumber($over) . " more than ordered";
            if ($received['assets'] !== null) {
                if ($received['assets']['assign'] !== null) {
                    $project = purchaseOrderAssignProject($purchaseOrder);
                    if (is_string($project)) return $project;
                    if ($project['projects_id'] != $received['assets']['assign']) return "The purchase order's project has changed. Reload the page and try again";
                }
                $made = purchaseOrderAddAssets($purchaseOrder, $line, $receiptLine, $received['quantity'], $receipt['date'], $received['assets']);
                if (is_string($made)) return $made;
                array_push($assets, ...array_column($made, "id"));
                if ($received['assets']['assign'] !== null) foreach ($made as $asset) $toAssign[] = $asset + ["project" => $project, "quantity" => $received['assets']['together'] ? $received['assets']['count'] : 1];
                $said[] = "added to the assets as " . implode(", ", array_slice(array_column($made, "tag"), 0, 10)) . (count($made) > 10 ? " and " . (count($made) - 10) . " more" : "");
            }
        }
        purchaseOrderReceiptsRecount($id);
        purchaseOrderSplitAgain($changes, $before);
        $bCMS->auditLog("RECEIVE", "purchaseOrders", "Received " . implode("; ", $said) . ($receipt['note'] !== null ? ". " . $receipt['note'] : ""), $AUTH->data['users_userid'], null, null, $id);
        return ["id" => $receiptId, "warnings" => $warnings, "assets" => $assets];
    });
    if (is_string($received)) return $received;
    //Only once the receipt is saved, so that it and the assets are kept if they can't be assigned
    $assigned = purchaseOrderAssignAssets($toAssign);
    array_push($received['warnings'], ...$assigned['warnings']);
    return $received + $assigned;
}

/**
 * The project that goods received on a purchase order can be assigned to: its "projects_id" and "projects_name", or why
 * there isn't one. Like the project's page, it offers no assets on an archived project or a type of project without them.
 * One without dates is given: only assigning says what's wrong with those
 */
function purchaseOrderAssignProject(array $purchaseOrder)
{
    global $DBLIB, $AUTH;
    if (!$purchaseOrder['projects_id']) return "This purchase order isn't for a project";
    $DBLIB->join("projectsTypes", "projects.projectsTypes_id=projectsTypes.projectsTypes_id", "LEFT");
    $DBLIB->where("projects.projects_id", $purchaseOrder['projects_id']);
    $DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects.projects_deleted", 0);
    $project = $DBLIB->getOne("projects", ["projects.projects_id", "projects.projects_name", "projects.projects_archived", "projectsTypes.*"]);
    if (!$project) return "The purchase order's project wasn't found";
    if ($project['projects_archived'] == 1) return "The purchase order's project is archived, so assets can't be assigned to it";
    if (!projectTypeHas($project, "assets")) return "The purchase order's project is of a type that doesn't have assets";
    return $project;
}

/**
 * Assigns new assets to their purchase order's project, as assigning each from the project's page does. Each is saved by
 * itself, so one that can't be assigned doesn't stop the others
 *
 * @param array $assets [["id", "tag", "quantity" => units to assign, "project" => from purchaseOrderAssignProject()], ...]
 * @return array ["assigned" => IDs, "notAssigned" => [["assets_id", "assets_tag", "message"], ...], "warnings" => that in words]
 */
function purchaseOrderAssignAssets(array $assets): array
{
    global $DBLIB, $AUTH;
    $assigned = $notAssigned = $reasons = [];
    foreach ($assets as $asset) {
        $DBLIB->startTransaction();
        try {
            $result = projectForAssigning($asset['project']['projects_id']);
            if (is_array($result)) {
                $DBLIB->join("assetTypes", "assets.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
                $DBLIB->where("assets.assets_id", $asset['id']);
                $DBLIB->where("assets.instances_id", $AUTH->data['instance']['instances_id']);
                $DBLIB->where("assets.assets_deleted", 0);
                $rows = $DBLIB->get("assets", null, PROJECT_ASSIGN_ASSET_FIELDS);
                $result = count($rows) == 1 ? assignAssetsToProject($result, $rows, $asset['id'], $asset['quantity']) : "Asset not found";
            }
            if (is_array($result) and !$DBLIB->commit()) $result = "It could not be saved";
        } catch (Throwable $e) {
            error_log("Could not assign a received asset to its project: " . $e->getMessage());
            $result = "Something went wrong";
        }
        if (is_array($result)) {
            $assigned[] = $asset['id'];
            continue;
        }
        $DBLIB->rollback();
        $notAssigned[] = ["assets_id" => $asset['id'], "assets_tag" => $asset['tag'], "message" => $result];
        $reasons[$asset['project']['projects_name']][$result][] = $asset['tag'];
    }
    $warnings = [];
    foreach ($reasons as $project => $tagsOf) foreach ($tagsOf as $reason => $tags) $warnings[] = "Added to the assets but not assigned to " . $project . ": " . implode(", ", $tags) . " (" . $reason . ")";
    return ["assigned" => $assigned, "notAssigned" => $notAssigned, "warnings" => $warnings];
}

/** Records that rented gear has gone back. $receipt is as for purchaseOrderReceive(), with only quantities for its lines */
function purchaseOrderReturn(int $id, array $receipt)
{
    return purchaseOrderReceiving($id, function ($purchaseOrder) use ($id, $receipt) {
        global $AUTH, $bCMS;
        if ($purchaseOrder['purchaseOrders_type'] != "subrental") return "Only a subrental is returned to its vendor";
        if (count($receipt['lines']) == 0) return "Enter how much has been returned";
        $lines = array_column(purchaseOrderLines($id), null, "purchaseOrderLines_id");
        $receiptId = purchaseOrderReceiptInsert($id, "return", $receipt);
        $said = [];
        foreach ($receipt['lines'] as $lineId => $returned) {
            $line = $lines[$lineId] ?? null;
            if (!$line) return "One of the lines has been removed. Reload the page and try again";
            $out = round(floatval($line['purchaseOrderLines_receivedQuantity']) - floatval($line['purchaseOrderLines_returnedQuantity']), 3);
            if (floatval($returned['quantity']) > $out) return $out > 0 ? "Only " . purchaseOrderNumber($out) . " of " . $line['purchaseOrderLines_description'] . " " . ($out == 1 ? "is" : "are") . " out" : "None of " . $line['purchaseOrderLines_description'] . " is out. Receive it before returning it";
            purchaseOrderReceiptLineInsert(["purchaseOrderReceipts_id" => $receiptId, "purchaseOrderLines_id" => $lineId, "purchaseOrderReceiptLines_quantity" => $returned['quantity']]);
            $said[] = purchaseOrderNumber($returned['quantity']) . " x " . $line['purchaseOrderLines_description'];
        }
        purchaseOrderReceiptsRecount($id);
        $bCMS->auditLog("RETURN", "purchaseOrders", "Returned to the vendor: " . implode("; ", $said) . ($receipt['note'] !== null ? ". " . $receipt['note'] : ""), $AUTH->data['users_userid'], null, null, $id);
        return ["id" => $receiptId, "warnings" => [], "assets" => []];
    });
}

/**
 * Undoes a receipt or a return: it stays in the history, with why, but no longer counts. A crew assignment whose time it
 * changed gets the time it had, unless that has been changed since. Assets made from it are kept, as they may be in use.
 *
 * @return array|string ["warnings" => [...], "assets" => as purchaseOrderReceiptAssets()], or what's wrong
 */
function purchaseOrderReverseReceipt(array $receipt, string $reason)
{
    $id = intval($receipt['purchaseOrders_id']);
    return purchaseOrderReceiving($id, function () use ($id, $receipt, $reason) {
        global $DBLIB, $AUTH, $bCMS;
        $isReturn = $receipt['purchaseOrderReceipts_type'] == "return";
        $receipts = array_column(purchaseOrderReceipts($id, true), null, "purchaseOrderReceipts_id");
        $current = $receipts[$receipt['purchaseOrderReceipts_id']] ?? null;
        if (!$current) return "This has already been reversed";
        $DBLIB->where("purchaseOrderReceipts_id", $receipt['purchaseOrderReceipts_id']);
        if (!$DBLIB->update("purchaseOrderReceipts", ["purchaseOrderReceipts_deleted" => 1, "purchaseOrderReceipts_reversed" => date("Y-m-d H:i:s"), "purchaseOrderReceipts_reversedBy" => $AUTH->data['users_userid'], "purchaseOrderReceipts_reversedReason" => $reason])) throw new Exception("Could not reverse the receipt");
        purchaseOrderReceiptsRecount($id);
        foreach (purchaseOrderLines($id) as $line) if (floatval($line['purchaseOrderLines_returnedQuantity']) > floatval($line['purchaseOrderLines_receivedQuantity'])) return "Some of this has been returned to the vendor. Reverse the return first";

        $warnings = $changes = $restored = [];
        foreach ($current['lines'] as $line) {
            if ($line['purchaseOrderReceiptLines_crewChange'] === null) continue;
            $kept = json_decode($line['purchaseOrderReceiptLines_crewChange'], true);
            $key = "crew:" . $line['purchaseOrderLines_sourceId'];
            $source = purchaseOrderSources([$key])[$key] ?? null;
            if (!$source) continue;
            $change = $AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:EDIT") ? purchaseOrderCrewRestore($source, $kept) : "You can't edit the crew";
            if (is_string($change)) $warnings[] = "The time of " . $source['name'] . ($source['who'] !== null ? ", " . $source['who'] : "") . " on the project wasn't put back. " . $change;
            else {
                $restored[$key] = true;
                array_push($changes, ...$change);
            }
        }
        if (count($changes) > 0 and !crewWeeksSync($changes, purchaseOrderSourceIds(array_keys($restored))['crew'])) throw new Exception("Could not update the crew's prices");
        purchaseOrderSplitAgain($changes, $restored);
        $assets = purchaseOrderReceiptAssets([$receipt['purchaseOrderReceipts_id']]);
        $bCMS->auditLog("REVERSE-RECEIPT", "purchaseOrders", ($isReturn ? "Return to the vendor" : "Receipt") . " of " . regionDate($receipt['purchaseOrderReceipts_date']) . " reversed: " . $reason . (count($assets) > 0 ? ". " . count($assets) . (count($assets) == 1 ? " asset" : " assets") . " made from it kept" : ""), $AUTH->data['users_userid'], null, null, $id);
        return ["warnings" => $warnings, "assets" => $assets];
    });
}

/** Adds a receipt without lines, and returns its ID */
function purchaseOrderReceiptInsert(int $id, string $type, array $receipt): int
{
    global $DBLIB, $AUTH;
    $receiptId = $DBLIB->insert("purchaseOrderReceipts", ["purchaseOrders_id" => $id, "purchaseOrderReceipts_type" => $type, "purchaseOrderReceipts_date" => $receipt['date'], "purchaseOrderReceipts_note" => $receipt['note'], "users_userid" => $AUTH->data['users_userid'], "purchaseOrderReceipts_created" => date("Y-m-d H:i:s")]);
    if (!$receiptId) throw new Exception("Could not save the receipt");
    return $receiptId;
}

function purchaseOrderReceiptLineInsert(array $columns): int
{
    global $DBLIB;
    $id = $DBLIB->insert("purchaseOrderReceiptLines", $columns);
    if (!$id) throw new Exception("Could not save a line of the receipt");
    return $id;
}

/** Makes the received and returned quantities of a purchase order's lines the sums of its receipts */
function purchaseOrderReceiptsRecount(int $id): void
{
    global $DBLIB;
    $sum = fn($type) => "COALESCE((SELECT SUM(purchaseOrderReceiptLines_quantity) FROM purchaseOrderReceiptLines JOIN purchaseOrderReceipts USING (purchaseOrderReceipts_id) WHERE purchaseOrderReceiptLines.purchaseOrderLines_id = purchaseOrderLines.purchaseOrderLines_id AND purchaseOrderReceiptLines_part IS NULL AND purchaseOrderReceipts_deleted = 0 AND purchaseOrderReceipts_type = '" . $type . "'), 0)";
    $DBLIB->rawQuery("UPDATE purchaseOrderLines SET purchaseOrderLines_receivedQuantity = " . $sum("receipt") . ", purchaseOrderLines_returnedQuantity = " . $sum("return") . " WHERE purchaseOrders_id = ?", [$id]);
    if ($DBLIB->getLastErrno() !== 0) throw new Exception("Could not add up what has been received");
}

/**
 * The lines of a receipt for one crew assignment: one for each of the purchase order's lines for its time, and one for each
 * part that wasn't ordered
 *
 * @param array $parts from purchaseOrderSplitTime()
 * @param array|null $kept what to put back on the assignment if the receipt is reversed
 */
function purchaseOrderReceiveCrew(int $receiptId, array $lines, array $parts, ?array $kept): void
{
    foreach ($lines as $i => $line) {
        purchaseOrderReceiptLineInsert(["purchaseOrderReceipts_id" => $receiptId, "purchaseOrderLines_id" => $line['purchaseOrderLines_id'], "purchaseOrderReceiptLines_quantity" => $line['purchaseOrderLines_quantity'],
            "purchaseOrderReceiptLines_timeQuantity" => $parts[$line['purchaseOrderLines_sourcePart']]['purchaseOrderLines_timeQuantity'] ?? "0", "purchaseOrderReceiptLines_crewChange" => ($i == 0 and $kept) ? json_encode($kept) : null]);
        unset($parts[$line['purchaseOrderLines_sourcePart']]);
    }
    foreach ($parts as $part => $columns) purchaseOrderReceiptLineInsert(purchaseOrderExtraPart($receiptId, $lines[0], $part, $columns));
}

/** The columns of a receipt line for a part of a crew assignment that wasn't ordered */
function purchaseOrderExtraPart(int $receiptId, array $line, string $part, array $columns): array
{
    return ["purchaseOrderReceipts_id" => $receiptId, "purchaseOrderLines_id" => $line['purchaseOrderLines_id'], "purchaseOrderReceiptLines_quantity" => "1", "purchaseOrderReceiptLines_timeQuantity" => $columns['purchaseOrderLines_timeQuantity'],
        "purchaseOrderReceiptLines_rate" => $columns['purchaseOrderLines_rate'], "purchaseOrderReceiptLines_part" => $part, "purchaseOrderReceiptLines_description" => $columns['purchaseOrderLines_description']];
}

/**
 * Makes a crew assignment's time, or only what its cost goes by, the time that was really worked. Its overtime rules stay as
 * they were saved, so that nothing but the time changes. Weekly overtime and the project's totals are for crewWeeksSync()
 *
 * @return array|string|null ["kept" => what purchaseOrderCrewRestore() needs, "rows" => for crewWeeksSync()], what's wrong, or null if it has that time already
 */
function purchaseOrderCrewActual(array $source, string $mode, string $time)
{
    $row = $source['row'];
    if ($mode == "cost") $input = ["crewAssignments_actualQuantity" => $time];
    else $input = ["crewAssignments_quantity" => $time] + ($row['crewAssignments_actualQuantity'] !== null ? ["crewAssignments_actualQuantity" => ""] : []);
    $rows = purchaseOrderCrewSave($source, $input);
    if (is_string($rows) or $rows === null) return $rows;
    $columns = array_flip(["crewAssignments_quantity", "crewAssignments_actualQuantity"]);
    return ["kept" => ["mode" => $mode, "from" => array_intersect_key($rows[0], $columns), "to" => array_intersect_key($rows[1], $columns)], "rows" => $rows];
}

/** Puts back the time a crew assignment had before a receipt changed it. Returns the rows for crewWeeksSync(), or why it can't */
function purchaseOrderCrewRestore(array $source, array $kept)
{
    foreach ($kept['to'] as $column => $value) if ((string) $source['row'][$column] !== (string) $value) return "It has been changed since";
    $input = $kept['from']['crewAssignments_quantity'] !== $kept['to']['crewAssignments_quantity'] ? ["crewAssignments_quantity" => $kept['from']['crewAssignments_quantity']] : [];
    if ($kept['from']['crewAssignments_actualQuantity'] !== $kept['to']['crewAssignments_actualQuantity']) $input['crewAssignments_actualQuantity'] = (string) $kept['from']['crewAssignments_actualQuantity'];
    return purchaseOrderCrewSave($source, $input) ?? [];
}

/** Saves a crew assignment's times as api/projects/crew/edit.php does. Returns its row before and after, what's wrong, or null if nothing changed */
function purchaseOrderCrewSave(array $source, array $input)
{
    global $DBLIB, $AUTH, $bCMS;
    $DBLIB->where("crewAssignments_id", $source['id']);
    $current = $DBLIB->getOne("crewAssignments");
    $pricing = crewPricingFromInput($input, $current, purchaseOrderCostAccess($source['projects_id']));
    if (isset($pricing['error'])) return $pricing['error']['message'];
    $update = array_diff_key($pricing['update'], ["crewAssignments_overtime" => 1]);
    if (count($update) == 0) return null;
    $DBLIB->where("crewAssignments_id", $source['id']);
    if (!$DBLIB->update("crewAssignments", $update)) throw new Exception("Could not change the crew member's time");
    $bCMS->auditLog("EDIT-CREW-PRICE", "crewAssignments", json_encode($update), $AUTH->data['users_userid'], null, $source['projects_id'], $source['id']);
    return [$current, $update + $current];
}

/**
 * After the time of some crew changed ($changes, as for crewWeeksSync()), splits again what has been received of the same
 * people's other shifts that week: hours that were regular when they were received may be weekly overtime now. $except are
 * the sources that were changed themselves
 */
function purchaseOrderSplitAgain(array $changes, array $except): void
{
    global $DBLIB, $AUTH, $bCMS;
    $keys = [];
    foreach ($changes as $change) {
        $person = crewWeekPerson($change);
        $week = crewWeekOf($change['crewAssignments_start']);
        if ($person !== null and $week !== null) foreach (crewWeekEntries($person, $week) as $entry) $keys["crew:" . $entry['crewAssignments_id']] = true;
    }
    $keys = array_keys(array_diff_key($keys, $except));
    if (count($keys) == 0) return;
    $sources = purchaseOrderSources($keys);
    foreach (purchaseOrdersOfSources($keys) as $key => $places) foreach ($places as $place) {
        $id = $place['purchaseOrder']['purchaseOrders_id'];
        if (!$place['prevailing'] or !isset($sources[$key]) or !in_array($place['purchaseOrder']['purchaseOrders_status'], PURCHASE_ORDER_RECEIVABLE, true)) continue;
        $receipts = purchaseOrderReceipts($id, true);
        $time = purchaseOrderCrewTimes($place['lines'], $sources, $receipts)[$key] ?? null;
        if (!$time or $time['worked'] === null) continue;
        $parts = purchaseOrderSplitTime($sources[$key], number_format($time['worked'], 2, ".", ""), purchaseOrderBaseRate($place['lines']) ?? $sources[$key]['cost']);
        $partOf = array_column($time['lines'], "purchaseOrderLines_sourcePart", "purchaseOrderLines_id");
        $changed = false;
        $receiptId = null;
        foreach ($receipts as $receipt) foreach ($receipt['lines'] as $line) {
            if (!isset($partOf[$line['purchaseOrderLines_id']])) continue;
            $receiptId = $receipt['purchaseOrderReceipts_id'];
            $part = $line['purchaseOrderReceiptLines_part'] ?? $partOf[$line['purchaseOrderLines_id']];
            $new = floatval($parts[$part]['purchaseOrderLines_timeQuantity'] ?? 0);
            unset($parts[$part]);
            if ($new == floatval($line['purchaseOrderReceiptLines_timeQuantity'])) continue;
            $changed = true;
            $DBLIB->where("purchaseOrderReceiptLines_id", $line['purchaseOrderReceiptLines_id']);
            if (!$DBLIB->update("purchaseOrderReceiptLines", ["purchaseOrderReceiptLines_timeQuantity" => $new])) throw new Exception("Could not change a line of a receipt");
        }
        foreach ($parts as $part => $columns) {
            $changed = true;
            purchaseOrderReceiptLineInsert(purchaseOrderExtraPart($receiptId, $time['lines'][0], $part, $columns));
        }
        if ($changed) $bCMS->auditLog("RECEIVE", "purchaseOrders", "Overtime of " . $sources[$key]['name'] . ($sources[$key]['who'] !== null ? ", " . $sources[$key]['who'] : "") . " worked out again, as their other hours that week changed", $AUTH->data['users_userid'], null, null, $id);
    }
}

/** After an issued purchase order was brought up to date with its sources: time that was received without being ordered goes on the line there now is for it */
function purchaseOrderReceiptsRelink(int $id): void
{
    global $DBLIB;
    $lines = purchaseOrderLines($id);
    $sourceOf = array_map(fn($line) => purchaseOrderLineSource($line), array_column($lines, null, "purchaseOrderLines_id"));
    $lineOf = [];
    foreach ($lines as $line) $lineOf[purchaseOrderLineSource($line) . " " . $line['purchaseOrderLines_sourcePart']] = $line['purchaseOrderLines_id'];
    $moved = false;
    foreach (purchaseOrderReceipts($id, true) as $receipt) foreach ($receipt['lines'] as $line) {
        $to = $line['purchaseOrderReceiptLines_part'] === null ? null : ($lineOf[($sourceOf[$line['purchaseOrderLines_id']] ?? "") . " " . $line['purchaseOrderReceiptLines_part']] ?? null);
        if ($to === null) continue;
        $DBLIB->where("purchaseOrderReceiptLines_id", $line['purchaseOrderReceiptLines_id']);
        if (!$DBLIB->update("purchaseOrderReceiptLines", ["purchaseOrderLines_id" => $to, "purchaseOrderReceiptLines_part" => null, "purchaseOrderReceiptLines_description" => null, "purchaseOrderReceiptLines_rate" => null])) throw new Exception("Could not change a line of a receipt");
        $moved = true;
    }
    if ($moved) purchaseOrderReceiptsRecount($id);
}

/**
 * Adds what came to the business's assets, bought on the day it was received for the line's rate
 *
 * @param array $assets ["type" => an asset type's ID, or an array of the columns of a new one, "count" => how many, "together" => one asset with that quantity instead of an asset each,
 *   "assign" => the ID of the project to assign them to after, or null]
 * @return array|string [["id", "tag"], ...], or what's wrong
 */
function purchaseOrderAddAssets(array $purchaseOrder, array $line, int $receiptLineId, string $quantity, string $date, array $assets)
{
    global $DBLIB, $AUTH, $bCMS;
    $instanceId = $AUTH->data['instance']['instances_id'];
    $rate = $line['purchaseOrderLines_rate'] === null ? null : intval($line['purchaseOrderLines_rate']);
    if ($purchaseOrder['purchaseOrders_type'] != "goods") return "Only goods can be added to the assets";
    if ($assets['count'] > floatval($quantity)) return "You can't add more to the assets than you're receiving";
    if (is_array($assets['type'])) {
        $typeId = $DBLIB->insert("assetTypes", $assets['type'] + ["instances_id" => $instanceId, "assetTypes_inserted" => date("Y-m-d H:i:s"), "assetTypes_definableFields" => implode(",", array_fill(0, 10, "")), "assetTypes_value" => $rate ?? 0, "assetTypes_dayRate" => 0, "assetTypes_weekRate" => 0]);
        if (!$typeId) throw new Exception("Could not add the asset type");
    } else $typeId = $assets['type'];
    $made = [];
    foreach (range(1, $assets['together'] ? 1 : $assets['count']) as $i) {
        if (!$bCMS->instanceHasAssetCapacity($instanceId)) return $bCMS->instanceLimitReachedMessage($instanceId, "asset");
        $tag = generateNewTag();
        $assetId = $DBLIB->insert("assets", ["assets_tag" => $tag, "assetTypes_id" => $typeId, "instances_id" => $instanceId, "assets_inserted" => date("Y-m-d H:i:s"), "assets_unserialized" => $assets['together'] ? 1 : 0, "assets_quantity" => $assets['together'] ? $assets['count'] : 1,
            "assets_purchaseCost" => $assets['together'] ? null : $rate, "assets_purchaseDate" => $assets['together'] ? null : $date, "purchaseOrderReceiptLines_id" => $receiptLineId]);
        if (!$assetId) throw new Exception("Could not add an asset");
        if ($assets['together'] and $rate !== null and !$DBLIB->insert("assetsPurchaseBatches", ["assets_id" => $assetId, "assetsPurchaseBatches_quantity" => $assets['count'], "assetsPurchaseBatches_date" => $date, "assetsPurchaseBatches_unitCost" => $rate, "assetsPurchaseBatches_note" => $purchaseOrder['number'], "users_userid" => $AUTH->data['users_userid'], "assetsPurchaseBatches_added" => date("Y-m-d H:i:s"), "assetsPurchaseBatches_deleted" => 0])) throw new Exception("Could not record the purchase");
        //Its barcode, as api/assets/newAssetFromType.php makes one
        $barcode = $tag;
        while (true) {
            $DBLIB->where("assetsBarcodes_value", $barcode);
            $DBLIB->where("assetsBarcodes_type", "QR_CODE");
            if (!$DBLIB->getOne("assetsBarcodes", ["assetsBarcodes_id"])) break;
            $barcode = mt_rand(1000, 999999);
        }
        $DBLIB->insert("assetsBarcodes", ["assetsBarcodes_value" => $barcode, "assetsBarcodes_type" => "QR_CODE", "assets_id" => $assetId, "users_userid" => $AUTH->data['users_userid'], "assetsBarcodes_added" => date("Y-m-d H:i:s")]);
        $made[] = ["id" => $assetId, "tag" => $tag];
    }
    return $made;
}

/** The purchase order an asset was bought on: its row, with "receipt" for when it came. Null without one, or for someone who can't see purchase orders */
function purchaseOrderOfAsset(array $asset): ?array
{
    global $DBLIB, $AUTH;
    if (!$asset['purchaseOrderReceiptLines_id'] or !$AUTH->instancePermissionCheck("PURCHASE_ORDERS:VIEW")) return null;
    $DBLIB->join("purchaseOrderReceipts", "purchaseOrderReceiptLines.purchaseOrderReceipts_id=purchaseOrderReceipts.purchaseOrderReceipts_id", "INNER");
    $DBLIB->where("purchaseOrderReceiptLines.purchaseOrderReceiptLines_id", $asset['purchaseOrderReceiptLines_id']);
    $receipt = $DBLIB->getOne("purchaseOrderReceiptLines", ["purchaseOrderReceipts.*"]);
    $purchaseOrder = $receipt ? purchaseOrderById($receipt['purchaseOrders_id']) : null;
    return $purchaseOrder ? $purchaseOrder + ["receipt" => $receipt] : null;
}

/**
 * Puts what is still to come and go back on each purchase order:
 *   outstanding  ["lines" => how many haven't all come, "amount" => what those still to come cost], or null if it isn't waiting for any
 *   toReturn     ["quantity" => how many rented things are out, "due" => the first date any is due back, or null, "overdue" => bool], or null if none are
 */
function purchaseOrdersWithReceiving(array $purchaseOrders): array
{
    $lines = purchaseOrderLinesOf(array_column($purchaseOrders, "purchaseOrders_id"));
    foreach ($purchaseOrders as &$purchaseOrder) {
        $purchaseOrder['outstanding'] = $purchaseOrder['toReturn'] = null;
        $waiting = $out = $due = [];
        foreach ($lines[$purchaseOrder['purchaseOrders_id']] as $line) {
            $left = floatval($line['purchaseOrderLines_quantity']) - floatval($line['purchaseOrderLines_receivedQuantity']);
            if ($left > 0) $waiting[] = ["purchaseOrderLines_quantity" => number_format($left, 3, ".", "")] + $line;
            $here = floatval($line['purchaseOrderLines_receivedQuantity']) - floatval($line['purchaseOrderLines_returnedQuantity']);
            if ($here <= 0) continue;
            $out[] = $here;
            if ($line['purchaseOrderLines_end']) $due[] = substr($line['purchaseOrderLines_end'], 0, 10);
        }
        if (in_array($purchaseOrder['purchaseOrders_status'], PURCHASE_ORDER_TO_RECEIVE, true) and count($waiting) > 0) $purchaseOrder['outstanding'] = ["lines" => count($waiting), "amount" => purchaseOrderTotals($waiting)['subtotal']];
        if ($purchaseOrder['purchaseOrders_type'] == "subrental" and in_array($purchaseOrder['purchaseOrders_status'], PURCHASE_ORDER_RECEIVABLE, true) and count($out) > 0) {
            $purchaseOrder['toReturn'] = ["quantity" => array_sum($out), "due" => count($due) > 0 ? min($due) : null, "overdue" => count($due) > 0 and min($due) < date("Y-m-d")];
        }
    }
    return $purchaseOrders;
}

//What the list of purchase orders can be narrowed to, besides their own details
const PURCHASE_ORDER_SHOWS = ["toReceive" => "To receive", "toReturn" => "Subrentals to return", "overdue" => "Overdue subrentals", "oldDrafts" => "Old drafts"];

/** The SQL and parameters for one of PURCHASE_ORDER_SHOWS, to match purchaseOrdersWithReceiving() */
function purchaseOrdersShow(string $show): array
{
    $line = fn($where) => "EXISTS (SELECT 1 FROM purchaseOrderLines WHERE purchaseOrderLines.purchaseOrders_id = purchaseOrders.purchaseOrders_id AND purchaseOrderLines_deleted = 0 AND purchaseOrderLines_parent IS NULL AND " . $where . ")";
    if ($show == "toReceive") return ["purchaseOrders.purchaseOrders_status IN ('" . implode("','", PURCHASE_ORDER_TO_RECEIVE) . "') AND " . $line("purchaseOrderLines_receivedQuantity < purchaseOrderLines_quantity"), []];
    if ($show == "oldDrafts") return ["purchaseOrders.purchaseOrders_status = 'draft' AND purchaseOrders.purchaseOrders_created < ?", [date("Y-m-d H:i:s", strtotime("-" . documentSettingsStored()['poDraftDays'] . " days"))]];
    return ["purchaseOrders.purchaseOrders_type = 'subrental' AND purchaseOrders.purchaseOrders_status IN ('" . implode("','", PURCHASE_ORDER_RECEIVABLE) . "') AND " . $line("purchaseOrderLines_receivedQuantity > purchaseOrderLines_returnedQuantity" . ($show == "overdue" ? " AND purchaseOrderLines_end < ?" : "")), $show == "overdue" ? [date("Y-m-d 00:00:00")] : []];
}

/**
 * Everything a purchase order's page shows about receiving it:
 *   receipts   as purchaseOrderReceipts(), each of its lines with its "amount"
 *   rows       by line of the purchase order, and after it the parts of the crew assignment that weren't ordered: "line" or "extra" (its name),
 *              "ordered", "received", "outstanding", "over", "out", "due", "overdue", "time" => ["ordered", "actual"] or null, "cost" => ["ordered", "actual"]
 *   crew       as purchaseOrderCrewTimes(), with "access" as crewMoneyAccess(), "estimate" and "priced"
 *   totals     what has been received comes to
 */
function purchaseOrderReceivingForPage(array $purchaseOrder, array $lines): array
{
    global $AUTH;
    $receipts = purchaseOrderReceipts($purchaseOrder['purchaseOrders_id']);
    $live = array_values(array_filter($receipts, fn($receipt) => $receipt['purchaseOrderReceipts_deleted'] == 0));
    $totals = purchaseOrderReceivedTotals($purchaseOrder, $live);
    $ordered = purchaseOrderTotalsFor($purchaseOrder, $lines);
    //Those of reversed receipts are shown too, but not added up
    $amounts = purchaseOrderTotals(purchaseOrderReceivedLines(array_map(fn($receipt) => array_replace($receipt, ["purchaseOrderReceipts_deleted" => 0]), $receipts)))['lines'];
    $byLine = $extras = [];
    foreach ($receipts as &$receipt) foreach ($receipt['lines'] as &$line) {
        $line['amount'] = $amounts[$line['purchaseOrderReceiptLines_id']]['extended'] ?? null;
        if ($receipt['purchaseOrderReceipts_deleted'] == 1 or $receipt['purchaseOrderReceipts_type'] != "receipt") continue;
        $time = floatval($line['purchaseOrderReceiptLines_timeQuantity']) * floatval($line['purchaseOrderReceiptLines_quantity']);
        if ($line['purchaseOrderReceiptLines_part'] === null) {
            $sum = $byLine[$line['purchaseOrderLines_id']] ?? ["time" => 0, "cost" => 0];
            $byLine[$line['purchaseOrderLines_id']] = ["time" => $sum['time'] + $time, "cost" => $sum['cost'] + $line['amount']];
        } elseif ($time > 0) $extras[$line['purchaseOrderLines_id']][] = ["extra" => $line['purchaseOrderReceiptLines_description'], "unit" => $line['purchaseOrderLines_unit'], "time" => ["ordered" => 0, "actual" => $time], "cost" => ["ordered" => 0, "actual" => $line['amount']]];
    }
    unset($receipt, $line);
    $rows = [];
    foreach ($lines as $i => $line) {
        $quantity = floatval($line['purchaseOrderLines_quantity']);
        $received = floatval($line['purchaseOrderLines_receivedQuantity']);
        $out = $received - floatval($line['purchaseOrderLines_returnedQuantity']);
        $due = $line['purchaseOrderLines_end'] ? substr($line['purchaseOrderLines_end'], 0, 10) : null;
        $sum = $byLine[$line['purchaseOrderLines_id']] ?? ["time" => 0, "cost" => 0];
        $rows[] = [
            "line" => $line, "unit" => $line['purchaseOrderLines_unit'], "ordered" => $quantity, "received" => $received, "outstanding" => max(0, round($quantity - $received, 3)), "over" => max(0, round($received - $quantity, 3)),
            "returned" => floatval($line['purchaseOrderLines_returnedQuantity']), "out" => round($out, 3), "due" => $due, "overdue" => ($out > 0 and $due !== null and $due < date("Y-m-d")),
            "time" => $line['purchaseOrderLines_timeQuantity'] === null ? null : ["ordered" => floatval($line['purchaseOrderLines_timeQuantity']) * $quantity, "actual" => $received > 0 ? $sum['time'] : null],
            "cost" => ["ordered" => $ordered['lines'][$i]['extended'], "actual" => $received > 0 ? $sum['cost'] : null],
        ];
        array_push($rows, ...($extras[$line['purchaseOrderLines_id']] ?? []));
    }
    $crew = [];
    $keys = array_values(array_filter(array_keys(purchaseOrderLinesBySource($lines, true)), fn($key) => str_starts_with($key, "crew:")));
    foreach (purchaseOrderCrewTimes($lines, purchaseOrderSources($keys), $live) as $key => $time) {
        $access = $AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:EDIT") ? purchaseOrderCostAccess($time['source']['projects_id']) : ["setPrice" => false, "setCost" => false];
        $crew[$key] = $time + ["access" => $access, "estimate" => $time['source']['row']['crewAssignments_estimate'] == 1, "priced" => $time['source']['row']['crewAssignments_price'] !== null];
    }
    return ["receipts" => $receipts, "rows" => $rows, "crew" => $crew, "crewLines" => array_merge([], ...array_values(array_map(fn($time) => array_column($time['lines'], "purchaseOrderLines_id"), $crew))), "totals" => $totals, "ordered" => $ordered, "isReceived" => count($live) > 0];
}

/** The asset types' manufacturers and categories a new one can have, for the receiving form */
function purchaseOrderAssetChoices(): array
{
    global $DBLIB, $AUTH;
    $own = fn($table) => $DBLIB->where("(" . $table . ".instances_id IS NULL OR " . $table . ".instances_id = ?)", [$AUTH->data['instance']['instances_id']]);
    $own("manufacturers");
    $DBLIB->orderBy("manufacturers_name", "ASC");
    $manufacturers = $DBLIB->get("manufacturers", null, ["manufacturers_id", "manufacturers_name"]);
    $own("assetCategories");
    $own("assetCategoriesGroups");
    $DBLIB->where("assetCategories.assetCategories_deleted", 0);
    $DBLIB->where("assetCategoriesGroups.assetCategoriesGroups_deleted", 0);
    $DBLIB->join("assetCategoriesGroups", "assetCategoriesGroups.assetCategoriesGroups_id=assetCategories.assetCategoriesGroups_id", "LEFT");
    $DBLIB->orderBy("assetCategoriesGroups.assetCategoriesGroups_order", "ASC");
    $DBLIB->orderBy("assetCategories.assetCategories_rank", "ASC");
    return ["manufacturers" => $manufacturers, "categories" => $DBLIB->get("assetCategories", null, ["assetCategories.assetCategories_id", "assetCategories.assetCategories_name", "assetCategoriesGroups.assetCategoriesGroups_name"])];
}

/**
 * A receipt or return in a request, checked. Ends the request if it isn't valid. It is sent as "date" (YYYY-MM-DD), "note",
 * "lines", a JSON list of {line, quantity, time, assets: {type or new: {name, manufacturer, category}, count, together, assign}}, and
 * "crew", a JSON list of {source, time, update}. See purchaseOrderReceive().
 */
function purchaseOrderReceiptFromPost(): array
{
    global $DBLIB, $AUTH;
    $invalid = function ($message) { finish(false, ["code" => "PARAM-ERROR", "message" => $message]); };
    $date = $_POST['date'] ?? "";
    $day = is_string($date) ? DateTime::createFromFormat("!Y-m-d", $date) : false;
    if (!$day or $day->format("Y-m-d") !== $date or $date < "2000-01-01") $invalid("Enter the date");
    if ($date > date("Y-m-d", strtotime("+1 day"))) $invalid("The date can't be in the future"); //A day's leeway, as it may be tomorrow where they are
    $note = $_POST['note'] ?? "";
    if (!is_string($note) or strlen($note) > 5000) $invalid("The note is too long");
    $receipt = ["date" => $date, "note" => trim($note) === "" ? null : trim($note), "lines" => [], "crew" => []];
    $lists = [];
    foreach (["lines", "crew"] as $list) {
        $lists[$list] = is_string($_POST[$list] ?? "[]") ? json_decode($_POST[$list] ?? "[]", true) : null;
        if (!is_array($lists[$list]) or count($lists[$list]) > PURCHASE_ORDER_LINE_LIMIT) $invalid("Those lines aren't valid");
    }
    foreach ($lists['lines'] as $line) {
        if (!is_array($line) or !is_scalar($line['line'] ?? null) or !ctype_digit((string) $line['line']) or isset($receipt['lines'][intval($line['line'])])) $invalid("Those lines aren't valid");
        $quantity = purchaseOrderDecimal($line['quantity'] ?? null, PURCHASE_ORDER_QUANTITY_LIMIT);
        if ($quantity === false) $invalid("A quantity isn't a number");
        $time = purchaseOrderDecimal($line['time'] ?? null, PURCHASE_ORDER_QUANTITY_LIMIT);
        if ($time === false) $invalid("An actual time isn't a number");
        if ($quantity === null or floatval($quantity) == 0) continue;
        $receipt['lines'][intval($line['line'])] = ["quantity" => $quantity, "time" => $time, "assets" => isset($line['assets']) ? purchaseOrderAssetsFromInput($line['assets'], $invalid) : null];
    }
    foreach ($lists['crew'] as $worked) {
        if (!is_array($worked) or !is_string($worked['source'] ?? null) or !preg_match('/^crew:[1-9]\d{0,9}$/D', $worked['source']) or isset($receipt['crew'][$worked['source']])) $invalid("Those crew aren't valid");
        $time = crewDecimalParse($worked['time'] ?? null, 99999);
        if ($time === false) $invalid("An actual time isn't a number");
        if ($time === null) continue;
        $update = $worked['update'] ?? "";
        if (!in_array($update, ["", "cost", "price"], true)) $invalid("Choose what to update on the crew entry");
        if ($update !== "" and !$AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "You don't have permission to change the crew entry"]);
        $receipt['crew'][$worked['source']] = ["time" => $time, "update" => $update];
    }
    return $receipt;
}

/** What to add to the assets, in a request, as purchaseOrderAddAssets() takes it */
function purchaseOrderAssetsFromInput($input, callable $invalid): array
{
    global $DBLIB, $AUTH;
    if (!is_array($input)) $invalid("Those assets aren't valid");
    if (!$AUTH->instancePermissionCheck("ASSETS:CREATE")) finish(false, ["code" => "AUTH-ERROR", "message" => "You don't have permission to add assets"]);
    if (!is_scalar($input['count'] ?? null) or !preg_match('/^[1-9]\d{0,6}$/D', (string) $input['count'])) $invalid("Enter how many to add to the assets, as a whole number");
    $assets = ["count" => intval($input['count']), "together" => !empty($input['together']), "assign" => null];
    if (!empty($input['assign'])) {
        if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN")) finish(false, ["code" => "AUTH-ERROR", "message" => "You don't have permission to assign assets to a project"]);
        if (!is_scalar($input['assign']) or !ctype_digit((string) $input['assign'])) $invalid("That project isn't valid");
        $assets['assign'] = intval($input['assign']);
    }
    if (!$assets['together'] and $assets['count'] > PURCHASE_ORDER_ASSET_LIMIT) $invalid("Add up to " . PURCHASE_ORDER_ASSET_LIMIT . " assets from a line at a time, or add them as one asset with a quantity");
    $find = function ($table, $id) {
        global $DBLIB, $AUTH;
        if (!is_scalar($id) or !ctype_digit((string) $id)) return null;
        $DBLIB->where("(instances_id IS NULL OR instances_id = ?)", [$AUTH->data['instance']['instances_id']]);
        $DBLIB->where($table . "_id", $id);
        return $DBLIB->getValue($table, $table . "_id");
    };
    if (!isset($input['new'])) {
        $assets['type'] = $find("assetTypes", $input['type'] ?? null);
        if (!$assets['type']) $invalid("Choose what type of asset it is");
        return $assets;
    }
    if (!$AUTH->instancePermissionCheck("ASSETS:ASSET_TYPES:CREATE")) finish(false, ["code" => "AUTH-ERROR", "message" => "You don't have permission to add asset types"]);
    $new = $input['new'];
    if (!is_array($new) or !is_string($new['name'] ?? null) or trim($new['name']) === "") $invalid("Enter a name for the new asset type");
    if (mb_strlen(trim($new['name'])) > 500) $invalid("The asset type's name is too long");
    $manufacturer = $find("manufacturers", $new['manufacturer'] ?? null);
    if (!$manufacturer) $invalid("Choose the new asset type's manufacturer");
    $category = ($new['category'] ?? "") === "" ? null : $find("assetCategories", $new['category']);
    if (!$category) $invalid("Choose the new asset type's category");
    $assets['type'] = ["assetTypes_name" => trim($new['name']), "manufacturers_id" => $manufacturer, "assetCategories_id" => $category];
    return $assets;
}

/** A file sent with a receipt or an invoice, checked, or null without one. Ends the request if it can't be stored. $_FILES' own entry, for purchaseOrderStoreFile() */
function purchaseOrderFileFromPost(): ?array
{
    global $DBLIB, $AUTH, $bCMS;
    $invalid = function ($message) { finish(false, ["code" => "PARAM-ERROR", "message" => $message]); };
    $upload = $_FILES['file'] ?? null;
    if ($upload === null or ($upload['error'] ?? null) === UPLOAD_ERR_NO_FILE) return null;
    if (!vendorPaperworkFilesOn()) $invalid("File storage is turned off");
    if (!is_string($upload['tmp_name'] ?? null) or $upload['error'] !== UPLOAD_ERR_OK or !is_uploaded_file($upload['tmp_name'])) $invalid("The file didn't arrive, or is too large");
    if (!in_array(strtolower(pathinfo((string) $upload['name'], PATHINFO_EXTENSION)), VENDOR_PAPERWORK_EXTENSIONS, true)) $invalid("The file has to be a PDF, a picture or a Word document");
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $capacity = $DBLIB->getValue("instances", "instances_storageLimit");
    if ($capacity > 0 and $capacity < $bCMS->s3StorageUsed($AUTH->data['instance']['instances_id']) + $upload['size']) $invalid("Storage limit reached");
    return $upload;
}

/** Stores a checked file for the receipt or invoice with this ID. Returns whether it worked */
function purchaseOrderStoreFile(array $upload, int $type, int $id, string $name): bool
{
    global $DBLIB, $AUTH, $bCMS;
    $extension = strtolower(pathinfo($upload['name'], PATHINFO_EXTENSION));
    $path = "uploads/PURCHASE_ORDERS";
    $filename = time() . "-" . random_int(1000000000, 9999999999);
    $storage = FileStorage::forUpload($type, $AUTH->data['instance']['instances_id'], $upload['size']);
    if (!$storage->put($path . "/" . $filename . "." . $extension, $upload['tmp_name'], $bCMS->s3ContentType($extension)['type'])) return false;
    $id = $DBLIB->insert("s3files", [
        "s3files_extension" => $extension, "s3files_path" => $path, "s3files_meta_size" => $upload['size'],
        "s3files_meta_type" => $type, "s3files_meta_subType" => $id, "users_userid" => $AUTH->data['users_userid'],
        "s3files_original_name" => mb_substr($bCMS->sanitizeString($upload['name']), 0, 500), "s3files_filename" => $filename, "s3files_name" => $name,
        "s3files_meta_public" => 0, "instances_id" => $AUTH->data['instance']['instances_id'],
    ] + $storage->fileColumns());
    if (!$id) return false;
    FileStorage::stored($id, $upload['tmp_name']);
    return true;
}
