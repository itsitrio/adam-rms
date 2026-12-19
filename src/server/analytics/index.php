<?php
require_once __DIR__ . '/../../common/headSecure.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Analytics", "BREADCRUMB" => false];
if (!$AUTH->serverPermissionCheck("VIEW-ANALYTICS")) die($TWIG->render('404.twig', $PAGEDATA));

$bCMS->pruneAnalyticsEvents(); // Clear out a batch of events older than the retention period (this also happens now and then on ordinary requests)
//The analytics pages are in the server admin menu (see serverMenu()): this address opens the first of them
header("Location: " . $CONFIG['ROOTURL'] . "/server/analytics/pageViews.php");
