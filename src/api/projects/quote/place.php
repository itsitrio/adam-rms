<?php
/**
 * API
 * \projects\quote\place.php
 * Moves lines of any kind to one of a project's quote headings, or out of them, and sets the order of the lines there
 *
 *  - projects_id and projectsQuoteSections_id: where to. A projectsQuoteSections_id of -1 is out of the headings, where a line is printed with others of its kind
 *  - items: the lines to move, as keys with commas between them (see common/libs/bCMS/quoteLayout.php), or left out to only set the order. One string, as
 *    a big row has more lines than PHP takes parameters
 *  - quantity: move only this many of their units, taking from the first line first. A line that isn't equipment is one unit
 *  - order: everything under the heading in the order to print it: rows with | between them, each the keys of its lines. What isn't in it stays as it is
 */
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/quoteLayout.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:QUOTE_SECTIONS_AND_LINES")) die("404");
if (!isset($_POST['projects_id']) or !is_scalar($_POST['projects_id']) or !isset($_POST['projectsQuoteSections_id']) or !is_scalar($_POST['projectsQuoteSections_id'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
$items = (isset($_POST['items']) and $_POST['items'] !== "") ? quoteItemsParse($_POST['items']) : [];
$order = [];
if (isset($_POST['order']) and $_POST['order'] !== "") {
    foreach (is_string($_POST['order']) ? explode("|", $_POST['order']) : [null] as $row) $order[] = quoteItemsParse($row);
}
if ($items === null or in_array(null, $order, true)) finish(false, ["code" => "PARAM-ERROR", "message" => "Those lines aren't valid"]);
if (count($items) + count($order) < 1) finish(false, ["code" => "PARAM-ERROR", "message" => "No lines selected"]);
$quantity = null;
if (isset($_POST['quantity']) and $_POST['quantity'] !== "") {
    $quantity = is_scalar($_POST['quantity']) ? intval($_POST['quantity']) : 0;
    if ($quantity < 1) finish(false, ["message" => "Quantity must be at least one"]);
}

$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("projects.projects_id", $_POST['projects_id']);
$project = $DBLIB->getone("projects", ["projects_id"]);
if (!$project) finish(false, ["message" => "Cannot find project"]);
projectTypeRefuse($project['projects_id'], ["finance", "assets"]);

$DBLIB->where("projects_id", $project['projects_id']);
$DBLIB->where("projectsQuoteSections_deleted", 0);
$DBLIB->orderBy("projectsQuoteSections_rank", "ASC");
$DBLIB->orderBy("projectsQuoteSections_id", "ASC");
$sections = array_column($DBLIB->get("projectsQuoteSections", null, ["projectsQuoteSections_id"]) ?: [], "projectsQuoteSections_id");
$target = intval($_POST['projectsQuoteSections_id']) == -1 ? 0 : intval($_POST['projectsQuoteSections_id']); //0 is none of them
if ($target !== 0 and !in_array($target, $sections)) finish(false, ["message" => "Cannot find section"]);
if ($target === 0 and count($order) > 0) finish(false, ["message" => "Only lines under a heading can be put in order"]);

//Every line has to be one of this project's
$ids = ["asset" => [], "note" => [], "payment" => [], "crew" => []];
foreach (array_merge($items, ...$order) as $item) $ids[$item[0]][$item[1]] = $item[1];
$tables = ["asset" => "assetsAssignments", "note" => "projectsQuoteLines", "payment" => "payments", "crew" => "crewAssignments"];
$found = [];
foreach ($tables as $kind => $table) {
    if (count($ids[$kind]) < 1) continue;
    $DBLIB->where($table . "." . $table . "_id", array_values($ids[$kind]), "IN");
    $DBLIB->where($table . ".projects_id", $project['projects_id']);
    $DBLIB->where($table . "." . $table . "_deleted", 0);
    if ($kind == "payment") {
        $DBLIB->where("payments.payments_type", [2, 3, 4], "IN"); //Sales, subrentals and staff, not payments received
        $DBLIB->where("payments.payments_id NOT IN (SELECT crewAssignments.payments_id FROM crewAssignments WHERE crewAssignments.payments_id IS NOT NULL AND crewAssignments.crewAssignments_deleted = 0)"); //They're placed by their crew assignment
    }
    $found[$kind] = $DBLIB->get($table, null, array_merge([$table . "." . $table . "_id AS id"], $kind == "asset" ? ["assetsAssignments.assetsAssignments_quantity AS quantity"] : [])) ?: [];
    if (count($found[$kind]) != count($ids[$kind])) finish(false, ["message" => "Cannot find line"]);
}

$DBLIB->startTransaction();
$failed = function () use ($DBLIB) {
    $DBLIB->rollback();
    finish(false, ["message" => "Could not place the lines"]);
};

//How many of each assignment's units are where, as projectQuoteLayout() works it out: headings in order, for as many units as there are
$units = [];
if (in_array("asset", array_column($items, 0), true)) {
    $allocated = [];
    if (count($sections) > 0) {
        $DBLIB->where("assetsAssignments_id", array_values($ids['asset']), "IN");
        $DBLIB->where("projectsQuoteSections_id", $sections, "IN");
        foreach ($DBLIB->get("projectsQuoteAllocations") ?: [] as $allocation) $allocated[$allocation['assetsAssignments_id']][$allocation['projectsQuoteSections_id']] = $allocation['projectsQuoteAllocations_quantity'];
    }
    foreach ($found['asset'] as $assignment) {
        $remaining = max(1, intval($assignment['quantity']));
        foreach ($sections as $section) {
            $units[$assignment['id']][$section] = min($remaining, max(0, $allocated[$assignment['id']][$section] ?? 0));
            $remaining -= $units[$assignment['id']][$section];
        }
        $units[$assignment['id']][0] = $remaining;
    }
}

$left = $quantity ?? PHP_INT_MAX;
$changed = [];
foreach ($items as [$kind, $id, $from]) {
    if ($left < 1) break;
    if ($kind == "asset") {
        if ($from !== null and !isset($units[$id][$from])) $failed();
        foreach ($from === null ? array_keys($units[$id]) : [$from] as $section) {
            if ($section === $target) continue;
            $moving = min($left, $units[$id][$section]);
            $units[$id][$section] -= $moving;
            $units[$id][$target] += $moving;
            $left -= $moving;
            if ($moving > 0) $changed[$id] = true;
        }
        continue;
    }
    $left--;
    if ($kind == "note") {
        $DBLIB->where("projectsQuoteLines_id", $id);
        $DBLIB->where("IFNULL(projectsQuoteSections_id, 0) != ?", [$target]);
        if (!$DBLIB->update("projectsQuoteLines", ["projectsQuoteSections_id" => $target ?: null, "projectsQuoteLines_position" => null])) $failed();
        continue;
    }
    $column = $kind == "crew" ? "crewAssignments_id" : "payments_id";
    $DBLIB->where($column, $id);
    $placement = $DBLIB->getone("projectsQuotePlacements", ["projectsQuotePlacements_id", "projectsQuoteSections_id"]);
    if ($placement ? intval($placement['projectsQuoteSections_id']) === $target : $target === 0) continue;
    $place = ["projects_id" => $project['projects_id'], "projectsQuoteSections_id" => $target ?: null, "projectsQuotePlacements_position" => null];
    if ($placement) $DBLIB->where("projectsQuotePlacements_id", $placement['projectsQuotePlacements_id']);
    if (!($placement ? $DBLIB->update("projectsQuotePlacements", $place) : $DBLIB->insert("projectsQuotePlacements", [$column => $id] + $place))) $failed();
}
foreach (array_keys($changed) as $id) {
    $DBLIB->where("assetsAssignments_id", $id);
    if (!$DBLIB->update("projectsQuoteAllocations", ["projectsQuoteAllocations_quantity" => 0])) $failed();
    foreach ($units[$id] as $section => $number) {
        if ($section === 0 or $number < 1) continue;
        $DBLIB->onDuplicate(["projectsQuoteAllocations_quantity"]);
        if (!$DBLIB->insert("projectsQuoteAllocations", ["assetsAssignments_id" => $id, "projectsQuoteSections_id" => $section, "projectsQuoteAllocations_quantity" => $number])) $failed();
    }
    //If they're put back later they go to the end, like any other line
    $DBLIB->where("assetsAssignments_id", $id);
    $DBLIB->where("projectsQuoteAllocations_quantity", 0);
    if (!$DBLIB->update("projectsQuoteAllocations", ["projectsQuoteAllocations_position" => null])) $failed();
}

//A row's lines all have its position, whichever of them are under the heading
$places = ["asset" => ["projectsQuoteAllocations", "assetsAssignments_id", "projectsQuoteAllocations_position"], "note" => ["projectsQuoteLines", "projectsQuoteLines_id", "projectsQuoteLines_position"],
    "payment" => ["projectsQuotePlacements", "payments_id", "projectsQuotePlacements_position"], "crew" => ["projectsQuotePlacements", "crewAssignments_id", "projectsQuotePlacements_position"]];
foreach ($order as $position => $row) {
    $rowIds = [];
    foreach ($row as $item) $rowIds[$item[0]][] = $item[1];
    foreach ($rowIds as $kind => $kindIds) {
        [$table, $column, $field] = $places[$kind];
        $DBLIB->where($column, $kindIds, "IN");
        $DBLIB->where("projectsQuoteSections_id", $target);
        if ($kind == "asset") $DBLIB->where("projectsQuoteAllocations_quantity", 0, ">");
        if (!$DBLIB->update($table, [$field => $position])) $failed();
    }
}
$DBLIB->commit();

$bCMS->auditLog("UPDATE-QUOTE-LAYOUT", "projectsQuoteSections", json_encode(["section" => $target ?: null, "lines" => count($items), "quantity" => $quantity, "ordered" => count($order) > 0]), $AUTH->data['users_userid'], null, $project['projects_id']);
finish(true);

/** @OA\Post(
 *     path="/projects/quote/place.php",
 *     summary="Place Lines Under a Quote Heading",
 *     description="Move equipment, subrental, sale, staff and note lines under one of a project's quote headings, or out of them, and set the order of the lines there. Only where they are printed changes, not what is charged
Requires Instance Permission PROJECTS:PROJECT_ASSETS:EDIT:QUOTE_SECTIONS_AND_LINES
",
 *     operationId="placeQuoteLines",
 *     tags={"project_quote"},
 *     @OA\Response(
 *         response="200",
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(
 *                 type="object",
 *                 @OA\Property(
 *                     property="result",
 *                     type="boolean",
 *                     description="Whether the request was successful",
 *                 ),
 *             ),
 *         ),
 *     ),
 *     @OA\Response(
 *         response="404",
 *         description="Permission Error",
 *     ),
 *     @OA\Parameter(
 *         name="projects_id",
 *         in="query",
 *         description="Project ID",
 *         required="true",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="projectsQuoteSections_id",
 *         in="query",
 *         description="Heading to place them under, or -1 to print them with others of their kind",
 *         required="true",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="items",
 *         in="query",
 *         description="The lines, with commas between them: asset:(assignment ID), asset:(assignment ID):(ID of the heading its units are under, or 0), note:(note line ID), payment:(payment ID) or crew:(crew assignment ID)",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="quantity",
 *         in="query",
 *         description="Move only this many of their units",
 *         required="false",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="order",
 *         in="query",
 *         description="The rows under the heading, in the order to print them: rows with | between them, each a list of lines as for items",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 * )
 */
