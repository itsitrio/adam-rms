<?php
require_once __DIR__ . '/common/headSecure.php';
require_once __DIR__ . '/common/libs/bCMS/vendorBills.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Payables", "BREADCRUMB" => false];

if (!$AUTH->instancePermissionCheck("VENDOR_BILLS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['payables'] = vendorPayables();
$PAGEDATA['pay'] = vendorPayDialog();

echo $TWIG->render('payables.twig', $PAGEDATA);
