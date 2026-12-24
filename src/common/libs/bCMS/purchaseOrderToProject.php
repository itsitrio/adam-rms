<?php
require_once __DIR__ . '/projectFinance.php';
require_once __DIR__ . '/purchaseOrders.php';

/**
 * Adding lines typed onto a purchase order to its project, so that the client can be charged for them. Each makes a finance
 * line on the project that says what the purchase order's line does, and from then on is that line's, as if the purchase
 * order had been made from it: purchaseOrderSources.php has what follows from that.
 *
 * Labor is a staff line rather than a crew assignment. A crew assignment is one person, and its overtime rules decide which
 * lines a purchase order for it has, so one made from a line for two stagehands couldn't match it.
 */

//What a line can be added as: the type of finance line it makes, and what to call it
const PURCHASE_LINE_KINDS = ["subrental" => ["type" => 3, "name" => "Subrental"], "sale" => ["type" => 2, "name" => "Sale"], "labor" => ["type" => 4, "name" => "Labor"]];
const PURCHASE_LINE_NAME_LIMIT = 500; //payments_comment

/** Why the user can't add a purchase order's lines to its project, or null if they can. It takes changing the purchase order's lines, and the project's costs and prices */
function purchaseOrderToProjectRefuse(array $purchaseOrder): ?string
{
    global $AUTH;
    if (!$purchaseOrder['status']['editable']) return "This purchase order is " . strtolower($purchaseOrder['status']['name']) . ". Reopen it first";
    if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:EDIT") or ($purchaseOrder['status']['issued'] and !$AUTH->instancePermissionCheck("PURCHASE_ORDERS:ISSUE"))) return "You can't change this purchase order's lines";
    if ($purchaseOrder['projects_name'] === null) return "Choose a project for this purchase order first";
    if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW") or !purchaseOrderCostAccess(intval($purchaseOrder['projects_id']))['setCost']) return "You can't add lines with costs and prices to this project";
    return null;
}

/** What has to be changed about a purchase order's line before it can be on a project, or null if nothing does */
function purchaseOrderLineProjectProblem(array $line): ?string
{
    $quantity = floatval($line['purchaseOrderLines_quantity']);
    if (trim((string) $line['purchaseOrderLines_description']) === "") return "It needs a description";
    if (mb_strlen(trim($line['purchaseOrderLines_description'])) > PURCHASE_LINE_NAME_LIMIT) return "Its description is too long for a project's line";
    if ($quantity < 1 or $quantity != floor($quantity)) return "Lines on a project have whole quantities";
    if ($line['purchaseOrderLines_timeQuantity'] !== null and floatval($line['purchaseOrderLines_timeQuantity']) <= 0) return "Its time is 0";
    if (purchaseOrderLineCost($line) > PURCHASE_ORDER_AMOUNT_LIMIT) return "It costs too much";
    return null;
}

/** A project's quote headings, in order */
function purchaseOrderProjectHeadings(int $projectId): array
{
    global $DBLIB;
    $DBLIB->where("projects_id", $projectId);
    $DBLIB->where("projectsQuoteSections_deleted", 0);
    $DBLIB->orderBy("projectsQuoteSections_rank", "ASC");
    $DBLIB->orderBy("projectsQuoteSections_id", "ASC");
    return $DBLIB->get("projectsQuoteSections", null, ["projectsQuoteSections_id", "projectsQuoteSections_name"]) ?: [];
}

/** Which of PURCHASE_LINE_KINDS a project can have lines of, by its type: labor is a staff line, which only needs prices */
function purchaseOrderProjectKinds(int $projectId): array
{
    $features = projectTypeFeaturesOf($projectId);
    if (!$features or !$features['purchasing']) return [];
    return array_filter(PURCHASE_LINE_KINDS, fn($kind) => $features[PROJECT_TYPE_PAYMENTS[$kind['type']]]);
}

/**
 * What a purchase order's page needs to offer it, or null if it can't be: the "kinds" they can be added as, the "lines" that can be added, with their "cost" (of
 * one, or null) and "problem", whether they start "muted", and the project's "headings" (empty if the user can't place lines
 * under them)
 */
function purchaseOrderToProjectForPage(array $purchaseOrder, array $lines): ?array
{
    global $AUTH;
    if (purchaseOrderToProjectRefuse($purchaseOrder) !== null) return null;
    $typed = array_values(array_filter($lines, fn($line) => purchaseOrderLineSource($line) === null));
    $kinds = purchaseOrderProjectKinds(intval($purchaseOrder['projects_id']));
    if (count($typed) == 0 or count($kinds) == 0) return null;
    return [
        "kinds" => array_keys($kinds),
        "lines" => array_map(fn($line) => $line + ["cost" => purchaseOrderLineCost($line), "problem" => purchaseOrderLineProjectProblem($line)], $typed),
        "muted" => purchaseSourceStartsMuted(null) == 1,
        "headings" => $AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:QUOTE_SECTIONS_AND_LINES") ? purchaseOrderProjectHeadings(intval($purchaseOrder['projects_id'])) : [],
    ];
}

/**
 * Adds lines of a purchase order to its project. It's all of them or none.
 *
 * @param string $kind one of PURCHASE_LINE_KINDS
 * @param array $wanted [purchaseOrderLines_id => ["price" => what the client pays for one, or null, "markup" => a percentage over the cost instead, or null]]
 * @param int|null $heading the quote heading to print them under
 * @return array|string the finance lines' IDs, by purchaseOrderLines_id, or what's wrong
 */
function purchaseOrderAddToProject(int $id, string $kind, array $wanted, ?int $heading = null)
{
    return purchaseOrderTransaction($id, null, function ($purchaseOrder) use ($id, $kind, $wanted, $heading) {
        global $DBLIB, $AUTH, $bCMS;
        $refused = purchaseOrderToProjectRefuse($purchaseOrder);
        if ($refused !== null) return $refused;
        $projectId = intval($purchaseOrder['projects_id']);
        if ($heading !== null and !in_array($heading, array_column(purchaseOrderProjectHeadings($projectId), "projectsQuoteSections_id"))) return "That heading isn't on the project's quote any more. Reload the page and try again";
        $lines = array_column(purchaseOrderLines($id), null, "purchaseOrderLines_id");
        $cacher = new projectFinanceCacher($projectId);
        $muted = purchaseSourceStartsMuted(null);
        $added = [];
        foreach ($wanted as $lineId => $pricing) {
            $line = $lines[$lineId] ?? null;
            if (!$line) return "One of the lines has been removed. Reload the page and try again";
            $name = trim((string) $line['purchaseOrderLines_description']);
            if (purchaseOrderLineSource($line) !== null) return $name . " is already on the project";
            $problem = purchaseOrderLineProjectProblem($line);
            if ($problem !== null) return ($name === "" ? "Line " . ($line['purchaseOrderLines_order'] + 1) : mb_strimwidth($name, 0, 100, "...")) . " can't be added to the project. " . $problem;
            $cost = purchaseOrderLineCost($line);
            $price = $pricing['price'];
            if ($pricing['markup'] !== null) {
                if ($cost === null) return $name . " has no cost to add a markup to. Enter its price instead";
                $price = purchaseOrderMultiply($cost, number_format(1 + floatval($pricing['markup']) / 100, 4, ".", ""));
            }
            if ($price > PURCHASE_ORDER_AMOUNT_LIMIT) return "The price of " . $name . " is too much";

            $payment = projectPaymentInsert([
                "projects_id" => $projectId, "payments_type" => PURCHASE_LINE_KINDS[$kind]['type'], "payments_amount" => $price ?? 0, "payments_cost" => $cost, "payments_quantity" => intval($line['purchaseOrderLines_quantity']),
                "payments_date" => date("Y-m-d H:i:s"), "payments_comment" => $name, "payments_muted" => $muted, "vendors_id" => $purchaseOrder['vendors_id'],
                //Clients' documents can print the supplier, so as purchaseOrderSetVendor() has it, a vendor doesn't become one by itself
                "payments_supplier" => $purchaseOrder['vendors_id'] ? null : $purchaseOrder['purchaseOrders_payeeName'],
            ], $cacher);
            if (!$payment) throw new Exception("Could not add a line to the project");
            if ($heading !== null and !$DBLIB->insert("projectsQuotePlacements", ["projects_id" => $projectId, "payments_id" => $payment, "projectsQuoteSections_id" => $heading])) throw new Exception("Could not place a line under a heading");
            $DBLIB->where("purchaseOrderLines_id", $lineId);
            if (!$DBLIB->update("purchaseOrderLines", purchaseOrderSourceColumns(["type" => "payment", "id" => $payment], "line", true, null))) throw new Exception("Could not link a line to the project");
            $added[$lineId] = $payment;
        }
        if (!$cacher->save()) throw new Exception("Could not save the project's running totals");
        if ($heading !== null) $bCMS->auditLog("UPDATE-QUOTE-LAYOUT", "projectsQuoteSections", json_encode(["section" => $heading, "lines" => count($added), "quantity" => null, "ordered" => false]), $AUTH->data['users_userid'], null, $projectId);
        $bCMS->auditLog("SOURCES", "purchaseOrders", "Added to the project as " . strtolower($kind == "subrental" ? subrentalLabel() : PURCHASE_LINE_KINDS[$kind]['name']) . ": " . implode(", ", array_map(fn($lineId) => trim($lines[$lineId]['purchaseOrderLines_description']), array_keys($added))), $AUTH->data['users_userid'], null, null, $id);
        return $added;
    });
}
