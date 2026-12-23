<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/reports/accounting.php';
//The accounting export: choosing what to export, and with ?format=csv the file

$kinds = accountingKinds();
if (!$AUTH->instancePermissionCheck("FINANCE:REPORTS:VIEW") or count($kinds) == 0) die($TWIG->render('404.twig', $PAGEDATA));

$ctx = new ReportContext($AUTH->data['instance']);
$PAGEDATA['form'] = reportReadParams($ctx, ["params" => ["period"], "defaultPeriod" => "last-month"], $_GET);
$kind = (isset($_GET['kind']) and is_string($_GET['kind']) and isset($kinds[$_GET['kind']])) ? $_GET['kind'] : "";

if (($_GET['format'] ?? "") === "csv") {
    $bCMS->auditLog("VIEW-REPORT", "reports", "accounting csv " . ($kind ?: "all") . " " . $ctx->start . " to " . $ctx->end, $AUTH->data['users_userid']);
    $rows = accountingRows($ctx, $kind !== "" ? [$kind] : array_keys($kinds));
    $write = csvStart("accounting-" . ($kind !== "" ? strtolower(preg_replace('/([A-Z])/', '-$1', $kind)) . "-" : "") . $ctx->start . "-to-" . $ctx->end, $out);
    $write(ACCOUNTING_COLUMNS);
    foreach ($rows as $row) $write($row);
    fclose($out);
    exit;
}

$PAGEDATA['kinds'] = $kinds;
$PAGEDATA['kind'] = $kind;
$PAGEDATA['codes'] = array_filter(documentSettingsStored()['accountCodes'], fn($code) => $code !== "");
$PAGEDATA['pageConfig'] = ["TITLE" => "Accounting export", "BREADCRUMB" => false];
echo $TWIG->render('reports/reports_accounting.twig', $PAGEDATA);
