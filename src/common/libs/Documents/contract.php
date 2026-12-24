<?php
/**
 * What a project's quotes and change orders said, and the contract they add up to.
 *
 * Every revision of a quote or change order keeps a snapshot of the project's billable lines (documentSnapshot()) in its
 * documents row. The quote the client accepted last is the start of the contract, and each accepted change order moves it
 * on: it is based on the quote or change order before it (documents_basedOn), and its snapshot is every line of the
 * contract once it is accepted. So the contract is always the last snapshot in that chain, and comparing it with the
 * project as it is now gives what hasn't been issued yet.
 *
 * A quote that was imported (documentImport.php) is listed, but isn't part of the contract until it is locked, and has a
 * snapshot only if someone filled it in from the project.
 *
 * Money is in minor units of the business's currency. Nothing here checks permissions, which is up to whatever calls it.
 */

const DOCUMENT_SNAPSHOT_VERSION = 1;
const DOCUMENT_SNAPSHOT_DATES = ["deliver" => "projects_dates_deliver_start", "start" => "projects_dates_use_start", "finish" => "projects_dates_use_end", "collect" => "projects_dates_deliver_end"];
//A change order's statuses, and the color of each one's badge. A quote only has "accepted", or none
const CHANGE_ORDER_STATUSES = ["draft" => ["name" => "Draft", "badge" => "secondary"], "sent" => ["name" => "Sent", "badge" => "primary"], "accepted" => ["name" => "Accepted", "badge" => "success"], "declined" => ["name" => "Declined", "badge" => "danger"]];
//s3files_meta_type of the PDFs that s3files/uploadProjectInvoice.php stores, besides the invoice, quote and delivery note
const CHANGE_ORDER_FILE_TYPE = 28;
const CALL_SHEET_FILE_TYPE = 29;

/**
 * Every line the client is charged for, whoever is asking and whatever is printed, and what it comes to. The total is
 * always payments.subTotal of projectFinancials(), as each line is rounded the same way.
 *
 * Its format, which is what is stored as JSON:
 *   version, type, currency, date (Y-m-d)
 *   projects: [{id, name, deliver, start, finish, collect, days, weeks}] (the dates, or null, and how long equipment is charged for), the project first, then its sub-projects if they are on the document; subProjects: bool
 *                 Snapshots from before days and weeks were kept don't have them
 *   options: the names of the options ticked when it was made
 *   lines: [{key, group, project, item, description, quantity, unit, discount, total, hidden, estimate}]
 *     key          what the line is on the project, which stays the same however it is edited: asset:(assetsAssignments_id),
 *                  note:(projectsQuoteLines_id), crew:(crewAssignments_id) or payment:(payments_id)
 *     group        equipment, notes, subHire, sales or staff
 *     item         type:(assetTypes_id) for equipment, otherwise null
 *     unit         the price of one, before the discount (a percentage). 0 if it isn't charged for
 *     total        the price of them all, after the discount
 *     hidden       true if the client isn't shown the line, though it is charged for
 *     estimate     true if it is for crew whose time is an estimate, which the document says
 *     rates        [a day's, a week's] for equipment whose price goes by how long it is charged for. Not on other lines, or in older snapshots
 *   totals: {equipment (with the notes), subHire, sales, staff, total, received (payments up to then)}
 *
 * @param array $project From projectDetails(), with its $financials from projectFinancials()
 * @param array $children From subProjectsWithFinancials(), to include them
 * @param array $context type, options, and publishedNames (false to describe equipment as what it really is)
 */
function documentSnapshot(array $project, array $financials, array $children = [], array $context = []): array
{
    global $AUTH;
    $snapshot = [
        "version" => DOCUMENT_SNAPSHOT_VERSION, "type" => $context['type'] ?? null, "currency" => $AUTH->data['instance']['instances_config_currency'], "date" => date("Y-m-d"),
        "projects" => [], "subProjects" => !empty($context['subProjects']), "options" => $context['options'] ?? [], "lines" => [],
        "totals" => ["equipment" => 0, "subHire" => 0, "sales" => 0, "staff" => 0, "total" => 0, "received" => 0],
    ];
    foreach (array_merge([["project" => $project, "FINANCIALS" => $financials]], $children) as $part) {
        $id = (int) $part['project']['projects_id'];
        $snapshot['projects'][] = ["id" => $id, "name" => $part['project']['projects_name']] + array_map(fn($column) => $part['project'][$column] ?? null, DOCUMENT_SNAPSHOT_DATES)
            + ["days" => (int) $part['FINANCIALS']['priceMaths']['days'], "weeks" => (int) $part['FINANCIALS']['priceMaths']['weeks']];
        array_push($snapshot['lines'], ...documentSnapshotLines($id, $part['FINANCIALS'], $context['publishedNames'] ?? true));
        $snapshot['totals']['equipment'] += (int) $part['FINANCIALS']['prices']['total']->getAmount();
        foreach (["subHire", "sales", "staff"] as $ledger) $snapshot['totals'][$ledger] += (int) $part['FINANCIALS']['payments'][$ledger]['total']->getAmount();
        $snapshot['totals']['total'] += (int) $part['FINANCIALS']['payments']['subTotal']->getAmount();
        $snapshot['totals']['received'] += (int) $part['FINANCIALS']['payments']['received']['total']->getAmount();
    }
    return $snapshot;
}

/** One project's lines for documentSnapshot() */
function documentSnapshotLines(int $projectId, array $financials, bool $publishedNames): array
{
    global $DBLIB;
    $lines = [];
    $add = function ($line) use (&$lines, $projectId) {
        $lines[] = array_replace(["key" => null, "group" => null, "project" => $projectId, "item" => null, "description" => "", "quantity" => 1, "unit" => 0, "discount" => 0, "total" => 0, "hidden" => false, "estimate" => false], $line);
    };
    foreach (array_merge([$financials['assetsAssigned']], array_column($financials['assetsAssignedSUB'], "assets")) as $types) {
        foreach ($types as $type) foreach ($type['assets'] as $asset) {
            $name = ($asset['manufacturers_id'] != 1 ? $asset['manufacturers_name'] . " - " : "") . $asset['assetTypes_name'];
            $add([
                "key" => "asset:" . $asset['assetsAssignments_id'], "group" => "equipment", "item" => "type:" . $asset['assetTypes_id'],
                "description" => ($publishedNames and $asset['publishedName'] !== null) ? $asset['publishedName'] : $name,
                "quantity" => (int) $asset['assetsAssignments_quantity'], "unit" => (int) $asset['unitPrice']->getAmount(),
                "discount" => round((float) $asset['assetsAssignments_discount'], 4), "total" => (int) $asset['discountPrice']->getAmount(), "hidden" => $asset['assetsAssignments_hidden'] == 1,
            ] + (($asset['assetsAssignments_customPrice'] == null and $asset['assetsAssignments_excludedFromTotals'] != 1) ? ["rates" => [(int) projectFinance::assignmentRate($asset, "dayRate"), (int) projectFinance::assignmentRate($asset, "weekRate")]] : []));
        }
    }
    foreach (array_merge(...array_column($financials['quote']['sections'], "lines"), ...[$financials['quote']['lines']]) as $line) {
        $add([
            "key" => "note:" . $line['projectsQuoteLines_id'], "group" => "notes", "description" => (string) $line['projectsQuoteLines_text'],
            "quantity" => (int) $line['projectsQuoteLines_quantity'], "unit" => (int) $line['unitPrice']->getAmount(), "total" => (int) $line['price']->getAmount(),
        ]);
    }
    $estimates = [];
    $crew = array_values(array_filter(array_column($financials['payments']['staff']['ledger'], "crewAssignments_id")));
    if ($crew) {
        $DBLIB->where("crewAssignments_id", $crew, "IN");
        $DBLIB->where("crewAssignments_estimate", 1);
        $estimates = $DBLIB->getValue("crewAssignments", "crewAssignments_id", null) ?: [];
    }
    foreach (["subHire", "sales", "staff"] as $ledger) foreach ($financials['payments'][$ledger]['ledger'] as $payment) {
        $add([
            "key" => $payment['crewAssignments_id'] !== null ? "crew:" . $payment['crewAssignments_id'] : "payment:" . $payment['payments_id'], "group" => $ledger,
            "description" => (string) $payment['payments_comment'], "quantity" => (int) $payment['payments_quantity'], "discount" => $payment['payments_discount'] > 0 ? round((float) $payment['payments_discount'], 4) : 0,
            "unit" => (int) $payment['payments_amount']->getAmount(), "total" => (int) $payment['payments_discountPrice']->getAmount(), "estimate" => in_array($payment['crewAssignments_id'], $estimates),
        ]);
    }
    //Discounts on the whole project, as lines that take off what they come to, so that the lines add up to the total
    foreach ($financials['payments']['discount']['ledger'] ?? [] as $payment) {
        $amount = 0 - (int) $payment['payments_discountPrice']->getAmount();
        $add(["key" => "payment:" . $payment['payments_id'], "group" => "discount", "description" => projectFinance::projectDiscountLabel($payment), "unit" => $amount, "total" => $amount]);
    }
    return $lines;
}

/**
 * What a line says, for telling whether two are the same. Equipment is told apart by its asset type, as its name can
 * change without what was agreed changing; everything else is its description.
 */
function documentLineSays(array $line): string
{
    return json_encode([$line['group'], $line['item'] ?? $line['description'], $line['quantity'], $line['unit'], (float) $line['discount'], $line['total']]);
}

/**
 * What changed between two snapshots:
 *  1. Lines with the same key are the same line. If what they say (documentLineSays()) differs, the line is changed.
 *  2. A line only in the first is removed, and one only in the second is added.
 *  3. A removed line and an added one that say exactly the same cancel out: one microphone taken off and another of the
 *     same type put on at the same price, or a stagehand replaced by another, changes nothing for the client.
 *
 * @return array [{change: added|removed|changed, before: line or null, after: line or null, delta: int}]. The deltas always
 *               add up to the difference between the snapshots' totals
 */
function documentChanges(array $from, array $to): array
{
    $before = array_column($from['lines'], null, "key");
    $after = array_column($to['lines'], null, "key");
    $removed = [];
    foreach (array_diff_key($before, $after) as $key => $line) $removed[documentLineSays($line)][] = $key;
    foreach (array_diff_key($after, $before) as $key => $line) {
        $says = documentLineSays($line);
        if (empty($removed[$says])) continue;
        unset($before[array_shift($removed[$says])], $after[$key]);
    }
    $changes = [];
    foreach ($before as $key => $line) {
        $now = $after[$key] ?? null;
        if ($now !== null and documentLineSays($now) === documentLineSays($line)) continue;
        $changes[] = ["change" => $now === null ? "removed" : "changed", "before" => $line, "after" => $now, "delta" => ($now['total'] ?? 0) - $line['total']];
    }
    foreach (array_diff_key($after, $before) as $line) $changes[] = ["change" => "added", "before" => null, "after" => $line, "delta" => $line['total']];
    return $changes;
}

/** Whether two snapshots' projects have different dates: [{project, date (deliver, start, finish or collect), before, after}]. None for a snapshot that doesn't say what they were */
function documentDateChanges(array $from, array $to): array
{
    $changes = [];
    $before = array_column($from['projects'], null, "id");
    foreach ($to['projects'] as $project) foreach (array_keys(DOCUMENT_SNAPSHOT_DATES) as $date) {
        if (!isset($before[$project['id']]) or !array_key_exists($date, $before[$project['id']]) or $before[$project['id']][$date] === $project[$date]) continue;
        $changes[] = ["project" => $project['name'], "date" => $date, "before" => $before[$project['id']][$date], "after" => $project[$date]];
    }
    return $changes;
}

/**
 * How much of the difference between two snapshots is from equipment being charged for longer or shorter, which is already in
 * documentChanges(): what the lines on both cost for $to's days and weeks, less what they would for $from's, at $to's rates,
 * quantities and discounts. Lines with a price of their own don't go by the dates
 */
function documentDurationEffect(array $from, array $to): int
{
    $lengths = [];
    foreach ([$from, $to] as $side => $snapshot) foreach ($snapshot['projects'] as $project) {
        //An older snapshot only has the dates
        if (!isset($project['days'], $project['weeks']) and !empty($project['deliver']) and !empty($project['collect'])) $project = (new projectFinance())->durationMathsByDates($project['deliver'], $project['collect']) + $project;
        if (isset($project['days'], $project['weeks'])) $lengths[$project['id'] ?? 0][$side] = [(int) $project['days'], (int) $project['weeks']];
    }
    $before = array_column($from['lines'], null, "key");
    $effect = 0;
    foreach ($to['lines'] as $line) {
        $length = $lengths[$line['project']] ?? [];
        if (!isset($line['rates'], $before[$line['key']], $length[0], $length[1]) or $length[0] === $length[1]) continue;
        $unit = $line['rates'][0] * $length[0][0] + $line['rates'][1] * $length[0][1];
        $effect += $line['total'] - (int) (new Money\Money($unit * $line['quantity'], new Money\Currency($to['currency'])))->multiply(1 - $line['discount'] / 100)->getAmount();
    }
    return $effect;
}

/**
 * documentChanges() as they are shown: added, then removed, then changed, with those that say the same for one unit put
 * together with their quantities and totals added up (ten microphones added are one line). Changes are put together if both
 * what they were and what they are now are the same. For the client, lines they aren't shown are one line, if it comes to anything.
 */
function documentChangesForDisplay(array $changes, bool $forClient = false, string $otherAdjustments = ""): array
{
    $order = ["added" => 0, "removed" => 1, "changed" => 2];
    $groups = [];
    $hidden = 0;
    foreach ($changes as $change) {
        if ($forClient and ($change['before']['hidden'] ?? true) and ($change['after']['hidden'] ?? true)) {
            $hidden += $change['delta'];
            continue;
        }
        //The quantity is left out of an added or removed line, but not of one that changed, as "2 were 3" can't be added up
        $one = fn($line) => $line === null ? null : [$line['project'], $line['group'], $line['item'] ?? "", $line['description'], $line['unit'], $line['discount'], $line['estimate'], $change['change'] == "changed" ? $line['quantity'] : null];
        $key = json_encode([$change['change'], $one($change['before']), $one($change['after'])]);
        if (!isset($groups[$key])) {
            $groups[$key] = $change;
            continue;
        }
        foreach (["before", "after"] as $side) if ($change[$side] !== null) foreach (["quantity", "total"] as $add) $groups[$key][$side][$add] += $change[$side][$add];
        $groups[$key]['delta'] += $change['delta'];
    }
    $groups = array_values($groups);
    usort($groups, fn($a, $b) => $order[$a['change']] <=> $order[$b['change']]);
    if ($hidden !== 0) $groups[] = ["change" => "changed", "before" => null, "after" => null, "description" => $otherAdjustments, "delta" => $hidden];
    return $groups;
}

const DOCUMENT_SEARCH_TEXT_LENGTH = 16000; //Bytes: a very long document can only be found by its first few hundred lines

/** What to keep in documents_searchText, so that a document can be found by what its lines say without reading its snapshot */
function documentSearchText(array $texts): ?string
{
    $texts = array_unique(array_filter(array_map(fn($text) => trim((string) $text), $texts), fn($text) => $text !== ""));
    return $texts ? mb_strcut(implode("\n", $texts), 0, DOCUMENT_SEARCH_TEXT_LENGTH, "UTF-8") : null;
}

/** documentSearchText() for a snapshot: its projects, and the lines it is about - those an invoice bills, those a change order changes, or all of them */
function documentSnapshotSearchText(array $snapshot): ?string
{
    if (isset($snapshot['invoice'])) $lines = array_column($snapshot['invoice']['billed'], "line");
    elseif (isset($snapshot['changes'])) $lines = array_filter(array_merge(array_column($snapshot['changes'], "before"), array_column($snapshot['changes'], "after")));
    else $lines = $snapshot['lines'];
    return documentSearchText(array_merge(array_column($snapshot['projects'], "name"), array_column($lines, "description")));
}

/** Notes a document's snapshot on the row that take() reserved for it, and what its projects are expected to cost (projectBudget.php), which nothing that prints it has. A change order starts as a draft, $basedOn what it changes. Returns the snapshot's hash, for documentSnapshotHash() */
function documentSnapshotSave(int $documentId, array $snapshot, ?int $basedOn = null): string
{
    global $DBLIB;
    require_once __DIR__ . '/../bCMS/projectBudget.php';
    $json = json_encode($snapshot, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
    $costs = json_encode((object) projectPlannedCosts(array_column($snapshot['projects'], "id")));
    $DBLIB->where("documents_id", $documentId);
    $DBLIB->where("documents_reserved", 1); //What a stored document said never changes
    if (!$DBLIB->update("documents", ["documents_snapshot" => $json, "documents_costs" => $costs, "documents_searchText" => documentSnapshotSearchText($snapshot), "documents_total" => $snapshot['totals']['total'], "documents_basedOn" => $basedOn, "documents_status" => $basedOn === null ? null : "draft"])) throw new Exception("Could not save what the document says");
    return md5($json);
}

/** The hash of a document's snapshot as it is stored, or "" if it has none */
function documentSnapshotHash(int $documentId): string
{
    global $DBLIB;
    $DBLIB->where("documents_id", $documentId);
    $snapshot = $DBLIB->getValue("documents", "documents_snapshot");
    return $snapshot === null ? "" : md5($snapshot);
}

/** A document's snapshot, or null if it has none, as those from before there were any don't */
function documentSnapshotLoad(int $documentId): ?array
{
    global $DBLIB, $AUTH;
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("documents_id", $documentId);
    $snapshot = json_decode((string) $DBLIB->getValue("documents", "documents_snapshot"), true);
    return (is_array($snapshot) and ($snapshot['version'] ?? null) === DOCUMENT_SNAPSHOT_VERSION) ? $snapshot : null;
}

/**
 * A project's stored quotes and change orders, newest first, without their snapshots: the documents row with "printed"
 * (its number), "hasSnapshot", who made it, and its PDF's file, or null if that has been deleted. "group" is the same for
 * the revisions of one, "sort" puts them in this order, and "unlocked" is whether it was imported and isn't locked yet.
 * Imported ones come after the others, by date, as what number they have only says when they were imported.
 */
function contractDocuments(int $projectId): array
{
    global $DBLIB, $AUTH;
    $rows = $DBLIB->rawQuery(
        "SELECT documents.documents_id, documents_type, documents_prefix, documents_number, documents_revision, documents.projects_id, documents_created, documents_total, documents_basedOn, documents_status,
            documents_acceptedDate, documents_acceptedName, documents_acceptedNote, documents_acceptedRecorded, documents_snapshot IS NOT NULL AS hasSnapshot,
            documents_imported, documents_locked, documents_importGroup,
            users.users_name1, users.users_name2, s3files.s3files_id, s3files.s3files_name
        FROM documents
            LEFT JOIN users ON users.users_userid = documents.users_userid
            LEFT JOIN s3files ON s3files.s3files_id = documents.s3files_id AND s3files_meta_physicallyStored = 1 AND (s3files_meta_deleteOn IS NULL OR s3files_meta_deleteOn >= NOW())
        WHERE documents.instances_id = ? AND documents.projects_id = ? AND documents_type IN ('quote', 'changeOrder') AND documents_reserved = 0 AND documents_deleted = 0
        ORDER BY documents_number DESC, documents_revision DESC",
        [$AUTH->data['instance']['instances_id'], $projectId]
    );
    $made = $dates = [];
    foreach ($rows as $key => $row) {
        $group = $row['documents_type'] . ":" . DocumentNumbers::key($row);
        $rows[$key] += ["printed" => DocumentNumbers::printed($row), "group" => $group, "unlocked" => DocumentNumbers::isUnlocked($row)];
        if ($row['documents_imported'] === null) $made[$group] = (int) $row['documents_number'];
        $dates[$group] = max($dates[$group] ?? "", $row['documents_created']);
    }
    foreach ($rows as $key => $row) $rows[$key]['sort'] = [$made[$row['group']] ?? 0, $dates[$row['group']], $row['group'], (int) $row['documents_revision']];
    usort($rows, fn($a, $b) => $b['sort'] <=> $a['sort']);
    return $rows;
}

/**
 * Where a project's contract has got to:
 *   quotes, changeOrders  from contractDocuments()
 *   latest                the quote to make revisions of: the newest number's newest revision (DocumentNumbers::followed()), or null
 *   trail                 the accepted quote in force, then each change order accepted on it. Empty if there is no accepted quote
 *   tip                   the last of the trail, or null
 *   total                 what the contract comes to, or null if there is none or it isn't known
 *   open                  the change order to make revisions of: the newest still waiting for an answer, or null
 */
function projectContract(int $projectId): array
{
    $documents = contractDocuments($projectId);
    $contract = ["quotes" => [], "changeOrders" => [], "latest" => null, "trail" => [], "tip" => null, "total" => null, "open" => null];
    foreach ($documents as $document) $contract[$document['documents_type'] == "quote" ? "quotes" : "changeOrders"][] = $document;
    $contract['latest'] = DocumentNumbers::followed($contract['quotes']);

    $accepted = array_filter($contract['quotes'], fn($quote) => $quote['documents_status'] == "accepted" and !$quote['unlocked']);
    if (!$accepted) return $contract;
    usort($accepted, fn($a, $b) => [$b['documents_acceptedRecorded'], $b['documents_id']] <=> [$a['documents_acceptedRecorded'], $a['documents_id']]);
    $contract['trail'] = [$accepted[0]];
    $next = array_column(array_filter($contract['changeOrders'], fn($order) => $order['documents_status'] == "accepted"), null, "documents_basedOn");
    while (isset($next[end($contract['trail'])['documents_id']])) $contract['trail'][] = $next[end($contract['trail'])['documents_id']];
    $contract['tip'] = end($contract['trail']);
    $contract['total'] = $contract['tip']['documents_total'];
    foreach ($contract['trail'] as $key => $document) $contract['trail'][$key]['delta'] = $key == 0 ? null : $document['documents_total'] - $contract['trail'][$key - 1]['documents_total'];
    //Only the newest revision of a change order can be revised, and only until it is answered or something else is accepted
    $newest = $contract['changeOrders'][0] ?? null;
    if ($newest and $newest['documents_basedOn'] == $contract['tip']['documents_id'] and in_array($newest['documents_status'], ["draft", "sent"])) $contract['open'] = $newest;
    return $contract;
}

/**
 * The project as it is now, to compare with a snapshot: with its sub-projects if that has them. $children can be given
 * if they have already been worked out
 */
function projectSnapshotNow(array $project, array $financials, bool $subProjects, ?array $children = null, string $type = "quote", array $options = []): array
{
    if (!$subProjects) $children = [];
    elseif ($children === null) $children = count($project['subProjects']) > 0 ? subProjectsWithFinancials($project['subProjects']) : [];
    return documentSnapshot($project, $financials, $children, ["type" => $type, "subProjects" => $subProjects, "options" => $options]);
}

/**
 * Why the newest quote can't be made again as the same revision, or null if it can: only if it would say the same, and the
 * client hasn't accepted the copy that is stored
 *
 * @param array|null $quote projectContract()'s latest
 * @param array $now From projectSnapshotNow(), with sub-projects or not as the new copy would be
 */
function quoteRemakeProblem(?array $quote, array $now): ?string
{
    if (!$quote) return "There is no quote to generate again yet";
    if ($quote['documents_imported'] !== null) return $quote['printed'] . " was imported, so the copy the client has is kept. Make a new revision instead";
    if ($quote['documents_status'] == "accepted") return $quote['printed'] . " has been accepted, so the copy the client accepted is kept. Make a new revision instead";
    $before = documentSnapshotLoad((int) $quote['documents_id']);
    if (!$before) return $quote['printed'] . " is from before revisions kept what they said, so it can't be generated again. Make a new revision instead";
    if ($before['subProjects'] != $now['subProjects'] or documentChanges($before, $now) or documentDateChanges($before, $now)) return "The project has changed since " . $quote['printed'] . " was made. Make a new revision instead";
    return null;
}

/**
 * What the project's next change order says: a snapshot (documentSnapshot()) of the contract once it is accepted, with
 *   changes        from documentChanges(), against the contract as it is
 *   dates          from documentDateChanges(), against the contract as it is
 *   datesEffect    how much of the changes is from those dates (documentDurationEffect())
 *   previousTotal  what the contract comes to before it
 *   basis          the printed number of the quote or change order it changes, or "" for an example
 *   basedOn        that one's documents_id, or null
 * or a string saying why there can't be one
 *
 * @param bool $example For previewing the document settings: with no contract to change, everything counts as added
 */
function changeOrderDraft(array $project, array $financials, array $contract, bool $example = false)
{
    $tip = $contract['tip'];
    $before = $tip ? documentSnapshotLoad((int) $tip['documents_id']) : null;
    if (!$before and !$example) return $tip ? $tip['printed'] . " is from before quotes kept what they said, so there is nothing to compare with. Make a new revision of the quote and have that accepted" : "Mark a quote as accepted first. A change order changes what the client has agreed to";
    $now = projectSnapshotNow($project, $financials, $before['subProjects'] ?? false, null, "changeOrder");
    $changes = documentChanges($before ?? ["lines" => []], $now);
    $dates = $before ? documentDateChanges($before, $now) : [];
    if (!documentChangesForDisplay($changes, true) and !$dates and !$example) return "Nothing has changed since " . $tip['printed'];
    return $now + ["changes" => $changes, "dates" => $dates, "datesEffect" => $dates ? documentDurationEffect($before, $now) : 0, "previousTotal" => $before['totals']['total'] ?? 0, "basis" => $before ? DocumentNumbers::printedForClient($tip) : "", "basedOn" => $before ? (int) $tip['documents_id'] : null];
}

/** What a revision prints about the one it replaces ("Revision 2 - supersedes Revision 1 dated ..."), or "" if it is the first */
function documentSupersedes(array $document, string $type, int $projectId, array $settings): string
{
    global $DBLIB, $AUTH;
    if ($document['documents_revision'] < 2) return "";
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects_id", $projectId);
    $DBLIB->where("documents_type", $type);
    $DBLIB->where("documents_number", $document['documents_number']);
    $DBLIB->where("documents_revision", $document['documents_revision'], "<");
    $DBLIB->where("documents_reserved", 0);
    $DBLIB->where("documents_deleted", 0);
    $DBLIB->orderBy("documents_revision", "DESC");
    $previous = $DBLIB->getOne("documents", ["documents_revision", "documents_created"]);
    if (!$previous) return "";
    return strtr($settings['labels']['supersedes'], ["{revision}" => $document['documents_revision'], "{previous}" => $previous['documents_revision'], "{date}" => date($settings['dateFormat'], strtotime($previous['documents_created']))]);
}

/** One of the business's stored quotes or change orders, whose project isn't deleted, or null */
function contractDocumentById($id): ?array
{
    global $DBLIB, $AUTH;
    if (!is_scalar($id) or !ctype_digit((string) $id)) return null;
    return $DBLIB->rawQueryOne(
        "SELECT documents.*, projects_name FROM documents JOIN projects ON projects.projects_id = documents.projects_id
        WHERE documents_id = ? AND documents.instances_id = ? AND projects.instances_id = documents.instances_id AND projects_deleted = 0
            AND documents_type IN ('quote', 'changeOrder') AND documents_reserved = 0 AND documents_deleted = 0",
        [$id, $AUTH->data['instance']['instances_id']]
    ) ?: null;
}

/** The columns of a document that the client has accepted, from the date (Y-m-d), name and note entered, or what is wrong with them */
function contractAcceptance(array $acceptance)
{
    global $AUTH;
    $date = DateTime::createFromFormat("!Y-m-d", $acceptance['date'] ?? "");
    if (!$date or $date->format("Y-m-d") !== $acceptance['date']) return "Enter the date it was accepted";
    $name = trim($acceptance['name'] ?? "");
    if ($name === "" or mb_strlen($name) > 200) return "Enter who accepted it, in up to 200 characters";
    $note = trim($acceptance['note'] ?? "");
    if (mb_strlen($note) > 1000) return "The note can be up to 1000 characters";
    return ["documents_status" => "accepted", "documents_acceptedDate" => $acceptance['date'], "documents_acceptedName" => $name, "documents_acceptedNote" => $note === "" ? null : $note, "documents_acceptedUser" => $AUTH->data['users_userid']];
}

/**
 * Changes the status of a quote or change order. Accepting a change order makes it the contract, so it must have been made
 * from the contract as it is now. Accepting can be undone until something else has been accepted on top of it.
 *
 * @param array $document From contractDocumentById()
 * @param string $status accepted, or for a change order draft, sent or declined too. "" takes a quote's acceptance back
 * @param array $acceptance date (Y-m-d), name and note, for accepted
 * @return string|null What is wrong, or null if it was changed
 */
function contractSetStatus(array $document, string $status, array $acceptance = []): ?string
{
    global $DBLIB, $AUTH, $bCMS;
    $isQuote = $document['documents_type'] == "quote";
    if (DocumentNumbers::isUnlocked($document)) return "This was imported and isn't locked yet, so edit it instead";
    if (!($isQuote ? in_array($status, ["", "accepted"], true) : isset(CHANGE_ORDER_STATUSES[$status]))) return "Status not recognized";
    $update = ["documents_status" => $status === "" ? null : $status, "documents_acceptedDate" => null, "documents_acceptedName" => null, "documents_acceptedNote" => null, "documents_acceptedRecorded" => null, "documents_acceptedUser" => null];
    if ($status == "accepted") {
        $update = contractAcceptance($acceptance);
        if (is_string($update)) return $update;
        $name = $update['documents_acceptedName'];
    }

    $DBLIB->startTransaction();
    try {
        //Two answers at once wait their turn, so that they can't both build on the same contract
        $DBLIB->rawQueryOne("SELECT projects_id FROM projects WHERE projects_id = ? FOR UPDATE", [$document['projects_id']]);
        $contract = projectContract((int) $document['projects_id']);
        $documents = array_column(array_merge($contract['quotes'], $contract['changeOrders']), null, "documents_id");
        $current = $documents[$document['documents_id']] ?? null;
        $error = $current ? null : "Document not found";
        if (!$error and $current['documents_status'] == "accepted") {
            $later = array_values(array_filter($contract['changeOrders'], fn($order) => $order['documents_status'] == "accepted" and $order['documents_basedOn'] == $current['documents_id']));
            if ($status != "accepted" and $later) $error = $later[0]['printed'] . " was accepted on top of this. Take back its acceptance first";
        } elseif (!$error and $status == "accepted") {
            $update['documents_acceptedRecorded'] = date("Y-m-d H:i:s");
            if (!$isQuote and (!$contract['tip'] or $contract['tip']['documents_id'] != $current['documents_basedOn'])) $error = "The contract has changed since this change order was made. Create it again, then mark that one as accepted";
        }
        if ($error) {
            $DBLIB->rollback();
            return $error;
        }
        $DBLIB->where("documents_id", $current['documents_id']);
        if (!$DBLIB->update("documents", $update)) throw new Exception("Could not change the document's status");
        if ($status == "accepted") $said = "Marked " . $current['printed'] . " as accepted by " . $name;
        elseif ($current['documents_status'] == "accepted") $said = "Took back the acceptance of " . $current['printed'];
        else $said = "Marked " . $current['printed'] . " as " . strtolower(CHANGE_ORDER_STATUSES[$status]['name'] ?? "not accepted");
        $bCMS->auditLog("DOCUMENT-STATUS", "projects", $said, $AUTH->data['users_userid'], null, $document['projects_id'], $current['documents_id']);
        $DBLIB->commit();
    } catch (Throwable $e) {
        $DBLIB->rollback();
        throw $e;
    }
    return null;
}

/** An amount in minor units as money with its sign, for a difference: +£10.00 */
function moneyChange(int $amount): string
{
    global $AUTH;
    $formatter = new Money\Formatter\IntlMoneyFormatter(new NumberFormatter(moneyLocale(), NumberFormatter::CURRENCY), new Money\Currencies\ISOCurrencies());
    return ($amount > 0 ? "+" : "") . $formatter->format(new Money\Money($amount, new Money\Currency($AUTH->data['instance']['instances_config_currency'])));
}

/**
 * The contract as the project page's Documents tab shows it: projectContract() with
 *   remake   {problem, subProjects} for making the latest quote's revision again: why it can't be (or null), and whether it has the sub-projects
 *   unissued {count, delta, dates} how the project differs from the contract, with whether its dates do, or null if there is none to compare with
 *   canChange whether a change order can be made: there is something in it to show the client
 *
 * @param array $children From subProjectsWithFinancials()
 */
function projectContractForPage(array $project, array $financials, array $children): array
{
    $contract = projectContract((int) $project['projects_id']);
    $contract += ["remake" => null, "unissued" => null, "canChange" => false];
    if ($contract['latest']) {
        $before = documentSnapshotLoad((int) $contract['latest']['documents_id']);
        $subProjects = $before['subProjects'] ?? false;
        $contract['remake'] = ["problem" => quoteRemakeProblem($contract['latest'], projectSnapshotNow($project, $financials, $subProjects, $children)), "subProjects" => $subProjects];
    }
    $agreed = $contract['tip'] ? documentSnapshotLoad((int) $contract['tip']['documents_id']) : null;
    if ($agreed) {
        $now = projectSnapshotNow($project, $financials, $agreed['subProjects'], $children);
        $changes = documentChanges($agreed, $now);
        $dates = documentDateChanges($agreed, $now);
        $contract['unissued'] = ["count" => count($changes) + count($dates), "delta" => array_sum(array_column($changes, "delta")), "dates" => count($dates) > 0];
        $contract['canChange'] = count(documentChangesForDisplay($changes, true)) > 0 or count($dates) > 0;
    }
    return $contract;
}
