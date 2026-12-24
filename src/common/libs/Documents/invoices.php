<?php
/**
 * What a project's invoices bill, what has been paid on them, and what is left to invoice.
 *
 * An invoice is a row of the documents table with a snapshot of the project (documentSnapshot()) that also has an "invoice"
 * part: what it bills of each line. Its number stays the same however often it is revised, and only the newest revision
 * counts. One that isn't void is "in force". Together those in force say how much of each line has been invoiced, so the
 * next one can bill what is left - which is negative for a line that has since become cheaper or been removed. That is
 * what makes the invoices always add up to the project's total in the end.
 *
 * A deposit bills no lines. It asks for money that becomes credit, for the invoices after it to use.
 *
 * Invoices stored before this (documents_kind is null) are "untracked": what they billed isn't known, so they are listed but
 * never count as having billed anything. Imported invoices (documentImport.php) are untracked too, until they are locked.
 *
 * Money is in minor units of the business's currency. Nothing here checks permissions, except invoiceDraft().
 */

use Money\Currency;
use Money\Money;

require_once __DIR__ . '/../reports/moneyInput.php';

const INVOICE_KINDS = ["full" => "Full", "partial" => "Partial", "deposit" => "Deposit", "final" => "Final"];
//The states an invoice is shown in. Only draft, sent and void are stored (documents_status); the others follow from what has been paid
const INVOICE_STATUSES = [
    "draft" => ["name" => "Draft", "badge" => "secondary"], "sent" => ["name" => "Sent", "badge" => "primary"], "partPaid" => ["name" => "Part paid", "badge" => "warning"],
    "paid" => ["name" => "Paid", "badge" => "success"], "void" => ["name" => "Void", "badge" => "dark"],
];
//What an invoice can be asked to bill (invoiceKind of project/projectInvoice.php)
const INVOICE_METHODS = ["full", "lines", "percent", "amount", "deposit", "final"];

/**
 * The invoices of these projects, and any others that bill their lines (a project's invoice can have its sub-projects on it).
 *
 * @return array By number (DocumentNumbers::key()), oldest first (invoiceSort()): the documents row of the newest revision without its snapshot, with "printed" (its
 *               number), "ids" (every revision's documents_id), "tracked", "inForce", "unlocked" (whether it was imported and isn't locked yet), and its PDF's s3files_id and name if it still has one
 */
function invoicesOf(array $projectIds): array
{
    global $DBLIB, $AUTH;
    $projectIds = array_values(array_unique(array_map("intval", $projectIds)));
    if (!$projectIds) return [];
    $rows = $DBLIB->rawQuery(
        "SELECT documents.documents_id, documents_type, documents_prefix, documents_number, documents_revision, documents.projects_id, documents_created, documents_total, documents_status, documents_kind,
            documents_dueDate, documents_credit, documents_creditHeld, documents_billsProjects, documents_voided, documents_voidReason, documents_imported, documents_locked, documents_total IS NOT NULL AS hasTotal, users.users_name1, users.users_name2, s3files.s3files_id, s3files.s3files_name
        FROM documents
            LEFT JOIN users ON users.users_userid = documents.users_userid
            LEFT JOIN s3files ON s3files.s3files_id = documents.s3files_id AND s3files_meta_physicallyStored = 1 AND (s3files_meta_deleteOn IS NULL OR s3files_meta_deleteOn >= NOW())
        WHERE documents.instances_id = ? AND documents_type = 'invoice' AND documents_reserved = 0 AND documents_deleted = 0
            AND (documents.projects_id IN (" . implode(",", array_fill(0, count($projectIds), "?")) . ")" . str_repeat(" OR FIND_IN_SET(?, documents_billsProjects)", count($projectIds)) . ")
        ORDER BY documents_number ASC, documents_revision ASC",
        [$AUTH->data['instance']['instances_id'], ...$projectIds, ...$projectIds]
    ) ?: [];
    $invoices = [];
    foreach ($rows as $row) {
        $number = DocumentNumbers::key($row);
        $row['ids'] = [...($invoices[$number]['ids'] ?? []), (int) $row['documents_id']];
        $row['printed'] = DocumentNumbers::printed($row);
        $row['unlocked'] = DocumentNumbers::isUnlocked($row);
        $row['tracked'] = ($row['documents_kind'] !== null and !$row['unlocked']);
        $row['inForce'] = ($row['tracked'] and $row['documents_status'] !== "void");
        foreach (["documents_total", "documents_credit", "documents_creditHeld"] as $amount) $row[$amount] = (int) $row[$amount];
        $invoices[$number] = $row;
    }
    return invoiceSort($invoices);
}

/**
 * Puts invoices in the order they were made, oldest first. That is by their numbers, except for imported ones, which got theirs
 * when they were imported: each goes before the first of the others that is from after its date.
 */
function invoiceSort(array $invoices): array
{
    ksort($invoices);
    $imported = array_filter($invoices, fn($invoice) => ($invoice['documents_imported'] ?? null) !== null);
    if (!$imported) return $invoices;
    uasort($imported, fn($a, $b) => [$a['documents_created'], $a['documents_id']] <=> [$b['documents_created'], $b['documents_id']]);
    $sorted = [];
    foreach (array_diff_key($invoices, $imported) as $number => $invoice) {
        foreach ($imported as $other => $old) {
            if ($old['documents_created'] >= $invoice['documents_created']) break;
            $sorted[$other] = $old;
            unset($imported[$other]);
        }
        $sorted[$number] = $invoice;
    }
    return $sorted + $imported;
}

/** What each of these invoices bills, by number: the "invoice" part of its snapshot, with the names of its projects if it has several. Only those in force, without deposits */
function invoicesBilled(array $invoices): array
{
    $billed = [];
    foreach ($invoices as $number => $invoice) {
        if (!$invoice['inForce'] or $invoice['documents_kind'] == "deposit") continue;
        $snapshot = documentSnapshotLoad((int) $invoice['documents_id']);
        if (!isset($snapshot['invoice'])) throw new Exception("Could not read what " . $invoice['printed'] . " bills"); //Taking it to bill nothing would bill it all twice
        $billed[$number] = $snapshot['invoice'] + ["names" => count($snapshot['projects']) > 1 ? array_column($snapshot['projects'], "name", "id") : []];
    }
    return $billed;
}

/**
 * Each line of the project with how much of it has been invoiced and what is left, which always add up to the project's
 * total. A line that has been invoiced but isn't on the project any more has a total of 0, so what is left is negative -
 * unless there is a line that says exactly the same in its place (one microphone swapped for another), which takes over
 * what was invoiced.
 *
 * @param array $lines The lines of a snapshot of the project as it is now
 * @param array $billed From invoicesBilled()
 * @param array $projectIds Only what was billed of these projects' lines
 * @return array By key: [line, total, invoiced, invoicedQuantity, remaining, remainingQuantity, removed, overBilled, adjustment,
 *               rest (what the last invoice left of it, or null), byAmount (whether some of it was invoiced as an amount rather than a quantity)]
 */
function invoiceLines(array $lines, array $billed, array $projectIds): array
{
    $rows = [];
    foreach ($lines as $line) $rows[$line['key']] = ["line" => $line, "total" => $line['total'], "invoiced" => 0, "invoicedQuantity" => 0, "removed" => false, "rest" => null, "byAmount" => false];
    $gone = [];
    foreach ($billed as $invoice) foreach ($invoice['billed'] as $bill) {
        if (!in_array($bill['line']['project'], $projectIds)) continue;
        if (isset($rows[$bill['key']])) $row = &$rows[$bill['key']];
        else {
            if (!isset($gone[$bill['key']])) $gone[$bill['key']] = ["line" => $bill['line'], "total" => 0, "invoiced" => 0, "invoicedQuantity" => 0, "removed" => true, "rest" => null, "byAmount" => false];
            $row = &$gone[$bill['key']];
            $row['line'] = $bill['line'];
        }
        $row['invoiced'] += $bill['amount'];
        $row['invoicedQuantity'] += $bill['quantity'] ?? 0;
        $row['rest'] = $bill['rest'];
        if ($bill['quantity'] === null) $row['byAmount'] = true;
        unset($row);
    }
    foreach ($gone as $key => $was) {
        if ($was['invoiced'] === 0) continue;
        foreach ($rows as $other => $row) {
            if ($row['removed'] or $was['line']['project'] != $row['line']['project'] or documentLineSays($was['line']) !== documentLineSays($row['line'])) continue;
            if ($was['invoiced'] < 0 ? $row['invoiced'] + $was['invoiced'] < $row['total'] : $row['invoiced'] + $was['invoiced'] > $row['total']) continue;
            $rows[$other] = array_replace($row, ["invoiced" => $row['invoiced'] + $was['invoiced'], "invoicedQuantity" => $row['invoicedQuantity'] + $was['invoicedQuantity'], "rest" => $was['rest'], "byAmount" => ($row['byAmount'] or $was['byAmount'])]);
            continue 2;
        }
        $rows[$key] = $was;
    }
    foreach ($rows as $key => $row) {
        $remaining = $row['total'] - $row['invoiced'];
        $rows[$key] += [
            "remaining" => $remaining,
            "remainingQuantity" => $row['removed'] ? 0 : max(0, $row['line']['quantity'] - $row['invoicedQuantity']),
            //More has been invoiced than it comes to now. That is always put right on the next invoice, whatever else it bills
            "overBilled" => ($remaining !== 0 and $row['invoiced'] !== 0 and ($row['total'] === 0 or ($remaining < 0) === ($row['total'] > 0))),
            //It had been invoiced in full, so what is left is only because it has changed since
            "adjustment" => ($remaining !== 0 and $row['rest'] === 0),
        ];
        $rows[$key]['adjustment'] = ($rows[$key]['adjustment'] or $rows[$key]['overBilled']);
    }
    return $rows;
}

/** How many of a line billing all that is left of it is for, or null if that can't be said: it is an adjustment, or some of it was billed as an amount */
function invoiceQuantityLeft(array $row): ?int
{
    return ($row['adjustment'] or $row['byAmount']) ? null : $row['remainingQuantity'];
}

/** Lines that are the same but for which one they are (ten microphones), as one to choose from: [keys, line, and the sums of the rest] by the first key */
function invoiceLineGroups(array $rows): array
{
    $groups = [];
    foreach ($rows as $key => $row) {
        $line = $row['line'];
        $same = json_encode([$line['project'], $line['group'], $line['item'], $line['description'], $line['unit'], $line['discount'], $line['estimate'], $line['hidden'], $row['removed'], $row['overBilled']]);
        if (!isset($groups[$same])) {
            $groups[$same] = ["keys" => [$key], "quantity" => $line['quantity']] + $row;
            continue;
        }
        $groups[$same]['keys'][] = $key;
        $groups[$same]['quantity'] += $line['quantity'];
        $groups[$same]['adjustment'] = ($groups[$same]['adjustment'] or $row['adjustment']);
        foreach (["total", "invoiced", "invoicedQuantity", "remaining", "remainingQuantity"] as $sum) $groups[$same][$sum] += $row[$sum];
    }
    return array_combine(array_map(fn($group) => $group['keys'][0], $groups), $groups);
}

/** One line's part of an invoice, as it is kept in the snapshot. `rest` is what is left of the line after it */
function invoiceBill(string $key, array $row, int $amount, ?int $quantity): array
{
    return ["key" => $key, "amount" => $amount, "quantity" => $quantity, "invoiced" => $row['invoiced'], "rest" => $row['remaining'] - $amount, "adjustment" => $row['adjustment'], "line" => ["total" => $row['total']] + $row['line']];
}

/** Everything that is left. A line nothing is charged for is kept only if $free, for the first invoice */
function invoiceBillAll(array $rows, bool $free = false): array
{
    $billed = [];
    foreach ($rows as $key => $row) if ($row['remaining'] !== 0 or ($free and !$row['removed'])) $billed[] = invoiceBill($key, $row, $row['remaining'], invoiceQuantityLeft($row));
    return $billed;
}

/**
 * The lines chosen: "asset:12,asset:13=q2,payment:4=a10.50", each the first key of a group from invoiceLineGroups(), for
 * all that is left of it, a quantity or an amount. Lines that were billed too much are put right whether chosen or not.
 *
 * @return array|string What to bill, or what is wrong
 */
function invoiceBillChosen(array $rows, string $chosen, string $currency)
{
    $groups = invoiceLineGroups($rows);
    $billed = [];
    foreach ($rows as $key => $row) if ($row['overBilled']) $billed[$key] = invoiceBill($key, $row, $row['remaining'], null);
    $any = false;
    foreach (array_filter(explode(",", $chosen), fn($part) => $part !== "") as $part) {
        [$first, $how] = array_pad(explode("=", $part, 2), 2, "");
        $group = $groups[$first] ?? null;
        if (!$group) return "A line you chose isn't on the project any more. Open the dialog again";
        if ($group['overBilled']) continue;
        $name = '"' . $group['line']['description'] . '"';
        if (isset($billed[$first])) return $name . " was chosen twice";
        if ($group['remaining'] === 0) return $name . " has already been invoiced in full";
        $any = true;
        if ($how === "") {
            foreach ($group['keys'] as $key) if ($rows[$key]['remaining'] !== 0) $billed[$key] = invoiceBill($key, $rows[$key], $rows[$key]['remaining'], invoiceQuantityLeft($rows[$key]));
        } elseif ($how[0] === "q") {
            $left = ctype_digit(substr($how, 1)) ? (int) substr($how, 1) : 0;
            if ($left < 1) return "The quantity of " . $name . " must be a whole number";
            if ($left > $group['remainingQuantity']) return "Only " . $group['remainingQuantity'] . " of " . $name . " " . ($group['remainingQuantity'] == 1 ? "is" : "are") . " left to invoice";
            foreach ($group['keys'] as $key) {
                $quantity = min($left, $rows[$key]['remainingQuantity']);
                if ($quantity < 1) continue;
                $amount = $quantity === $rows[$key]['remainingQuantity'] ? $rows[$key]['remaining'] : (int) round($rows[$key]['total'] * $quantity / $rows[$key]['line']['quantity']);
                if (abs($amount) > abs($rows[$key]['remaining'])) return "That is more than is left to invoice of " . $name;
                $billed[$key] = invoiceBill($key, $rows[$key], $amount, $quantity);
                $left -= $quantity;
            }
        } else {
            $left = $how[0] === "a" ? moneyInputParse(substr($how, 1), $currency) : false;
            if (!$left or $left < 1) return "The amount for " . $name . " must be more than zero, like 250.00";
            if ($left > $group['remaining']) return "That is more than is left to invoice of " . $name;
            $left = (int) $left;
            foreach ($group['keys'] as $key) {
                $amount = min($left, $rows[$key]['remaining']);
                if ($amount < 1) continue;
                $billed[$key] = invoiceBill($key, $rows[$key], $amount, $amount === $rows[$key]['remaining'] ? invoiceQuantityLeft($rows[$key]) : null);
                $left -= $amount;
            }
        }
    }
    return $any ? array_values($billed) : "Choose at least one line to invoice";
}

/**
 * An amount spread over everything that is left, in proportion to what is left of each line. Lines that were billed too much
 * are put right in full first, and the others make up the amount. Each line gets the difference between two running totals
 * that are rounded, so together they are always exactly the amount, and none gets more than it has left.
 */
function invoiceBillSpread(array $rows, int $amount): array
{
    $billed = [];
    $left = 0;
    foreach ($rows as $key => $row) {
        if ($row['overBilled']) {
            $billed[] = invoiceBill($key, $row, $row['remaining'], null);
            $amount -= $row['remaining'];
        } else $left += $row['remaining'];
    }
    $running = 0;
    $before = 0;
    foreach ($rows as $key => $row) {
        if ($row['overBilled'] or $row['remaining'] === 0) continue;
        $running += $row['remaining'];
        $share = $running === $left ? $amount : (int) round($amount * $running / $left);
        if ($share !== $before) $billed[] = invoiceBill($key, $row, $share - $before, $share - $before === $row['remaining'] ? invoiceQuantityLeft($row) : null);
        $before = $share;
    }
    return $billed;
}

/**
 * Which money pays which invoice. In this order:
 *  1. A payment for an invoice pays that invoice. If it is more than the invoice needs, the rest goes to the project.
 *  2. A payment for a deposit is credit. So is any payment that isn't for an invoice in force, and what a negative invoice gives back.
 *  3. Each invoice, oldest first, uses the credit it says it does (documents_credit), from the oldest deposit first, then the rest.
 *  4. What is left pays whatever is still owed on them, oldest first: payments that aren't for an invoice, then deposits asked for
 *     before that invoice. But not the credit that the newest invoice said to keep (documents_creditHeld).
 * So every payment counts once: what the invoices got, and the credit that is left, always add up to what was received.
 *
 * @param array $invoices From invoicesOf(), or like them. Only those in force are paid
 * @param array $payments [documents_id => amount], with what is for the project under 0
 * @return array ["invoices" => by number: [paid, credit, balance], "available" => credit left, "held", "deposits" => [asked, received, owed]]
 */
function invoiceAllocate(array $invoices, array $payments): array
{
    $general = 0;
    $direct = [];
    foreach ($payments as $id => $amount) {
        foreach ($invoices as $number => $invoice) if ($invoice['inForce'] and in_array($id, $invoice['ids'])) {
            $direct[$number] = ($direct[$number] ?? 0) + $amount;
            continue 2;
        }
        $general += $amount;
    }
    $invoices = array_filter($invoices, fn($invoice) => $invoice['inForce']);
    $invoices = invoiceSort($invoices);
    $order = array_flip(array_keys($invoices));
    $results = [];
    $deposits = [];
    $held = 0;
    foreach ($invoices as $number => $invoice) {
        if ($invoice['documents_kind'] == "deposit") {
            $deposits[$number] = $direct[$number] ?? 0;
            $results[$number] = ["paid" => $deposits[$number], "credit" => 0];
        } else $held = $invoice['documents_creditHeld'];
    }
    $use = function ($wanted, $before = null) use (&$deposits, &$general, &$results, $order) { //Takes from the deposits, oldest first
        $used = 0;
        foreach ($deposits as $number => $left) {
            if ($before !== null and $order[$number] >= $order[$before]) continue;
            $take = max(0, min($left, $wanted - $used));
            $deposits[$number] -= $take;
            $used += $take;
        }
        return $used;
    };
    foreach ($invoices as $number => $invoice) {
        if ($invoice['documents_kind'] == "deposit") continue;
        if ($invoice['documents_total'] < 0) $general -= $invoice['documents_total'];
        $total = max(0, $invoice['documents_total']);
        $wanted = min($total, max(0, $invoice['documents_credit']));
        $credit = $use($wanted);
        $fromGeneral = max(0, min($general, $wanted - $credit));
        $general -= $fromGeneral;
        $credit += $fromGeneral;
        $paid = min($direct[$number] ?? 0, $total - $credit);
        $general += ($direct[$number] ?? 0) - $paid;
        $results[$number] = ["paid" => $paid, "credit" => $credit];
    }
    foreach ($invoices as $number => $invoice) {
        $owed = max(0, $invoice['documents_total'] - $results[$number]['paid'] - $results[$number]['credit']);
        if ($invoice['documents_kind'] == "deposit") {
            $cover = max(0, min($general, $owed));
            $general -= $cover;
            $deposits[$number] += $cover;
            $results[$number]['paid'] += $cover;
        } else {
            $free = max(0, $general + array_sum($deposits) - $held);
            $cover = max(0, min($general, $owed, $free));
            $general -= $cover;
            $credit = $use(min($owed - $cover, $free - $cover), $number);
            $results[$number]['paid'] += $cover;
            $results[$number]['credit'] += $credit;
        }
        $results[$number]['balance'] = max(0, $invoice['documents_total']) - $results[$number]['paid'] - $results[$number]['credit'];
        if ($invoice['documents_kind'] == "deposit") $results[$number]['balance'] = max(0, $results[$number]['balance']);
    }
    $asked = array_filter($invoices, fn($invoice) => $invoice['documents_kind'] == "deposit");
    return [
        "invoices" => $results, "available" => $general + array_sum($deposits), "held" => $held,
        "deposits" => ["asked" => array_sum(array_column($asked, "documents_total")), "received" => array_sum(array_map(fn($number) => $results[$number]['paid'], array_keys($asked))), "owed" => array_sum(array_map(fn($number) => $results[$number]['balance'], array_keys($asked)))],
    ];
}

/**
 * The payments received on a project, as invoiceAllocate() has them: [documents_id, or 0 => amount]. Those of a sub-project count
 * too if the project's own invoices bill it and it has none of its own to put them to.
 *
 * @param array $invoices The project's, from invoicesOf()
 * @param array $also Other projects that an invoice about to be made bills
 */
function invoicePayments(int $projectId, array $invoices, array $also = []): array
{
    global $DBLIB;
    $projects = [$projectId];
    foreach ($invoices as $invoice) if ($invoice['inForce'] and $invoice['projects_id'] == $projectId) array_push($also, ...explode(",", (string) $invoice['documents_billsProjects']));
    foreach (array_diff(array_unique(array_filter(array_map("intval", $also))), [$projectId]) as $other) {
        if (!array_filter(invoicesOf([$other]), fn($invoice) => $invoice['inForce'] and $invoice['projects_id'] == $other)) $projects[] = $other;
    }
    $DBLIB->where("projects_id", $projects, "IN");
    $DBLIB->where("payments_type", 1);
    $DBLIB->where("payments_deleted", 0);
    $payments = [];
    foreach ($DBLIB->get("payments", null, ["documents_id", "payments_amount", "payments_quantity"]) ?: [] as $payment) {
        $id = (int) $payment['documents_id'];
        $payments[$id] = ($payments[$id] ?? 0) + (int) (new Money($payment['payments_amount'] ?? 0, new Currency("XXX")))->multiply($payment['payments_quantity'])->getAmount();
    }
    return $payments;
}

/** The state an invoice is shown in, a key of INVOICE_STATUSES, or null if it is untracked. $paid is its part of invoiceAllocate() */
function invoiceState(array $invoice, ?array $paid): ?string
{
    if ($invoice['documents_status'] === "void") return "void";
    if (!$invoice['tracked']) return null;
    if ($invoice['documents_total'] > 0 and $paid['balance'] <= 0) return "paid";
    if ($invoice['documents_total'] <= 0 and $invoice['documents_status'] == "sent") return "paid"; //Nothing to pay
    if ($paid['paid'] + $paid['credit'] > 0) return "partPaid";
    return $invoice['documents_status'] == "sent" ? "sent" : "draft";
}

/** A project's own invoices with what has been paid on each: [invoices (by number, with state, paid, credit and balance), money (from invoiceAllocate())] */
function invoiceAccount(int $projectId): array
{
    $invoices = array_filter(invoicesOf([$projectId]), fn($invoice) => $invoice['projects_id'] == $projectId);
    $money = invoiceAllocate($invoices, invoicePayments($projectId, $invoices));
    foreach ($invoices as $number => $invoice) {
        $paid = $money['invoices'][$number] ?? null;
        $invoices[$number] += ["state" => invoiceState($invoice, $paid), "paid" => $paid['paid'] ?? 0, "credit" => $paid['credit'] ?? 0, "balance" => $paid['balance'] ?? 0];
    }
    return ["invoices" => $invoices, "money" => $money];
}

/**
 * The state of every invoice of the business that is in force, as invoiceAccount() works it out for one project, but in two
 * queries however many projects there are: [documents_id of the newest revision => state]
 */
function invoiceStates(): array
{
    global $DBLIB, $AUTH;
    $instanceId = $AUTH->data['instance']['instances_id'];
    $projects = [];
    foreach ($DBLIB->rawQuery(
        "SELECT documents_id, documents_number, documents_importGroup, documents_created, documents_imported, documents_locked, projects_id, documents_total, documents_status, documents_kind, documents_credit, documents_creditHeld, documents_billsProjects FROM documents
        WHERE instances_id = ? AND documents_type = 'invoice' AND documents_reserved = 0 AND documents_deleted = 0 ORDER BY documents_number ASC, documents_revision ASC",
        [$instanceId]
    ) ?: [] as $row) {
        $number = DocumentNumbers::key($row);
        $row['ids'] = [...($projects[$row['projects_id']][$number]['ids'] ?? []), (int) $row['documents_id']];
        $row['tracked'] = ($row['documents_kind'] !== null and !DocumentNumbers::isUnlocked($row));
        $row['inForce'] = ($row['tracked'] and $row['documents_status'] !== "void");
        foreach (["documents_total", "documents_credit", "documents_creditHeld"] as $amount) $row[$amount] = (int) $row[$amount];
        $projects[$row['projects_id']][$number] = $row;
    }
    $projects = array_filter(array_map(fn($invoices) => array_filter($invoices, fn($invoice) => $invoice['inForce']), $projects));
    $received = [];
    foreach ($DBLIB->rawQuery(
        "SELECT payments.projects_id, COALESCE(payments.documents_id, 0) AS id, SUM(payments_amount * payments_quantity) AS amount FROM payments JOIN projects ON projects.projects_id = payments.projects_id
        WHERE projects.instances_id = ? AND payments_type = 1 AND payments_deleted = 0 GROUP BY payments.projects_id, COALESCE(payments.documents_id, 0)",
        [$instanceId]
    ) ?: [] as $row) $received[$row['projects_id']][$row['id']] = (int) $row['amount'];
    $states = [];
    foreach ($projects as $projectId => $invoices) {
        //Those of a sub-project count too, as invoicePayments() has it
        $payments = $received[$projectId] ?? [];
        $also = array_unique(array_map("intval", explode(",", implode(",", array_column($invoices, "documents_billsProjects")))));
        foreach (array_diff($also, [$projectId]) as $other) {
            if (!isset($projects[$other])) foreach ($received[$other] ?? [] as $id => $amount) $payments[$id] = ($payments[$id] ?? 0) + $amount;
        }
        $money = invoiceAllocate($invoices, $payments);
        foreach ($invoices as $number => $invoice) $states[(int) $invoice['documents_id']] = invoiceState($invoice, $money['invoices'][$number] ?? null);
    }
    return $states;
}

/** Changes whenever another invoice is made, revised or voided, or this one is no longer a draft: what an invoice about to be stored was worked out from */
function invoiceBasis(array $invoices, $number): string
{
    $basis = [];
    foreach ($invoices as $key => $invoice) if ($invoice['inForce'] or $key == $number) $basis[] = [$invoice['documents_id'], $invoice['inForce'], $key == $number ? $invoice['documents_status'] : null];
    return md5(json_encode($basis));
}

/** The projects whose lines an invoice of this project bills, going by whether it has its sub-projects on it */
function invoiceScope(array $project, array $children): array
{
    return [(int) $project['projects_id'], ...array_map(fn($child) => (int) $child['project']['projects_id'], $children)];
}

/**
 * What the project comes to, for its invoices: what the client agreed to if there is an accepted quote for the same projects,
 * and otherwise what it is now.
 *
 * @return array [total (as it is now), contract (or null), contractNumber, contractPrinted (what a document calls it)]
 */
function invoiceProjectTotal(array $now): array
{
    $tip = projectContract($now['projects'][0]['id'])['tip'];
    $agreed = $tip ? documentSnapshotLoad((int) $tip['documents_id']) : null;
    //An imported quote may have no lines on record, only what it came to, which is for the project by itself
    $same = $agreed ? array_column($agreed['projects'], "id") == array_column($now['projects'], "id") : ($tip and $tip['documents_imported'] !== null and count($now['projects']) === 1);
    return ["total" => $now['totals']['total'], "contract" => $same ? (int) ($agreed['totals']['total'] ?? $tip['documents_total']) : null, "contractNumber" => $same ? $tip['printed'] : null, "contractPrinted" => $same ? DocumentNumbers::printedForClient($tip) : null];
}

/**
 * Works out the invoice that is asked for: what it bills, the credit it uses, and which number it gets. Asked for nothing in
 * particular it bills everything not yet invoiced, which is the whole project for the first.
 *
 * @param array $input What was asked for, as project/projectInvoice.php has it:
 *   invoiceKind     one of INVOICE_METHODS
 *   invoiceLines    for lines, see invoiceBillChosen()
 *   invoicePercent, invoiceAmount  for percent and amount (of what is left to invoice), and one of them for deposit (of the project's total)
 *   invoiceCredit   how much of the credit there is to use. All it can, if it isn't given
 *   invoiceHold     to use none, and keep any that is paid later for the final invoice
 *   invoiceDue      Y-m-d
 *   numbering       new, revise:(number) or same:(number). Worked out if it isn't given
 *   legacyOk        that it's understood that earlier, untracked invoices don't count
 * @param array $options For the snapshot: options, publishedNames, subProjects
 * @return array|string What is wrong, or:
 *   snapshot  to keep, or null when printing one again
 *   columns   the documents columns to keep with it
 *   revise    for DocumentNumbers::take()
 *   same      the invoice to print again, or null
 *   available, most  the credit there is, and how much of it this invoice could use
 *   print     from invoiceForPrinting(), or null to print the project as it is, as an invoice did before there were partial ones
 */
function invoiceDraft(array $project, array $financials, array $children, array $input, array $options)
{
    global $AUTH;
    $asked = fn($name) => is_string($input[$name] ?? null) ? trim($input[$name]) : "";
    $currency = $AUTH->data['instance']['instances_config_currency'];
    $method = $asked("invoiceKind") ?: "full";
    if (!in_array($method, INVOICE_METHODS, true)) return "Choose what the invoice is for";
    $canView = $AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:VIEW");
    $numbering = $asked("numbering");
    if (($method !== "full" or $asked("invoiceCredit") !== "" or $asked("invoiceHold") !== "" or $asked("invoiceDue") !== "" or $numbering !== "") and !$AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:CREATE")) return "You need permission to add project payments to choose what an invoice bills";

    $projectId = (int) $project['projects_id'];
    $scope = invoiceScope($project, $children);
    $invoices = invoicesOf($scope);
    $mine = array_filter($invoices, fn($invoice) => $invoice['projects_id'] == $projectId);
    $now = documentSnapshot($project, $financials, $children, ["type" => "invoice"] + $options);

    //Which number it gets
    $billers = array_filter($mine, fn($invoice) => $invoice['inForce'] and $invoice['documents_kind'] != "deposit");
    $untracked = array_filter($mine, fn($invoice) => !$invoice['tracked'] and $invoice['documents_status'] !== "void");
    $replaceable = array_filter($untracked, fn($invoice) => !$invoice['unlocked']);
    $revise = false;
    if ($numbering !== "" and $numbering !== "new") {
        [$what, $number] = array_pad(explode(":", $numbering, 2), 2, "");
        $chosen = $mine[$number] ?? null;
        if (!$chosen or !in_array($what, ["revise", "same"], true)) return "Invoice not found";
        if ($chosen['documents_imported'] !== null) return $chosen['printed'] . " was imported, so it can't be made again. Its PDF is on the project";
        if (!$chosen['inForce']) return $chosen['printed'] . ($chosen['tracked'] ? " is void, so it can't be made again" : " is from before invoices kept what they bill, so it can't be made again");
        if ($what === "same") return invoiceAgain($project, $financials, $chosen, $now, $canView);
        if ($chosen['documents_status'] != "draft") return $chosen['printed'] . " has been marked as sent, so it can't be revised. Mark it as a draft first, or void it";
        $revise = (int) $number;
    } elseif ($numbering === "") {
        $made = array_filter($billers, fn($invoice) => $invoice['documents_imported'] === null); //The PDF of an imported one is what the client has, so it isn't made again
        $newest = end($made) ?: null;
        if ($newest and $method === "full" and invoicesBilled([$newest])[0]['method'] === "full") {
            if ($newest['documents_status'] == "draft") $revise = (int) $newest['documents_number'];
            else {
                $rows = invoiceLines($now['lines'], invoicesBilled($invoices), $scope);
                if (!array_filter($rows, fn($row) => $row['remaining'] !== 0)) return invoiceAgain($project, $financials, $newest, $now, $canView);
            }
        } elseif (!$billers and $replaceable and $method === "full") $revise = (int) end($replaceable)['documents_number']; //As it was before: it replaces the one there is, so nothing is billed twice
    }
    $others = array_filter($invoices, fn($number) => $number !== $revise, ARRAY_FILTER_USE_KEY);
    if ($untracked and !$billers and $method !== "full" and $asked("legacyOk") === "") return end($untracked)['printed'] . (end($untracked)['unlocked'] ? " was imported and isn't locked yet, so what" : " is from before invoices kept what they bill, so what") . " it billed isn't known and would be left to invoice again. Tick that you understand to carry on";

    //What it bills
    $rows = invoiceLines($now['lines'], invoicesBilled($others), $scope);
    $remaining = array_sum(array_column($rows, "remaining"));
    $totals = invoiceProjectTotal($now);
    $first = !array_filter($others, fn($invoice) => $invoice['inForce'] and $invoice['documents_kind'] != "deposit");
    $percent = null;
    $amount = null;
    if (in_array($method, ["percent", "amount", "deposit"])) {
        if ($method === "percent" or ($method === "deposit" and $asked("invoicePercent") !== "")) {
            $percent = str_replace(["%", " "], "", $asked("invoicePercent"));
            if (!preg_match('/^\d{1,3}(\.\d{1,4})?$/', $percent) or $percent <= 0 or $percent > 100) return "Enter a percentage between 0 and 100";
            $percent = (float) $percent;
            $amount = (int) round(($method === "deposit" ? $totals['contract'] ?? $totals['total'] : $remaining) * $percent / 100);
        } else {
            $amount = moneyInputParse($asked("invoiceAmount"), $currency);
            if (!$amount) return "Enter an amount, like 250.00";
            $amount = (int) $amount;
        }
        if ($method !== "deposit" and $remaining <= 0) return "There is nothing left to invoice";
        if ($amount < 1) return "That comes to nothing";
        if ($method !== "deposit" and $amount > $remaining) return "That is more than is left to invoice";
    }
    if ($method === "deposit") {
        $asking = array_sum(array_map(fn($invoice) => $invoice['inForce'] ? ($invoice['documents_kind'] == "deposit" ? $invoice['documents_total'] : -$invoice['documents_credit']) : 0, array_filter($others, fn($invoice) => $invoice['projects_id'] == $projectId)));
        if ($amount > $remaining - max(0, $asking)) return "That is more than is left to ask for";
        $billed = [];
    } elseif ($method === "lines") {
        $billed = invoiceBillChosen($rows, $asked("invoiceLines"), $currency);
        if (is_string($billed)) return $billed;
    } elseif ($method === "full" or $method === "final") {
        $billed = invoiceBillAll($rows, $first);
        if (!$first and !$billed) return $canView ? "Everything on the project has been invoiced already. To print an invoice again, choose its number" : "Everything on the project has been invoiced already";
    } else $billed = invoiceBillSpread($rows, $amount);
    $total = $method === "deposit" ? $amount : array_sum(array_column($billed, "amount"));

    //The credit it uses
    $kind = ["deposit" => "deposit", "final" => "final", "full" => $first ? "full" : "partial"][$method] ?? "partial";
    $othersMine = array_filter($others, fn($invoice) => $invoice['projects_id'] == $projectId);
    $payments = invoicePayments($projectId, $othersMine, $scope);
    $ownPayments = 0;
    if ($revise !== false) foreach ($mine[$revise]['ids'] as $id) {
        $ownPayments += $payments[$id] ?? 0;
        unset($payments[$id]);
    }
    $money = invoiceAllocate($othersMine, $payments);
    $most = max(0, min($money['available'], $total - $ownPayments));
    $credit = 0;
    $held = 0;
    $hold = false;
    if ($kind !== "deposit") {
        //An earlier one that said to keep it all for the final is still kept to. One that only used less than it could isn't
        $billing = array_filter($othersMine, fn($invoice) => $invoice['inForce'] and $invoice['documents_kind'] !== "deposit");
        if ($kind === "partial" and $billing) $hold = invoicesBilled([end($billing)])[0]['hold'] ?? false;
        $keep = $hold ? min($money['held'], $money['available'] + $money['deposits']['owed']) : 0;
        $credit = max(0, min($most, $money['available'] - $keep));
        $held = $keep;
        if ($kind !== "final" and $asked("invoiceHold") !== "") {
            $credit = 0;
            $hold = true;
            $held = $money['available'] + $money['deposits']['owed'];
        } elseif ($kind !== "final" and $asked("invoiceCredit") !== "") {
            $credit = moneyInputParse($asked("invoiceCredit"), $currency);
            if ($credit === false or $credit === null) return "Enter the credit to use as an amount, like 250.00";
            $credit = (int) $credit;
            if ($credit > $most) return "Only " . invoiceMoney($most) . " of credit can be used on this invoice";
            $hold = ($hold and $credit < $most);
            $held = $credit < $most ? $money['available'] - $credit : 0;
        }
    }

    //When it is due
    $due = $asked("invoiceDue");
    if ($due !== "") {
        $date = DateTime::createFromFormat("!Y-m-d", $due);
        if (!$date or $date->format("Y-m-d") !== $due) return "Enter the date it is due";
    } else $due = invoiceDueDate($project, $kind);

    $columns = [
        "documents_total" => $total, "documents_kind" => $kind, "documents_dueDate" => $due, "documents_credit" => $credit, "documents_creditHeld" => $held, "documents_status" => "draft",
        "documents_billsProjects" => implode(",", $scope), "documents_basedOn" => null,
    ];
    $invoice = ["method" => $method, "percent" => $percent, "billed" => $billed, "total" => $total, "credit" => $credit, "hold" => $hold, "basis" => invoiceBasis($invoices, $revise)];
    //The project is printed as it always was when this is all there is to say
    $plain = ($kind === "full" and !array_filter($others, fn($other) => $other['inForce']) and $credit === $most and $asked("invoiceDue") === "");
    if (!$plain and !$canView) return "You need permission to see project payments to print this invoice, as it isn't the project's only one";
    $draft = $columns + ["projects_id" => $projectId, "ids" => $revise !== false ? $mine[$revise]['ids'] : [-1], "inForce" => true, "tracked" => true, "documents_created" => date("Y-m-d H:i:s"), "documents_number" => $revise !== false ? $revise : PHP_INT_MAX];
    return [
        "snapshot" => $now + ["invoice" => $invoice], "columns" => $columns, "revise" => $revise, "same" => null, "available" => $money['available'], "most" => $most,
        "print" => $canView ? invoiceForPrinting($project, $now, $scope, $draft, $invoice, $others + [$draft['documents_number'] => $draft], $plain, ($kind === "full" and count($scope) === 1)) : null,
    ];
}

/** An invoice that is stored, to print again: it says the same, but with what has been paid by now */
function invoiceAgain(array $project, array $financials, array $invoice, array $now, bool $canView)
{
    $snapshot = documentSnapshotLoad((int) $invoice['documents_id']);
    $scope = array_map("intval", explode(",", $invoice['documents_billsProjects']));
    $unchanged = ($snapshot['invoice']['method'] === "full" and array_column($snapshot['projects'], "id") == array_column($now['projects'], "id") and !documentChanges($snapshot, $now));
    $invoices = invoicesOf($scope);
    $plain = ($unchanged and $invoice['documents_kind'] === "full" and count(array_filter($invoices, fn($other) => $other['inForce'])) === 1);
    if (!$plain and !$canView) return "You need permission to see project payments to print this invoice, as it isn't the project's only one";
    //What is left to invoice is of every project it bills, whether or not this page was opened with the sub-projects
    if (array_column($now['projects'], "id") != $scope) {
        $children = array_filter($project['subProjects'], fn($child) => in_array($child['projects_id'], $scope));
        $now = documentSnapshot($project, $financials, $children ? subProjectsWithFinancials($children) : [], ["type" => "invoice"]);
    }
    return ["snapshot" => null, "columns" => [], "revise" => false, "same" => $invoice, "available" => 0, "most" => 0, "print" => $canView ? invoiceForPrinting($project, $now, $scope, $invoice, $snapshot['invoice'], $invoices, $plain, ($unchanged and $invoice['documents_kind'] === "full" and count($scope) === 1)) : null];
}

/** When an invoice is due unless it is given a date: a full or final one with the project's payment, any other the business's payment terms from today */
function invoiceDueDate(array $project, string $kind): string
{
    global $AUTH;
    $days = (int) $AUTH->data['instance']['instances_config_paymentDueDays'];
    $terms = date("Y-m-d", strtotime("+" . $days . " days"));
    return in_array($kind, ["full", "final"]) ? projectPaymentDueDate($project, $days) ?? $terms : $terms;
}

/** An amount in minor units as money */
function invoiceMoney(int $amount): string
{
    return str_replace("+", "", moneyChange($amount));
}

/**
 * Everything an invoice prints that the project alone doesn't say (project/twigIncludes/pdfInvoice.twig):
 *   plain      nothing but the optional sections is different from printing the project
 *   table      print `rows` in place of the project's own lines
 *   kind, percent, total, credit, paid, balance, dueDate, issueDate
 *   stamp      as invoicePaymentStamp() has it, for this invoice
 *   rows       what it bills: [{section or null, description, project, estimate, adjustment, quantity, of, total, invoiced, amount}]
 *   previous   the invoices before it: [{number, kind, date, total, rows}]
 *   remaining  what is left to invoice after it: {rows, total}
 *   account    {total, contract, changes, invoiced, remaining, deposits, applied, credit, received}
 */
function invoiceForPrinting(array $project, array $now, array $scope, array $invoice, array $bills, array $invoices, bool $plain, bool $ownLayout): array
{
    global $DBLIB;
    $projectId = (int) $project['projects_id'];
    $number = (int) $invoice['documents_number'];
    $mine = array_filter($invoices, fn($other) => $other['projects_id'] == $projectId);
    $payments = invoicePayments($projectId, $mine, $scope);
    $money = invoiceAllocate($mine, $payments);
    $paid = $money['invoices'][$number];
    $billed = invoicesBilled(array_filter($invoices, fn($key) => $key !== $number, ARRAY_FILTER_USE_KEY)) + ($invoice['documents_kind'] == "deposit" ? [] : [$number => $bills]);
    $left = invoiceLines($now['lines'], $billed, $scope);
    $totals = invoiceProjectTotal($now);
    $names = count($now['projects']) > 1 ? array_column($now['projects'], "name", "id") : [];

    $previous = [];
    foreach (invoiceSort($invoices) as $key => $other) {
        if ($key === $number) break;
        if (!$other['inForce']) continue;
        $previous[] = ["number" => DocumentNumbers::printedForClient($other), "kind" => $other['documents_kind'], "date" => $other['documents_created'], "total" => $other['documents_total'], "rows" => isset($billed[$key]) ? invoicePrintedRows($billed[$key]['billed'], $billed[$key]['names']) : []];
    }
    $rest = [];
    foreach ($left as $key => $row) if ($row['remaining'] !== 0) $rest[] = invoiceBill($key, $row, $row['remaining'], invoiceQuantityLeft($row));

    $DBLIB->where("payments_type", 1);
    $DBLIB->where("payments_deleted", 0);
    $DBLIB->where("projects_id", $projectId);
    $DBLIB->where("(documents_id IS NULL OR documents_id IN (" . implode(",", array_map("intval", $invoice['ids'])) . "))");
    $last = $DBLIB->getValue("payments", "MAX(payments_date)");
    $written = ($project['projects_collectionStatus'] ?? null) == "WRITTEN_OFF";
    $stamp = null;
    if ($invoice['documents_total'] < 0) $stamp = "credit";
    elseif ($invoice['documents_total'] == 0) $stamp = "noBalance";
    elseif ($paid['balance'] <= 0) $stamp = "paid";
    elseif ($written) $stamp = null;
    elseif ($invoice['documents_dueDate'] < date("Y-m-d") or ($project['projects_collectionStatus'] ?? null) == "COLLECTIONS") $stamp = "overdue";
    elseif ($paid['paid'] + $paid['credit'] > 0) $stamp = "partPaid";

    return [
        "plain" => $plain, "table" => !$plain and !$ownLayout, "kind" => $invoice['documents_kind'], "percent" => $bills['percent'], "total" => $invoice['documents_total'], "credit" => $paid['credit'], "paid" => $paid['paid'], "balance" => $invoice['documents_total'] < 0 ? $invoice['documents_total'] : $paid['balance'],
        "dueDate" => $invoice['documents_dueDate'], "issueDate" => $invoice['documents_created'],
        "stamp" => $stamp === null ? null : ["stamp" => $stamp, "colour" => INVOICE_PAYMENT_STAMPS[$stamp], "lastPaymentDate" => $last, "credit" => $stamp == "credit" ? new Money(-$invoice['documents_total'], new Currency($now['currency'])) : null],
        "rows" => invoicePrintedRows($bills['billed'], $names), "previous" => $previous,
        "remaining" => ["rows" => invoicePrintedRows($rest, $names), "total" => array_sum(array_column($left, "remaining"))],
        "account" => [
            "total" => $totals['contract'] ?? $totals['total'], "contract" => $totals['contractPrinted'], "changes" => $totals['total'] - ($totals['contract'] ?? $totals['total']),
            "invoiced" => array_sum(array_column($left, "invoiced")), "remaining" => array_sum(array_column($left, "remaining")),
            "deposits" => $money['deposits']['received'], "applied" => $paid['credit'], "credit" => $money['available'], "received" => array_sum($payments),
        ],
    ];
}

/** What an invoice bills as it is printed: lines that say the same are added up, and those the client isn't shown are one row at the end, without a description */
function invoicePrintedRows(array $billed, array $names): array
{
    $rows = [];
    $hidden = null;
    foreach ($billed as $bill) {
        $line = $bill['line'];
        if ($line['hidden']) {
            $hidden ??= ["hidden" => true, "group" => null, "project" => "", "description" => null, "estimate" => false, "adjustment" => false, "quantity" => null, "of" => null, "total" => 0, "invoiced" => 0, "amount" => 0];
            foreach (["total" => $line['total'], "invoiced" => $bill['invoiced'], "amount" => $bill['amount']] as $sum => $add) $hidden[$sum] += $add;
            continue;
        }
        $same = json_encode([$line['project'], $line['group'], $line['item'], $line['description'], $line['unit'], $line['discount'], $line['estimate'], $bill['adjustment'], $bill['quantity'] === null]);
        $rows[$same] ??= ["hidden" => false, "group" => $line['group'], "project" => $names[$line['project']] ?? "", "description" => $line['description'], "estimate" => $line['estimate'], "adjustment" => $bill['adjustment'], "quantity" => $bill['quantity'] === null ? null : 0, "of" => 0, "total" => 0, "invoiced" => 0, "amount" => 0];
        if ($bill['quantity'] !== null) $rows[$same]['quantity'] += $bill['quantity'];
        $rows[$same]['of'] += $line['quantity'];
        foreach (["total" => $line['total'], "invoiced" => $bill['invoiced'], "amount" => $bill['amount']] as $sum => $add) $rows[$same][$sum] += $add;
    }
    $rows = array_values($rows);
    if ($hidden and ($hidden['amount'] !== 0)) $rows[] = $hidden;
    return $rows;
}

/** Keeps what an invoice bills with the number that take() reserved for it. Returns the snapshot's hash, for documentSnapshotHash() */
function invoiceSave(int $documentId, array $snapshot, array $columns): string
{
    global $DBLIB;
    $json = json_encode($snapshot, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
    $DBLIB->where("documents_id", $documentId);
    $DBLIB->where("documents_reserved", 1); //What a stored invoice billed never changes
    if (!$DBLIB->update("documents", ["documents_snapshot" => $json, "documents_searchText" => documentSnapshotSearchText($snapshot)] + $columns)) throw new Exception("Could not save what the invoice bills");
    return md5($json);
}

/** Holds these projects until the transaction ends, so that two invoices can't bill the same thing at once */
function invoiceLock(array $projectIds): void
{
    global $DBLIB;
    sort($projectIds);
    $DBLIB->rawQuery("SELECT projects_id FROM projects WHERE projects_id IN (" . implode(",", array_map("intval", $projectIds)) . ") ORDER BY projects_id FOR UPDATE");
}

/**
 * Confirms an invoice's number now that its PDF is being kept, unless another invoice has been made, revised or voided since it was
 * worked out. One that has no snapshot (a project type without finance) is only confirmed.
 *
 * @return array|string|null The documents row, what is wrong, or null if there is no such reservation
 */
function invoiceStore(int $documentId, int $projectId)
{
    global $DBLIB, $AUTH, $bCMS;
    $snapshot = documentSnapshotLoad($documentId);
    if (!isset($snapshot['invoice'])) return DocumentNumbers::store($documentId, "invoice", $projectId);
    $scope = array_column($snapshot['projects'], "id");
    $DBLIB->startTransaction();
    try {
        invoiceLock($scope);
        $DBLIB->where("documents_id", $documentId);
        $number = $DBLIB->getValue("documents", "documents_number");
        if (invoiceBasis(invoicesOf($scope), $number) !== $snapshot['invoice']['basis']) {
            $DBLIB->rollback();
            return "Another invoice has been made or changed since. Generate this one again";
        }
        $document = DocumentNumbers::store($documentId, "invoice", $projectId);
        if ($document) $bCMS->auditLog("DOCUMENT-STATUS", "projects", "Created " . strtolower(INVOICE_KINDS[$document['documents_kind']]) . " invoice " . DocumentNumbers::printed($document) . " for " . invoiceMoney((int) $document['documents_total']), $AUTH->data['users_userid'], null, $projectId, $documentId);
        $DBLIB->commit();
    } catch (Throwable $e) {
        $DBLIB->rollback();
        throw $e;
    }
    return $document;
}

/** The newest revision of one of the business's stored invoices, whose project isn't deleted, as invoicesOf() has it, or null. $id can be any revision */
function invoiceById($id): ?array
{
    global $DBLIB, $AUTH;
    if (!is_scalar($id) or !ctype_digit((string) $id)) return null;
    $DBLIB->join("projects", "projects.projects_id=documents.projects_id");
    $DBLIB->where("documents_id", $id);
    $DBLIB->where("documents.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects_deleted", 0);
    $DBLIB->where("documents_type", "invoice");
    $projectId = $DBLIB->getValue("documents", "documents.projects_id");
    if (!$projectId) return null;
    foreach (invoicesOf([$projectId]) as $invoice) if ($invoice['projects_id'] == $projectId and in_array((int) $id, $invoice['ids'])) return $invoice;
    return null;
}

/**
 * Marks an invoice as a draft or sent, or voids it. A void one stays listed, but what it billed can be invoiced again, and what was
 * paid on it is credit for the project's other invoices. It can't be undone.
 *
 * @param array $invoice From invoiceById()
 * @param string $status draft, sent or void
 * @return string|null What is wrong, or null if it was changed
 */
function invoiceSetStatus(array $invoice, string $status, string $reason = ""): ?string
{
    global $DBLIB, $AUTH, $bCMS;
    if (!in_array($status, ["draft", "sent", "void"], true)) return "Status not recognized";
    $reason = trim($reason);
    if ($status == "void" and ($reason === "" or mb_strlen($reason) > 1000)) return "Enter why it is void, in up to 1000 characters";
    $DBLIB->startTransaction();
    try {
        invoiceLock(array_filter([$invoice['projects_id'], ...explode(",", (string) $invoice['documents_billsProjects'])]));
        $current = invoiceById($invoice['documents_id']);
        $error = null;
        if (!$current or $current['documents_id'] != $invoice['documents_id']) $error = "There is a newer revision of this invoice";
        elseif ($current['documents_status'] === "void") $error = $current['printed'] . " is void";
        elseif ($current['unlocked']) $error = $current['printed'] . " was imported and isn't locked yet, so edit it instead";
        elseif (!$current['tracked'] and $status != "void") $error = $current['printed'] . " is from before invoices had a status";
        if ($error) {
            $DBLIB->rollback();
            return $error;
        }
        $update = ["documents_status" => $status];
        if ($status == "void") $update += ["documents_voided" => date("Y-m-d H:i:s"), "documents_voidReason" => $reason, "documents_voidUser" => $AUTH->data['users_userid']];
        $DBLIB->where("documents_id", $current['documents_id']);
        if (!$DBLIB->update("documents", $update)) throw new Exception("Could not change the invoice's status");
        $bCMS->auditLog("DOCUMENT-STATUS", "projects", $status == "void" ? "Voided " . $current['printed'] . ": " . $reason : "Marked " . $current['printed'] . " as " . $status, $AUTH->data['users_userid'], null, $current['projects_id'], $current['documents_id']);
        $DBLIB->commit();
    } catch (Throwable $e) {
        $DBLIB->rollback();
        throw $e;
    }
    return null;
}

/**
 * The invoice a payment received is for, from what was sent: its documents_id, null for the project as a whole, or false if it can't be
 *
 * @param int|null $current The one it is for already, which is kept even if it has since been voided
 */
function invoiceForPayment($value, int $projectId, $current = null)
{
    if ($value === null or $value === "") return null;
    if ($current !== null and (string) $value === (string) $current) return (int) $current;
    $invoice = invoiceById($value);
    return ($invoice and $invoice['inForce'] and $invoice['projects_id'] == $projectId) ? (int) $invoice['documents_id'] : false;
}

/**
 * The invoices as the project page shows them:
 *   list       invoiceAccount()'s, newest first, with the rows each bills
 *   numbers    [documents_id => printed number] of every revision, for the payments made to them
 *   summary    {total, contract, contractNumber, invoiced, remaining, received, credit, held, outstanding}
 *   untracked  the untracked ones that aren't void, besides those in unlocked
 *   unlocked   those that were imported and aren't locked yet, unless they are void
 *   elsewhere  printed numbers of invoices of other projects that bill this one's lines
 *   canChoose  whether what an invoice bills can be chosen: only where they are stored, as nothing is known about them otherwise
 *   dues       when one is due unless it is given a date
 *
 * @param array $children From subProjectsWithFinancials()
 */
function projectInvoicesForPage(array $project, array $financials, array $children): array
{
    global $AUTH, $CONFIG;
    $projectId = (int) $project['projects_id'];
    $account = invoiceAccount($projectId);
    $billing = array_filter($account['invoices'], fn($invoice) => $invoice['inForce']);
    $children = array_filter($children, fn($child) => (bool) array_filter($billing, fn($invoice) => in_array($child['project']['projects_id'], explode(",", $invoice['documents_billsProjects']))));
    $scope = invoiceScope($project, $children);
    $all = invoicesOf($scope);
    $now = documentSnapshot($project, $financials, $children, ["type" => "invoice"]);
    $rows = invoiceLines($now['lines'], invoicesBilled($all), $scope);
    $received = array_sum(invoicePayments($projectId, $account['invoices']));
    foreach (invoicesBilled($billing) as $number => $bills) $account['invoices'][$number]['rows'] = invoicePrintedRows($bills['billed'], $bills['names']);
    return [
        "list" => array_reverse($account['invoices']),
        "numbers" => array_replace([], ...array_map(fn($invoice) => array_fill_keys($invoice['ids'], $invoice['printed']), $account['invoices'])),
        "summary" => invoiceProjectTotal($now) + [
            "invoiced" => array_sum(array_column($rows, "invoiced")), "remaining" => array_sum(array_column($rows, "remaining")), "received" => $received, "credit" => $account['money']['available'],
            "held" => min($account['money']['held'], $account['money']['available']), "outstanding" => array_sum(array_column($billing, "balance")), "subProjects" => count($children) > 0,
        ],
        "untracked" => array_values(array_filter($account['invoices'], fn($invoice) => !$invoice['tracked'] and !$invoice['unlocked'] and $invoice['documents_status'] !== "void")),
        "unlocked" => array_values(array_filter($account['invoices'], fn($invoice) => $invoice['unlocked'] and $invoice['documents_status'] !== "void")),
        "elsewhere" => array_values(array_map(fn($invoice) => $invoice['printed'], array_filter(invoicesOf([$projectId]), fn($invoice) => $invoice['inForce'] and $invoice['projects_id'] != $projectId))),
        "canChoose" => ($project['projectsTypes_config_finance'] == 1 and $CONFIG['FILES_ENABLED'] == "Enabled" and $AUTH->data['instance']['instances_storageEnabled'] == 1 and $AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:VIEW") and $AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:CREATE")),
        "dues" => ["project" => invoiceDueDate($project, "full"), "terms" => invoiceDueDate($project, "partial")],
    ];
}
