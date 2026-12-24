<?php
require_once __DIR__ . '/../../common/headSecure.php';
require_once __DIR__ . '/../../common/libs/reports/vendorReport.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Finance", "BREADCRUMB" => false];

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$settings = vendorReportSettings();
$currency = new \Money\Currency($AUTH->data['instance']['instances_config_currency']);
$decimal = fn($amount) => (new \Money\Formatter\DecimalMoneyFormatter(new \Money\Currencies\ISOCurrencies()))->format(new \Money\Money($amount, $currency));
$PAGEDATA['vendorReport'] = $settings + [
    "thresholdSet" => $AUTH->data['instance']['instances_config_vendorReportThreshold'] === null ? "" : $decimal($settings['threshold']),
    "thresholdDefault" => $decimal($settings['defaultThreshold']),
    "typeNames" => ["labor" => "Labor", "service" => "Services", "subrental" => subrentalLabel("Subrentals"), "goods" => "Goods"],
];

echo $TWIG->render('instances/configuration/instances_configuration_finance.twig', $PAGEDATA);
?>
