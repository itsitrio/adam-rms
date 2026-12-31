<?php
/**
 * The Quote Builder, in beta: a project's equipment, crew and quote on one screen, for those who have it (see
 * BetaFeatures). It works on the same records as the classic project page (index.php), which stays as it is.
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
//A type of project without any of these has nothing for it
$features = $PAGEDATA['project']['features'];
if (!$features['assets'] and !$features['finance'] and !$features['crew']) {
    header("Location: " . $classicUrl);
    exit;
}
BetaFeatures::used("quote-builder");
$PAGEDATA['classicUrl'] = $classicUrl;

//The lines, where the quote prints them
require_once __DIR__ . '/../common/libs/QuoteBuilder/quoteLens.php';
$PAGEDATA['quoteLens'] = quoteLens($PAGEDATA['project'], $PAGEDATA['FINANCIALS'], $classicUrl);

//The Crew lens
require_once __DIR__ . '/../common/libs/QuoteBuilder/crew.php';
$PAGEDATA['builderCrew'] = quoteBuilderCrew($PAGEDATA);

//The Gear lens
require_once __DIR__ . '/../common/libs/QuoteBuilder/gear.php';
$PAGEDATA['builderGear'] = quoteBuilderGear($PAGEDATA);

//The "Add equipment" panel
require_once __DIR__ . '/../common/libs/QuoteBuilder/addPanel.php';
$PAGEDATA['builderAdd'] = quoteBuilderAddPanel($PAGEDATA['project']);

//Whether the classic page has a Comments & History tab
$DBLIB->where("auditLog_deleted", 0);
$DBLIB->where("projects_id", $PAGEDATA['project']['projects_id']);
$DBLIB->where("auditLog_actionTable", "projects");
$PAGEDATA['hasHistory'] = $DBLIB->getValue("auditLog", "COUNT(*)") > 0;

$PAGEDATA['pageConfig'] = ["TITLE" => $PAGEDATA['project']['projects_name'], "BREADCRUMB" => false];
echo $TWIG->render('project/project_builder.twig', $PAGEDATA);
