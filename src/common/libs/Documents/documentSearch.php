<?php
/**
 * Finding the business's numbered documents and its vendors' bills, by number or by anything else: the Documents page (documents.php) and the
 * documents in the search box at the top of every page (Search.php).
 *
 * Each kind of document is a source (documentSearchSources()). A search asks each source the user may see for what matches,
 * and puts them together to sort and page through. A source's "allowed" is the only thing that decides whether its
 * documents are found at all, and is the permission it takes to open them where they live. To add a kind of document,
 * add a source: it doesn't have to be in the documents table.
 *
 * A source is an array of:
 *   types     [type => its name], for the type filter
 *   allowed   whether the user may see them
 *   from      SQL: its table and joins, with the alias "documents" only if it is the documents table
 *   where     SQL that keeps it to the current business's documents that aren't deleted, and params for its ?s
 *   columns   [name => SQL] for each of id, type, number, revision, date, total, project, client, vendor, current (whether
 *             it is the newest revision), revised (whether it has more than one) and unlocked (whether it was imported and
 *             isn't locked yet). A search that needs one that a source
 *             doesn't have finds none of its documents. "number" must be a whole number, as they are sorted together: a
 *             source whose numbers can be anything, such as a vendor's own, leaves it out
 *   search    [SQL with one ?, ...] of what the words of a search can be in
 *   numbers   function: the IDs of the documents with the number that was typed, from documentNumberParse(). Or if its numbers can
 *             be anything, "numbersAsTyped", which is given what was typed
 *   projects  only if a document can be for several projects, instead of a project column: SQL to select their IDs, that a
 *             condition on the document's ID can be put after
 *   statuses  [key => ["name", "badge"]]
 *   status    function: SQL for being in one of these statuses, given a list of keys of statuses (from no request: checked)
 *   rows      function: what to show for these IDs, as [id => row]. See documentSearchRows()
 *
 * Money is in minor units of the business's currency.
 */

require_once __DIR__ . '/../bCMS/purchaseOrders.php';
require_once __DIR__ . '/../bCMS/vendorBills.php';

const DOCUMENT_SEARCH_WORDS = 6; //More words than this in a search are left out of it
const DOCUMENT_SEARCH_SORTS = ["date", "number", "total"];
//What a document that has no status of its own, or has been replaced by a newer revision, is shown as
const DOCUMENT_SEARCH_NO_STATUS = ["none" => ["name" => "No status", "badge" => null], "superseded" => ["name" => "Superseded", "badge" => "info"]];
//Whether a row of documents was imported and isn't locked yet: DocumentNumbers::isUnlocked()
const DOCUMENT_SEARCH_UNLOCKED = "(documents.documents_imported IS NOT NULL AND documents.documents_locked IS NULL)";

/** Whether the user can see invoices: as the project's Documents tab has it, for the prices */
function documentSearchSeesMoney(): bool
{
    global $AUTH;
    return $AUTH->instancePermissionCheck("PROJECTS:VIEW") and $AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:VIEW");
}

/** Whether the user can see quotes and change orders, with what they come to */
function documentSearchSeesQuotes(): bool
{
    global $AUTH;
    return $AUTH->instancePermissionCheck("PROJECTS:VIEW") and $AUTH->instancePermissionCheck("PROJECTS:QUOTES:VIEW");
}

/** What the business calls a type of document that projects have */
function documentSearchName(string $type): string
{
    return documentName($type, $type == "quote" ? "Quote" : DOCUMENT_NAMES[$type]);
}

/** Every source, by name */
function documentSearchSources(): array
{
    global $AUTH;
    $money = documentSearchSeesMoney();
    $own = "CASE WHEN documents.documents_status = 'accepted' THEN 'accepted' WHEN NOT " . DOCUMENT_SEARCH_CURRENT . " THEN 'superseded' ELSE COALESCE(documents.documents_status, 'none') END";
    return [
        "quote" => documentSearchProjectSource("quote", documentSearchName("quote"), documentSearchSeesQuotes(), array_diff_key(CHANGE_ORDER_STATUSES, ["draft" => 1]), $own),
        "changeOrder" => documentSearchProjectSource("changeOrder", documentSearchName("changeOrder"), documentSearchSeesQuotes(), CHANGE_ORDER_STATUSES, $own, "projectsTypes.projectsTypes_config_finance = 1"),
        "invoice" => array_replace(documentSearchProjectSource("invoice", documentSearchName("invoice"), $money, INVOICE_STATUSES, $own), ["status" => "documentSearchInvoiceStatus"]),
        "deliveryNote" => documentSearchProjectSource("deliveryNote", documentSearchName("deliveryNote"), $AUTH->instancePermissionCheck("PROJECTS:VIEW"), [], $own),
        "purchaseOrder" => documentSearchPurchaseOrders(),
        "vendorBill" => documentSearchVendorBills(),
    ];
}

/** Whether a row of documents is the newest revision of its number, or for an imported one without a number, of those it was put together with */
const DOCUMENT_SEARCH_CURRENT = "(NOT EXISTS (SELECT 1 FROM documents newer WHERE newer.instances_id = documents.instances_id AND newer.documents_number = documents.documents_number
    AND newer.documents_type = documents.documents_type AND newer.documents_revision > documents.documents_revision AND newer.documents_reserved = 0 AND newer.documents_deleted = 0)
    AND NOT EXISTS (SELECT 1 FROM documents newer WHERE newer.instances_id = documents.instances_id AND newer.documents_importGroup = documents.documents_importGroup
    AND newer.documents_revision > documents.documents_revision AND newer.documents_deleted = 0))";
const DOCUMENT_SEARCH_REVISED = "(EXISTS (SELECT 1 FROM documents other WHERE other.instances_id = documents.instances_id AND other.documents_number = documents.documents_number
    AND other.documents_type = documents.documents_type AND other.documents_revision <> documents.documents_revision AND other.documents_reserved = 0 AND other.documents_deleted = 0)
    OR EXISTS (SELECT 1 FROM documents other WHERE other.instances_id = documents.instances_id AND other.documents_importGroup = documents.documents_importGroup
    AND other.documents_revision <> documents.documents_revision AND other.documents_deleted = 0))";
const DOCUMENT_SEARCH_COLUMNS = [
    "id" => "documents.documents_id", "type" => "documents.documents_type", "number" => "documents.documents_number", "revision" => "documents.documents_revision", "date" => "documents.documents_created",
    "current" => DOCUMENT_SEARCH_CURRENT, "revised" => DOCUMENT_SEARCH_REVISED, "unlocked" => DOCUMENT_SEARCH_UNLOCKED,
];

/** A source for one type of document that a project has. They live on its Documents tab, and one whose project is deleted isn't found */
function documentSearchProjectSource(string $type, string $name, bool $allowed, array $statuses, string $status, string $also = "1=1"): array
{
    global $AUTH;
    return [
        "types" => [$type => $name],
        "allowed" => $allowed,
        "from" => "documents
            JOIN projects ON projects.projects_id = documents.projects_id AND projects.instances_id = documents.instances_id AND projects.projects_deleted = 0
            LEFT JOIN projectsTypes ON projectsTypes.projectsTypes_id = projects.projectsTypes_id
            LEFT JOIN clients ON clients.clients_id = projects.clients_id",
        "where" => "documents.instances_id = ? AND documents.documents_type = ? AND documents.documents_reserved = 0 AND documents.documents_deleted = 0 AND " . $also,
        "params" => [$AUTH->data['instance']['instances_id'], $type],
        //A project of a type without finance doesn't show what its documents come to
        "columns" => DOCUMENT_SEARCH_COLUMNS + ["project" => "documents.projects_id", "client" => "projects.clients_id", "total" => "IF(projectsTypes.projectsTypes_config_finance = 1, documents.documents_total, NULL)"],
        "search" => ["projects.projects_name LIKE ?", "clients.clients_name LIKE ?", "documents.documents_searchText LIKE ?", "documents.documents_acceptedName LIKE ?", "documents.documents_acceptedNote LIKE ?"],
        "numbers" => fn($parsed) => documentSearchByNumber($parsed, [$type]),
        "statuses" => $statuses + DOCUMENT_SEARCH_NO_STATUS,
        "status" => fn($keys) => $status . " IN ('" . implode("','", $keys) . "')",
        "rows" => fn($ids) => documentSearchProjectRows($ids, $type),
    ];
}

/** The source for purchase orders, whose documents are its revisions. Its status is its newest revision's */
function documentSearchPurchaseOrders(): array
{
    global $AUTH;
    $types = [];
    foreach (PURCHASE_ORDER_TYPES as $key => $type) $types[$type['document']] = ($key == "subrental" ? subrentalLabel($type['name']) : $type['name']) . " PO";
    return [
        "types" => $types,
        "allowed" => $AUTH->instancePermissionCheck("PURCHASE_ORDERS:VIEW"),
        "from" => "documents
            JOIN purchaseOrders ON purchaseOrders.purchaseOrders_id = documents.purchaseOrders_id AND purchaseOrders.instances_id = documents.instances_id AND purchaseOrders.purchaseOrders_deleted = 0
            LEFT JOIN projects ON projects.projects_id = purchaseOrders.projects_id AND projects.projects_deleted = 0",
        "where" => "documents.instances_id = ? AND documents.documents_reserved = 0 AND documents.documents_deleted = 0",
        "params" => [$AUTH->data['instance']['instances_id']],
        //Who the project's client is takes permission to see projects
        "columns" => DOCUMENT_SEARCH_COLUMNS + ["project" => "purchaseOrders.projects_id", "vendor" => "purchaseOrders.vendors_id", "total" => "documents.documents_total"] + ($AUTH->instancePermissionCheck("PROJECTS:VIEW") ? ["client" => "projects.clients_id"] : []),
        "search" => ["projects.projects_name LIKE ?", "purchaseOrders.purchaseOrders_payeeName LIKE ?", "purchaseOrders.purchaseOrders_payeeContact LIKE ?", "purchaseOrders.purchaseOrders_shipToName LIKE ?", "documents.documents_searchText LIKE ?"],
        "numbers" => fn($parsed) => documentSearchByNumber($parsed, array_keys($types)),
        "statuses" => array_map(fn($status) => array_intersect_key($status, ["name" => 1, "badge" => 1]), PURCHASE_ORDER_STATUSES) + ["superseded" => DOCUMENT_SEARCH_NO_STATUS['superseded']],
        "status" => fn($keys) => "IF(purchaseOrders.documents_id = documents.documents_id, purchaseOrders.purchaseOrders_status, 'superseded') IN ('" . implode("','", $keys) . "')",
        "rows" => "documentSearchPurchaseOrderRows",
    ];
}

/** The source for vendors' bills, which aren't in the documents table. Their numbers are the vendors' own, so they can be anything, and two can be the same */
function documentSearchVendorBills(): array
{
    global $DBLIB, $AUTH;
    $instanceId = $AUTH->data['instance']['instances_id'];
    return [
        "types" => ["vendorBill" => "Vendor Bill"],
        "allowed" => $AUTH->instancePermissionCheck("VENDOR_BILLS:VIEW"),
        "from" => "vendorBills",
        "where" => "vendorBills.instances_id = ? AND vendorBills.vendorBills_deleted = 0",
        "params" => [$instanceId],
        "columns" => ["id" => "vendorBills.vendorBills_id", "type" => "'vendorBill'", "date" => "vendorBills.vendorBills_date", "total" => "vendorBills.vendorBills_amount", "vendor" => "vendorBills.vendors_id"],
        //Each line can be for a project, or for a purchase order that is for one
        "projects" => "SELECT projects.projects_id AS id FROM vendorBillLines LEFT JOIN purchaseOrders ON purchaseOrders.purchaseOrders_id = vendorBillLines.purchaseOrders_id
            JOIN projects ON projects.projects_id = COALESCE(vendorBillLines.projects_id, purchaseOrders.projects_id) AND projects.projects_deleted = 0 WHERE vendorBillLines.vendorBillLines_deleted = 0 AND vendorBillLines.vendorBills_id",
        "search" => ["vendorBills.vendorBills_number LIKE ?", "vendorBills.vendorBills_payeeName LIKE ?"],
        "numbersAsTyped" => fn($text) => array_column($DBLIB->rawQuery("SELECT vendorBills_id FROM vendorBills WHERE instances_id = ? AND vendorBills_deleted = 0 AND vendorBills_number = ?", [$instanceId, $text]) ?: [], "vendorBills_id"),
        "statuses" => array_map(fn($status) => array_intersect_key($status, ["name" => 1, "badge" => 1]), VENDOR_BILL_STATUSES),
        "status" => fn($keys) => "vendorBills.vendorBills_status IN ('" . implode("','", $keys) . "')",
        "rows" => "documentSearchVendorBillRows",
    ];
}

/** SQL for an invoice being in one of these statuses. Whether it is paid isn't stored, so those are worked out for all of the business's */
function documentSearchInvoiceStatus(array $keys): string
{
    $any = ["0=1"];
    if (in_array("void", $keys)) $any[] = "documents.documents_status = 'void'";
    if (in_array("superseded", $keys)) $any[] = "(COALESCE(documents.documents_status, '') <> 'void' AND NOT " . DOCUMENT_SEARCH_CURRENT . ")";
    if (in_array("none", $keys)) $any[] = "((documents.documents_kind IS NULL OR " . DOCUMENT_SEARCH_UNLOCKED . ") AND COALESCE(documents.documents_status, '') <> 'void' AND " . DOCUMENT_SEARCH_CURRENT . ")";
    if (array_intersect($keys, ["draft", "sent", "partPaid", "paid"])) {
        $ids = array_keys(array_filter(invoiceStates(), fn($state) => in_array($state, $keys, true)));
        if ($ids) $any[] = "(projectsTypes.projectsTypes_config_finance = 1 AND documents.documents_id IN (" . implode(",", array_map("intval", $ids)) . "))";
    }
    return "(" . implode(" OR ", $any) . ")";
}

/**
 * Reads a document's number however it was typed: "INV-12", "inv12", "#12", "12", "LPO-12 R2", "Q-18r2".
 *
 * Every document of a business has a different number, whatever is printed before it, so the number is enough. But what is
 * before it must be something that goes before one - a prefix the business uses or has used, or what the document is
 * called - so that "Tour 2026" isn't taken for document 2026.
 *
 * @return array|null ["numbers" => usually one, but a prefix can end with a digit, "revision" => int or null], or null if it isn't one
 */
function documentNumberParse(string $text): ?array
{
    global $DBLIB, $AUTH;
    if (mb_strlen($text) > 60 or !preg_match('/^(.*?)(\d+)(?:[\s\-.,\/]*r(?:ev(?:ision)?)?[\s.]*(\d{1,4}))?$/isu', trim($text), $match)) return null;
    $simple = fn($prefix) => preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string) $prefix));
    [, $prefix, $digits] = $match;
    $prefix = $simple($prefix);
    $typed = $simple($prefix . $digits);
    $known = array_map($simple, [...DOCUMENT_PREFIXES, ...documentSettingsStored()['prefix'], ...array_values(DOCUMENT_NAMES), ...array_map(fn($type) => documentName($type, ""), array_keys(DOCUMENT_NAMES)), "PO", "Purchase Order", "Number", "No"]);
    $numbers = [];
    if ($prefix === "" or in_array($prefix, $known, true)) $numbers[] = $digits;
    foreach ($known as $one) if ($one !== "" and is_numeric(mb_substr($one, -1)) and str_starts_with($typed, $one)) $numbers[] = substr($typed, strlen($one));
    if (!$numbers) {
        //One that it used to use
        $used = $DBLIB->rawQuery("SELECT DISTINCT documents_prefix FROM documents WHERE instances_id = ?", [$AUTH->data['instance']['instances_id']]) ?: [];
        if (in_array($prefix, array_map($simple, array_column($used, "documents_prefix")), true)) $numbers[] = $digits;
    }
    $numbers = array_values(array_unique(array_map("intval", array_filter($numbers, fn($number) => ctype_digit($number) and strlen($number) < 11 and $number > 0 and $number <= 2147483647))));
    return $numbers ? ["numbers" => $numbers, "revision" => isset($match[3]) ? (int) $match[3] : null] : null;
}

/** The documents with a number, of these types: the revision that was typed, or the newest if none was or there is no such one */
function documentSearchByNumber(array $parsed, array $types): array
{
    global $DBLIB, $AUTH;
    $in = fn($values) => implode(",", array_fill(0, count($values), "?"));
    $rows = $DBLIB->rawQuery(
        "SELECT documents_id, documents_number, documents_revision FROM documents WHERE instances_id = ? AND documents_number IN (" . $in($parsed['numbers']) . ") AND documents_type IN (" . $in($types) . ")
            AND documents_reserved = 0 AND documents_deleted = 0 ORDER BY documents_revision ASC",
        [$AUTH->data['instance']['instances_id'], ...$parsed['numbers'], ...$types]
    ) ?: [];
    $found = [];
    foreach ($rows as $row) if (($found[$row['documents_number']]['documents_revision'] ?? null) !== $parsed['revision'] or $parsed['revision'] === null) $found[$row['documents_number']] = $row;
    return array_map("intval", array_column($found, "documents_id"));
}

/**
 * The filters in a request, checked, for documentSearch(). What isn't valid is left out.
 *
 * @param array $input q, type (one or a list), status, from and to (Y-m-d), project, client, vendor, min and max (amounts as
 *   typed), imported ("unlocked" for only those that were imported and aren't locked yet, whatever their revision), revised
 *   ("1" for only those with more than one revision) and revisions ("all" to find earlier revisions too)
 * @return array those, with min and max in minor units, and "problems": what to tell the user is wrong with them
 */
function documentSearchFilters(array $input): array
{
    global $AUTH;
    $sources = array_filter(documentSearchSources(), fn($source) => $source['allowed']);
    $text = fn($name) => is_string($input[$name] ?? null) ? trim($input[$name]) : "";
    $types = array_merge([], ...array_values(array_map(fn($source) => array_keys($source['types']), $sources)));
    $statuses = array_merge([], ...array_values(array_map(fn($source) => array_keys($source['statuses']), $sources)));
    $filters = [
        "q" => mb_substr($text("q"), 0, 200), "problems" => [],
        "type" => array_values(array_intersect($types, is_array($input['type'] ?? null) ? array_filter($input['type'], "is_string") : [$text("type")])),
        "status" => in_array($text("status"), $statuses, true) ? $text("status") : "",
        "imported" => $text("imported") === "unlocked" ? "unlocked" : "", "revised" => $text("revised") === "1", "revisions" => $text("revisions") === "all" ? "all" : "",
    ];
    foreach (["project", "client", "vendor"] as $record) $filters[$record] = (ctype_digit($text($record)) and strlen($text($record)) < 11) ? (int) $text($record) : null;
    foreach (["from" => "from", "to" => "to"] as $name => $label) {
        $date = DateTime::createFromFormat("!Y-m-d", $text($name));
        $filters[$name] = ($date and $date->format("Y-m-d") === $text($name) and $date->format("Y") > 1900) ? $text($name) : "";
        if ($text($name) !== "" and $filters[$name] === "") $filters['problems'][] = "The " . $label . " date isn't a date";
    }
    foreach (["min" => "smallest", "max" => "largest"] as $name => $label) {
        $amount = $text($name) === "" ? null : moneyInputParse($text($name), $AUTH->data['instance']['instances_config_currency']);
        $filters[$name] = ($amount === null or $amount === false or strlen($amount) > 15) ? null : (int) $amount;
        if ($text($name) !== "" and $filters[$name] === null) $filters['problems'][] = "The " . $label . " total isn't an amount";
    }
    return $filters;
}

/**
 * The documents that match these filters and that the user may see
 *
 * @param array $filters From documentSearchFilters()
 * @param string $sort One of DOCUMENT_SEARCH_SORTS. Whatever it is, a document whose number was searched for comes first
 * @return array ["rows" => for documentSearchRows(), "total" => how many match, "exact" => how many of them have the number that was searched for]
 */
function documentSearch(array $filters, string $sort = "date", bool $descending = true, int $limit = 25, int $offset = 0): array
{
    global $DBLIB;
    $number = $filters['q'] === "" ? null : documentNumberParse($filters['q']);
    $words = array_slice(preg_split('/\s+/u', $filters['q'], -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, DOCUMENT_SEARCH_WORDS);
    $selects = [];
    $params = [];
    $exact = 0;
    foreach (documentSearchSources() as $name => $source) {
        if (!$source['allowed']) continue;
        $columns = $source['columns'];
        $where = ["(" . $source['where'] . ")"];
        $values = $source['params'];
        $match = function ($column, $condition, $value) use ($columns, &$where, &$values) {
            $where[] = isset($columns[$column]) ? $columns[$column] . $condition : "0=1";
            if (isset($columns[$column])) $values[] = $value;
        };
        if ($filters['type']) {
            $types = array_intersect($filters['type'], array_keys($source['types']));
            if (!$types) continue;
            $where[] = $columns['type'] . " IN ('" . implode("','", $types) . "')";
        }
        if ($filters['status'] !== "") {
            if (!isset($source['statuses'][$filters['status']])) continue;
            $where[] = $source['status']([$filters['status']]);
        }
        foreach (["project", "client", "vendor"] as $record) if ($filters[$record] !== null and !($record == "project" and isset($source['projects']))) $match($record, " = ?", $filters[$record]);
        if ($filters['project'] !== null and isset($source['projects'])) {
            $where[] = "? IN (" . $source['projects'] . " = " . $columns['id'] . ")";
            $values[] = $filters['project'];
        }
        if ($filters['from'] !== "") $match("date", " >= ?", $filters['from'] . " 00:00:00");
        if ($filters['to'] !== "") $match("date", " <= ?", $filters['to'] . " 23:59:59");
        if ($filters['min'] !== null) $match("total", " >= ?", $filters['min']);
        if ($filters['max'] !== null) $match("total", " <= ?", $filters['max']);
        if ($filters['revised']) $where[] = $columns['revised'] ?? "0=1";
        if ($filters['imported'] !== "") $where[] = $columns['unlocked'] ?? "0=1";
        if (isset($source['numbersAsTyped'])) $ids = $filters['q'] === "" ? [] : $source['numbersAsTyped']($filters['q']);
        else $ids = $number ? $source['numbers']($number) : [];
        $isExact = $ids ? $columns['id'] . " IN (" . implode(",", array_map("intval", $ids)) . ")" : "0";
        //An earlier revision that was asked for by its number is found whether or not the others are
        if ($filters['revisions'] !== "all" and $filters['imported'] === "" and isset($columns['current'])) $where[] = "(" . $columns['current'] . " OR " . $isExact . ")";
        if ($words) {
            $found = [];
            foreach ($words as $word) {
                $found[] = "(" . implode(" OR ", $source['search']) . ")";
                array_push($values, ...array_fill(0, count($source['search']), "%" . addcslashes($word, "%_\\") . "%"));
            }
            $where[] = "(" . $isExact . " OR (" . implode(" AND ", $found) . "))";
        }
        $selects[] = "SELECT '" . $name . "' AS source, " . $columns['id'] . " AS id, " . $isExact . " AS exact, " . implode(", ", array_map(fn($column) => ($columns[$column] ?? "NULL") . " AS sort_" . $column, [...DOCUMENT_SEARCH_SORTS, "revision"])) . "
            FROM " . $source['from'] . " WHERE " . implode(" AND ", $where);
        array_push($params, ...$values);
    }
    if (!$selects) return ["rows" => [], "total" => 0, "exact" => 0];
    $all = "(" . implode(") UNION ALL (", $selects) . ")";
    $by = "sort_" . (in_array($sort, DOCUMENT_SEARCH_SORTS, true) ? $sort : "date");
    $direction = $descending ? "DESC" : "ASC";
    //How many there are is counted along with them, as looking twice would take twice as long
    $rows = $DBLIB->rawQuery("SELECT source, id, exact, COUNT(*) OVER () AS total, SUM(exact) OVER () AS allExact FROM (" . $all . ") found
        ORDER BY exact DESC, " . $by . " IS NULL, " . $by . " " . $direction . ", sort_number " . $direction . ", sort_revision " . $direction . ", source, id LIMIT " . $limit . " OFFSET " . max(0, $offset), $params) ?: [];
    $counts = $rows[0] ?? ($offset > 0 ? $DBLIB->rawQueryOne("SELECT COUNT(*) AS total, COALESCE(SUM(exact), 0) AS allExact FROM (" . $all . ") found", $params) : ["total" => 0, "allExact" => 0]);
    return ["rows" => $rows, "total" => (int) $counts['total'], "exact" => (int) $counts['allExact']];
}

/**
 * What to show for the rows of documentSearch(), in the same order. Each is:
 *   source, id, exact
 *   type      its type's name, and kind, such as an invoice's Partial, or null
 *   printed   its number, as it is printed on it
 *   status    ["key", "name", "badge"], or null if it has none
 *   date, due, total   as stored, or null
 *   project   ["name", "url"], and party, the client or who it was bought from. url is null if the user can't open it, or it is several projects. Either can be null
 *   by        who made it, or entered it
 *   imported  "unlocked" or "locked" for one that was imported, otherwise null, and mayEdit, whether the user may edit it (only until it is locked), and mayDelete, whether they may delete it
 *   file      its PDF's s3files_id, or null. Whether the user may open it is up to s3URL(), as ever
 *   url       where it lives, without the ROOTURL
 *   earlier   the revisions before it, newest first: [printed, date, total, url, file]
 */
function documentSearchRows(array $found): array
{
    $sources = documentSearchSources();
    $rows = [];
    foreach (array_unique(array_column($found, "source")) as $name) {
        $ids = array_map("intval", array_column(array_filter($found, fn($row) => $row['source'] === $name), "id"));
        if ($sources[$name]['allowed']) $rows[$name] = $sources[$name]['rows']($ids);
    }
    return array_values(array_filter(array_map(fn($row) => isset($rows[$row['source']][$row['id']]) ? $rows[$row['source']][$row['id']] + ["source" => $row['source'], "id" => (int) $row['id'], "exact" => $row['exact'] == 1] : null, $found)));
}

/** The rows of documents with these IDs, with $columns and $joins of their own, and what is the same for every document in the table */
function documentSearchDocuments(array $ids, string $columns, string $joins): array
{
    global $DBLIB, $AUTH;
    if (!$ids) return [];
    $file = "LEFT JOIN s3files ON s3files.s3files_id = documents.s3files_id AND s3files_meta_physicallyStored = 1 AND (s3files_meta_deleteOn IS NULL OR s3files_meta_deleteOn >= NOW())";
    $rows = $DBLIB->rawQuery(
        "SELECT documents.documents_id, documents.documents_type, documents.documents_prefix, documents.documents_number, documents.documents_revision, documents.documents_created, documents.documents_dueDate, documents.documents_total,
            documents.documents_kind, documents.documents_status, documents.documents_imported, documents.documents_locked, documents.documents_importGroup, documents.projects_id, NOT " . DOCUMENT_SEARCH_CURRENT . " AS superseded, users.users_name1, users.users_name2, s3files.s3files_id, " . $columns . "
        FROM documents LEFT JOIN users ON users.users_userid = documents.users_userid " . $file . " " . $joins . "
        WHERE documents.instances_id = ? AND documents.documents_id IN (" . implode(",", array_map("intval", $ids)) . ")",
        [$AUTH->data['instance']['instances_id']]
    ) ?: [];
    //The revisions before each, by type and number, or for imported ones without a number by what they were put together with
    $earlier = [];
    $revised = array_filter($rows, fn($row) => $row['documents_revision'] > 1);
    foreach (["documents_number", "documents_importGroup"] as $column) {
        $numbers = array_unique(array_filter(array_column($revised, $column), fn($number) => $number !== null));
        if ($numbers) foreach ($DBLIB->rawQuery(
            "SELECT documents_id, documents_type, documents_prefix, documents_number, documents_importGroup, documents_revision, documents_created, documents_total, s3files.s3files_id FROM documents " . $file . "
            WHERE documents.instances_id = ? AND " . $column . " IN (" . implode(",", array_map("intval", $numbers)) . ") AND documents_reserved = 0 AND documents_deleted = 0 ORDER BY documents_revision DESC",
            [$AUTH->data['instance']['instances_id']]
        ) as $row) $earlier[$row['documents_type']][DocumentNumbers::key($row)][] = $row;
    }
    foreach ($rows as $key => $row) $rows[$key]['earlier'] = array_filter($earlier[$row['documents_type']][DocumentNumbers::key($row)] ?? [], fn($other) => $other['documents_revision'] < $row['documents_revision']);
    return array_column($rows, null, "documents_id");
}

/** A row for documentSearchRows() from one of documentSearchDocuments(). $url is a function that gives where one of its revisions lives */
function documentSearchRow(array $row, string $type, ?string $kind, ?array $status, bool $seeTotal, ?array $project, ?array $party, callable $url, bool $mayEdit = false, bool $mayDelete = false): array
{
    $total = fn($document) => ($seeTotal and $document['documents_total'] !== null) ? (int) $document['documents_total'] : null;
    return [
        "type" => $type, "kind" => $kind, "printed" => DocumentNumbers::printed($row), "status" => $status, "date" => $row['documents_created'], "due" => $row['documents_dueDate'], "total" => $total($row),
        "project" => $project, "party" => $party, "by" => trim($row['users_name1'] . " " . $row['users_name2']), "file" => $row['s3files_id'], "url" => $url($row),
        "imported" => $row['documents_imported'] === null ? null : (DocumentNumbers::isUnlocked($row) ? "unlocked" : "locked"), "mayEdit" => ($mayEdit and DocumentNumbers::isUnlocked($row)), "mayDelete" => ($mayDelete and $row['documents_imported'] !== null),
        "earlier" => array_map(fn($other) => ["printed" => DocumentNumbers::printed($other), "date" => $other['documents_created'], "total" => $total($other), "url" => $url($other), "file" => $other['s3files_id']], array_values($row['earlier'])),
    ];
}

/** A status for a row, or null for one with nothing to say */
function documentSearchStatus(string $key, array $statuses): ?array
{
    return $key === "none" ? null : ["key" => $key] + array_intersect_key(($statuses + DOCUMENT_SEARCH_NO_STATUS)[$key], ["name" => 1, "badge" => 1]);
}

/** documentSearchRows() for a type of document that projects have */
function documentSearchProjectRows(array $ids, string $type): array
{
    global $AUTH;
    $rows = documentSearchDocuments($ids, "projects.projects_name, projectsTypes.projectsTypes_config_finance, clients.clients_id, clients.clients_name", "
        JOIN projects ON projects.projects_id = documents.projects_id LEFT JOIN projectsTypes ON projectsTypes.projectsTypes_id = projects.projectsTypes_id LEFT JOIN clients ON clients.clients_id = projects.clients_id");
    $states = $type == "invoice" && $rows ? invoiceStates() : [];
    $name = documentSearchName($type);
    $seeClients = $AUTH->instancePermissionCheck("CLIENTS:VIEW");
    return array_map(function ($row) use ($type, $name, $states, $seeClients) {
        $id = (int) $row['documents_id'];
        if ($type == "invoice") $status = $row['documents_status'] === "void" ? "void" : ($row['superseded'] ? "superseded" : ($row['projectsTypes_config_finance'] == 1 ? ($states[$id] ?? "none") : "none"));
        else $status = $row['documents_status'] === "accepted" ? "accepted" : ($row['superseded'] ? "superseded" : ($row['documents_status'] ?? "none"));
        $project = "/project/?id=" . $row['projects_id'];
        return documentSearchRow(
            $row, $name, $row['documents_kind'] === null ? null : INVOICE_KINDS[$row['documents_kind']], documentSearchStatus($status, $type == "invoice" ? INVOICE_STATUSES : CHANGE_ORDER_STATUSES),
            $row['projectsTypes_config_finance'] == 1 and $type != "deliveryNote",
            ["name" => $row['projects_name'], "url" => $project],
            $row['clients_id'] === null ? null : ["name" => $row['clients_name'], "url" => $seeClients ? "/client.php?id=" . $row['clients_id'] : null],
            //The Documents tab, which shows this one (project_index.twig). It lists delivery notes, and earlier revisions of invoices, by their files
            fn($document) => $project . (($type != "deliveryNote" and ($type != "invoice" or !($document['superseded'] ?? true))) ? "&show=document-" . $document['documents_id'] : ($document['s3files_id'] ? "&show=file-" . $document['s3files_id'] : "")) . "#file-view",
            documentImportMayEdit($type, $row['projectsTypes_config_finance'] == 1), documentImportMayDelete($type, $row['projectsTypes_config_finance'] == 1)
        );
    }, $rows);
}

/** documentSearchRows() for purchase orders */
function documentSearchPurchaseOrderRows(array $ids): array
{
    global $AUTH;
    $rows = documentSearchDocuments($ids, "purchaseOrders.purchaseOrders_id, purchaseOrders.documents_id AS currentId, purchaseOrders_type, purchaseOrders_status, purchaseOrders_payeeName, vendors_id, projects.projects_id AS projectId, projects.projects_name", "
        JOIN purchaseOrders ON purchaseOrders.purchaseOrders_id = documents.purchaseOrders_id LEFT JOIN projects ON projects.projects_id = purchaseOrders.projects_id AND projects.projects_deleted = 0");
    $seeVendors = $AUTH->instancePermissionCheck("VENDORS:VIEW");
    $seeProjects = $AUTH->instancePermissionCheck("PROJECTS:VIEW");
    return array_map(fn($row) => documentSearchRow(
        $row, ($row['purchaseOrders_type'] == "subrental" ? subrentalLabel("Subrental") : PURCHASE_ORDER_TYPES[$row['purchaseOrders_type']]['name']) . " PO", null,
        documentSearchStatus($row['currentId'] == $row['documents_id'] ? $row['purchaseOrders_status'] : "superseded", PURCHASE_ORDER_STATUSES), true,
        $row['projectId'] === null ? null : ["name" => $row['projects_name'], "url" => $seeProjects ? "/project/?id=" . $row['projectId'] : null],
        ["name" => $row['purchaseOrders_payeeName'], "url" => ($row['vendors_id'] !== null and $seeVendors) ? "/vendor.php?id=" . $row['vendors_id'] : null],
        fn($document) => "/purchaseOrder.php?id=" . $row['purchaseOrders_id']
    ), $rows);
}

/** documentSearchRows() for vendors' bills */
function documentSearchVendorBillRows(array $ids): array
{
    global $DBLIB, $AUTH;
    if (!$ids) return [];
    $in = implode(",", array_map("intval", $ids));
    $seeVendors = $AUTH->instancePermissionCheck("VENDORS:VIEW");
    $seeProjects = $AUTH->instancePermissionCheck("PROJECTS:VIEW");
    $projects = array_map(fn($lines) => array_filter(array_column($lines, "projects_name", "project"), fn($name) => $name !== null), vendorBillLinesOf($ids));
    //The newest PDF that is attached to each
    $files = array_column($DBLIB->rawQuery("SELECT s3files_id, s3files_meta_subType FROM s3files WHERE instances_id = ? AND s3files_meta_type = ? AND s3files_meta_subType IN (" . $in . ") AND LOWER(s3files_extension) = 'pdf'
        AND s3files_meta_physicallyStored = 1 AND (s3files_meta_deleteOn IS NULL OR s3files_meta_deleteOn >= NOW()) ORDER BY s3files_id ASC", [$AUTH->data['instance']['instances_id'], VENDOR_BILL_FILE_TYPE]) ?: [], "s3files_id", "s3files_meta_subType");
    $rows = [];
    foreach (vendorBillRows("vendorBills.vendorBills_id IN (" . $in . ")") as $bill) {
        $id = $bill['vendorBills_id'];
        $rows[$id] = [
            "type" => "Vendor Bill", "kind" => null, "printed" => $bill['vendorBills_number'], "status" => documentSearchStatus($bill['vendorBills_status'], VENDOR_BILL_STATUSES),
            "date" => $bill['vendorBills_date'], "due" => $bill['vendorBills_dueDate'], "total" => $bill['vendorBills_amount'],
            "project" => $projects[$id] ? ["name" => implode(", ", $projects[$id]), "url" => ($seeProjects and count($projects[$id]) == 1) ? "/project/?id=" . array_key_first($projects[$id]) : null] : null,
            "party" => ["name" => $bill['vendorBills_payeeName'], "url" => ($bill['vendors_id'] !== null and $seeVendors) ? "/vendor.php?id=" . $bill['vendors_id'] : null],
            "by" => $bill['enteredByName'], "file" => $files[$id] ?? null, "url" => "/vendorBill.php?id=" . $id, "imported" => null, "mayEdit" => false, "mayDelete" => false, "earlier" => [],
        ];
    }
    return $rows;
}

/** What the filters can be: ["type", "status", "project", "client", "vendor" => [value => name]], and "imported", whether any were imported and aren't locked yet. The records are those with documents that the user may see */
function documentSearchChoices(): array
{
    global $DBLIB, $AUTH;
    $instanceId = $AUTH->data['instance']['instances_id'];
    $sources = array_filter(documentSearchSources(), fn($source) => $source['allowed']);
    $choices = ["type" => array_merge([], ...array_values(array_column($sources, "types"))), "status" => [], "project" => [], "client" => [], "vendor" => [], "imported" => false];
    foreach ($sources as $source) $choices['status'] += array_column(array_map(fn($key, $status) => ["key" => $key, "name" => $status['name']], array_keys($source['statuses']), $source['statuses']), "name", "key");
    //Those for documents without a status, or that have been replaced, go last
    $last = array_intersect_key($choices['status'], DOCUMENT_SEARCH_NO_STATUS);
    $choices['status'] = array_diff_key($choices['status'], $last) + $last;
    if (!$sources) return $choices;
    foreach (["project" => "project", "client" => "client", "vendor" => "vendor"] as $record => $column) {
        $selects = $params = [];
        foreach ($sources as $source) {
            if ($record == "project" and isset($source['projects'])) $selects[] = $source['projects'] . " IN (SELECT " . $source['columns']['id'] . " FROM " . $source['from'] . " WHERE " . $source['where'] . ")";
            elseif (isset($source['columns'][$column])) $selects[] = "SELECT " . $source['columns'][$column] . " AS id FROM " . $source['from'] . " WHERE " . $source['where'];
            else continue;
            array_push($params, ...$source['params']);
        }
        if (!$selects) continue;
        $table = $record . "s";
        $choices[$record] = array_column($DBLIB->rawQuery(
            "SELECT records." . $table . "_id AS id, records." . $table . "_name AS name FROM " . $table . " records JOIN (" . implode(" UNION ", $selects) . ") used ON used.id = records." . $table . "_id
            WHERE records.instances_id = ? ORDER BY records." . $table . "_name ASC, records." . $table . "_id ASC",
            [...$params, $instanceId]
        ) ?: [], "name", "id");
    }
    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("documents_type", array_keys($choices['type']), "IN");
    $DBLIB->where("documents_deleted", 0);
    $DBLIB->where(DOCUMENT_SEARCH_UNLOCKED);
    $choices['imported'] = $DBLIB->getValue("documents", "documents_id") !== null;
    return $choices;
}

/** Sends every document that matches as a CSV file, in the order they are shown */
function documentSearchSendCsv(array $filters, string $sort, bool $descending): void
{
    global $AUTH, $CONFIG;
    $currency = $AUTH->data['instance']['instances_config_currency'];
    $formatter = new Money\Formatter\DecimalMoneyFormatter(new Money\Currencies\ISOCurrencies());
    header("Content-Type: text/csv; charset=utf-8");
    header('Content-Disposition: attachment; filename="documents-' . date("Y-m-d") . '.csv"');
    header("Cache-Control: no-store");
    $out = fopen("php://output", "w");
    fwrite($out, "\xEF\xBB\xBF"); //So Excel reads it as UTF-8
    //As in reportSendCsv(): cells starting with these would run as formulas in a spreadsheet
    $write = fn($cells) => fputcsv($out, array_map(fn($cell) => (strlen((string) $cell) > 0 and in_array(((string) $cell)[0], ["=", "+", "-", "@", "\t", "\r"]) and !is_numeric($cell)) ? "'" . $cell : $cell, $cells));
    $write(["Number", "Type", "Kind", "Status", "Project", "Client, vendor or payee", "Date", "Due", "Total (" . $currency . ")", "Made by", "Link", "Imported"]);
    for ($offset = 0; $found = documentSearch($filters, $sort, $descending, 5000, $offset)['rows']; $offset += 5000) {
        foreach (documentSearchRows($found) as $row) $write([
            $row['printed'], $row['type'], $row['kind'] ?? "", $row['status']['name'] ?? "", $row['project']['name'] ?? "", $row['party']['name'] ?? "", substr($row['date'], 0, 10), $row['due'] ?? "",
            $row['total'] === null ? "" : $formatter->format(new Money\Money($row['total'], new Money\Currency($currency))), $row['by'], $CONFIG['ROOTURL'] . $row['url'], ["locked" => "Imported", "unlocked" => "Imported, not locked yet"][$row['imported']] ?? "",
        ]);
    }
    fclose($out);
}
