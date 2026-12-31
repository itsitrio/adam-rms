<?php
/**
 * The Quote Builder's "Print or send": one document at a time (?type=), with every option classic's dialogs have for it
 * and a preview. builderPdf.php makes the document. The options start as classic's do, and share its saved defaults
 */
require_once __DIR__ . '/../common/headSecure.php';
if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW") or !isset($_GET['id']) or !is_string($_GET['id'])) die($TWIG->render('404.twig', $PAGEDATA));
$classicUrl = $CONFIG['ROOTURL'] . "/project/?id=" . intval($_GET['id']);
if (!BetaFeatures::enabledFor("quote-builder")) {
    header("Location: " . $classicUrl);
    exit;
}
$PAGEDATA['USE_TWIG_404'] = true;
require_once __DIR__ . '/../api/projects/data.php'; //Only finds the business's own projects, as for the classic page
require_once __DIR__ . '/../common/libs/QuoteBuilder/documents.php';
$PAGEDATA['classicUrl'] = $classicUrl;
$project = $PAGEDATA['project'];
$children = ($project['features']['subprojects'] and count($project['subProjects']) > 0) ? subProjectsWithFinancials($project['subProjects']) : [];

//The quotes there are, for the number and for change orders. Null for someone who can't see them, who can still make one
$PAGEDATA['contract'] = $AUTH->instancePermissionCheck("PROJECTS:QUOTES:VIEW") ? projectContractForPage($project, $PAGEDATA['FINANCIALS'], $children) : null;

//The documents this type of project has, for those who can make them: as on the classic page
$types = [];
foreach (["quote" => "Quote", "invoice" => "Invoice", "deliveryNote" => "Delivery Note", "changeOrder" => "Change Order", "callSheet" => "Call Sheet"] as $type => $name) {
    if (projectTypeDocumentProblem($project['features'], $type) !== null) continue;
    if ($type == "changeOrder" and (!$PAGEDATA['contract'] or !$PAGEDATA['contract']['canChange'])) continue;
    if ($type == "callSheet" and !$AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:VIEW")) continue;
    $types[$type] = documentName($type, $name);
}
if (!$types) {
    header("Location: " . $CONFIG['ROOTURL'] . "/project/builder.php?id=" . $project['projects_id']);
    exit;
}
$PAGEDATA['documentTypes'] = $types;
$PAGEDATA['type'] = $type = (isset($_GET['type']) and is_string($_GET['type']) and isset($types[$_GET['type']])) ? $_GET['type'] : array_key_first($types);

if ($type == "invoice") $PAGEDATA['projectInvoices'] = projectInvoicesForPage($project, $PAGEDATA['FINANCIALS'], $children);
if ($type == "callSheet") {
    require_once __DIR__ . '/../common/libs/Documents/callSheet.php';
    $PAGEDATA['callSheetDays'] = array_map("strval", array_keys(callSheetDays($project['crewAssignments'])));
}
//Options for groups, if the project has any and the document lists its equipment under headings
$PAGEDATA['groups'] = ($project['features']['assets'] and in_array($type, ["quote", "invoice", "deliveryNote"], true)) ? quoteDocumentGroups((int) $project['projects_id']) : [];
$PAGEDATA['canPrintOneGroup'] = in_array($type, QUOTE_BUILDER_ONE_GROUP_TYPES, true);

$PAGEDATA['pageConfig'] = ["TITLE" => "Print or send - " . $project['projects_name'], "BREADCRUMB" => false];
echo $TWIG->render('project/project_builderPrint.twig', $PAGEDATA);
