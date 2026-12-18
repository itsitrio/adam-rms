<?php
require_once __DIR__ . '/../../common/headSecure.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Analytics", "BREADCRUMB" => false];
if (!$AUTH->serverPermissionCheck("VIEW-ANALYTICS")) die($TWIG->render('404.twig', $PAGEDATA));

//The analytics pages are in the server admin menu (see serverMenu()): this address opens the first of them
header("Location: " . $CONFIG['ROOTURL'] . "/server/analytics/pageViews.php");
