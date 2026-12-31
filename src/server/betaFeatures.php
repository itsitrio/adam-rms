<?php
/**
 * Which businesses can have each beta feature: see BetaFeatures. Saved by api/server/betaFeature.php.
 */
require_once __DIR__ . '/../common/headSecure.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Beta features", "BREADCRUMB" => false];

if (!$AUTH->serverPermissionCheck("CONFIG:SET")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['betas'] = BetaFeatures::serverSettings();
$DBLIB->where("instances_deleted", 0);
$DBLIB->orderBy("instances_name", "ASC");
$PAGEDATA['businesses'] = $DBLIB->get("instances", null, ["instances_id", "instances_name"]) ?: [];

echo $TWIG->render('server/betaFeatures.twig', $PAGEDATA);
