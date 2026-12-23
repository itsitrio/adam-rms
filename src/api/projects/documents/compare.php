<?php
/**
 * What changed between two of a project's stored quotes and change orders, or between one and the project as it is now
 */
require_once __DIR__ . '/../../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW") or !$AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:VIEW")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
foreach (["projects_id", "from", "to"] as $field) if (!isset($_POST[$field]) or !is_string($_POST[$field])) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);

$snapshots = [];
$names = [];
foreach (["from", "to"] as $side) {
    if ($side == "to" and $_POST['to'] === "current") continue;
    $document = contractDocumentById($_POST[$side]);
    if (!$document or $document['projects_id'] != $_POST['projects_id']) finish(false, ["code" => "PARAM-ERROR", "message" => "Document not found"]);
    $names[$side] = DocumentNumbers::printed($document);
    $snapshots[$side] = documentSnapshotLoad((int) $document['documents_id']);
    if (!$snapshots[$side]) finish(false, ["code" => "PARAM-ERROR", "message" => $names[$side] . " is from before quotes kept what they said, so it can't be compared"]);
}
if ($_POST['to'] === "current") {
    unset($_POST['id'], $_POST['formData']); //data.php reads these for itself
    $_GET['id'] = $document['projects_id'];
    $PAGEDATA['USE_TWIG_404'] = false;
    require_once __DIR__ . '/../data.php';
    $snapshots['to'] = projectSnapshotNow($PAGEDATA['project'], $PAGEDATA['FINANCIALS'], $snapshots['from']['subProjects']);
    $names['to'] = "The project now";
}

$money = fn($amount) => str_replace("+", "", moneyChange($amount));
$projects = array_column([...$snapshots['from']['projects'], ...$snapshots['to']['projects']], "name", "id");
$side = fn($line) => $line === null ? null : ["description" => $line['description'], "quantity" => $line['quantity'], "unit" => $money($line['unit']), "discount" => $line['discount'], "total" => $money($line['total'])];
$changes = [];
foreach (documentChangesForDisplay(documentChanges($snapshots['from'], $snapshots['to'])) as $change) {
    $line = $change['after'] ?? $change['before'];
    $changes[] = ["change" => $change['change'], "project" => count($projects) > 1 ? $projects[$line['project']] : null, "hidden" => $line['hidden'], "before" => $side($change['before']), "after" => $side($change['after']), "delta" => $change['delta'], "deltaFormatted" => moneyChange($change['delta'])];
}
$labels = documentSettings()['labels'];
$date = fn($value) => $value ? regionDate($value, "datetime") : "";
$dates = array_map(fn($change) => ["name" => (count($projects) > 1 ? $change['project'] . ": " : "") . $labels[$change['date']], "before" => $date($change['before']), "after" => $date($change['after'])], documentDateChanges($snapshots['from'], $snapshots['to']));
$totals = array_map(fn($snapshot) => $snapshot['totals']['total'], $snapshots);
finish(true, null, [
    "from" => ["name" => $names['from'], "total" => $totals['from'], "totalFormatted" => $money($totals['from'])], "to" => ["name" => $names['to'], "total" => $totals['to'], "totalFormatted" => $money($totals['to'])],
    "delta" => $totals['to'] - $totals['from'], "deltaFormatted" => moneyChange($totals['to'] - $totals['from']), "changes" => $changes, "dates" => $dates,
]);

/** @OA\Post(
 *     path="/projects/documents/compare.php",
 *     summary="Compare Quotes",
 *     description="What changed between two of a project's quotes and change orders, or between one of them and the project now: lines added, removed and changed, dates, and the difference in the total. Amounts are in minor units
Requires Instance Permissions PROJECTS:VIEW and PROJECTS:PROJECT_PAYMENTS:VIEW
",
 *     operationId="compareProjectDocuments",
 *     tags={"projects"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="projects_id", in="query", description="Project ID", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="from", in="query", description="The documents_id of the earlier quote or change order", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="to", in="query", description="The documents_id of the later one, or current for the project as it is now", required="true", @OA\Schema(type="string")),
 * )
 */
