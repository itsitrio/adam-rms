<?php
require_once __DIR__ . '/purchaseOrders.php';

/**
 * Purchase orders made from others: duplicates, and templates to start new ones from.
 *
 * What is copied is what the purchase order says and nothing about what became of it. Its number, status, dates, internal
 * notes, receipts, bills, emails and files stay behind. So does where its lines came from: a line of a project can only be on one purchase
 * order, so a copy of one is an ordinary line that can be changed, and doesn't follow the project.
 */

const PURCHASE_ORDER_TEMPLATE_NAME_LENGTH = 200;
const PURCHASE_ORDER_PAYEE_FIELDS = ["vendors_id", "purchaseOrders_payeeUser", "purchaseOrders_payeeName", "purchaseOrders_payeeContact", "purchaseOrders_payeeAddress", "purchaseOrders_payeeEmail", "purchaseOrders_payeePhone"];
const PURCHASE_ORDER_COPIED_FIELDS = ["purchaseOrders_type", "locations_id", "purchaseOrders_shipToName", "purchaseOrders_shipToAddress", "purchaseOrders_terms", "purchaseOrders_vendorNotes", "purchaseOrders_taxRate", "purchaseOrders_taxAmount", "purchaseOrders_shipping"];

/** A purchase order's lines as those of a new one: without IDs, where they came from or how much was received. Their dates are left out, or moved by $days */
function purchaseOrderCopyLines(array $lines, ?int $days = null): array
{
    return array_map(function ($line) use ($days) {
        $copy = array_intersect_key($line, PURCHASE_ORDER_LINE_FIELDS);
        foreach (["purchaseOrderLines_start", "purchaseOrderLines_end"] as $date) $copy[$date] = ($days === null or $copy[$date] === null) ? null : date("Y-m-d H:i:s", strtotime($copy[$date] . " " . sprintf("%+d", $days) . " days"));
        return $copy + ["subrows" => array_map(fn($subrow) => ["purchaseOrderLines_description" => $subrow['purchaseOrderLines_description']], $line['subrows'])];
    }, $lines);
}

/** Who a purchase order is for, as columns. A vendor or team member who has gone is only a name */
function purchaseOrderCopyPayee(array $fields): array
{
    global $AUTH, $bCMS;
    $payee = array_intersect_key($fields, array_flip(PURCHASE_ORDER_PAYEE_FIELDS));
    if (($payee['vendors_id'] ?? null) and !vendorById($payee['vendors_id'])) $payee['vendors_id'] = null;
    if (($payee['purchaseOrders_payeeUser'] ?? null) and !$bCMS->userIsInInstance($payee['purchaseOrders_payeeUser'], $AUTH->data['instance']['instances_id'])) $payee['purchaseOrders_payeeUser'] = null;
    return $payee;
}

/** The first date in a purchase order: what it is required by, or when a line starts or ends (Y-m-d), or null if it has none */
function purchaseOrderFirstDate(array $purchaseOrder, array $lines): ?string
{
    $dates = array_filter([$purchaseOrder['purchaseOrders_requiredDate'], ...array_column($lines, "purchaseOrderLines_start"), ...array_column($lines, "purchaseOrderLines_end")]);
    return count($dates) > 0 ? min(array_map(fn($date) => substr($date, 0, 10), $dates)) : null;
}

/**
 * Makes a new draft that says what another purchase order does.
 *
 * @param int|null $projectId a project of the business for the new one to be for. The lines aren't put on the project
 * @param string|null $firstDate moves its dates so that the first is on this one (Y-m-d). Without it they are left out
 * @return int|string the new one's ID, or what's wrong
 */
function purchaseOrderDuplicate(array $purchaseOrder, ?int $projectId, ?string $firstDate)
{
    global $AUTH, $bCMS;
    $lines = purchaseOrderLines($purchaseOrder['purchaseOrders_id']);
    $days = null;
    if ($firstDate !== null) {
        $first = purchaseOrderFirstDate($purchaseOrder, $lines);
        if ($first === null) return "This purchase order has no dates to move";
        $days = (new DateTime($first))->diff(new DateTime($firstDate))->format("%r%a");
    }
    $fields = purchaseOrderCopyPayee($purchaseOrder) + array_intersect_key($purchaseOrder, array_flip(PURCHASE_ORDER_COPIED_FIELDS)) + ["projects_id" => $projectId];
    if ($projectId !== null and $projectId != $purchaseOrder['projects_id']) $fields = array_replace($fields, purchaseOrderVenue($projectId));
    if ($days !== null and $purchaseOrder['purchaseOrders_requiredDate']) $fields['purchaseOrders_requiredDate'] = date("Y-m-d", strtotime($purchaseOrder['purchaseOrders_requiredDate'] . " " . sprintf("%+d", $days) . " days"));
    $id = purchaseOrderCreate($fields, purchaseOrderCopyLines($lines, $days === null ? null : intval($days)));
    if (!is_string($id)) $bCMS->auditLog("DUPLICATE", "purchaseOrders", "Duplicated from " . $purchaseOrder['numberPrinted'], $AUTH->data['users_userid'], null, null, $id);
    return $id;
}

/** The business's templates, by name. Each has "content" (its fields and lines) and "type" */
function purchaseOrderTemplates(?int $id = null): array
{
    global $DBLIB, $AUTH;
    $DBLIB->where("purchaseOrderTemplates.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("purchaseOrderTemplates_deleted", 0);
    if ($id !== null) $DBLIB->where("purchaseOrderTemplates_id", $id);
    $DBLIB->orderBy("purchaseOrderTemplates_name", "ASC");
    $DBLIB->orderBy("purchaseOrderTemplates_id", "ASC");
    return array_map(function ($template) {
        $template['content'] = (json_decode($template['purchaseOrderTemplates_content'], true) ?: []) + ["fields" => [], "lines" => []];
        $template['type'] = PURCHASE_ORDER_TYPES[$template['purchaseOrderTemplates_type']];
        return $template;
    }, $DBLIB->get("purchaseOrderTemplates") ?: []);
}

/** One of the business's templates, or null */
function purchaseOrderTemplateById($id): ?array
{
    if (!is_scalar($id) or !ctype_digit((string) $id)) return null;
    return purchaseOrderTemplates(intval($id))[0] ?? null;
}

/** A template's name as typed, or what's wrong with it as ["error"]. $exceptId is the one that is being renamed */
function purchaseOrderTemplateName($name, ?int $exceptId = null)
{
    $name = is_string($name) ? trim($name) : "";
    if ($name === "" or mb_strlen($name) > PURCHASE_ORDER_TEMPLATE_NAME_LENGTH) return ["error" => "Give the template a name of up to " . PURCHASE_ORDER_TEMPLATE_NAME_LENGTH . " characters"];
    foreach (purchaseOrderTemplates() as $template) if ($template['purchaseOrderTemplates_id'] != $exceptId and mb_strtolower($template['purchaseOrderTemplates_name']) === mb_strtolower($name)) return ["error" => "There is already a template with that name"];
    return $name;
}

/** Saves what a purchase order says as a template, with or without who it is for. Returns its ID */
function purchaseOrderTemplateSave(array $purchaseOrder, string $name, bool $keepPayee): int
{
    global $DBLIB, $AUTH, $bCMS;
    $fields = array_intersect_key($purchaseOrder, array_flip([...PURCHASE_ORDER_COPIED_FIELDS, ...($keepPayee ? PURCHASE_ORDER_PAYEE_FIELDS : [])]));
    $id = $DBLIB->insert("purchaseOrderTemplates", [
        "instances_id" => $AUTH->data['instance']['instances_id'], "users_userid" => $AUTH->data['users_userid'], "purchaseOrderTemplates_name" => $name, "purchaseOrderTemplates_type" => $purchaseOrder['purchaseOrders_type'],
        "purchaseOrderTemplates_content" => json_encode(["fields" => $fields, "lines" => purchaseOrderCopyLines(purchaseOrderLines($purchaseOrder['purchaseOrders_id']))], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE),
        "purchaseOrderTemplates_created" => date("Y-m-d H:i:s"),
    ]);
    if (!$id) throw new Exception("Could not save the template");
    $bCMS->auditLog("CREATE", "purchaseOrderTemplates", "Saved " . $name . " from " . $purchaseOrder['number'], $AUTH->data['users_userid'], null, null, $id);
    return $id;
}

/** What a new purchase order starts with from a template: ["fields" => columns, "lines" => as purchaseOrderLines() gives them] */
function purchaseOrderFromTemplate(array $template): array
{
    global $DBLIB, $AUTH;
    $fields = array_intersect_key($template['content']['fields'], array_flip([...PURCHASE_ORDER_COPIED_FIELDS, ...PURCHASE_ORDER_PAYEE_FIELDS]));
    $fields = array_replace($fields, purchaseOrderCopyPayee($fields));
    if (!$AUTH->instancePermissionCheck("VENDORS:VIEW")) $fields['vendors_id'] = null; //They can only make it for the name
    if ($fields['locations_id'] ?? null) {
        $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->where("locations_deleted", 0);
        $DBLIB->where("locations_id", $fields['locations_id']);
        if (!$AUTH->instancePermissionCheck("LOCATIONS:VIEW") or !$DBLIB->getOne("locations", ["locations_id"])) $fields['locations_id'] = null;
    }
    $own = ["purchaseOrderLines_id" => null, "purchaseOrderLines_sourceType" => null, "purchaseOrderLines_sourceId" => null, "purchaseOrderLines_sourcePart" => null, "purchaseOrderLines_prevailing" => 0, "purchaseOrderLines_quotedRate" => null];
    $lines = array_map(fn($line) => array_replace($own, PURCHASE_ORDER_LINE_FIELDS, $line, ["subrows" => array_map(fn($subrow) => ["purchaseOrderLines_id" => null] + $subrow, $line['subrows'] ?? [])]), $template['content']['lines']);
    return ["fields" => $fields, "lines" => $lines];
}
