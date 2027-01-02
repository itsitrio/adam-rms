<?php
/**
 * A document made in the Quote Builder: the page classic makes it with, drawn with the builder's own templates
 * (project/twigIncludes/quoteBuilder/documents/). It takes the same options and gives out the same numbers, and also
 *   groupSummary, groupSubtotals, sectionSubtotals, groupPageBreaks   for a project with groups (see quoteDocumentGrouped())
 *   group                                                             the id of the only group to print
 */
require_once __DIR__ . '/../common/headSecure.php';
if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW") or !isset($_GET['id']) or !is_string($_GET['id']) or !ctype_digit($_GET['id'])) die($TWIG->render('404.twig', $PAGEDATA));
if (!BetaFeatures::enabledFor("quote-builder")) {
    header("Location: " . $CONFIG['ROOTURL'] . "/project/?id=" . intval($_GET['id']));
    exit;
}
require_once __DIR__ . '/../common/libs/QuoteBuilder/documents.php';
$_POST = []; //What the document settings page previews with, which is on the classic page
if (!isset($_GET['type']) or !is_string($_GET['type'])) $_GET['type'] = "invoice";

$onlyGroup = 0;
if (!empty($_GET['group'])) {
    $cantPrint = function ($message) use ($TWIG) { die($TWIG->render('project/pdfProblem.twig', ["message" => $message])); };
    $DBLIB->where("projects_id", $_GET['id']);
    $DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects_deleted", 0);
    if (!$DBLIB->getOne("projects", ["projects_id"])) die($TWIG->render('404.twig', $PAGEDATA));
    foreach (quoteDocumentGroups((int) $_GET['id']) as $group) if ((string) $group['id'] === $_GET['group']) $onlyGroup = (int) $group['id'];
    if ($onlyGroup === 0) $cantPrint("That group isn't on this project");
    if (!in_array($_GET['type'], QUOTE_BUILDER_ONE_GROUP_TYPES, true)) $cantPrint("Only a quote or delivery note can print one group");
    //A quote's number stands for all of it: it is what the client accepts, and what change orders are worked out from
    if ($_GET['type'] == "quote" and empty($_GET['draft']) and !isset($_GET['preview'])) $cantPrint("One group of a quote can only be a draft printout, as a quote's number is for the whole project");
    if ($_GET['type'] == "quote") $_GET['draft'] = "true";
    $_GET['assets'] = "on";
}

$TWIG = new quoteBuilderDocumentTwig($TWIG, $onlyGroup);
require __DIR__ . '/projectInvoice.php';
