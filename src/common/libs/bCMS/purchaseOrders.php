<?php
require_once __DIR__ . '/../reports/moneyInput.php';
require_once __DIR__ . '/vendors.php';
require_once __DIR__ . '/purchaseOrderSources.php';

use Money\Currency;
use Money\Money;

/**
 * Purchase orders: what the business has agreed to buy or hire in, and from whom. Each has a number from
 * DocumentNumbers, and lines, any of which can have notes under it. Money is in minor units of the business's currency.
 *
 * purchaseOrderCreate(), purchaseOrderUpdate() and purchaseOrderSetStatus() are the only things that should write to
 * the tables, so that revisions, the totals and the history stay right. They take column names and values ready to
 * store; purchaseOrderFieldsFromPost() and purchaseOrderLinesFromPost() make those from what someone typed.
 * They do not check permissions, which is up to whatever calls them.
 */

//Each type: its name, its title on the PDF, and the type of its document (which has a prefix in the document settings)
const PURCHASE_ORDER_TYPES = [
    "labor" => ["name" => "Labor", "title" => "Labor Purchase Order", "document" => "poLabor"],
    "subrental" => ["name" => "Subrental", "title" => "Subrental Purchase Order", "document" => "poSubrental"],
    "service" => ["name" => "Service", "title" => "Service Purchase Order", "document" => "poService"],
    "goods" => ["name" => "Goods", "title" => "Purchase Order", "document" => "poGoods"],
];
/**
 * Each status: its name, the color of its badge, whether the purchase order has been issued (so changing what it says
 * makes a new revision), whether it can be edited, and the statuses it can move to. A closed or cancelled one can only
 * go back to the status it had before, which purchaseOrderNextStatuses() adds.
 */
const PURCHASE_ORDER_STATUSES = [
    "draft" => ["name" => "Draft", "badge" => "secondary", "issued" => false, "editable" => true, "next" => ["quoteRequested", "tentative", "issued", "cancelled"]],
    "quoteRequested" => ["name" => "Quote requested", "badge" => "info", "issued" => false, "editable" => true, "next" => ["draft", "tentative", "issued", "cancelled"]],
    "tentative" => ["name" => "Tentative", "badge" => "warning", "issued" => false, "editable" => true, "next" => ["draft", "quoteRequested", "issued", "cancelled"]],
    "issued" => ["name" => "Issued", "badge" => "primary", "issued" => true, "editable" => true, "next" => ["confirmed", "partReceived", "received", "closed", "cancelled"]],
    "confirmed" => ["name" => "Confirmed", "badge" => "success", "issued" => true, "editable" => true, "next" => ["issued", "partReceived", "received", "closed", "cancelled"]],
    "partReceived" => ["name" => "Part received", "badge" => "warning", "issued" => true, "editable" => true, "next" => ["confirmed", "received", "closed"]],
    "received" => ["name" => "Received", "badge" => "success", "issued" => true, "editable" => true, "next" => ["confirmed", "partReceived", "closed"]],
    "closed" => ["name" => "Closed", "badge" => "dark", "issued" => true, "editable" => false, "next" => []],
    "cancelled" => ["name" => "Cancelled", "badge" => "danger", "issued" => false, "editable" => false, "next" => []],
];
//The text a user can set, with its longest value (the notes are TEXT columns, counted in bytes) and what to call it
const PURCHASE_ORDER_TEXTS = [
    "purchaseOrders_payeeName" => [500, "vendor"], "purchaseOrders_payeeContact" => [200, "vendor's contact"], "purchaseOrders_payeeAddress" => [500, "vendor's address"],
    "purchaseOrders_payeeEmail" => [500, "vendor's email"], "purchaseOrders_payeePhone" => [500, "vendor's phone"],
    "purchaseOrders_shipToName" => [500, "ship-to name"], "purchaseOrders_shipToAddress" => [500, "ship-to address"],
    "purchaseOrders_terms" => [200, "terms"], "purchaseOrders_vendorNotes" => [65535, "notes to the vendor"], "purchaseOrders_internalNotes" => [65535, "internal notes"],
];
//Everything else purchaseOrderUpdate() can change, and what the history calls it
const PURCHASE_ORDER_OTHER_FIELDS = [
    "purchaseOrders_type" => "type", "projects_id" => "project", "vendors_id" => "vendor", "purchaseOrders_payeeUser" => "vendor", "locations_id" => "ship-to location",
    "purchaseOrders_orderDate" => "order date", "purchaseOrders_requiredDate" => "required by date", "purchaseOrders_accountManager" => "account manager",
    "purchaseOrders_taxRate" => "sales tax", "purchaseOrders_taxAmount" => "sales tax", "purchaseOrders_shipping" => "shipping",
];
//Changing one of these on an issued purchase order doesn't change what was agreed, so doesn't make a new revision
const PURCHASE_ORDER_UNREVISED_FIELDS = ["purchaseOrders_internalNotes", "projects_id", "purchaseOrders_accountManager", "locations_id"];
//A line's columns that can be set, and their values when they aren't
const PURCHASE_ORDER_LINE_FIELDS = [
    "purchaseOrderLines_quantity" => "1.000", "purchaseOrderLines_description" => null, "purchaseOrderLines_notes" => null, "purchaseOrderLines_unit" => null,
    "purchaseOrderLines_timeQuantity" => null, "purchaseOrderLines_rate" => null, "purchaseOrderLines_start" => null, "purchaseOrderLines_end" => null, "purchaseOrderLines_partNumber" => null,
];
//What only some types of line have. On others these are left empty: they have nowhere to show a time that multiplies the rate, or dates.
//A subrental's are when it is rented from and due back
const PURCHASE_ORDER_LABOR_FIELDS = ["purchaseOrderLines_timeQuantity" => null, "purchaseOrderLines_start" => null, "purchaseOrderLines_end" => null];
const PURCHASE_ORDER_NOT_SUBRENTAL_FIELDS = ["purchaseOrderLines_timeQuantity" => null];
const PURCHASE_ORDER_LINE_LIMIT = 500; //Lines on one purchase order, and notes under one line
const PURCHASE_ORDER_AMOUNT_LIMIT = 100000000000; //The most a rate, a line, the tax or the shipping can be
const PURCHASE_ORDER_QUANTITY_LIMIT = 1000000;
const PURCHASE_ORDER_FILE_TYPE = 23; //s3files_meta_type of a stored PDF

/** Text as it is stored, so that a form sending it back unchanged isn't taken for a change: trimmed, with \n for new lines, and null rather than empty */
function purchaseOrderTidy(array $values): array
{
    return array_map(function ($value) {
        if (!is_string($value)) return $value;
        $value = trim(str_replace("\r\n", "\n", $value));
        return $value === "" ? null : $value;
    }, $values);
}

/** An amount times a decimal, given as a string: rounded to a whole minor unit, halves up */
function purchaseOrderMultiply($amount, string $by): int
{
    return intval((new Money($amount, new Currency("USD")))->multiply($by, Money::ROUND_HALF_UP)->getAmount()); //The currency makes no difference to the sum
}

/**
 * Works out what a purchase order comes to. Everything that shows or prints a total uses this, and it reads nothing but
 * what it is given.
 *
 * Each step is rounded to a whole minor unit (halves up) before the next, so the amounts printed always add up:
 *   cost     = rate x time quantity (just the rate, where a line has no time quantity)
 *   extended = cost x quantity
 *   subtotal = the extended amounts added up
 *   tax      = the amount given, or the percentage of the subtotal. Shipping isn't taxed
 *   total    = subtotal + tax + shipping
 *
 * @param array $lines rows of purchaseOrderLines. Notes under a line (those with a parent) have no money and are skipped
 * @param string|float|null $taxRate a percentage, such as "8.875"
 * @param int|string|null $taxAmount an amount, used instead of the percentage
 * @param int|string|null $shipping
 * @return array ["lines" => [["cost" => int, "extended" => int], ...] with the keys $lines has, "subtotal", "tax", "shipping", "total" => int]
 */
function purchaseOrderTotals(array $lines, $taxRate = null, $taxAmount = null, $shipping = 0): array
{
    $totals = ["lines" => [], "subtotal" => 0];
    foreach ($lines as $key => $line) {
        if (!empty($line['purchaseOrderLines_parent'])) continue;
        $cost = intval($line['purchaseOrderLines_rate'] ?? 0);
        if (($line['purchaseOrderLines_timeQuantity'] ?? null) !== null) $cost = purchaseOrderMultiply($cost, (string) $line['purchaseOrderLines_timeQuantity']);
        $extended = purchaseOrderMultiply($cost, (string) $line['purchaseOrderLines_quantity']);
        $totals['lines'][$key] = ["cost" => $cost, "extended" => $extended];
        $totals['subtotal'] += $extended;
    }
    if ($taxAmount !== null) $totals['tax'] = intval($taxAmount);
    elseif ($taxRate !== null) $totals['tax'] = purchaseOrderMultiply($totals['subtotal'], number_format(floatval($taxRate) / 100, 5, ".", ""));
    else $totals['tax'] = 0;
    $totals['shipping'] = intval($shipping);
    $totals['total'] = $totals['subtotal'] + $totals['tax'] + $totals['shipping'];
    return $totals;
}

/**
 * One of the business's purchase orders, or null: its row, with its number, and the names of what it refers to
 *
 * @param mixed $id the ID, which can be as it was sent in a request
 * @param int|null $instanceId the business, if it isn't the current one
 */
function purchaseOrderById($id, ?int $instanceId = null): ?array
{
    if (!is_scalar($id) or !ctype_digit((string) $id)) return null;
    return purchaseOrderRows("purchaseOrders.purchaseOrders_id = ?", [intval($id)], 1, $instanceId)[0] ?? null;
}

/**
 * Purchase orders of a business, newest first, as purchaseOrderById() gives them
 *
 * @param string $where SQL, with ? for each of $params
 */
function purchaseOrderRows(string $where, array $params, $limit = null, ?int $instanceId = null): array
{
    global $DBLIB, $AUTH;
    $DBLIB->where("purchaseOrders.instances_id", $instanceId ?? $AUTH->data['instance']['instances_id']);
    $DBLIB->where("purchaseOrders.purchaseOrders_deleted", 0);
    if ($where !== "") $DBLIB->where("(" . $where . ")", $params);
    $DBLIB->join("documents", "purchaseOrders.documents_id=documents.documents_id", "LEFT");
    $DBLIB->join("projects", "purchaseOrders.projects_id=projects.projects_id AND projects.projects_deleted=0", "LEFT");
    $DBLIB->join("users enteredBy", "purchaseOrders.users_userid=enteredBy.users_userid", "LEFT");
    $DBLIB->join("users accountManager", "purchaseOrders.purchaseOrders_accountManager=accountManager.users_userid", "LEFT");
    $DBLIB->orderBy("purchaseOrders.purchaseOrders_id", "DESC");
    $purchaseOrders = $DBLIB->get("purchaseOrders", $limit, [
        "purchaseOrders.*", "documents.documents_type", "documents.documents_prefix", "documents.documents_number", "documents.documents_revision", "documents.s3files_id",
        "projects.projects_name", "projects.locations_id AS projectVenue",
        "TRIM(CONCAT(COALESCE(enteredBy.users_name1, ''), ' ', COALESCE(enteredBy.users_name2, ''))) AS enteredByName",
        "TRIM(CONCAT(COALESCE(accountManager.users_name1, ''), ' ', COALESCE(accountManager.users_name2, ''))) AS accountManagerName", "accountManager.users_email AS accountManagerEmail",
    ]);
    foreach ($purchaseOrders as &$purchaseOrder) {
        $purchaseOrder['number'] = $purchaseOrder['documents_number'] === null ? "" : $purchaseOrder['documents_prefix'] . $purchaseOrder['documents_number'];
        $purchaseOrder['numberPrinted'] = $purchaseOrder['documents_number'] === null ? "" : DocumentNumbers::printed($purchaseOrder);
        $purchaseOrder['status'] = PURCHASE_ORDER_STATUSES[$purchaseOrder['purchaseOrders_status']];
        $purchaseOrder['type'] = PURCHASE_ORDER_TYPES[$purchaseOrder['purchaseOrders_type']];
    }
    return $purchaseOrders;
}

/** A purchase order's lines in order, each with the notes under it as its "subrows" */
function purchaseOrderLines(int $purchaseOrderId): array
{
    return purchaseOrderLinesOf([$purchaseOrderId])[$purchaseOrderId];
}

/** The lines of several purchase orders, by purchase order ID */
function purchaseOrderLinesOf(array $purchaseOrderIds): array
{
    global $DBLIB;
    if (count($purchaseOrderIds) == 0) return [];
    $DBLIB->where("purchaseOrders_id", $purchaseOrderIds, "IN");
    $DBLIB->where("purchaseOrderLines_deleted", 0);
    $DBLIB->orderBy("purchaseOrderLines_order", "ASC");
    $DBLIB->orderBy("purchaseOrderLines_id", "ASC");
    $rows = $DBLIB->get("purchaseOrderLines");
    $lines = array_fill_keys($purchaseOrderIds, []);
    foreach ($rows as $row) if (!$row['purchaseOrderLines_parent']) $lines[$row['purchaseOrders_id']][$row['purchaseOrderLines_id']] = $row + ["subrows" => []];
    foreach ($rows as $row) if ($row['purchaseOrderLines_parent'] and isset($lines[$row['purchaseOrders_id']][$row['purchaseOrderLines_parent']])) $lines[$row['purchaseOrders_id']][$row['purchaseOrderLines_parent']]['subrows'][] = $row;
    return array_map("array_values", $lines);
}

/** purchaseOrderTotals() for a purchase order's row and its lines */
function purchaseOrderTotalsFor(array $purchaseOrder, array $lines): array
{
    return purchaseOrderTotals($lines, $purchaseOrder['purchaseOrders_taxRate'], $purchaseOrder['purchaseOrders_taxAmount'], $purchaseOrder['purchaseOrders_shipping']);
}

/**
 * Notes what a purchase order comes to and what its lines say on the document of its current revision, which is what the
 * Documents page finds it by. Call it after changing either, once any new revision has been made.
 *
 * @return array its purchaseOrderTotals()
 */
function purchaseOrderIndex(array $purchaseOrder): array
{
    global $DBLIB;
    $lines = purchaseOrderLines($purchaseOrder['purchaseOrders_id']);
    $totals = purchaseOrderTotalsFor($purchaseOrder, $lines);
    $texts = [];
    foreach ($lines as $line) array_push($texts, $line['purchaseOrderLines_partNumber'], $line['purchaseOrderLines_description'], $line['purchaseOrderLines_notes'], ...array_column($line['subrows'], "purchaseOrderLines_description"));
    $DBLIB->where("documents_id", $purchaseOrder['documents_id']);
    if (!$DBLIB->update("documents", ["documents_total" => $totals['total'], "documents_searchText" => documentSearchText($texts)])) throw new Exception("Could not save what the purchase order comes to");
    return $totals;
}

/** Puts each purchase order's "totals" on it */
function purchaseOrdersWithTotals(array $purchaseOrders): array
{
    $lines = purchaseOrderLinesOf(array_column($purchaseOrders, "purchaseOrders_id"));
    foreach ($purchaseOrders as &$purchaseOrder) $purchaseOrder['totals'] = purchaseOrderTotalsFor($purchaseOrder, $lines[$purchaseOrder['purchaseOrders_id']]);
    return $purchaseOrders;
}

/**
 * A page of the business's purchase orders with their totals, newest first
 *
 * @param array $filters any of status, type, vendor, project, show (one of PURCHASE_ORDER_SHOWS) and q (part of the number or of who it is for), as sent in a request
 * @return array ["purchaseOrders" => rows as purchaseOrderById() gives, each with "totals", "quote", "outstanding" and "toReturn", "pages" => int]
 */
function purchaseOrdersList(array $filters, int $page = 1, int $pageLimit = 20): array
{
    global $DBLIB, $AUTH;
    $where = ["1=1"];
    $params = [];
    foreach (["id" => "purchaseOrders.purchaseOrders_id", "status" => "purchaseOrders.purchaseOrders_status", "type" => "purchaseOrders.purchaseOrders_type", "vendor" => "purchaseOrders.vendors_id", "project" => "purchaseOrders.projects_id"] as $filter => $column) {
        if (!isset($filters[$filter]) or !is_scalar($filters[$filter]) or (string) $filters[$filter] === "") continue;
        $where[] = $column . " = ?";
        $params[] = (string) $filters[$filter];
    }
    if (isset($filters['q']) and is_string($filters['q']) and trim($filters['q']) !== "") {
        $like = "%" . addcslashes(trim($filters['q']), "%_\\") . "%";
        $where[] = "(CONCAT(documents.documents_prefix, documents.documents_number) LIKE ? OR purchaseOrders.purchaseOrders_payeeName LIKE ? OR purchaseOrders.purchaseOrders_payeeContact LIKE ?)";
        array_push($params, $like, $like, $like);
    }
    if (is_string($filters['show'] ?? null) and isset(PURCHASE_ORDER_SHOWS[$filters['show']])) {
        [$show, $values] = purchaseOrdersShow($filters['show']);
        $where[] = $show;
        array_push($params, ...$values);
    }
    $where = implode(" AND ", $where);
    $DBLIB->where("purchaseOrders.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("purchaseOrders.purchaseOrders_deleted", 0);
    $DBLIB->where("(" . $where . ")", $params);
    $DBLIB->join("documents", "purchaseOrders.documents_id=documents.documents_id", "LEFT");
    $count = $DBLIB->getValue("purchaseOrders", "COUNT(*)");
    return ["purchaseOrders" => purchaseOrdersWithReceiving(purchaseOrdersWithQuotes(purchaseOrdersWithTotals(purchaseOrderRows($where, $params, [($page - 1) * $pageLimit, $pageLimit])))), "pages" => intval(ceil($count / $pageLimit))];
}

/**
 * Who a purchase order is for, as columns to store on it: exactly one of a vendor, a user of the business or a name.
 * Their details, and a vendor's terms if it has any, are copied, so later changes to the vendor don't change the
 * purchase order.
 *
 * @param mixed $vendorId, $userId, $name two of them null or ""
 * @return array|string the columns, or what's wrong
 */
function purchaseOrderPayee($vendorId, $userId, $name)
{
    global $DBLIB, $AUTH, $bCMS;
    $chosen = array_filter([$vendorId, $userId, is_string($name) ? trim($name) : $name], fn($value) => $value !== null and $value !== "");
    if (count($chosen) != 1) return "Choose one vendor, person or name for the purchase order";
    $payee = ["vendors_id" => null, "purchaseOrders_payeeUser" => null, "purchaseOrders_payeeName" => null, "purchaseOrders_payeeContact" => null, "purchaseOrders_payeeAddress" => null, "purchaseOrders_payeeEmail" => null, "purchaseOrders_payeePhone" => null];
    if (isset($chosen[0])) {
        $vendor = vendorById($vendorId);
        if (!$vendor) return "Vendor not found";
        return array_replace($payee, $vendor['vendors_terms'] ? ["purchaseOrders_terms" => $vendor['vendors_terms']] : [], [
            "vendors_id" => $vendor['vendors_id'], "purchaseOrders_payeeName" => $vendor['vendors_name'], "purchaseOrders_payeeContact" => $vendor['vendors_contactName'],
            "purchaseOrders_payeeAddress" => $vendor['vendors_address'], "purchaseOrders_payeeEmail" => $vendor['vendors_email'], "purchaseOrders_payeePhone" => $vendor['vendors_phone'],
        ]);
    }
    if (isset($chosen[1])) {
        if (!is_scalar($userId) or !ctype_digit((string) $userId) or !$bCMS->userIsInInstance($userId, $AUTH->data['instance']['instances_id'])) return "User not found";
        $DBLIB->where("users_userid", $userId);
        $user = $DBLIB->getOne("users", ["users_userid", "users_name1", "users_name2", "users_email"]);
        return array_replace($payee, ["purchaseOrders_payeeUser" => $user['users_userid'], "purchaseOrders_payeeName" => trim($user['users_name1'] . " " . $user['users_name2']) ?: $user['users_email'], "purchaseOrders_payeeEmail" => $user['users_email']]);
    }
    if (!is_string($name)) return "Vendor not found";
    if (mb_strlen(trim($name)) > PURCHASE_ORDER_TEXTS['purchaseOrders_payeeName'][0]) return "The vendor's name is too long";
    return array_replace($payee, ["purchaseOrders_payeeName" => trim($name)]);
}

/**
 * Makes a purchase order for the current business, as a draft, and gives it a number
 *
 * @param array $fields its columns: purchaseOrders_type, who it is for (from purchaseOrderPayee()), and any others of
 *   PURCHASE_ORDER_TEXTS and PURCHASE_ORDER_OTHER_FIELDS
 * @param array $lines as purchaseOrderUpdate() takes them
 * @return int|string its ID, or what's wrong
 */
function purchaseOrderCreate(array $fields, array $lines = [])
{
    global $DBLIB, $AUTH, $bCMS;
    $fields = purchaseOrderTidy(array_intersect_key($fields, PURCHASE_ORDER_TEXTS + PURCHASE_ORDER_OTHER_FIELDS));
    if (!isset(PURCHASE_ORDER_TYPES[$fields['purchaseOrders_type'] ?? ""])) return "Choose what type of purchase order it is";
    if (($fields['purchaseOrders_payeeName'] ?? "") === "") return "Choose who the purchase order is for";

    //The number is taken first, as that is a transaction of its own. If the rest fails its number isn't used
    $document = DocumentNumbers::take(PURCHASE_ORDER_TYPES[$fields['purchaseOrders_type']]['document'], $fields['projects_id'] ?? null, true);
    $DBLIB->startTransaction();
    try {
        $id = $DBLIB->insert("purchaseOrders", $fields + [
            "instances_id" => $AUTH->data['instance']['instances_id'], "documents_id" => $document['documents_id'], "users_userid" => $AUTH->data['users_userid'],
            "purchaseOrders_accountManager" => $AUTH->data['users_userid'], "purchaseOrders_created" => date("Y-m-d H:i:s"),
        ]);
        if (!$id) throw new Exception("Could not save the purchase order");
        $DBLIB->where("documents_id", $document['documents_id']);
        if (!$DBLIB->update("documents", ["purchaseOrders_id" => $id, "documents_reserved" => 0])) throw new Exception("Could not number the purchase order");
        $saved = purchaseOrderSaveLines($id, $fields['purchaseOrders_type'], $lines);
        if (is_string($saved)) {
            $DBLIB->rollback();
            return $saved;
        }
        purchaseOrderIndex(purchaseOrderById($id));
        $bCMS->auditLog("CREATE", "purchaseOrders", "Created " . DocumentNumbers::printed($document), $AUTH->data['users_userid'], null, null, $id);
        $DBLIB->commit();
    } catch (Throwable $e) {
        $DBLIB->rollback();
        throw $e;
    }
    return $id;
}

/**
 * Changes a purchase order. If it has been issued and what it says changes, it becomes the next revision: its number
 * gets a new row in documents, and the PDFs of the revisions before are kept with theirs.
 *
 * @param array $fields the columns to change, out of PURCHASE_ORDER_TEXTS and PURCHASE_ORDER_OTHER_FIELDS
 * @param array|null $lines all of its lines, in order, or null to leave them. Each has any of
 *   PURCHASE_ORDER_LINE_FIELDS, purchaseOrderLines_id if it is already one of its lines, purchaseOrderLines_sourceType
 *   and _sourceId if it was made from something, and "subrows": the notes under it, each with
 *   purchaseOrderLines_description and purchaseOrderLines_id likewise. Its lines that aren't there are deleted
 * @param bool $mayRevise false to refuse a change that would make a new revision
 * @param bool $sourcesMayChange whether $lines can change what comes from the project's lines (purchaseOrderSources.php).
 *   Otherwise that is put back as it was
 * @return array|string ["changed" => names of what changed, "revised" => bool, "revision" => int], or what's wrong
 */
function purchaseOrderUpdate(int $id, array $fields, ?array $lines = null, bool $mayRevise = true, bool $sourcesMayChange = false)
{
    global $DBLIB, $AUTH, $bCMS;
    $fields = purchaseOrderTidy(array_intersect_key($fields, PURCHASE_ORDER_TEXTS + PURCHASE_ORDER_OTHER_FIELDS));
    $result = purchaseOrderTransaction($id, null, function ($purchaseOrder) use ($id, $fields, $lines, $mayRevise, $sourcesMayChange) {
        global $DBLIB, $AUTH, $bCMS;
        if (!$purchaseOrder['status']['editable']) return "This purchase order is " . strtolower($purchaseOrder['status']['name']) . ". Reopen it to change it";
        $before = purchaseOrderTotalsFor($purchaseOrder, purchaseOrderLines($id));
        $changes = array_filter($fields, fn($value, $field) => ($value === null) !== ($purchaseOrder[$field] === null) or (string) $value !== (string) $purchaseOrder[$field], ARRAY_FILTER_USE_BOTH);
        $changed = [];
        foreach (array_keys($changes) as $field) $changed[] = PURCHASE_ORDER_TEXTS[$field][1] ?? PURCHASE_ORDER_OTHER_FIELDS[$field];
        $refused = purchaseOrderSourcesRefuse($purchaseOrder, $changes);
        if ($refused !== null) return $refused;

        if (isset($changes['purchaseOrders_type'])) {
            if (!isset(PURCHASE_ORDER_TYPES[$changes['purchaseOrders_type']])) return "Choose what type of purchase order it is";
            //Its number starts with its type's prefix, and people outside the business now have it
            if ($purchaseOrder['purchaseOrders_revision'] > 1 or $purchaseOrder['status']['issued']) return "The type can't be changed once a purchase order has been issued";
            DocumentNumbers::changeType($purchaseOrder['documents_id'], PURCHASE_ORDER_TYPES[$changes['purchaseOrders_type']]['document']);
            if ($lines === null) $lines = purchaseOrderLines($id); //They may have details the new type doesn't
        }
        if (array_key_exists("purchaseOrders_payeeName", $changes) and (string) $changes['purchaseOrders_payeeName'] === "") return "Choose who the purchase order is for";
        if (array_key_exists("projects_id", $changes)) {
            $DBLIB->where("purchaseOrders_id", $id);
            if (!$DBLIB->update("documents", ["projects_id" => $changes['projects_id']])) throw new Exception("Could not change the document's project");
        }
        if ($lines !== null) {
            $type = $changes['purchaseOrders_type'] ?? $purchaseOrder['purchaseOrders_type'];
            if (!$sourcesMayChange) $lines = purchaseOrderKeepSources($purchaseOrder, $lines);
            $saved = purchaseOrderSaveLines($id, $type, $lines);
            if (is_string($saved)) return $saved;
            if ($saved) $changed[] = "lines";
        }
        $changed = array_values(array_unique($changed));
        $result = ["changed" => $changed, "revised" => false, "revision" => intval($purchaseOrder['purchaseOrders_revision'])];
        if (count($changed) == 0) return $result;

        if ($purchaseOrder['status']['issued'] and (in_array("lines", $changed) or array_diff(array_keys($changes), PURCHASE_ORDER_UNREVISED_FIELDS))) {
            if (!$mayRevise) return "This purchase order has been issued, so changing it needs permission to issue purchase orders";
            $document = DocumentNumbers::revise($purchaseOrder['documents_id']);
            $changes['documents_id'] = $document['documents_id'];
            $changes['purchaseOrders_revision'] = $result['revision'] = $document['documents_revision'];
            $result['revised'] = true;
        }
        if (count($changes) > 0) {
            $DBLIB->where("purchaseOrders_id", $id);
            if (!$DBLIB->update("purchaseOrders", $changes)) throw new Exception("Could not save the purchase order");
            if (array_intersect_key($changes, ["vendors_id" => 1, "purchaseOrders_payeeUser" => 1, "purchaseOrders_payeeName" => 1])) purchaseOrderPayeeChanged(array_replace($purchaseOrder, $changes));
        }
        $after = purchaseOrderIndex(array_replace($purchaseOrder, $changes));
        $note = ($result['revised'] ? "Revision " . $result['revision'] . ": changed " : "Changed ") . implode(", ", $changed);
        if ($before['total'] !== $after['total']) $note .= ". Total was " . apiMoney(new Money($before['total'], new Currency($AUTH->data['instance']['instances_config_currency']))) . ", now " . apiMoney(new Money($after['total'], new Currency($AUTH->data['instance']['instances_config_currency'])));
        $bCMS->auditLog($result['revised'] ? "REVISION" : "EDIT", "purchaseOrders", $note, $AUTH->data['users_userid'], null, null, $id);
        return $result;
    });
    //What has been received may be less than all of it now, or all of it after all
    if (is_array($result) and in_array("lines", $result['changed'])) {
        if ($sourcesMayChange) purchaseOrderReceiptsRelink($id);
        if (count(array_filter(purchaseOrderLines($id), fn($line) => floatval($line['purchaseOrderLines_receivedQuantity']) > 0)) > 0) purchaseOrderUpdateReceived($id, "The lines were changed");
    }
    return $result;
}

/** The statuses a purchase order (its row) can be moved to now */
function purchaseOrderNextStatuses(array $purchaseOrder): array
{
    $next = PURCHASE_ORDER_STATUSES[$purchaseOrder['purchaseOrders_status']]['next'];
    if (purchaseOrderCanReopen($purchaseOrder)) $next[] = $purchaseOrder['purchaseOrders_statusBefore'];
    return $next;
}

/** Whether it is closed or cancelled, and so can go back to the status it had before */
function purchaseOrderCanReopen(array $purchaseOrder): bool
{
    return !PURCHASE_ORDER_STATUSES[$purchaseOrder['purchaseOrders_status']]['editable'] and isset(PURCHASE_ORDER_STATUSES[$purchaseOrder['purchaseOrders_statusBefore'] ?? ""]);
}

/** The permission it takes to move a purchase order (its row) to a status: issuing it, or reopening it as issued, commits the business to it */
function purchaseOrderStatusPermission(array $purchaseOrder, string $status): string
{
    if ($status == "issued") return "PURCHASE_ORDERS:ISSUE";
    return (purchaseOrderCanReopen($purchaseOrder) and PURCHASE_ORDER_STATUSES[$status]['issued']) ? "PURCHASE_ORDERS:ISSUE" : "PURCHASE_ORDERS:EDIT";
}

/**
 * Moves a purchase order to another status, if it can go there from the one it has, and notes it in its history
 *
 * @param string $note added to the history, such as why, or who confirmed it
 * @param int|null $instanceId the business, if nobody is logged in to it
 * @param array $only columns and the values they must still have for it to be changed, such as its documents_id
 * @return string|null what's wrong, or null if it worked
 */
function purchaseOrderSetStatus(int $id, string $status, string $note = "", ?int $instanceId = null, array $only = []): ?string
{
    return purchaseOrderTransaction($id, $instanceId, function ($purchaseOrder) use ($id, $status, $note, $only) {
        global $DBLIB, $AUTH, $bCMS;
        foreach ($only as $column => $value) if ((string) $purchaseOrder[$column] !== (string) $value) return "The purchase order has been changed";
        if (!in_array($status, purchaseOrderNextStatuses($purchaseOrder), true)) return "A purchase order that is " . strtolower($purchaseOrder['status']['name']) . " can't be changed to " . strtolower(PURCHASE_ORDER_STATUSES[$status]['name'] ?? "that");
        $update = ["purchaseOrders_status" => $status, "purchaseOrders_statusBefore" => PURCHASE_ORDER_STATUSES[$status]['editable'] ? null : $purchaseOrder['purchaseOrders_status']];
        if (PURCHASE_ORDER_STATUSES[$status]['issued'] and !$purchaseOrder['status']['issued']) {
            if (count(purchaseOrderLines($id)) == 0) return "Add a line before issuing the purchase order";
            if (!$purchaseOrder['purchaseOrders_orderDate']) $update['purchaseOrders_orderDate'] = date("Y-m-d");
        }
        if ($status == "cancelled" and $DBLIB->rawQueryOne("SELECT vendorBills_id FROM vendorBillLines JOIN vendorBills USING (vendorBills_id) WHERE purchaseOrders_id = ? AND vendorBillLines_deleted = 0 AND vendorBills_deleted = 0 AND vendorBills_status != 'void'", [$id])) return "There is a vendor's bill for this purchase order. Void it, or take the purchase order off it, first";
        $refused = purchaseOrderSourcesStatus($purchaseOrder, $status);
        if ($refused !== null) return $refused;
        $DBLIB->where("purchaseOrders_id", $id);
        if (!$DBLIB->update("purchaseOrders", $update)) throw new Exception("Could not change the purchase order's status");
        if ($status == "cancelled") {
            //The links the vendor was emailed to confirm it (purchaseOrderEmails.php) stay dead if it is reopened
            $DBLIB->where("purchaseOrders_id", $id);
            $DBLIB->update("purchaseOrderEmails", ["purchaseOrderEmails_tokenHash" => null]);
        }
        $bCMS->auditLog("STATUS", "purchaseOrders", $purchaseOrder['status']['name'] . " to " . PURCHASE_ORDER_STATUSES[$status]['name'] . (trim($note) !== "" ? ": " . trim($note) : ""), $AUTH->login ? $AUTH->data['users_userid'] : null, null, null, $id);
        return null;
    });
}

/**
 * Sets a purchase order to Part received or Received from how much of each line has come (purchaseOrderLines_receivedQuantity),
 * or back to Confirmed if none of it has after all. Call it after changing those, inside no transaction of your own. It
 * does nothing to one that isn't between Issued and Received.
 *
 * @return string|null what's wrong, or null if it worked or there was nothing to change
 */
function purchaseOrderUpdateReceived(int $id, string $note = ""): ?string
{
    $purchaseOrder = purchaseOrderById($id);
    if (!$purchaseOrder) return "Purchase order not found";
    if (!in_array($purchaseOrder['purchaseOrders_status'], ["issued", "confirmed", "partReceived", "received"])) return null;
    $lines = purchaseOrderLines($id);
    $some = count(array_filter($lines, fn($line) => floatval($line['purchaseOrderLines_receivedQuantity']) > 0)) > 0;
    $all = count(array_filter($lines, fn($line) => floatval($line['purchaseOrderLines_receivedQuantity']) < floatval($line['purchaseOrderLines_quantity']))) == 0;
    if ($some) $status = $all ? "received" : "partReceived";
    elseif (in_array($purchaseOrder['purchaseOrders_status'], ["partReceived", "received"])) $status = "confirmed";
    else return null;
    return $status == $purchaseOrder['purchaseOrders_status'] ? null : purchaseOrderSetStatus($id, $status, $note);
}

/** Deletes a purchase order that was never issued, or has been cancelled. Returns what's wrong, or null if it worked */
function purchaseOrderDelete(int $id): ?string
{
    return purchaseOrderTransaction($id, null, function ($purchaseOrder) use ($id) {
        global $DBLIB, $AUTH, $bCMS;
        if ($purchaseOrder['status']['issued']) return "A purchase order that has been issued can't be deleted. Cancel it first";
        $DBLIB->where("purchaseOrders_id", $id);
        if (!$DBLIB->update("purchaseOrders", ["purchaseOrders_deleted" => 1])) throw new Exception("Could not delete the purchase order");
        $DBLIB->where("purchaseOrders_id", $id);
        if (!$DBLIB->update("documents", ["documents_deleted" => 1])) throw new Exception("Could not delete the purchase order's documents");
        $bCMS->auditLog("DELETE", "purchaseOrders", "Deleted " . $purchaseOrder['numberPrinted'], $AUTH->data['users_userid'], null, null, $id);
        return null;
    });
}

/** What has happened to a purchase order, newest first: auditLog rows with the user's name. auditLog_actionData says what in words */
function purchaseOrderHistory(int $id): array
{
    global $DBLIB;
    $DBLIB->where("auditLog.auditLog_deleted", 0);
    $DBLIB->where("auditLog.auditLog_actionTable", "purchaseOrders");
    $DBLIB->where("auditLog.auditLog_targetID", $id);
    $DBLIB->join("users", "auditLog.users_userid=users.users_userid", "LEFT");
    $DBLIB->orderBy("auditLog.auditLog_id", "DESC");
    return $DBLIB->get("auditLog", null, ["auditLog.auditLog_id", "auditLog.auditLog_actionType", "auditLog.auditLog_actionData", "auditLog.auditLog_timestamp", "users.users_name1", "users.users_name2"]);
}

/** The numbered documents of a purchase order's revisions, newest first. s3files_id is each one's latest stored PDF, if there is one */
function purchaseOrderRevisions(int $id): array
{
    global $DBLIB;
    $DBLIB->where("documents.purchaseOrders_id", $id);
    $DBLIB->where("documents.documents_deleted", 0);
    $DBLIB->join("s3files", "documents.s3files_id=s3files.s3files_id AND s3files.s3files_meta_physicallyStored=1 AND (s3files.s3files_meta_deleteOn IS NULL OR s3files.s3files_meta_deleteOn >= NOW())", "LEFT");
    $DBLIB->join("users", "documents.users_userid=users.users_userid", "LEFT");
    $DBLIB->orderBy("documents.documents_revision", "DESC");
    return array_map(fn($document) => $document + ["numberPrinted" => DocumentNumbers::printed($document)], $DBLIB->get("documents", null, [
        "documents.documents_id", "documents.documents_prefix", "documents.documents_number", "documents.documents_revision", "documents.documents_created", "s3files.s3files_id", "users.users_name1", "users.users_name2",
    ]));
}

/** Runs $change with a purchase order's row held, so that two changes at once wait for each other. Undoes everything if it returns a string, which is what's wrong */
function purchaseOrderTransaction(int $id, ?int $instanceId, callable $change)
{
    global $DBLIB;
    $DBLIB->startTransaction();
    try {
        $DBLIB->rawQueryOne("SELECT purchaseOrders_id FROM purchaseOrders WHERE purchaseOrders_id = ? FOR UPDATE", [$id]);
        $purchaseOrder = purchaseOrderById($id, $instanceId);
        $result = $purchaseOrder ? $change($purchaseOrder) : "Purchase order not found";
        if (is_string($result)) $DBLIB->rollback();
        else $DBLIB->commit();
        return $result;
    } catch (Throwable $e) {
        $DBLIB->rollback();
        throw $e;
    }
}

/**
 * Makes a purchase order's lines the ones given (see purchaseOrderUpdate()). Only for the functions here: it needs a transaction.
 *
 * @return bool|string whether anything changed, or what's wrong
 */
function purchaseOrderSaveLines(int $id, string $type, array $lines)
{
    global $DBLIB;
    $existing = [];
    foreach (purchaseOrderLines($id) as $line) {
        $existing[$line['purchaseOrderLines_id']] = $line;
        foreach ($line['subrows'] as $subrow) $existing[$subrow['purchaseOrderLines_id']] = $subrow;
    }
    $changed = false;
    //Returns the line's ID, or null if there is no such line under that parent
    $save = function ($line, $columns, $parent, $order) use ($id, &$existing, &$changed) {
        global $DBLIB;
        $columns += ["purchaseOrderLines_parent" => $parent, "purchaseOrderLines_order" => $order];
        $lineId = $line['purchaseOrderLines_id'] ?? null;
        if ($lineId === null) {
            $lineId = $DBLIB->insert("purchaseOrderLines", ["purchaseOrders_id" => $id] + $columns);
            if (!$lineId) throw new Exception("Could not save a line");
            $changed = true;
            return $lineId;
        }
        $current = $existing[$lineId] ?? null;
        if (!$current or $current['purchaseOrderLines_parent'] != $parent) return null;
        unset($existing[$lineId]);
        $update = array_filter($columns, fn($value, $column) => ($value === null) !== ($current[$column] === null) or (string) $value !== (string) $current[$column], ARRAY_FILTER_USE_BOTH);
        if (count($update) > 0) {
            $DBLIB->where("purchaseOrderLines_id", $lineId);
            if (!$DBLIB->update("purchaseOrderLines", $update)) throw new Exception("Could not save a line");
            $changed = true;
        }
        return $lineId;
    };
    $source = array_flip(["purchaseOrderLines_sourceType", "purchaseOrderLines_sourceId", "purchaseOrderLines_sourcePart", "purchaseOrderLines_prevailing", "purchaseOrderLines_quotedRate"]);
    foreach (array_values($lines) as $order => $line) {
        $columns = purchaseOrderTidy(array_intersect_key($line, PURCHASE_ORDER_LINE_FIELDS)) + PURCHASE_ORDER_LINE_FIELDS;
        if ($type != "labor") $columns = array_replace($columns, $type == "subrental" ? PURCHASE_ORDER_NOT_SUBRENTAL_FIELDS : PURCHASE_ORDER_LABOR_FIELDS);
        foreach (["purchaseOrderLines_quantity", "purchaseOrderLines_timeQuantity"] as $decimal) if ($columns[$decimal] !== null) $columns[$decimal] = number_format(floatval($columns[$decimal]), 3, ".", "");
        $current = $existing[$line['purchaseOrderLines_id'] ?? ""] ?? null;
        //One that more came of than was ordered can stay as it is
        if ($current and floatval($columns['purchaseOrderLines_quantity']) < min(floatval($current['purchaseOrderLines_quantity']), floatval($current['purchaseOrderLines_receivedQuantity']))) return "A line's quantity can't be less than what has been received";
        $lineId = $save($line, $columns + array_intersect_key($line, $source), null, $order);
        if (!$lineId) return "One of the lines has been removed. Reload the page and try again";
        foreach (array_values($line['subrows'] ?? []) as $subOrder => $subrow) {
            if (!$save($subrow, purchaseOrderTidy(["purchaseOrderLines_description" => $subrow['purchaseOrderLines_description']]), $lineId, $subOrder)) return "One of the lines has been removed. Reload the page and try again";
        }
    }
    if (count($existing) > 0) {
        if (count(array_filter($existing, fn($line) => floatval($line['purchaseOrderLines_receivedQuantity']) > 0)) > 0) return "A line that has been received can't be removed";
        $DBLIB->where("purchaseOrderLines_id", array_keys($existing), "IN");
        if (!$DBLIB->update("purchaseOrderLines", ["purchaseOrderLines_deleted" => 1])) throw new Exception("Could not delete a line");
        $changed = true;
    }
    return $changed;
}

/**
 * The columns of a purchase order in a request, checked and ready to save. Ends the request if one isn't valid. Only
 * what was sent is there.
 *
 * Who it is for is sent as one of vendors_id, purchaseOrders_payeeUser or purchaseOrders_payeeName. Their other details
 * are copied from the vendor or user, unless they are sent too.
 *
 * @param array|null $purchaseOrder the one being edited
 */
function purchaseOrderFieldsFromPost(?array $purchaseOrder = null): array
{
    global $DBLIB, $AUTH, $bCMS;
    $invalid = function ($message) { finish(false, ["code" => "PARAM-ERROR", "message" => $message]); };
    $instanceId = $AUTH->data['instance']['instances_id'];
    $currency = $AUTH->data['instance']['instances_config_currency'];
    $sent = array_intersect_key($_POST, PURCHASE_ORDER_TEXTS + PURCHASE_ORDER_OTHER_FIELDS);
    foreach ($sent as $value) if ($value !== null and !is_scalar($value)) $invalid("Those purchase order details aren't valid");
    $sent = array_map(fn($value) => trim((string) $value), $sent);
    //A record that is only being kept needn't be one the user can choose, or still be there
    $kept = fn($field) => ($purchaseOrder !== null and $sent[$field] === (string) $purchaseOrder[$field]);
    $fields = [];

    if (isset($sent['purchaseOrders_type'])) {
        if (!isset(PURCHASE_ORDER_TYPES[$sent['purchaseOrders_type']])) $invalid("Choose what type of purchase order it is");
        $fields['purchaseOrders_type'] = $sent['purchaseOrders_type'];
    }

    //Choosing a vendor or a user copies their details, and typing a name with neither makes it for that name
    $vendor = $sent['vendors_id'] ?? "";
    $user = $sent['purchaseOrders_payeeUser'] ?? "";
    if ($vendor !== "" and $user !== "") $invalid("Choose one vendor, person or name for the purchase order");
    if (($vendor !== "" and !$kept("vendors_id")) or ($user !== "" and !$kept("purchaseOrders_payeeUser"))) {
        if ($vendor !== "" and !$AUTH->instancePermissionCheck("VENDORS:VIEW")) finish(false, ["code" => "AUTH-ERROR", "message" => "You don't have permission to see vendors"]);
        $payee = purchaseOrderPayee($vendor, $user, null);
        if (is_string($payee)) $invalid($payee);
        $fields += $payee;
    } elseif ($vendor === "" and $user === "" and ($sent['purchaseOrders_payeeName'] ?? "") !== "") {
        $fields['vendors_id'] = $fields['purchaseOrders_payeeUser'] = null;
    }
    if ($vendor !== "" or $user !== "") unset($sent['purchaseOrders_payeeName']); //Their own name is used

    foreach (PURCHASE_ORDER_TEXTS as $field => [$limit, $name]) {
        if (!isset($sent[$field])) continue;
        if (($limit == 65535 ? strlen($sent[$field]) : mb_strlen($sent[$field])) > $limit) $invalid("The " . $name . " is too long");
        if ($field == "purchaseOrders_payeeName" and $sent[$field] === "") {
            $invalid("Choose who the purchase order is for");
        }
        $fields[$field] = $sent[$field] === "" ? null : $sent[$field];
    }

    foreach (["projects_id" => ["projects", "projects_deleted", "PROJECTS:VIEW", "Project"], "locations_id" => ["locations", "locations_deleted", "LOCATIONS:VIEW", "Location"]] as $field => [$table, $deleted, $permission, $name]) {
        if (!isset($sent[$field]) or $kept($field)) continue;
        $fields[$field] = null;
        if ($sent[$field] === "") continue;
        if (!$AUTH->instancePermissionCheck($permission)) finish(false, ["code" => "AUTH-ERROR", "message" => "You don't have permission to see " . strtolower($name) . "s"]);
        $DBLIB->where("instances_id", $instanceId);
        $DBLIB->where($deleted, 0);
        $DBLIB->where($field, $sent[$field]);
        $record = $DBLIB->getOne($table, $table == "locations" ? ["locations_id", "locations_name", "locations_address"] : ["projects_id"]);
        if (!$record) $invalid($name . " not found");
        if ($table == "projects") projectTypeRefuse($record['projects_id'], "purchasing");
        $fields[$field] = $record[$field];
        //As for who it is for, what it says is copied unless it was sent
        if ($table == "locations") $fields += ["purchaseOrders_shipToName" => $record['locations_name'], "purchaseOrders_shipToAddress" => $record['locations_address']];
    }

    if (isset($sent['purchaseOrders_accountManager']) and !$kept("purchaseOrders_accountManager")) {
        $manager = $sent['purchaseOrders_accountManager'];
        if ($manager !== "" and (!ctype_digit($manager) or !$bCMS->userIsInInstance($manager, $instanceId))) $invalid("Account manager not found");
        $fields['purchaseOrders_accountManager'] = $manager === "" ? null : intval($manager);
    }

    foreach (["purchaseOrders_orderDate" => "order date", "purchaseOrders_requiredDate" => "required by date"] as $field => $name) {
        if (!isset($sent[$field])) continue;
        $fields[$field] = purchaseOrderDate($sent[$field], "Y-m-d");
        if ($fields[$field] === false) $invalid("The " . $name . " isn't a date");
    }

    //Sales tax is a percentage or an amount: sending one clears the other
    $tax = array_filter(array_intersect_key($sent, array_flip(["purchaseOrders_taxRate", "purchaseOrders_taxAmount"])), fn($value) => $value !== "");
    if (count($tax) > 1) $invalid("Enter the sales tax as a percentage or an amount, not both");
    if (isset($sent['purchaseOrders_taxRate']) or isset($sent['purchaseOrders_taxAmount'])) {
        if (count($tax) > 0 or isset($sent['purchaseOrders_taxRate'])) $fields['purchaseOrders_taxRate'] = null;
        if (count($tax) > 0 or isset($sent['purchaseOrders_taxAmount'])) $fields['purchaseOrders_taxAmount'] = null;
        if (isset($tax['purchaseOrders_taxRate'])) {
            $rate = purchaseOrderDecimal($tax['purchaseOrders_taxRate'], 100);
            if ($rate === false) $invalid("The sales tax isn't a percentage from 0 to 100");
            $fields['purchaseOrders_taxRate'] = $rate;
        }
    }
    foreach (["purchaseOrders_taxAmount" => "sales tax", "purchaseOrders_shipping" => "shipping"] as $field => $name) {
        if (!isset($sent[$field]) or ($field == "purchaseOrders_taxAmount" and $sent[$field] === "")) continue;
        $amount = moneyInputParse($sent[$field], $currency);
        if ($amount === false or $amount > PURCHASE_ORDER_AMOUNT_LIMIT) $invalid("The " . $name . " isn't an amount");
        $fields[$field] = intval($amount);
    }
    return $fields;
}

/** A quantity as typed, with three decimal places. Null if nothing was typed, false if it isn't one or is more than $maximum */
function purchaseOrderDecimal($value, $maximum)
{
    $decimal = moneyInputNormalise($value);
    if ($decimal === "") return null;
    if ($decimal === false or floatval($decimal) > $maximum) return false;
    return number_format(round(floatval($decimal), 3), 3, ".", "");
}

/** A date as typed, in a format for the database. Null if nothing was typed, false if it isn't one */
function purchaseOrderDate($value, string $format)
{
    if ($value === "") return null;
    $time = regionParseDate($value);
    return ($time === false or $time < 0 or $time >= strtotime("2200-01-01")) ? false : date($format, $time);
}

/**
 * The lines in a request, checked and ready for purchaseOrderUpdate(), or null if none were sent. Ends the request if one
 * isn't valid. They are sent as "lines", a JSON list of {id, quantity, description, notes, unit, timeQuantity, rate, start,
 * end, partNumber, quote, subrows: [{id, description}]}. Anything can be left out; the money and quantities are as typed.
 * "quote" is what the vendor quoted for one unit, on a line that is their quote for one of the project's.
 */
function purchaseOrderLinesFromPost(): ?array
{
    global $AUTH;
    if (!isset($_POST['lines'])) return null;
    $lines = is_string($_POST['lines']) ? json_decode($_POST['lines'], true) : $_POST['lines'];
    $invalid = function ($message) { finish(false, ["code" => "PARAM-ERROR", "message" => $message]); };
    if (!is_array($lines) or count($lines) > PURCHASE_ORDER_LINE_LIMIT) $invalid("Those lines aren't valid");
    $currency = $AUTH->data['instance']['instances_config_currency'];
    $texts = ["description" => 65535, "notes" => 65535, "unit" => 50, "partNumber" => 200];
    $read = function ($line, $texts) use ($invalid) {
        if (!is_array($line)) $invalid("Those lines aren't valid");
        $row = [];
        if (isset($line['id']) and $line['id'] !== "") {
            if (!is_scalar($line['id']) or !ctype_digit((string) $line['id'])) $invalid("Those lines aren't valid");
            $row['purchaseOrderLines_id'] = intval($line['id']);
        }
        foreach ($texts as $field => $limit) {
            $value = $line[$field] ?? "";
            if (!is_scalar($value)) $invalid("Those lines aren't valid");
            $value = trim((string) $value);
            if (($limit == 65535 ? strlen($value) : mb_strlen($value)) > $limit) $invalid("Something on one of the lines is too long");
            $row["purchaseOrderLines_" . $field] = $value === "" ? null : $value;
        }
        return $row;
    };
    $rows = [];
    foreach (array_values($lines) as $i => $line) {
        $row = $read($line, $texts);
        $on = " on line " . ($i + 1) . " ";
        foreach (["quantity" => "quantity", "timeQuantity" => "time"] as $field => $name) {
            $row["purchaseOrderLines_" . $field] = purchaseOrderDecimal($line[$field] ?? null, PURCHASE_ORDER_QUANTITY_LIMIT);
            if ($row["purchaseOrderLines_" . $field] === false) $invalid("The " . $name . $on . "isn't a number");
        }
        $row['purchaseOrderLines_quantity'] = $row['purchaseOrderLines_quantity'] ?? "1.000";
        $row['purchaseOrderLines_rate'] = moneyInputParse($line['rate'] ?? null, $currency);
        if ($row['purchaseOrderLines_rate'] === false or $row['purchaseOrderLines_rate'] > PURCHASE_ORDER_AMOUNT_LIMIT) $invalid("The rate" . $on . "isn't an amount");
        if (array_key_exists("quote", $line)) {
            $row['purchaseOrderLines_quotedRate'] = moneyInputParse($line['quote'], $currency);
            if ($row['purchaseOrderLines_quotedRate'] === false or $row['purchaseOrderLines_quotedRate'] > PURCHASE_ORDER_AMOUNT_LIMIT) $invalid("The quote" . $on . "isn't an amount");
        }
        foreach (["start", "end"] as $field) {
            $row["purchaseOrderLines_" . $field] = purchaseOrderDate($line[$field] ?? "", "Y-m-d H:i:s");
            if ($row["purchaseOrderLines_" . $field] === false) $invalid("The " . $field . " time" . $on . "isn't a date and time");
        }
        if ($row['purchaseOrderLines_start'] and $row['purchaseOrderLines_end'] and $row['purchaseOrderLines_end'] < $row['purchaseOrderLines_start']) $invalid("The end time" . $on . "is before its start");
        if (purchaseOrderTotals([$row])['subtotal'] > PURCHASE_ORDER_AMOUNT_LIMIT) $invalid("The amount" . $on . "is too much");
        $subrows = $line['subrows'] ?? [];
        if (!is_array($subrows) or count($subrows) > PURCHASE_ORDER_LINE_LIMIT) $invalid("Those lines aren't valid");
        $row['subrows'] = array_values(array_filter(array_map(fn($subrow) => $read($subrow, ["description" => 65535]), $subrows), fn($subrow) => $subrow['purchaseOrderLines_description'] !== null));
        $rows[] = $row;
    }
    return $rows;
}
