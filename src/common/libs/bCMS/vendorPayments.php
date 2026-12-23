<?php
require_once __DIR__ . '/vendorBills.php';

/**
 * What the business pays on vendor bills (vendorBills.php), and credits that vendors give it. It is only a record: nothing
 * is sent to a bank. Money is in minor units of the business's currency.
 *
 * A payment is to one vendor and can go to several of its bills. Each vendorPaymentAllocations row is what went to one
 * bill, with any discount taken off that bill as well for paying early. What isn't on a bill is credit with the vendor,
 * whether the payment was for too much, was made in advance, or is a credit the vendor gave, and can be used on its bills
 * later. Only approved bills can be paid, and never for more than is owed on them.
 *
 * Voiding a payment takes it off its bills, which are then owed again. It and why it was voided stay in the history.
 *
 * vendorPaymentRecord(), vendorPaymentApply() and vendorPaymentVoid() are the only things that should write to the tables.
 * They don't check permissions.
 */

const VENDOR_PAYMENT_METHODS = ["Check", "ACH", "Card", "Cash", "Other"]; //Suggestions. Any other can be typed
//How late a bill is, for the payables page: each column's name and the most days overdue in it
const VENDOR_AGING = ["current" => ["Current", 0], "days30" => ["1–30 days", 30], "days60" => ["31–60 days", 60], "days90" => ["61–90 days", 90], "older" => ["Over 90 days", PHP_INT_MAX]];

/**
 * Payments and credits of the business, newest first, each with:
 *   bills      what went to each: vendorPaymentAllocations rows with the bill's number. A voided payment's are those it had
 *   applied, discount   the sums of those, or 0 if it is voided
 *   unapplied  what is still to be used
 *   recordedByName, voidedByName
 *
 * @param string $where SQL, with ? for each of $params
 */
function vendorPaymentRows(string $where = "1=1", array $params = [], ?int $limit = null): array
{
    global $DBLIB, $AUTH;
    $payments = $DBLIB->rawQuery("SELECT vendorPayments.*, TRIM(CONCAT(COALESCE(recorder.users_name1, ''), ' ', COALESCE(recorder.users_name2, ''))) AS recordedByName, TRIM(CONCAT(COALESCE(voider.users_name1, ''), ' ', COALESCE(voider.users_name2, ''))) AS voidedByName
        FROM vendorPayments LEFT JOIN users recorder ON vendorPayments.users_userid = recorder.users_userid LEFT JOIN users voider ON vendorPayments.vendorPayments_voidedBy = voider.users_userid
        WHERE vendorPayments.instances_id = ? AND (" . $where . ") ORDER BY vendorPayments_date DESC, vendorPayments_id DESC" . ($limit ? " LIMIT " . $limit : ""), [$AUTH->data['instance']['instances_id'], ...$params]) ?: [];
    if (count($payments) == 0) return [];
    $allocations = [];
    foreach ($DBLIB->rawQuery("SELECT vendorPaymentAllocations.*, vendorBills_number FROM vendorPaymentAllocations JOIN vendorBills USING (vendorBills_id) WHERE vendorPayments_id IN (" . implode(",", array_map("intval", array_column($payments, "vendorPayments_id"))) . ") ORDER BY vendorPaymentAllocations_id") ?: [] as $allocation) $allocations[$allocation['vendorPayments_id']][] = $allocation;
    foreach ($payments as &$payment) {
        $payment['vendorPayments_amount'] = intval($payment['vendorPayments_amount']);
        $payment['bills'] = $allocations[$payment['vendorPayments_id']] ?? [];
        $live = $payment['vendorPayments_deleted'] ? [] : $payment['bills'];
        $payment['applied'] = array_sum(array_map("intval", array_column($live, "vendorPaymentAllocations_amount")));
        $payment['discount'] = array_sum(array_map("intval", array_column($live, "vendorPaymentAllocations_discount")));
        $payment['unapplied'] = $payment['vendorPayments_deleted'] ? 0 : $payment['vendorPayments_amount'] - $payment['applied'];
        $payment['payee'] = vendorPayeeKey($payment, "vendorPayments");
    }
    return $payments;
}

/** One of the business's payments or credits, or null. The ID can be as it was sent in a request */
function vendorPaymentById($id): ?array
{
    if (!is_scalar($id) or !ctype_digit((string) $id)) return null;
    return vendorPaymentRows("vendorPayments_id = ?", [intval($id)])[0] ?? null;
}

/** The payments and credits that went to a bill, with those that have been voided */
function vendorPaymentsOfBill(int $billId): array
{
    return vendorPaymentRows("EXISTS (SELECT 1 FROM vendorPaymentAllocations WHERE vendorPaymentAllocations.vendorPayments_id = vendorPayments.vendorPayments_id AND vendorBills_id = ?)", [$billId]);
}

/** Payments and credits with something still to be used: a payee's, from vendorPayeeKey(), or everyone's. Oldest first */
function vendorCredits(?string $payee = null): array
{
    [$where, $params] = $payee === null ? ["1=1", []] : vendorPayeeWhere($payee, "vendorPayments");
    $unused = "vendorPayments_amount > (SELECT COALESCE(SUM(vendorPaymentAllocations_amount), 0) FROM vendorPaymentAllocations WHERE vendorPaymentAllocations.vendorPayments_id = vendorPayments.vendorPayments_id AND vendorPaymentAllocations_deleted = 0)";
    return array_reverse(vendorPaymentRows("vendorPayments_deleted = 0 AND $where AND $unused", $params));
}

/** How the business has paid, for suggestions: the usual ways and others it has typed */
function vendorPaymentMethods(): array
{
    global $DBLIB, $AUTH;
    $used = $DBLIB->rawQuery("SELECT vendorPayments_method, MAX(vendorPayments_id) AS last FROM vendorPayments WHERE instances_id = ? AND vendorPayments_deleted = 0 AND vendorPayments_method IS NOT NULL GROUP BY vendorPayments_method ORDER BY last DESC LIMIT 20", [$AUTH->data['instance']['instances_id']]) ?: [];
    $methods = VENDOR_PAYMENT_METHODS;
    foreach (array_column($used, "vendorPayments_method") as $method) if (!in_array(mb_strtolower($method), array_map("mb_strtolower", $methods), true)) $methods[] = $method;
    return $methods;
}

/**
 * Checks what is to go to bills
 *
 * @param array $allocations [bill ID => ["amount" => int, "discount" => int], ...]
 * @param string|null $payee who the bills have to be from, or null for whoever the first is
 * @return array|string the bills by ID, or what's wrong
 */
function vendorPaymentBills(array $allocations, ?string $payee)
{
    $bills = [];
    foreach ($allocations as $billId => $allocation) {
        $bill = vendorBillById($billId);
        if (!$bill) return "Bill not found";
        $name = "Bill " . $bill['vendorBills_number'];
        $payee ??= $bill['payee'];
        if ($bill['payee'] !== $payee) return $name . " is from someone else. A payment can only be to one vendor";
        if (!in_array($bill['vendorBills_status'], VENDOR_BILL_PAYABLE, true)) return $name . " is " . strtolower($bill['status']['name']) . ". Only approved bills can be paid";
        if ($allocation['amount'] + $allocation['discount'] <= 0) return "Enter how much goes to bill " . $bill['vendorBills_number'];
        if ($allocation['amount'] + $allocation['discount'] > $bill['balance']) return "Only " . purchaseOrderAmount($bill['balance']) . " is owed on bill " . $bill['vendorBills_number'];
        $bills[$bill['vendorBills_id']] = $bill;
    }
    return $bills;
}

/** Adds allocations that vendorPaymentBills() has checked. $what is for the bills' history, such as "Paid $50.00 by check" */
function vendorPaymentAllocate(int $paymentId, array $allocations, string $date, callable $what): void
{
    global $DBLIB, $AUTH;
    foreach ($allocations as $billId => $allocation) {
        if (!$DBLIB->insert("vendorPaymentAllocations", ["vendorPayments_id" => $paymentId, "vendorBills_id" => $billId, "vendorPaymentAllocations_amount" => $allocation['amount'], "vendorPaymentAllocations_discount" => $allocation['discount'], "vendorPaymentAllocations_date" => $date,
            "users_userid" => $AUTH->data['users_userid'], "vendorPaymentAllocations_created" => date("Y-m-d H:i:s")])) throw new Exception("Could not record what went to a bill");
        vendorBillLog($billId, "PAY", $what($allocation['amount']) . ($allocation['discount'] > 0 ? ", with " . purchaseOrderAmount($allocation['discount']) . " off for paying early" : ""));
    }
    vendorBillsRecount(array_keys($allocations));
}

/** The purchase orders that bills are for, which paying them might finish */
function vendorPaymentOrders(array $billIds): array
{
    return array_filter(array_merge([], ...array_map(fn($lines) => array_column($lines, "purchaseOrders_id"), array_values(vendorBillLinesOf($billIds)))));
}

/**
 * Records a payment, or a credit that a vendor gave
 *
 * @param array $payment its vendorPayments_ columns: type, date, amount, method, reference, note
 * @param array $allocations as vendorPaymentBills() takes. What is left over is credit
 * @param array|null $payee vendors_id, vendorPayments_payeeUser and vendorPayments_payeeName. Needed if there are no bills
 * @return array|string ["id" => int, "unapplied" => int, "warnings" => [string, ...]], or what's wrong
 */
function vendorPaymentRecord(array $payment, array $allocations, ?array $payee = null)
{
    $result = vendorBillsLocked(function () use ($payment, $allocations, $payee) {
        global $DBLIB, $AUTH, $bCMS;
        $bills = vendorPaymentBills($allocations, $payee ? vendorPayeeKey($payee, "vendorPayments") : null);
        if (is_string($bills)) return $bills;
        if (!$payee) {
            if (count($bills) == 0) return "Choose who it's for";
            $bill = reset($bills);
            $payee = ["vendors_id" => $bill['vendors_id'], "vendorPayments_payeeUser" => $bill['vendorBills_payeeUser'], "vendorPayments_payeeName" => $bill['vendorBills_payeeName']];
        }
        $isCredit = $payment['vendorPayments_type'] == "credit";
        $applied = array_sum(array_column($allocations, "amount"));
        if ($payment['vendorPayments_amount'] < $applied) return "The bills come to " . purchaseOrderAmount($applied) . ", which is more than the " . ($isCredit ? "credit" : "payment");
        //A discount can be all there is to a bill's allocation, but a payment has to be for something
        if ($payment['vendorPayments_amount'] <= 0) return "Enter the amount, like 250.00";
        $warnings = $isCredit ? [] : vendorBillPaperwork($payee['vendors_id']);
        if (count($warnings) > 0 and documentSettingsStored()['billsBlockPaperwork']) return $payee['vendorPayments_payeeName'] . " can't be paid until their paperwork is up to date: " . implode(", ", $warnings);
        $id = $DBLIB->insert("vendorPayments", $payment + $payee + ["instances_id" => $AUTH->data['instance']['instances_id'], "users_userid" => $AUTH->data['users_userid'], "vendorPayments_created" => date("Y-m-d H:i:s")]);
        if (!$id) throw new Exception("Could not record the payment");
        $how = ($payment['vendorPayments_method'] ? " by " . $payment['vendorPayments_method'] : "") . ($payment['vendorPayments_reference'] ? " (" . $payment['vendorPayments_reference'] . ")" : "");
        vendorPaymentAllocate($id, $allocations, $payment['vendorPayments_date'], fn($amount) => ($isCredit ? "Used " . purchaseOrderAmount($amount) . " of a credit" : "Paid " . purchaseOrderAmount($amount)) . $how . (count($warnings) > 0 ? ". Warned: " . implode("; ", $warnings) : ""));
        $bCMS->auditLog("INSERT", "vendorPayments", ($isCredit ? "Credit of " : "Payment of ") . purchaseOrderAmount($payment['vendorPayments_amount']) . $how, $AUTH->data['users_userid'], null, null, $id);
        return ["id" => $id, "unapplied" => $payment['vendorPayments_amount'] - $applied, "warnings" => $warnings];
    });
    if (is_array($result)) vendorBillsCloseOrders(vendorPaymentOrders(array_keys($allocations)));
    return $result;
}

/** Uses what is left of a payment or credit on bills. Returns ["unapplied" => int], or what's wrong */
function vendorPaymentApply(int $id, array $allocations, string $date)
{
    $result = vendorBillsLocked(function () use ($id, $allocations, $date) {
        global $AUTH, $bCMS;
        $payment = vendorPaymentById($id);
        if (!$payment or $payment['vendorPayments_deleted']) return "Credit not found";
        if (count($allocations) == 0) return "Choose a bill";
        $bills = vendorPaymentBills($allocations, $payment['payee']);
        if (is_string($bills)) return $bills;
        $applied = array_sum(array_column($allocations, "amount"));
        if ($applied > $payment['unapplied']) return "Only " . purchaseOrderAmount($payment['unapplied']) . " of the credit is left";
        vendorPaymentAllocate($id, $allocations, $date, fn($amount) => "Used " . purchaseOrderAmount($amount) . " of the credit from " . regionDate($payment['vendorPayments_date']) . ($payment['vendorPayments_reference'] ? " (" . $payment['vendorPayments_reference'] . ")" : ""));
        $bCMS->auditLog("APPLY", "vendorPayments", purchaseOrderAmount($applied) . " used on bills", $AUTH->data['users_userid'], null, null, $id);
        return ["unapplied" => $payment['unapplied'] - $applied];
    });
    if (is_array($result)) vendorBillsCloseOrders(vendorPaymentOrders(array_keys($allocations)));
    return $result;
}

/** Voids a payment or credit, so that what it paid is owed again. A purchase order that was closed stays closed. Returns what's wrong, or null */
function vendorPaymentVoid(int $id, string $reason): ?string
{
    $result = vendorBillsLocked(function () use ($id, $reason) {
        global $DBLIB, $AUTH, $bCMS;
        $payment = vendorPaymentById($id);
        if (!$payment) return "Payment not found";
        if ($payment['vendorPayments_deleted']) return "It has already been voided";
        if ($reason === "") return "Say why";
        $DBLIB->where("vendorPayments_id", $id);
        if (!$DBLIB->update("vendorPayments", ["vendorPayments_deleted" => 1, "vendorPayments_voided" => date("Y-m-d H:i:s"), "vendorPayments_voidedBy" => $AUTH->data['users_userid'], "vendorPayments_voidedReason" => $reason])) throw new Exception("Could not void the payment");
        $DBLIB->where("vendorPayments_id", $id);
        if (!$DBLIB->update("vendorPaymentAllocations", ["vendorPaymentAllocations_deleted" => 1])) throw new Exception("Could not void the payment");
        $name = $payment['vendorPayments_type'] == "credit" ? "Credit" : "Payment";
        foreach ($payment['bills'] as $allocation) vendorBillLog($allocation['vendorBills_id'], "VOID-PAYMENT", $name . " of " . purchaseOrderAmount(intval($allocation['vendorPaymentAllocations_amount'])) . " voided: " . $reason);
        vendorBillsRecount(array_column($payment['bills'], "vendorBills_id"));
        $bCMS->auditLog("VOID", "vendorPayments", $name . " of " . purchaseOrderAmount($payment['vendorPayments_amount']) . " voided: " . $reason, $AUTH->data['users_userid'], null, null, $id);
        return [];
    });
    return is_string($result) ? $result : null;
}

/** The column of VENDOR_AGING that a bill goes in, by its due date. One without a due date counts from the bill's own date */
function vendorBillAge(array $bill, ?string $today = null): string
{
    $days = intval((new DateTime($bill['vendorBills_dueDate'] ?? $bill['vendorBills_date']))->diff(new DateTime($today ?? "today"))->format("%r%a"));
    foreach (VENDOR_AGING as $key => [$name, $most]) if ($days <= $most) return $key;
}

/**
 * What the business owes, by who it owes it to. Bills count from when they are submitted for approval until they are paid
 *
 * @param string|null $payee only one, from vendorPayeeKey()
 * @return array [
 *   "payees" => largest first: "payee", "name", "vendors_id", "aging" (by VENDOR_AGING key), "total", "disputed" (of the total), "credit" (that can be used on what is owed) and "bills" (how many),
 *   "aging", "total", "disputed", "credit" => the sums of those,
 *   "week", "month" => the cash needed in the next 7 and 30 days, with what is overdue and without what is disputed,
 *   "awaiting" => how much of the total nobody has approved yet,
 *   "due" => the bills in "week", first due first]
 */
function vendorPayables(?string $payee = null): array
{
    $empty = ["aging" => array_fill_keys(array_keys(VENDOR_AGING), 0), "total" => 0, "disputed" => 0, "credit" => 0];
    $sums = $empty + ["week" => 0, "month" => 0, "awaiting" => 0, "due" => []];
    $payees = [];
    foreach (vendorBillsList(["status" => "open", "payee" => $payee], null)['bills'] as $bill) {
        if ($bill['balance'] == 0) continue;
        $key = $bill['payee'];
        $payees[$key] ??= ["payee" => $key, "name" => $bill['vendorBills_payeeName'], "vendors_id" => $bill['vendors_id'], "bills" => 0] + $empty;
        $payees[$key]['bills']++;
        $age = vendorBillAge($bill);
        $due = $bill['vendorBills_dueDate'] ?? $bill['vendorBills_date'];
        foreach ([&$payees[$key], &$sums] as &$to) {
            $to['aging'][$age] += $bill['balance'];
            $to['total'] += $bill['balance'];
            if ($bill['vendorBills_status'] == "disputed") $to['disputed'] += $bill['balance'];
        }
        unset($to);
        if ($bill['vendorBills_status'] == "awaiting") $sums['awaiting'] += $bill['balance'];
        if ($bill['vendorBills_status'] == "disputed") continue;
        if ($due <= date("Y-m-d", strtotime("+30 days"))) $sums['month'] += $bill['balance'];
        if ($due > date("Y-m-d", strtotime("+7 days"))) continue;
        $sums['week'] += $bill['balance'];
        $sums['due'][] = $bill;
    }
    foreach (vendorCredits($payee) as $credit) {
        $key = $credit['payee'];
        $payees[$key] ??= ["payee" => $key, "name" => $credit['vendorPayments_payeeName'], "vendors_id" => $credit['vendors_id'], "bills" => 0] + $empty;
        $payees[$key]['credit'] += $credit['unapplied'];
        $sums['credit'] += $credit['unapplied'];
    }
    usort($sums['due'], fn($one, $two) => ($one['vendorBills_dueDate'] ?? $one['vendorBills_date']) <=> ($two['vendorBills_dueDate'] ?? $two['vendorBills_date']));
    usort($payees, fn($one, $two) => $two['total'] <=> $one['total'] ?: strcasecmp($one['name'], $two['name']));
    return ["payees" => $payees] + $sums;
}

/**
 * What goes to bills, in a request: "bills", a JSON list of {bill, amount, discount}. Ends the request if it isn't valid
 *
 * @return array as vendorPaymentBills() takes
 */
function vendorPaymentAllocationsFromPost(): array
{
    global $AUTH;
    $invalid = function ($message) { finish(false, ["code" => "PARAM-ERROR", "message" => $message]); };
    if (!isset($_POST['bills']) or $_POST['bills'] === "") return [];
    $sent = is_string($_POST['bills']) ? json_decode($_POST['bills'], true) : null;
    if (!is_array($sent) or count($sent) > 500) $invalid("Those bills aren't valid");
    $allocations = [];
    foreach ($sent as $line) {
        if (!is_array($line) or !is_scalar($line['bill'] ?? null) or !ctype_digit((string) $line['bill']) or isset($allocations[intval($line['bill'])])) $invalid("Those bills aren't valid");
        foreach (["amount", "discount"] as $field) {
            $amount = is_scalar($line[$field] ?? "") ? moneyInputParse((string) ($line[$field] ?? ""), $AUTH->data['instance']['instances_config_currency']) : false;
            if ($amount === false or $amount > PURCHASE_ORDER_AMOUNT_LIMIT) $invalid("Enter amounts like 250.00");
            $allocations[intval($line['bill'])][$field] = intval($amount);
        }
    }
    return $allocations;
}

/** A payment or credit in a request, as vendorPaymentRecord() takes it. Ends the request if it isn't valid */
function vendorPaymentFromPost(string $type): array
{
    global $AUTH;
    $invalid = function ($message) { finish(false, ["code" => "PARAM-ERROR", "message" => $message]); };
    $payment = ["vendorPayments_type" => $type, "vendorPayments_date" => vendorPaperworkDate($_POST['date'] ?? null)];
    if (!$payment['vendorPayments_date']) $invalid("Enter the date");
    $amount = moneyInputParse($_POST['amount'] ?? null, $AUTH->data['instance']['instances_config_currency']);
    if (!$amount or $amount > PURCHASE_ORDER_AMOUNT_LIMIT) $invalid("Enter the amount, like 250.00");
    $payment['vendorPayments_amount'] = intval($amount);
    foreach (["method" => 50, "reference" => 200, "note" => 5000] as $field => $limit) {
        $value = $_POST[$field] ?? "";
        if (!is_string($value) or mb_strlen(trim($value)) > $limit) $invalid("The " . $field . " is too long");
        $payment['vendorPayments_' . $field] = purchaseOrderTidy([$value])[0];
    }
    return $payment;
}

/**
 * What the dialogs to pay bills and use credits need (twigIncludes/vendorPay.twig), or null if the user can't
 *
 * @param string|null $payee only this one, from vendorPayeeKey(), or everyone with a bill that can be paid
 * @return array|null ["payees" => [key => ["name", "vendors_id", "paperwork" => [what is wrong], "bills" => [...], "credits" => [...]], ...], "methods" => [string, ...], "blocked" => whether wrong paperwork stops payments, "locale" => for the browser to show money in]
 */
function vendorPayDialog(?string $payee = null): ?array
{
    global $AUTH;
    if (!$AUTH->instancePermissionCheck("VENDOR_BILLS:PAY")) return null;
    [$where, $params] = $payee === null ? ["1=1", []] : vendorPayeeWhere($payee, "vendorBills");
    $payees = [];
    foreach (vendorBillRows($where . " AND vendorBills_status IN ('" . implode("','", VENDOR_BILL_PAYABLE) . "')", $params, "vendorBills.vendorBills_dueDate IS NULL, vendorBills.vendorBills_dueDate ASC, vendorBills.vendorBills_id ASC") as $bill) {
        $payees[$bill['payee']] ??= ["name" => $bill['vendorBills_payeeName'], "vendors_id" => $bill['vendors_id'], "bills" => [], "credits" => []];
        $discount = vendorBillTerms($bill['vendorBills_terms'], $bill['vendorBills_date'])['discount'];
        $payees[$bill['payee']]['bills'][] = ["id" => $bill['vendorBills_id'], "number" => $bill['vendorBills_number'], "due" => $bill['vendorBills_dueDate'] ? regionDate($bill['vendorBills_dueDate']) : "", "overdue" => $bill['daysOverdue'] > 0, "balance" => $bill['balance'],
            "discount" => $discount ? vendorBillDiscount($bill, $discount['until']) : 0, "discountUntil" => $discount['until'] ?? null];
    }
    foreach (vendorCredits($payee) as $credit) if (isset($payees[$credit['payee']])) {
        $payees[$credit['payee']]['credits'][] = ["id" => $credit['vendorPayments_id'], "left" => $credit['unapplied'], "name" => ($credit['vendorPayments_type'] == "credit" ? "Credit" : "Payment") . " of " . regionDate($credit['vendorPayments_date']) . ($credit['vendorPayments_reference'] ? " (" . $credit['vendorPayments_reference'] . ")" : "")];
    }
    foreach ($payees as &$one) $one['paperwork'] = vendorBillPaperwork($one['vendors_id']);
    return ["payees" => $payees, "methods" => vendorPaymentMethods(), "blocked" => documentSettingsStored()['billsBlockPaperwork'], "locale" => str_replace("_", "-", moneyLocale())];
}

/** Who a bill, a payment or a vendor's row is for, as vendorPay.twig takes it as payTo, for a payment without any bills or a credit */
function vendorPayTo(array $row, string $table): array
{
    $vendor = $row['vendors_id'] ?? null;
    $user = $vendor ? null : ($row[$table . '_payeeUser'] ?? null);
    $name = $row[$table . '_payeeName'];
    return ["vendors_id" => $vendor, "payeeUser" => $user, "payeeName" => ($vendor or $user) ? null : $name, "name" => $name, "paperwork" => vendorBillPaperwork($vendor)];
}
