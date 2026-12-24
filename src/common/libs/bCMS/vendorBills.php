<?php
require_once __DIR__ . '/purchaseOrderReceiving.php';
require_once __DIR__ . '/vendorPaperwork.php';
require_once __DIR__ . '/vendorPayments.php';

use Money\Currency;
use Money\Money;

/**
 * Vendor bills: what vendors ask the business to pay. Paying them is in vendorPayments.php. Money is in minor units of the
 * business's currency.
 *
 * A bill's lines say what it is for. Each is for a purchase order, or for one line of a receipt of it, or is an expense
 * with a description, which can be for a project. Sales tax and shipping that the bill shows separately are shared out over
 * the lines by their amounts, so vendorBillLines_total is what a line really comes to. All the sums here use that, except
 * comparing a line with one line of a receipt, which has no tax in it either.
 *
 * The three-way match (vendorBillMatch()) compares, for each purchase order, what was ordered, what was received (its actual
 * value, purchaseOrderReceivedTotals()) and what has been billed: by all of its bills that aren't drafts or void. A
 * difference is only pointed out when it's more than the business allows: the larger of an amount and a percentage. It
 * never stops a bill being approved by someone, but only a bill without any can be approved automatically.
 *
 * What a bill costs a project: a line for a purchase order never adds anything, as the project's own lines already have what
 * that costs. An expense line for a project does (vendorBillsProjectCosts()) once the bill is approved, unless it is marked
 * as something the project's lines already have. A credit from the vendor that is used on a bill lowers what its projects
 * cost, shared out as the bill is (projectVendorCredits() in projectBudget.php).
 *
 * vendorBillSave() and vendorBillSetStatus() are the only things that should write to the bills, besides
 * vendorBillsRecount(), which sets Approved, Part paid or Paid from the payments. They don't check permissions.
 */

const VENDOR_BILL_FILE_TYPE = 26; //s3files_meta_type of a bill's file, whose subType is its vendorBills_id
//Each status: its name, the color of its badge, whether what the bill says can be changed, and whether money is owed on it
const VENDOR_BILL_STATUSES = [
    "draft" => ["name" => "Draft", "badge" => "secondary", "editable" => true, "open" => false],
    "awaiting" => ["name" => "Awaiting approval", "badge" => "warning", "editable" => true, "open" => true],
    "approved" => ["name" => "Approved", "badge" => "primary", "editable" => false, "open" => true],
    "partPaid" => ["name" => "Part paid", "badge" => "info", "editable" => false, "open" => true],
    "paid" => ["name" => "Paid", "badge" => "success", "editable" => false, "open" => false],
    "disputed" => ["name" => "Disputed", "badge" => "danger", "editable" => false, "open" => true],
    "void" => ["name" => "Void", "badge" => "dark", "editable" => false, "open" => false],
];
const VENDOR_BILL_PAYABLE = ["approved", "partPaid"]; //Statuses that a payment can go to
//What can be done to a bill: the statuses it can be done from, what the button says, and whether to ask why
const VENDOR_BILL_ACTIONS = [
    "submit" => [["draft"], "Submit for approval", false],
    "approve" => [["awaiting"], "Approve", false],
    "sendBack" => [["awaiting"], "Back to draft", false],
    "unapprove" => [["approved"], "Take back approval", false],
    "dispute" => [["awaiting", "approved", "partPaid"], "Dispute", true],
    "resolve" => [["disputed"], "Resolve dispute", false],
    "void" => [["draft", "awaiting", "approved", "disputed"], "Void", true],
];
//What the list can be narrowed to by when bills are due. Only bills with something owing on them
const VENDOR_BILL_DUE = ["overdue" => "Overdue", "week" => "Due in the next 7 days", "later" => "Due later", "none" => "No due date"];
const VENDOR_BILL_LINE_LIMIT = 200;

/** Runs $change while nobody else in the business can change its bills or payments, in a transaction. Undoes everything if it returns a string, which is what's wrong */
function vendorBillsLocked(callable $change)
{
    global $DBLIB, $AUTH;
    $instanceId = $AUTH->data['instance']['instances_id'];
    if ($DBLIB->rawQueryOne("SELECT GET_LOCK(CONCAT('vendorBills:', MD5(DATABASE()), ':', ?), 20) AS locked", [$instanceId])['locked'] != 1) return "Someone else is changing the bills. Please try again";
    try {
        $DBLIB->startTransaction();
        $result = $change();
        if (is_string($result)) $DBLIB->rollback();
        else $DBLIB->commit();
        return $result;
    } catch (Throwable $e) {
        $DBLIB->rollback();
        throw $e;
    } finally {
        $DBLIB->rawQueryOne("SELECT RELEASE_LOCK(CONCAT('vendorBills:', MD5(DATABASE()), ':', ?)) AS released", [$instanceId]);
    }
}

/** Who a bill, payment or purchase order is for, as text that is the same for the same one: a vendor, a user or a name. $table is its table, which its columns are named after */
function vendorPayeeKey(array $row, string $table): string
{
    if ($row['vendors_id'] ?? null) return "vendor:" . $row['vendors_id'];
    if ($row[$table . '_payeeUser'] ?? null) return "user:" . $row[$table . '_payeeUser'];
    return "name:" . mb_strtolower(trim((string) $row[$table . '_payeeName']));
}

/** The SQL and parameters to find what is for the same payee as a vendorPayeeKey(), in one of those tables */
function vendorPayeeWhere(string $key, string $table): array
{
    [$kind, $value] = explode(":", $key, 2);
    if ($kind == "vendor") return ["$table.vendors_id = ?", [$value]];
    if ($kind == "user") return ["($table.vendors_id IS NULL AND $table.{$table}_payeeUser = ?)", [$value]];
    return ["($table.vendors_id IS NULL AND $table.{$table}_payeeUser IS NULL AND LOWER(TRIM($table.{$table}_payeeName)) = ?)", [$value]];
}

/** One of the business's bills, as vendorBillRows() gives it, or null. The ID can be as it was sent in a request */
function vendorBillById($id): ?array
{
    if (!is_scalar($id) or !ctype_digit((string) $id)) return null;
    return vendorBillRows("vendorBills.vendorBills_id = ?", [intval($id)])[0] ?? null;
}

/**
 * Bills of the business, newest first. Each has:
 *   paid, discount  what has been paid on it, and taken off for paying early
 *   credited        how much of what was paid was with credits the vendor gave, rather than money
 *   balance         what is still owed
 *   status          from VENDOR_BILL_STATUSES, and "payee", its vendorPayeeKey()
 *   daysOverdue     how many days past its due date it is, if anything is owed on it, or else 0
 *   enteredByName, approvedByName
 *
 * @param string $where SQL, with ? for each of $params. "balance" can't be used in it: use VENDOR_BILL_PAID_SQL
 */
function vendorBillRows(string $where = "1=1", array $params = [], string $order = "vendorBills.vendorBills_date DESC, vendorBills.vendorBills_id DESC", ?array $limit = null): array
{
    global $DBLIB, $AUTH;
    $allocated = fn($column) => "(SELECT COALESCE(SUM(vendorPaymentAllocations_" . $column . "), 0) FROM vendorPaymentAllocations WHERE vendorPaymentAllocations.vendorBills_id = vendorBills.vendorBills_id AND vendorPaymentAllocations_deleted = 0)";
    $bills = $DBLIB->rawQuery("SELECT vendorBills.*, " . $allocated("amount") . " AS paid, " . $allocated("discount") . " AS discount,
            (SELECT COALESCE(SUM(vendorPaymentAllocations_amount), 0) FROM vendorPaymentAllocations JOIN vendorPayments USING (vendorPayments_id) WHERE vendorPaymentAllocations.vendorBills_id = vendorBills.vendorBills_id AND vendorPaymentAllocations_deleted = 0 AND vendorPayments_type = 'credit') AS credited,
            TRIM(CONCAT(COALESCE(entered.users_name1, ''), ' ', COALESCE(entered.users_name2, ''))) AS enteredByName, TRIM(CONCAT(COALESCE(approver.users_name1, ''), ' ', COALESCE(approver.users_name2, ''))) AS approvedByName
        FROM vendorBills LEFT JOIN users entered ON vendorBills.users_userid = entered.users_userid LEFT JOIN users approver ON vendorBills.vendorBills_approvedBy = approver.users_userid
        WHERE vendorBills.instances_id = ? AND vendorBills.vendorBills_deleted = 0 AND (" . $where . ") ORDER BY " . $order . ($limit ? " LIMIT " . intval($limit[0]) . ", " . intval($limit[1]) : ""),
        [$AUTH->data['instance']['instances_id'], ...$params]) ?: [];
    foreach ($bills as &$bill) {
        foreach (["vendorBills_amount", "paid", "discount", "credited"] as $amount) $bill[$amount] = intval($bill[$amount]);
        $bill['status'] = VENDOR_BILL_STATUSES[$bill['vendorBills_status']];
        $bill['payee'] = vendorPayeeKey($bill, "vendorBills");
        $bill['balance'] = $bill['vendorBills_status'] == "void" ? 0 : max(0, $bill['vendorBills_amount'] - $bill['paid'] - $bill['discount']);
        $bill['daysOverdue'] = ($bill['status']['open'] and $bill['balance'] > 0 and $bill['vendorBills_dueDate'] !== null) ? max(0, -vendorPaperworkDays($bill['vendorBills_dueDate'])) : 0;
    }
    return $bills;
}

/** The lines of bills, by bill ID. Each has its purchase order's "number" and its project's name: the purchase order's, on a line for one */
function vendorBillLinesOf(array $billIds): array
{
    global $DBLIB;
    $lines = array_fill_keys($billIds, []);
    if (count($billIds) == 0) return $lines;
    $rows = $DBLIB->rawQuery("SELECT vendorBillLines.*, CONCAT(documents.documents_prefix, documents.documents_number) AS number, projects.projects_name, projects.projects_id AS project, purchaseOrders.purchaseOrders_type
        FROM vendorBillLines LEFT JOIN purchaseOrders ON vendorBillLines.purchaseOrders_id = purchaseOrders.purchaseOrders_id LEFT JOIN documents ON purchaseOrders.documents_id = documents.documents_id
        LEFT JOIN projects ON COALESCE(vendorBillLines.projects_id, purchaseOrders.projects_id) = projects.projects_id AND projects.projects_deleted = 0
        WHERE vendorBillLines_deleted = 0 AND vendorBills_id IN (" . implode(",", array_map("intval", $billIds)) . ") ORDER BY vendorBillLines_id ASC") ?: [];
    foreach ($rows as $row) $lines[$row['vendorBills_id']][] = $row;
    return $lines;
}

/**
 * What a bill's terms say about when to pay: "Net 30", "30 days", "2/10 Net 30" (2% off if paid within 10 days), "Due on
 * receipt", "COD" and any of those counted from the end of the month (EOM).
 *
 * @return array ["dueDate" => Y-m-d or null if the terms don't say, "discount" => ["rate" => float, "until" => Y-m-d] or null]
 */
function vendorBillTerms(?string $terms, string $date): array
{
    $terms = mb_strtolower(trim((string) $terms));
    $result = ["dueDate" => null, "discount" => null];
    if (preg_match('/(\d{1,2}(?:\.\d+)?)\s*%?\s*\/\s*(\d{1,3})\b/', $terms, $match) and floatval($match[1]) > 0) {
        $result['discount'] = ["rate" => floatval($match[1]), "until" => date("Y-m-d", strtotime($date . " +" . $match[2] . " days"))];
        $terms = trim(str_replace($match[0], "", $terms));
    }
    $endOfMonth = preg_match('/\b(eom|end of month)\b/', $terms) === 1;
    if ($endOfMonth) $date = date("Y-m-t", strtotime($date));
    if (preg_match('/\b(?:net|n)\s*\/?\s*(\d{1,3})\b/', $terms, $match) or preg_match('/\b(\d{1,3})\s*days?\b/', $terms, $match)) $result['dueDate'] = date("Y-m-d", strtotime($date . " +" . $match[1] . " days"));
    elseif ($endOfMonth or preg_match('/\b(on receipt|upon receipt|due now|immediate(ly)?|cod|cash on delivery)\b/', $terms)) $result['dueDate'] = $date;
    return $result;
}

/** What could be taken off a bill for paying the rest of it on a date: the discount its terms offer, or 0 */
function vendorBillDiscount(array $bill, string $date): int
{
    $discount = vendorBillTerms($bill['vendorBills_terms'], $bill['vendorBills_date'])['discount'];
    if (!$discount or $date > $discount['until'] or $bill['discount'] > 0) return 0;
    return min($bill['balance'], purchaseOrderMultiply($bill['vendorBills_amount'], number_format($discount['rate'] / 100, 6, ".", "")));
}

/** How big a difference from $value the business lets pass: the larger of its two limits */
function vendorBillTolerance(int $value): int
{
    $settings = documentSettingsStored();
    return max($settings['billToleranceAmount'], purchaseOrderMultiply($value, number_format($settings['billTolerancePercent'] / 100, 6, ".", "")));
}

/**
 * What has been ordered, received, billed and paid on purchase orders, by their ID:
 *   ordered, received  as purchaseOrderTotals() gives them
 *   billed, paid       amounts, by bills that aren't drafts or void. Paid has discounts for paying early in it
 *   credited           how much of what was paid was with credits from the vendor, which lower what it cost
 *   unpaid             how many of those bills still have something owing
 *   receiptLines       what each line of its receipts comes to, by ID: "description", "date", "quantity", "amount", and what is "billed" and "billedQuantity" against it alone
 *
 * @param array $purchaseOrders rows as purchaseOrderRows() gives them
 * @param int|null $exceptBill a bill not to count
 */
function vendorBillsOfOrders(array $purchaseOrders, ?int $exceptBill = null): array
{
    global $DBLIB;
    $ids = array_map("intval", array_column($purchaseOrders, "purchaseOrders_id"));
    if (count($ids) == 0) return [];
    $in = implode(",", $ids);
    $lines = purchaseOrderLinesOf($ids);
    $receipts = array_fill_keys($ids, []);
    foreach ($DBLIB->rawQuery("SELECT purchaseOrderReceiptLines.*, purchaseOrderReceipts.purchaseOrders_id, purchaseOrderReceipts_date, purchaseOrderLines_rate, purchaseOrderLines_description
        FROM purchaseOrderReceiptLines JOIN purchaseOrderReceipts USING (purchaseOrderReceipts_id) JOIN purchaseOrderLines USING (purchaseOrderLines_id)
        WHERE purchaseOrderReceipts.purchaseOrders_id IN ($in) AND purchaseOrderReceipts_deleted = 0 AND purchaseOrderReceipts_type = 'receipt' ORDER BY purchaseOrderReceipts_date, purchaseOrderReceiptLines_id") ?: [] as $line) $receipts[$line['purchaseOrders_id']][] = $line;

    $figures = [];
    foreach ($purchaseOrders as $purchaseOrder) {
        $id = $purchaseOrder['purchaseOrders_id'];
        $received = purchaseOrderReceivedTotals($purchaseOrder, [["purchaseOrderReceipts_type" => "receipt", "purchaseOrderReceipts_deleted" => 0, "lines" => $receipts[$id]]]);
        $figures[$id] = ["ordered" => purchaseOrderTotalsFor($purchaseOrder, $lines[$id]), "received" => $received, "billed" => 0, "paid" => 0, "credited" => 0, "unpaid" => 0, "receiptLines" => []];
        foreach ($receipts[$id] as $line) {
            $lineId = $line['purchaseOrderReceiptLines_id'];
            $figures[$id]['receiptLines'][$lineId] = ["description" => $line['purchaseOrderReceiptLines_description'] ?? $line['purchaseOrderLines_description'], "date" => $line['purchaseOrderReceipts_date'],
                "quantity" => floatval($line['purchaseOrderReceiptLines_quantity']), "amount" => $received['lines'][$lineId]['extended'], "billed" => 0, "billedQuantity" => 0.0];
        }
    }
    $bills = array_column(vendorBillRows("vendorBills_status NOT IN ('draft', 'void') AND vendorBills.vendorBills_id != ? AND EXISTS (SELECT 1 FROM vendorBillLines WHERE vendorBillLines.vendorBills_id = vendorBills.vendorBills_id AND vendorBillLines_deleted = 0 AND purchaseOrders_id IN ($in))", [$exceptBill ?? 0]), null, "vendorBills_id");
    foreach (vendorBillLinesOf(array_keys($bills)) as $billId => $billLines) {
        $counted = [];
        $credits = vendorBillSplit($billLines, $bills[$billId]['credited']);
        foreach ($billLines as $i => $line) {
            $id = $line['purchaseOrders_id'];
            if (!isset($figures[$id])) continue;
            $figures[$id]['billed'] += intval($line['vendorBillLines_total']);
            $figures[$id]['paid'] += vendorBillLinePaid($bills[$billId], $line);
            $figures[$id]['credited'] += $credits[$i];
            if ($bills[$billId]['balance'] > 0 and !isset($counted[$id])) $figures[$id]['unpaid']++;
            $counted[$id] = true;
            $receiptLine = $line['purchaseOrderReceiptLines_id'];
            if ($receiptLine === null or !isset($figures[$id]['receiptLines'][$receiptLine])) continue;
            $figures[$id]['receiptLines'][$receiptLine]['billed'] += intval($line['vendorBillLines_amount']);
            $figures[$id]['receiptLines'][$receiptLine]['billedQuantity'] += floatval($line['vendorBillLines_quantity'] ?? 0);
        }
    }
    return $figures;
}

/** The bills for a purchase order, newest first, each with its "lines". Void ones too, as they are part of its history */
function vendorBillsOfOrder(int $purchaseOrderId): array
{
    $bills = vendorBillRows("EXISTS (SELECT 1 FROM vendorBillLines WHERE vendorBillLines.vendorBills_id = vendorBills.vendorBills_id AND vendorBillLines_deleted = 0 AND purchaseOrders_id = ?)", [$purchaseOrderId]);
    $lines = vendorBillLinesOf(array_column($bills, "vendorBills_id"));
    foreach ($bills as &$bill) $bill['lines'] = $lines[$bill['vendorBills_id']];
    return $bills;
}

/** How much of one of a bill's lines has been paid, or taken off for paying early: its share of what has been on the bill */
function vendorBillLinePaid(array $bill, array $line): int
{
    $settled = min($bill['vendorBills_amount'], $bill['paid'] + $bill['discount']);
    if ($settled <= 0) return 0;
    return intval(round(intval($line['vendorBillLines_total']) * ($settled / $bill['vendorBills_amount'])));
}

/** An amount of a bill shared out over its lines by what each comes to, such as a credit used on it. By the same keys, and it always adds up to the amount */
function vendorBillSplit(array $lines, int $amount): array
{
    if ($amount == 0 or count($lines) == 0) return array_fill_keys(array_keys($lines), 0);
    $shares = (new Money($amount, new Currency("USD")))->allocate(array_map("intval", array_values(array_column($lines, "vendorBillLines_total")))); //The currency makes no difference to the sum
    return array_combine(array_keys($lines), array_map(fn($share) => intval($share->getAmount()), $shares));
}

/**
 * The three-way match of a bill: how each purchase order it is for compares with what was ordered, received and billed
 *
 * @param array $bill its row, and $lines as vendorBillLinesOf() gives them
 * @return array [
 *   "orders" => by purchase order ID: "purchaseOrder", "ordered", "received", "before" (billed by other bills), "now" (by this one), "billed" (by all) and "problems",
 *   "problems" => all of the purchase orders', and any about the bill itself: [["type" => "notReceived", "overReceived", "overOrdered", "quantity", "price" or "duplicate", "text" => string], ...],
 *   "matches" => whether it is only for purchase orders and has no problems]
 */
function vendorBillMatch(array $bill, array $lines): array
{
    $byOrder = [];
    foreach ($lines as $line) if ($line['purchaseOrders_id']) $byOrder[$line['purchaseOrders_id']][] = $line;
    $purchaseOrders = count($byOrder) > 0 ? array_column(purchaseOrderRows("purchaseOrders.purchaseOrders_id IN (" . implode(",", array_map("intval", array_keys($byOrder))) . ")", []), null, "purchaseOrders_id") : [];
    $orders = $problems = [];
    foreach (vendorBillsOfOrders(array_values($purchaseOrders), $bill['vendorBills_id'] ?? null) as $id => $figures) {
        $now = array_sum(array_map("intval", array_column($byOrder[$id], "vendorBillLines_total")));
        $number = $purchaseOrders[$id]['number'];
        $billed = $figures['billed'] + $now;
        $received = $figures['received']['total'];
        $ordered = $figures['ordered']['total'];
        $found = [];
        if ($received == 0) $found[] = ["type" => "notReceived", "text" => $number . ": nothing has been received yet"];
        elseif ($billed > $received + vendorBillTolerance($received)) $found[] = ["type" => "overReceived", "text" => $number . ": billed " . purchaseOrderAmount($billed - $received) . " more than was received"];
        if ($billed > $ordered + vendorBillTolerance($ordered)) $found[] = ["type" => "overOrdered", "text" => $number . ": billed " . purchaseOrderAmount($billed - $ordered) . " more than was ordered"];
        $byReceiptLine = [];
        foreach ($byOrder[$id] as $line) if ($line['purchaseOrderReceiptLines_id']) {
            $sum = $byReceiptLine[$line['purchaseOrderReceiptLines_id']] ?? ["amount" => 0, "quantity" => null];
            $byReceiptLine[$line['purchaseOrderReceiptLines_id']] = ["amount" => $sum['amount'] + $line['vendorBillLines_amount'], "quantity" => $line['vendorBillLines_quantity'] === null ? $sum['quantity'] : $sum['quantity'] + floatval($line['vendorBillLines_quantity'])];
        }
        foreach ($byReceiptLine as $receiptLineId => $sum) {
            $receiptLine = $figures['receiptLines'][$receiptLineId] ?? null;
            if (!$receiptLine) {
                $found[] = ["type" => "notReceived", "text" => $number . ": billed for a receipt that has been reversed"];
                continue;
            }
            $name = $number . ", " . $receiptLine['description'];
            if ($sum['quantity'] !== null and $sum['quantity'] + $receiptLine['billedQuantity'] > $receiptLine['quantity'] + 0.0005) $found[] = ["type" => "quantity", "text" => $name . ": billed for " . purchaseOrderNumber($sum['quantity'] + $receiptLine['billedQuantity']) . ", but " . purchaseOrderNumber($receiptLine['quantity']) . " came"];
            //With a quantity, what that many cost. Otherwise all of the line that no other bill is for
            $expected = ($sum['quantity'] !== null and $receiptLine['quantity'] > 0) ? intval(round($receiptLine['amount'] * $sum['quantity'] / $receiptLine['quantity'])) : max(0, $receiptLine['amount'] - $receiptLine['billed']);
            if ($sum['amount'] > $expected + vendorBillTolerance($expected)) $found[] = ["type" => "price", "text" => $name . ": billed at " . purchaseOrderAmount($sum['amount']) . " instead of " . purchaseOrderAmount($expected)];
        }
        $orders[$id] = ["purchaseOrder" => $purchaseOrders[$id], "ordered" => $ordered, "received" => $received, "before" => $figures['billed'], "now" => $now, "billed" => $billed, "problems" => $found];
        array_push($problems, ...$found);
    }
    $duplicates = vendorBillDuplicates($bill);
    foreach ($duplicates['exact'] as $other) $problems[] = ["type" => "duplicate", "text" => "Bill " . $other['vendorBills_number'] . " from them is already entered"];
    foreach ($duplicates['similar'] as $other) $problems[] = ["type" => "duplicate", "text" => "It looks like bill " . $other['vendorBills_number'] . " of " . regionDate($other['vendorBills_date']) . " for " . purchaseOrderAmount($other['vendorBills_amount'])];
    $onlyOrders = (count($lines) > 0 and count(array_filter($lines, fn($line) => !$line['purchaseOrders_id'])) == 0);
    return ["orders" => $orders, "problems" => $problems, "matches" => ($onlyOrders and count($problems) == 0)];
}

/** A bill's number without what people leave out or write differently: "INV-0077" and "inv 77" are the same */
function vendorBillNumberPlain(string $number): string
{
    return preg_replace('/(?<!\d)0+(?=\d)/', "", preg_replace('/[^\p{L}\p{N}]+/u', "", mb_strtolower($number)));
}

/**
 * The payee's other bills that this could be the same as, leaving out void ones
 *
 * @return array ["exact" => those with the same number, whatever its case, "similar" => those with nearly the same number, or the same date and amount]
 */
function vendorBillDuplicates(array $bill): array
{
    [$where, $params] = vendorPayeeWhere(vendorPayeeKey($bill, "vendorBills"), "vendorBills");
    $found = ["exact" => [], "similar" => []];
    $number = (string) $bill['vendorBills_number'];
    foreach (vendorBillRows($where . " AND vendorBills_status != 'void' AND vendorBills.vendorBills_id != ?", [...$params, $bill['vendorBills_id'] ?? 0]) as $other) {
        if (mb_strtolower(trim($other['vendorBills_number'])) === mb_strtolower(trim($number))) $found['exact'][] = $other;
        elseif (vendorBillNumberPlain($other['vendorBills_number']) === vendorBillNumberPlain($number) or ($other['vendorBills_date'] === $bill['vendorBills_date'] and $other['vendorBills_amount'] === intval($bill['vendorBills_amount']))) $found['similar'][] = $other;
    }
    return $found;
}

/** Puts each line's share of the bill's tax and shipping on it, as vendorBillLines_total */
function vendorBillShare(array $lines, int $extra): array
{
    $amounts = array_column($lines, "vendorBillLines_amount");
    if (count($lines) == 0) return $lines;
    if (array_sum($amounts) == 0) $amounts = array_fill(0, count($lines), 1);
    $shares = (new Money($extra, new Currency("USD")))->allocate($amounts); //The currency makes no difference to the sum
    foreach (array_values($lines) as $i => $line) $lines[$i]['vendorBillLines_total'] = $line['vendorBillLines_amount'] + intval($shares[$i]->getAmount());
    return $lines;
}

/** What's wrong with what a bill's lines come to, or null */
function vendorBillUnbalanced(array $bill, array $lines): ?string
{
    if (count($lines) == 0) return "Say what the bill is for: add a purchase order or an expense";
    $sum = array_sum(array_map("intval", array_column($lines, "vendorBillLines_amount"))) + intval($bill['vendorBills_tax']) + intval($bill['vendorBills_shipping']);
    if ($sum === intval($bill['vendorBills_amount'])) return null;
    return "The bill is for " . purchaseOrderAmount(intval($bill['vendorBills_amount'])) . ", but its lines, tax and shipping come to " . purchaseOrderAmount($sum);
}

/**
 * Adds a bill, or changes one that hasn't been approved
 *
 * @param int|null $id the bill to change
 * @param array $fields its columns, from vendorBillFromPost()
 * @param array|null $lines all of its lines, from there too, or null to leave them
 * @param bool $submit whether to submit it for approval too
 * @return array|string ["id" => int, "status" => string, "warnings" => [string, ...]], or what's wrong
 */
function vendorBillSave(?int $id, array $fields, ?array $lines, bool $submit = false)
{
    $result = vendorBillsLocked(function () use ($id, $fields, $lines, $submit) {
        global $DBLIB, $AUTH;
        $bill = $id === null ? null : vendorBillById($id);
        if ($id !== null and !$bill) return "Bill not found";
        $changes = $bill ? array_filter($fields, fn($value, $field) => ($value === null) !== ($bill[$field] === null) or (string) $value !== (string) $bill[$field], ARRAY_FILTER_USE_BOTH) : $fields;
        $after = array_replace($bill ?? ["vendorBills_status" => "draft", "vendorBills_tax" => null, "vendorBills_shipping" => null], $changes);

        $current = $id === null ? [] : vendorBillLinesOf([$id])[$id];
        $columns = ["purchaseOrders_id", "purchaseOrderReceiptLines_id", "projects_id", "vendorBillLines_addsCost", "vendorBillLines_description", "vendorBillLines_quantity", "vendorBillLines_amount", "vendorBillLines_total"];
        $of = fn($line) => array_map(fn($column) => ($line[$column] ?? null) === null ? null : (string) $line[$column], $columns);
        $new = array_values(vendorBillShare($lines ?? $current, intval($after['vendorBills_tax']) + intval($after['vendorBills_shipping'])));
        $linesChange = array_map($of, $new) !== array_map($of, $current);
        //The note and the due date can be changed whenever it isn't void. Nothing else can once it's approved
        if ($bill and !$bill['status']['editable'] and ($bill['vendorBills_status'] == "void" or $linesChange or array_diff(array_keys($changes), ["vendorBills_note", "vendorBills_dueDate"]))) return "This bill is " . strtolower($bill['status']['name']) . ", so what it says can't be changed" . ($bill['vendorBills_status'] == "approved" ? ". Take back its approval first" : "");
        $duplicates = vendorBillDuplicates($after);
        if (count($duplicates['exact']) > 0 and ($id === null or array_intersect_key($changes, ["vendorBills_number" => 1, "vendors_id" => 1, "vendorBills_payeeUser" => 1, "vendorBills_payeeName" => 1]))) return "Bill " . $duplicates['exact'][0]['vendorBills_number'] . " from " . $after['vendorBills_payeeName'] . " is already entered";
        $unbalanced = vendorBillUnbalanced($after, $new);
        if ($unbalanced and ($submit or $after['vendorBills_status'] == "awaiting")) return $unbalanced;

        if ($linesChange or count(array_diff(array_keys($changes), ["vendorBills_note", "vendorBills_dueDate"])) > 0) $changes['vendorBills_changedBy'] = $AUTH->data['users_userid'];
        if ($id === null) {
            $id = $DBLIB->insert("vendorBills", $changes + ["instances_id" => $AUTH->data['instance']['instances_id'], "users_userid" => $AUTH->data['users_userid'], "vendorBills_status" => "draft", "vendorBills_created" => date("Y-m-d H:i:s")]);
            if (!$id) throw new Exception("Could not save the bill");
        } elseif (count($changes) > 0) {
            $DBLIB->where("vendorBills_id", $id);
            if (!$DBLIB->update("vendorBills", $changes)) throw new Exception("Could not save the bill");
        }
        if ($linesChange) {
            $DBLIB->where("vendorBills_id", $id);
            $DBLIB->where("vendorBillLines_deleted", 0);
            if (!$DBLIB->update("vendorBillLines", ["vendorBillLines_deleted" => 1])) throw new Exception("Could not save the bill's lines");
            foreach ($new as $line) if (!$DBLIB->insert("vendorBillLines", ["vendorBills_id" => $id] + array_intersect_key($line, array_flip($columns)))) throw new Exception("Could not save one of the bill's lines");
        }
        $names = ["vendorBills_number" => "number", "vendorBills_date" => "date", "vendorBills_dueDate" => "due date", "vendorBills_terms" => "terms", "vendorBills_amount" => "total", "vendorBills_tax" => "sales tax", "vendorBills_shipping" => "shipping", "vendorBills_note" => "note", "vendorBills_payeeName" => "vendor", "vendors_id" => "vendor"];
        $changed = array_unique(array_values(array_intersect_key($names, $changes)));
        if ($linesChange) $changed[] = "lines";
        if (!$bill) vendorBillLog($id, "CREATE", "Entered bill " . $after['vendorBills_number'] . " for " . purchaseOrderAmount(intval($after['vendorBills_amount'])));
        elseif (count($changed) > 0) vendorBillLog($id, "EDIT", "Changed " . implode(", ", $changed) . (isset($changes['vendorBills_amount']) ? ". Total was " . purchaseOrderAmount($bill['vendorBills_amount']) . ", now " . purchaseOrderAmount(intval($changes['vendorBills_amount'])) : ""));
        if ($submit and $after['vendorBills_status'] == "draft") vendorBillUpdateStatus($id, ["vendorBills_status" => "awaiting"], "SUBMIT", "Submitted for approval");
        $saved = vendorBillById($id);
        vendorBillAutoApprove($saved);
        return ["id" => $id, "warnings" => array_column(vendorBillMatch($saved, vendorBillLinesOf([$id])[$id])['problems'], "text"), "orders" => array_merge(array_column($new, "purchaseOrders_id"), array_column($current, "purchaseOrders_id"))];
    });
    if (is_string($result)) return $result;
    vendorBillsCloseOrders($result['orders']);
    return ["id" => $result['id'], "status" => vendorBillById($result['id'])['vendorBills_status'], "warnings" => $result['warnings']];
}

/** Adds to a bill's history. $data is a sentence */
function vendorBillLog(int $id, string $action, string $data): void
{
    global $AUTH, $bCMS;
    $bCMS->auditLog($action, "vendorBills", $data, $AUTH->data['users_userid'], null, null, $id);
}

/** What has happened to a bill, newest first, as purchaseOrderHistory() */
function vendorBillHistory(int $id): array
{
    global $DBLIB;
    $DBLIB->where("auditLog.auditLog_deleted", 0);
    $DBLIB->where("auditLog.auditLog_actionTable", "vendorBills");
    $DBLIB->where("auditLog.auditLog_targetID", $id);
    $DBLIB->join("users", "auditLog.users_userid=users.users_userid", "LEFT");
    $DBLIB->orderBy("auditLog.auditLog_id", "DESC");
    return $DBLIB->get("auditLog", null, ["auditLog.auditLog_id", "auditLog.auditLog_actionType", "auditLog.auditLog_actionData", "auditLog.auditLog_timestamp", "users.users_name1", "users.users_name2"]);
}

function vendorBillUpdateStatus(int $id, array $columns, string $action, string $note): void
{
    global $DBLIB;
    $DBLIB->where("vendorBills_id", $id);
    if (!$DBLIB->update("vendorBills", $columns)) throw new Exception("Could not change the bill's status");
    vendorBillLog($id, $action, $note);
}

/** Approves a bill that is awaiting approval, if the business has bills that match approved automatically and it does */
function vendorBillAutoApprove(array $bill): bool
{
    if ($bill['vendorBills_status'] != "awaiting" or !documentSettingsStored()['billsAutoApprove']) return false;
    if (!vendorBillMatch($bill, vendorBillLinesOf([$bill['vendorBills_id']])[$bill['vendorBills_id']])['matches']) return false;
    vendorBillUpdateStatus($bill['vendorBills_id'], ["vendorBills_status" => "approved", "vendorBills_approved" => date("Y-m-d H:i:s"), "vendorBills_approvedBy" => null], "APPROVE", "Approved automatically: it matches what was ordered and received");
    vendorBillsRecount([$bill['vendorBills_id']]);
    return true;
}

/** The things that can be done to a bill now, out of VENDOR_BILL_ACTIONS */
function vendorBillActions(array $bill): array
{
    $actions = array_filter(VENDOR_BILL_ACTIONS, fn($action) => in_array($bill['vendorBills_status'], $action[0], true));
    if ($bill['paid'] + $bill['discount'] > 0) unset($actions['void'], $actions['unapprove']);
    return $actions;
}

/** The permission it takes to do something to a bill. What undoes an approval, or puts one back, takes the permission to approve */
function vendorBillActionPermission(array $bill, string $action): string
{
    if (in_array($action, ["approve", "unapprove"], true)) return "VENDOR_BILLS:APPROVE";
    return (in_array($action, ["void", "resolve"], true) and $bill['vendorBills_approved'] !== null) ? "VENDOR_BILLS:APPROVE" : "VENDOR_BILLS:EDIT";
}

/** Why the user can't approve a bill, whatever their permissions, or null */
function vendorBillOwn(array $bill): ?string
{
    global $AUTH;
    if (!documentSettingsStored()['billsNotOwnApproval'] or !in_array($AUTH->data['users_userid'], [$bill['users_userid'], $bill['vendorBills_changedBy']])) return null;
    return "You entered or changed this bill, so someone else has to approve it";
}

/**
 * Does one of VENDOR_BILL_ACTIONS to a bill
 *
 * @return array|string ["status" => string, "warnings" => [string, ...]], or what's wrong
 */
function vendorBillSetStatus(int $id, string $action, string $reason = "")
{
    $result = vendorBillsLocked(function () use ($id, $action, $reason) {
        $bill = vendorBillById($id);
        if (!$bill) return "Bill not found";
        $settled = $bill['paid'] + $bill['discount'];
        if ($settled > 0 and in_array($action, ["void", "unapprove"], true)) return "Void what has been paid on this bill first";
        if (!isset(vendorBillActions($bill)[$action])) return "That can't be done to a bill that is " . strtolower($bill['status']['name']);
        if (VENDOR_BILL_ACTIONS[$action][2] and $reason === "") return "Say why";
        $lines = vendorBillLinesOf([$id])[$id];
        $because = $reason === "" ? "" : ": " . $reason;
        $warnings = [];
        if ($action == "submit" or $action == "approve") {
            $unbalanced = vendorBillUnbalanced($bill, $lines);
            if ($unbalanced) return $unbalanced;
        }
        switch ($action) {
            case "submit":
                vendorBillUpdateStatus($id, ["vendorBills_status" => "awaiting"], "SUBMIT", "Submitted for approval" . $because);
                vendorBillAutoApprove(vendorBillById($id));
                break;
            case "approve":
                $own = vendorBillOwn($bill);
                if ($own) return $own;
                $warnings = array_merge(array_column(vendorBillMatch($bill, $lines)['problems'], "text"), vendorBillPaperwork($bill['vendors_id']));
                global $AUTH;
                vendorBillUpdateStatus($id, ["vendorBills_status" => "approved", "vendorBills_approved" => date("Y-m-d H:i:s"), "vendorBills_approvedBy" => $AUTH->data['users_userid']], "APPROVE", "Approved" . $because . (count($warnings) > 0 ? ". Warned: " . implode("; ", $warnings) : ""));
                break;
            case "sendBack":
                vendorBillUpdateStatus($id, ["vendorBills_status" => "draft"], "SEND-BACK", "Went back to draft" . $because);
                break;
            case "unapprove":
                vendorBillUpdateStatus($id, ["vendorBills_status" => "awaiting", "vendorBills_approved" => null, "vendorBills_approvedBy" => null], "UNAPPROVE", "Approval taken back" . $because);
                break;
            case "dispute":
                vendorBillUpdateStatus($id, ["vendorBills_status" => "disputed", "vendorBills_statusReason" => $reason], "DISPUTE", "Disputed" . $because);
                break;
            case "resolve":
                vendorBillUpdateStatus($id, ["vendorBills_status" => $bill['vendorBills_approved'] !== null ? "approved" : "awaiting", "vendorBills_statusReason" => null], "RESOLVE", "Dispute resolved" . $because);
                break;
            case "void":
                vendorBillUpdateStatus($id, ["vendorBills_status" => "void", "vendorBills_statusReason" => $reason], "VOID", "Voided" . $because);
                break;
        }
        vendorBillsRecount([$id]);
        return ["warnings" => $warnings, "orders" => array_column($lines, "purchaseOrders_id")];
    });
    if (is_string($result)) return $result;
    vendorBillsCloseOrders($result['orders']);
    return ["status" => vendorBillById($id)['vendorBills_status'], "warnings" => $result['warnings']];
}

/** Sets the status of approved bills from what has been paid on them */
function vendorBillsRecount(array $billIds): void
{
    global $DBLIB;
    foreach (array_unique($billIds) as $id) {
        $bill = vendorBillById($id);
        if (!$bill or !in_array($bill['vendorBills_status'], ["approved", "partPaid", "paid"], true)) continue;
        $status = $bill['balance'] == 0 ? "paid" : ($bill['paid'] + $bill['discount'] > 0 ? "partPaid" : "approved");
        if ($status == $bill['vendorBills_status']) continue;
        $DBLIB->where("vendorBills_id", $id);
        if (!$DBLIB->update("vendorBills", ["vendorBills_status" => $status])) throw new Exception("Could not change the bill's status");
    }
}

/** What is missing or expired of the paperwork that the business requires of a vendor: such as "W-9 missing". None if it doesn't keep any */
function vendorBillPaperwork($vendorId): array
{
    if (!$vendorId) return [];
    return array_values(array_column(array_filter(vendorPaperworkWarnings([$vendorId])[$vendorId], fn($warning) => $warning['required'] and $warning['problem'] != "expiring"), "text"));
}

/** Whether a purchase order has nothing left to do: all of it has come (and gone back, if it's rented), been billed and been paid. $figures is its own from vendorBillsOfOrders() */
function vendorBillOrderDone(array $purchaseOrder, array $figures): bool
{
    if ($purchaseOrder['purchaseOrders_status'] != "received" or $figures['billed'] == 0 or $figures['unpaid'] > 0) return false;
    if ($figures['billed'] + vendorBillTolerance($figures['received']['total']) < $figures['received']['total']) return false;
    return purchaseOrdersWithReceiving([$purchaseOrder])[0]['toReturn'] === null;
}

/** Closes those of these purchase orders that have nothing left to do, if the business has that done automatically. Call it outside any transaction */
function vendorBillsCloseOrders(array $purchaseOrderIds): void
{
    if (!documentSettingsStored()['poAutoClose']) return;
    foreach (array_unique(array_filter($purchaseOrderIds)) as $id) {
        $purchaseOrder = purchaseOrderById($id);
        if ($purchaseOrder and vendorBillOrderDone($purchaseOrder, vendorBillsOfOrders([$purchaseOrder])[$id])) purchaseOrderSetStatus($id, "closed", "Closed automatically, as everything has been received, billed and paid");
    }
}

/**
 * A page of the business's bills, or all of them
 *
 * @param array $filters any of status (or "open" for any that something is owed on), vendor, payee (a vendorPayeeKey()), due (one of VENDOR_BILL_DUE), project and q (part of the number or of who it is from), as sent in a request
 * @param int|null $page null for all of them
 * @return array ["bills" => rows as vendorBillRows() gives, each with its "lines", "pages" => int]
 */
function vendorBillsList(array $filters, ?int $page = 1, int $pageLimit = 20): array
{
    global $DBLIB, $AUTH;
    $filters = array_filter($filters, fn($value) => is_scalar($value) and trim((string) $value) !== "");
    $where = ["1=1"];
    $params = [];
    $open = "vendorBills_status IN ('" . implode("','", array_keys(array_filter(VENDOR_BILL_STATUSES, fn($status) => $status['open']))) . "')";
    $status = $filters['status'] ?? null;
    if ($status !== null) {
        $where[] = $status === "open" ? $open : "vendorBills_status = ?";
        if ($status !== "open") $params[] = (string) $status;
    }
    if (isset($filters['vendor'])) {
        $where[] = "vendorBills.vendors_id = ?";
        $params[] = (string) $filters['vendor'];
    }
    if (isset($filters['payee']) and preg_match('/^(vendor|user|name):/', (string) $filters['payee'])) {
        [$where[], $more] = vendorPayeeWhere(mb_strtolower((string) $filters['payee']), "vendorBills");
        array_push($params, ...$more);
    }
    if (isset($filters['project'])) {
        $where[] = "EXISTS (SELECT 1 FROM vendorBillLines LEFT JOIN purchaseOrders ON vendorBillLines.purchaseOrders_id = purchaseOrders.purchaseOrders_id WHERE vendorBillLines.vendorBills_id = vendorBills.vendorBills_id AND vendorBillLines_deleted = 0 AND COALESCE(vendorBillLines.projects_id, purchaseOrders.projects_id) = ?)";
        $params[] = (string) $filters['project'];
    }
    if (isset($filters['q'])) {
        $like = "%" . addcslashes(trim((string) $filters['q']), "%_\\") . "%";
        $where[] = "(vendorBills_number LIKE ? OR vendorBills_payeeName LIKE ?)";
        array_push($params, $like, $like);
    }
    $order = "vendorBills.vendorBills_date DESC, vendorBills.vendorBills_id DESC";
    if (isset(VENDOR_BILL_DUE[$filters['due'] ?? ""])) {
        $due = $filters['due'];
        $where[] = $open;
        $where[] = ["overdue" => "vendorBills_dueDate < ?", "week" => "vendorBills_dueDate BETWEEN ? AND ?", "later" => "vendorBills_dueDate > ?", "none" => "vendorBills_dueDate IS NULL"][$due];
        array_push($params, ...["overdue" => [date("Y-m-d")], "week" => [date("Y-m-d"), date("Y-m-d", strtotime("+7 days"))], "later" => [date("Y-m-d", strtotime("+7 days"))], "none" => []][$due]);
        $order = "vendorBills.vendorBills_dueDate ASC, vendorBills.vendorBills_id ASC";
    }
    $where = implode(" AND ", $where);
    $count = $DBLIB->rawQueryOne("SELECT COUNT(*) AS bills FROM vendorBills WHERE instances_id = ? AND vendorBills_deleted = 0 AND (" . $where . ")", [$AUTH->data['instance']['instances_id'], ...$params])['bills'] ?? 0;
    $bills = vendorBillRows($where, $params, $order, $page === null ? null : [($page - 1) * $pageLimit, $pageLimit]);
    $lines = vendorBillLinesOf(array_column($bills, "vendorBills_id"));
    foreach ($bills as &$bill) $bill['lines'] = $lines[$bill['vendorBills_id']];
    return ["bills" => $bills, "pages" => intval(ceil($count / $pageLimit))];
}

/**
 * Purchase orders that more has been received of than billed, oldest first: their rows, each with its "figures" from
 * vendorBillsOfOrders() and "unbilled". Closed ones are finished with, so aren't here
 */
function vendorBillsUnbilled($vendorId = null): array
{
    $where = "purchaseOrders.purchaseOrders_status IN ('" . implode("','", PURCHASE_ORDER_RECEIVABLE) . "') AND EXISTS (SELECT 1 FROM purchaseOrderReceipts WHERE purchaseOrderReceipts.purchaseOrders_id = purchaseOrders.purchaseOrders_id AND purchaseOrderReceipts_deleted = 0 AND purchaseOrderReceipts_type = 'receipt')";
    $purchaseOrders = purchaseOrderRows($where . ($vendorId ? " AND purchaseOrders.vendors_id = ?" : ""), $vendorId ? [intval($vendorId)] : []);
    $figures = vendorBillsOfOrders($purchaseOrders);
    foreach ($purchaseOrders as &$purchaseOrder) {
        $purchaseOrder['figures'] = $figures[$purchaseOrder['purchaseOrders_id']];
        $purchaseOrder['unbilled'] = $purchaseOrder['figures']['received']['total'] - $purchaseOrder['figures']['billed'];
    }
    unset($purchaseOrder);
    return array_reverse(array_values(array_filter($purchaseOrders, fn($purchaseOrder) => $purchaseOrder['unbilled'] > vendorBillTolerance($purchaseOrder['figures']['received']['total']))));
}

/**
 * The purchase orders that a payee's bill can be for, for the form: those that have been issued, newest first, and any in
 * $keep whatever their status
 */
function vendorBillOrderChoices(string $payee, array $keep = []): array
{
    [$where, $params] = vendorPayeeWhere($payee, "purchaseOrders");
    $issued = array_keys(array_filter(PURCHASE_ORDER_STATUSES, fn($status) => $status['issued'] and $status['editable']));
    $keep = implode(",", array_map("intval", [0, ...array_filter($keep)]));
    //Closed ones too, as a bill can come late, but only recent ones
    $purchaseOrders = purchaseOrderRows("(" . $where . " AND (purchaseOrders.purchaseOrders_status IN ('" . implode("','", $issued) . "') OR (purchaseOrders.purchaseOrders_status = 'closed' AND purchaseOrders.purchaseOrders_created > ?))) OR purchaseOrders.purchaseOrders_id IN ($keep)", [...$params, date("Y-m-d", strtotime("-1 year"))], 200);
    $figures = vendorBillsOfOrders($purchaseOrders);
    return array_map(function ($purchaseOrder) use ($figures) {
        $figure = $figures[$purchaseOrder['purchaseOrders_id']];
        $lines = [];
        foreach ($figure['receiptLines'] as $id => $line) $lines[] = ["id" => $id, "description" => $line['description'], "date" => regionDate($line['date']), "quantity" => $line['quantity'], "amount" => $line['amount'], "billed" => $line['billed']];
        return ["id" => $purchaseOrder['purchaseOrders_id'], "number" => $purchaseOrder['number'], "type" => $purchaseOrder['type']['name'], "project" => $purchaseOrder['projects_name'], "terms" => $purchaseOrder['purchaseOrders_terms'], "ordered" => $figure['ordered']['total'],
            "received" => array_intersect_key($figure['received'], array_flip(["subtotal", "tax", "shipping", "total"])), "billed" => $figure['billed'], "receiptLines" => $lines];
    }, $purchaseOrders);
}

/**
 * What expense lines of approved bills add to what projects cost, by project ID, for those with any. Lines for purchase
 * orders aren't in it, as the project's own lines have what those cost
 */
function vendorBillsProjectCosts(array $projectIds, ?int $instanceId = null): array
{
    global $DBLIB, $AUTH;
    if (count($projectIds) == 0) return [];
    $rows = $DBLIB->rawQuery("SELECT vendorBillLines.projects_id, SUM(vendorBillLines_total) AS cost FROM vendorBillLines JOIN vendorBills USING (vendorBills_id)
        WHERE vendorBills.instances_id = ? AND vendorBills_deleted = 0 AND vendorBills_approved IS NOT NULL AND vendorBills_status != 'void' AND vendorBillLines_deleted = 0 AND vendorBillLines_addsCost = 1
        AND vendorBillLines.purchaseOrders_id IS NULL AND vendorBillLines.projects_id IN (" . implode(",", array_map("intval", $projectIds)) . ") GROUP BY vendorBillLines.projects_id", [$instanceId ?? $AUTH->data['instance']['instances_id']]) ?: [];
    return array_map("intval", array_column($rows, "cost", "projects_id"));
}

/**
 * What a project has bought, from its purchase orders that have been issued and the bills for them, and its expenses on bills:
 *   committed  what its purchase orders come to
 *   received   what has come of them
 *   billed     by bills that aren't drafts or void, for the purchase orders and as expenses
 *   paid       of those, with discounts for paying early
 *   expenses   how much of what is billed isn't on a purchase order
 */
function vendorBillsOfProject(int $projectId): array
{
    $issued = array_keys(array_filter(PURCHASE_ORDER_STATUSES, fn($status) => $status['issued']));
    $sums = ["committed" => 0, "received" => 0, "billed" => 0, "paid" => 0, "expenses" => 0];
    foreach (vendorBillsOfOrders(purchaseOrderRows("purchaseOrders.projects_id = ? AND purchaseOrders.purchaseOrders_status IN ('" . implode("','", $issued) . "')", [$projectId])) as $figures) {
        $sums['committed'] += $figures['ordered']['total'];
        $sums['received'] += $figures['received']['total'];
        $sums['billed'] += $figures['billed'];
        $sums['paid'] += $figures['paid'];
    }
    foreach (vendorBillsList(["project" => $projectId], null)['bills'] as $bill) {
        if (in_array($bill['vendorBills_status'], ["draft", "void"], true)) continue;
        foreach ($bill['lines'] as $line) {
            if ($line['purchaseOrders_id'] or $line['projects_id'] != $projectId) continue;
            $sums['expenses'] += intval($line['vendorBillLines_total']);
            $sums['billed'] += intval($line['vendorBillLines_total']);
            $sums['paid'] += vendorBillLinePaid($bill, $line);
        }
    }
    return $sums;
}

/** A payee from a request, as columns of $table: one of vendors_id, payeeUser or payeeName. Ends the request if it isn't valid */
function vendorPayeeFromPost(string $table): array
{
    global $AUTH;
    if (($_POST['vendors_id'] ?? "") !== "" and !$AUTH->instancePermissionCheck("VENDORS:VIEW")) finish(false, ["code" => "AUTH-ERROR", "message" => "You don't have permission to see vendors"]);
    $payee = purchaseOrderPayee($_POST['vendors_id'] ?? null, $_POST['payeeUser'] ?? null, $_POST['payeeName'] ?? null);
    if (is_string($payee)) finish(false, ["code" => "PARAM-ERROR", "message" => $payee == "Choose one vendor, person or name for the purchase order" ? "Choose who it's from" : $payee]);
    return ["vendors_id" => $payee['vendors_id'], $table . "_payeeUser" => $payee['purchaseOrders_payeeUser'], $table . "_payeeName" => $payee['purchaseOrders_payeeName']];
}

/**
 * A bill in a request, checked and ready for vendorBillSave(). Ends the request if it isn't valid. When changing one, only
 * what was sent is there.
 *
 * Lines are sent as "lines", a JSON list of {purchaseOrder, receiptLine, project, addsCost, description, quantity, amount}:
 * "purchaseOrder" is an ID, or left out for an expense. The amount can be left out if there is only one line, and is then
 * the rest of the bill.
 *
 * @param array|null $bill the one being changed
 * @return array [its columns, its lines or null]
 */
function vendorBillFromPost(?array $bill = null): array
{
    global $DBLIB, $AUTH;
    $invalid = function ($message) { finish(false, ["code" => "PARAM-ERROR", "message" => $message]); };
    $currency = $AUTH->data['instance']['instances_config_currency'];
    $fields = [];
    if (!$bill or array_intersect_key($_POST, ["vendors_id" => 1, "payeeUser" => 1, "payeeName" => 1])) $fields = vendorPayeeFromPost("vendorBills");
    $payee = vendorPayeeKey($fields ?: $bill, "vendorBills");

    if (!$bill or isset($_POST['number'])) {
        $number = $_POST['number'] ?? "";
        if (!is_string($number) or trim($number) === "" or mb_strlen(trim($number)) > 200) $invalid("Enter the bill's number, up to 200 characters");
        $fields['vendorBills_number'] = trim($number);
    }
    if (!$bill or isset($_POST['date'])) {
        $fields['vendorBills_date'] = vendorPaperworkDate($_POST['date'] ?? null);
        if (!$fields['vendorBills_date']) $invalid("Enter the bill's date");
    }
    if (!$bill or isset($_POST['amount'])) {
        $amount = moneyInputParse($_POST['amount'] ?? null, $currency);
        if (!$amount or $amount > PURCHASE_ORDER_AMOUNT_LIMIT) $invalid("Enter the bill's total, like 250.00");
        $fields['vendorBills_amount'] = intval($amount);
    }
    foreach (["tax" => "sales tax", "shipping" => "shipping"] as $field => $name) {
        if (!isset($_POST[$field])) continue;
        $amount = moneyInputParse($_POST[$field], $currency);
        if ($amount === false or $amount > PURCHASE_ORDER_AMOUNT_LIMIT) $invalid("The " . $name . " isn't an amount");
        $fields['vendorBills_' . $field] = $amount === null ? null : intval($amount);
    }
    foreach (["terms" => 200, "note" => 5000] as $field => $limit) {
        if (!isset($_POST[$field])) continue;
        if (!is_string($_POST[$field]) or mb_strlen(trim($_POST[$field])) > $limit) $invalid("The " . $field . ($field == "terms" ? " are" : " is") . " too long");
        $fields['vendorBills_' . $field] = purchaseOrderTidy([$_POST[$field]])[0];
    }

    $lines = null;
    $orders = [];
    if ($bill and !isset($_POST['lines']) and $payee !== vendorPayeeKey($bill, "vendorBills") and count(array_filter(array_column(vendorBillLinesOf([$bill['vendorBills_id']])[$bill['vendorBills_id']], "purchaseOrders_id"))) > 0) $invalid("The bill's purchase orders are for someone else. Take them off it first");
    if (isset($_POST['lines'])) {
        $sent = is_string($_POST['lines']) ? json_decode($_POST['lines'], true) : null;
        if (!is_array($sent) or count($sent) > VENDOR_BILL_LINE_LIMIT) $invalid("Those lines aren't valid");
        $kept = $bill ? vendorBillLinesOf([$bill['vendorBills_id']])[$bill['vendorBills_id']] : [];
        $lines = [];
        foreach (array_values($sent) as $i => $line) {
            if (!is_array($line)) $invalid("Those lines aren't valid");
            foreach ($line as $value) if ($value !== null and !is_scalar($value)) $invalid("Those lines aren't valid");
            $on = " on line " . ($i + 1);
            $row = ["purchaseOrders_id" => null, "purchaseOrderReceiptLines_id" => null, "projects_id" => null, "vendorBillLines_addsCost" => 1];
            $row['vendorBillLines_description'] = purchaseOrderTidy([(string) ($line['description'] ?? "")])[0];
            if (mb_strlen((string) $row['vendorBillLines_description']) > 500) $invalid("The description" . $on . " is too long");
            $row['vendorBillLines_quantity'] = purchaseOrderDecimal($line['quantity'] ?? null, PURCHASE_ORDER_QUANTITY_LIMIT);
            if ($row['vendorBillLines_quantity'] === false) $invalid("The quantity" . $on . " isn't a number");
            if (($line['purchaseOrder'] ?? "") !== "") {
                $purchaseOrder = purchaseOrderById($line['purchaseOrder']);
                $isKept = ($purchaseOrder and in_array($purchaseOrder['purchaseOrders_id'], array_column($kept, "purchaseOrders_id")));
                if (!$purchaseOrder or (!$isKept and !$AUTH->instancePermissionCheck("PURCHASE_ORDERS:VIEW"))) $invalid("Purchase order not found" . $on);
                if (vendorPayeeKey($purchaseOrder, "purchaseOrders") !== $payee and (!$isKept or isset($fields['vendorBills_payeeName']) and vendorPayeeKey($fields, "vendorBills") !== vendorPayeeKey($bill, "vendorBills"))) $invalid($purchaseOrder['number'] . " is for " . $purchaseOrder['purchaseOrders_payeeName'] . ", not who the bill is from");
                if (!$isKept and !$purchaseOrder['status']['issued']) $invalid("Issue " . $purchaseOrder['number'] . " before adding a bill for it");
                $row['purchaseOrders_id'] = $purchaseOrder['purchaseOrders_id'];
                $orders[] = $purchaseOrder;
                if (($line['receiptLine'] ?? "") !== "") {
                    $receiptLine = $DBLIB->rawQueryOne("SELECT purchaseOrderReceiptLines_id, purchaseOrderReceipts_deleted FROM purchaseOrderReceiptLines JOIN purchaseOrderReceipts USING (purchaseOrderReceipts_id) WHERE purchaseOrderReceipts_type = 'receipt' AND purchaseOrders_id = ? AND purchaseOrderReceiptLines_id = ?", [$purchaseOrder['purchaseOrders_id'], (string) $line['receiptLine']]);
                    if (!$receiptLine or ($receiptLine['purchaseOrderReceipts_deleted'] == 1 and !in_array($receiptLine['purchaseOrderReceiptLines_id'], array_column($kept, "purchaseOrderReceiptLines_id")))) $invalid("What was received" . $on . " is no longer there. Reload the page and try again");
                    $row['purchaseOrderReceiptLines_id'] = $receiptLine['purchaseOrderReceiptLines_id'];
                }
            } else {
                if ($row['vendorBillLines_description'] === null) $invalid("Choose a purchase order or say what the expense is" . $on);
                if (($line['project'] ?? "") !== "") {
                    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
                    $DBLIB->where("projects_deleted", 0);
                    $DBLIB->where("projects_id", (string) $line['project']);
                    $project = $DBLIB->getOne("projects", ["projects_id"]);
                    if (!$project or (!$AUTH->instancePermissionCheck("PROJECTS:VIEW") and !in_array($project['projects_id'], array_column($kept, "projects_id")))) $invalid("Project not found" . $on);
                    if (!in_array($project['projects_id'], array_column($kept, "projects_id"))) projectTypeRefuse($project['projects_id'], "purchasing");
                    $row['projects_id'] = $project['projects_id'];
                    $row['vendorBillLines_addsCost'] = in_array($line['addsCost'] ?? true, [false, 0, "0", "false", ""], true) ? 0 : 1;
                }
            }
            $amount = moneyInputParse($line['amount'] ?? null, $currency);
            if ($amount === null and count($sent) == 1) $amount = max(0, ($fields['vendorBills_amount'] ?? $bill['vendorBills_amount']) - intval(array_replace($bill ?? [], $fields)['vendorBills_tax'] ?? 0) - intval(array_replace($bill ?? [], $fields)['vendorBills_shipping'] ?? 0));
            if ($amount === null or $amount === false or $amount > PURCHASE_ORDER_AMOUNT_LIMIT) $invalid("Enter the amount" . $on);
            $row['vendorBillLines_amount'] = intval($amount);
            $lines[] = $row;
        }
    }

    //The terms start as the first purchase order's, or the vendor's, and the due date is worked out from them unless it's typed
    if (!$bill and !isset($_POST['terms'])) $fields['vendorBills_terms'] = $orders[0]['purchaseOrders_terms'] ?? vendorById($fields['vendors_id'])['vendors_terms'] ?? null;
    if (($_POST['dueDate'] ?? "") !== "") {
        $fields['vendorBills_dueDate'] = vendorPaperworkDate($_POST['dueDate']);
        if (!$fields['vendorBills_dueDate']) $invalid("The due date isn't a date");
    } elseif (!$bill or isset($_POST['dueDate'])) {
        $whole = array_replace($bill ?? [], $fields);
        $fields['vendorBills_dueDate'] = vendorBillTerms($whole['vendorBills_terms'], $whole['vendorBills_date'])['dueDate'];
    }
    return [$fields, $lines];
}
