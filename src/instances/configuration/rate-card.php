<?php
require_once __DIR__ . '/../../common/headSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/crewPricing.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Rate card", "BREADCRUMB" => false];

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

//What crew cost is only for people who can see the payments ledger
$PAGEDATA['seeCost'] = $AUTH->instancePermissionCheck("FINANCE:PAYMENTS_LEDGER:VIEW");
$PAGEDATA['crewRates'] = array_map(function ($rate) use ($PAGEDATA) {
    $rate = crewRateHideCost($rate, $PAGEDATA['seeCost']);
    $rate['overtimeForm'] = $rate['crewRates_overtime'] === null ? "" : ($rate['crewRates_overtime'] ? crewRulesForForm($rate['crewRates_overtime'], $PAGEDATA['seeCost']) : "none");
    return $rate;
}, crewRateCard());
$PAGEDATA['overtime'] = crewRulesForForm(crewRulesDecode($AUTH->data['instance']['instances_config_overtime']), $PAGEDATA['seeCost']);

echo $TWIG->render('instances/configuration/instances_configuration_rate_card.twig', $PAGEDATA);
?>
