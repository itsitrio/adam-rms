<?php
/**
 * What the generate dialog needs to choose what an invoice bills: each line with what is left to invoice of it, the credit
 * there is, and what the choices made so far come to
 */
require_once __DIR__ . '/../../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW") or !$AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:VIEW") or !$AUTH->instancePermissionCheck("PROJECTS:PROJECT_PAYMENTS:CREATE")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
if (!is_string($_POST['projects_id'] ?? null)) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
unset($_POST['id'], $_POST['formData']); //data.php reads these for itself
$_GET['id'] = $_POST['projects_id'];
$PAGEDATA['USE_TWIG_404'] = false;
require_once __DIR__ . '/../data.php';

$project = $PAGEDATA['project'];
$children = (!empty($_POST['subProjects']) and count($project['subProjects']) > 0) ? subProjectsWithFinancials($project['subProjects']) : [];
$draft = invoiceDraft($project, $PAGEDATA['FINANCIALS'], $children, $_POST, ["subProjects" => !empty($_POST['subProjects'])]);

//The lines leave out the invoice being revised, as it is about to be replaced
$scope = invoiceScope($project, $children);
$invoices = invoicesOf($scope);
if (is_array($draft)) $revising = $draft['revise'];
else $revising = preg_match('/^revise:(\d+)$/', is_string($_POST['numbering'] ?? null) ? $_POST['numbering'] : "", $match) ? (int) $match[1] : false;
unset($invoices[$revising]);
$now = documentSnapshot($project, $PAGEDATA['FINANCIALS'], $children, ["type" => "invoice"]);
$names = array_column($now['projects'], "name", "id");
$rows = invoiceLines($now['lines'], invoicesBilled($invoices), $scope);
$lines = [];
foreach (invoiceLineGroups($rows) as $key => $group) {
    if ($group['total'] === 0 and $group['invoiced'] === 0) continue;
    $lines[] = [
        "key" => $key, "description" => $group['line']['description'], "project" => count($names) > 1 ? ($names[$group['line']['project']] ?? "") : null, "hidden" => $group['line']['hidden'], "quantity" => $group['quantity'],
        "removed" => $group['removed'], "overBilled" => $group['overBilled'], "total" => $group['total'], "invoiced" => $group['invoiced'], "remaining" => $group['remaining'], "remainingQuantity" => $group['remainingQuantity'],
        "totalFormatted" => invoiceMoney($group['total']), "invoicedFormatted" => invoiceMoney($group['invoiced']), "remainingFormatted" => invoiceMoney($group['remaining']),
    ];
}
$remaining = array_sum(array_column($rows, "remaining"));
$result = null;
if (is_array($draft) and !$draft['same']) $result = [
    "total" => $draft['columns']['documents_total'], "totalFormatted" => invoiceMoney($draft['columns']['documents_total']), "credit" => $draft['columns']['documents_credit'], "creditFormatted" => invoiceMoney($draft['columns']['documents_credit']),
    "available" => $draft['available'], "availableFormatted" => invoiceMoney($draft['available']), "most" => $draft['most'], "kind" => INVOICE_KINDS[$draft['columns']['documents_kind']], "dueDate" => $draft['columns']['documents_dueDate'],
    "creditDecimal" => (new Money\Formatter\DecimalMoneyFormatter(new Money\Currencies\ISOCurrencies()))->format(new Money\Money($draft['columns']['documents_credit'], new Money\Currency($AUTH->data['instance']['instances_config_currency']))), "dueDateFormatted" => regionDate($draft['columns']['documents_dueDate'], "date"),
];
finish(true, null, ["lines" => $lines, "remaining" => $remaining, "remainingFormatted" => invoiceMoney($remaining), "problem" => is_string($draft) ? $draft : null, "invoice" => $result]);

/** @OA\Post(
 *     path="/projects/documents/invoiceChoices.php",
 *     summary="Choose What an Invoice Bills",
 *     description="Each of a project's lines with what has been invoiced and is left of it, and what an invoice would come to with the choices given. Makes nothing. Amounts are in minor units
Requires Instance Permissions PROJECTS:VIEW, PROJECTS:PROJECT_PAYMENTS:VIEW and PROJECTS:PROJECT_PAYMENTS:CREATE
",
 *     operationId="projectInvoiceChoices",
 *     tags={"projects"},
 *     @OA\Response(response="200", description="Success", @OA\MediaType(mediaType="application/json", @OA\Schema(type="object", @OA\Property(property="result", type="boolean", description="Whether the request was successful")))),
 *     @OA\Parameter(name="projects_id", in="query", description="Project ID", required="true", @OA\Schema(type="number")),
 *     @OA\Parameter(name="subProjects", in="query", description="1 to bill its sub-projects' lines too", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="invoiceKind", in="query", description="full (everything not yet invoiced, the default), lines, percent, amount, deposit or final", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="invoiceLines", in="query", description="For lines: their keys separated by commas, each alone for all that is left of it, or followed by =q and a quantity or =a and an amount, such as asset:12,payment:4=q2,crew:9=a100.00", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="invoicePercent", in="query", description="For percent, of what is left to invoice. For deposit, of the project's total", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="invoiceAmount", in="query", description="For amount or deposit", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="invoiceCredit", in="query", description="How much of the project's credit to use. As much as it can if left out", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="invoiceHold", in="query", description="1 to use no credit, and keep it for the final invoice", required="false", @OA\Schema(type="number")),
 *     @OA\Parameter(name="invoiceDue", in="query", description="When it is due, as YYYY-MM-DD", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="numbering", in="query", description="new, or revise: or same: and the number of an invoice", required="false", @OA\Schema(type="string")),
 *     @OA\Parameter(name="legacyOk", in="query", description="1 if invoices from before AnthroRMS kept what they bill can be left out of account", required="false", @OA\Schema(type="number")),
 * )
 */
