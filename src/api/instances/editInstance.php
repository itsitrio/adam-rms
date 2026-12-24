<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/crewPricing.php';
require_once __DIR__ . '/../../common/libs/reports/vendorReport.php';

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT")) die("Sorry - you can't access this page");
$array = [];
if (!isset($_POST['formData'])) die("404");
foreach ($_POST['formData'] as $item) {
    if ($item['value'] == '') $item['value'] = null;
    $array[$item['name']] = $item['value'];
}

if (isset($array['instances_termsAndPayment'])) $array['instances_termsAndPayment'] = $bCMS->cleanString($array['instances_termsAndPayment']);
if (isset($array['instances_quoteTerms'])) $array['instances_quoteTerms'] = $bCMS->cleanString($array['instances_quoteTerms']);
if (array_key_exists('instances_config_massUnit', $array) and !in_array($array['instances_config_massUnit'], ["kg", "lb"], true)) unset($array['instances_config_massUnit']);
if (array_key_exists('instances_config_region', $array)) {
    //How the business writes dates, times and numbers (src/common/libs/Regions/regions.php)
    if (regionKey($array['instances_config_region']) === null) finish(false, ["code" => "PARAM-ERROR", "message" => "There's no region with that name"]);
    //A new region also moves documents that use one of the old region's formats onto the new region's
    if ($array['instances_config_region'] !== regionForBusiness()) {
        $documents = documentSettingsStored();
        if ($documents['dateFormat'] === "" or $documents['dateFormat'] === REGIONS[regionForBusiness()]['documentDate']) $documents['dateFormat'] = "";
        if ($documents['timeFormat'] === "" or $documents['timeFormat'] === REGIONS[regionForBusiness()]['documentTime']) $documents['timeFormat'] = "";
        $documentsUpdate = json_encode($documents);
    }
}
//A 12-hour or 24-hour clock chosen over the region's usual one; nothing (null) follows the region
if (array_key_exists('instances_config_clock', $array) and $array['instances_config_clock'] !== null) {
    if (clockKey($array['instances_config_clock']) === null) finish(false, ["code" => "PARAM-ERROR", "message" => "The clock must be 12 or 24, or empty to follow the region"]);
}
if (array_key_exists('instances_config_paymentDueDays', $array)) {
    //Days after a project ends that its payment is due
    if (!is_numeric($array['instances_config_paymentDueDays']) or intval($array['instances_config_paymentDueDays']) != $array['instances_config_paymentDueDays'] or $array['instances_config_paymentDueDays'] < 0 or $array['instances_config_paymentDueDays'] > 365) finish(false, ["code" => "PARAM-ERROR", "message" => "Payment terms must be a whole number of days between 0 and 365"]);
    $array['instances_config_paymentDueDays'] = intval($array['instances_config_paymentDueDays']);
}

if (array_key_exists('instances_config_financialYearStart', $array)) {
    //The month the business's financial year starts in
    if (!preg_match('/^\d+$/', (string) $array['instances_config_financialYearStart']) or intval($array['instances_config_financialYearStart']) < 1 or intval($array['instances_config_financialYearStart']) > 12) finish(false, ["code" => "PARAM-ERROR", "message" => "The financial year must start in a month from 1 to 12"]);
    $array['instances_config_financialYearStart'] = intval($array['instances_config_financialYearStart']);
}
if (array_key_exists('instances_config_depreciationMonths', $array)) {
    //How long assets are depreciated over, unless they have their own
    if (!preg_match('/^\d+$/', (string) $array['instances_config_depreciationMonths']) or intval($array['instances_config_depreciationMonths']) < 1 or intval($array['instances_config_depreciationMonths']) > 600) finish(false, ["code" => "PARAM-ERROR", "message" => "Depreciate assets over between 1 and 600 months"]);
    $array['instances_config_depreciationMonths'] = intval($array['instances_config_depreciationMonths']);
}
if (array_key_exists('instances_config_laborMarkupPercent', $array)) {
    //What new crew are marked up by, over what they cost - empty for no default
    $array['instances_config_laborMarkupPercent'] = crewDecimalParse($array['instances_config_laborMarkupPercent'], 10000);
    if ($array['instances_config_laborMarkupPercent'] === false) finish(false, ["code" => "PARAM-ERROR", "message" => "The labor markup must be a percentage between 0 and 10,000"]);
}
if (isset($array['instances_config_vendorReportName'])) {
    //What the report of who may need a 1099, or a form like it, is called - empty for the region's usual name
    $name = is_string($array['instances_config_vendorReportName']) ? trim($array['instances_config_vendorReportName']) : false;
    if ($name === false or mb_strlen($name) > VENDOR_REPORT_NAME_LENGTH) finish(false, ["code" => "PARAM-ERROR", "message" => "The report's name can be up to " . VENDOR_REPORT_NAME_LENGTH . " characters"]);
    $array['instances_config_vendorReportName'] = $name === "" ? null : $name;
}
if (array_key_exists('instances_config_vendorReportThreshold', $array)) {
    //The least someone was paid to be on it - empty for the usual amount
    $threshold = moneyInputParse($array['instances_config_vendorReportThreshold'], $AUTH->data['instance']['instances_config_currency']);
    if ($threshold === false or $threshold > VENDOR_REPORT_THRESHOLD_MAX) finish(false, ["code" => "PARAM-ERROR", "message" => "The least someone was paid to be on the report isn't an amount"]);
    $array['instances_config_vendorReportThreshold'] = $threshold;
}
if (array_key_exists('instances_config_vendorReportTypes', $array)) {
    //The types of purchase order that count
    $types = vendorReportTypes($array['instances_config_vendorReportTypes']);
    if (!$types) finish(false, ["code" => "PARAM-ERROR", "message" => "Choose at least one type of purchase order for the report to count"]);
    $array['instances_config_vendorReportTypes'] = implode(",", $types);
}
if (array_key_exists('instances_config_vendorReportYearStart', $array)) {
    //The month its years start in
    if (!is_string($array['instances_config_vendorReportYearStart']) or !preg_match('/^([1-9]|1[0-2])$/D', $array['instances_config_vendorReportYearStart'])) finish(false, ["code" => "PARAM-ERROR", "message" => "The report's year must start in a month from 1 to 12"]);
    $array['instances_config_vendorReportYearStart'] = intval($array['instances_config_vendorReportYearStart']);
}

$DBLIB->where("instances_id",$AUTH->data['instance']["instances_id"]);
$result = $DBLIB->update("instances", (isset($documentsUpdate) ? ["instances_config_documents" => $documentsUpdate] : []) + array_intersect_key( $array, array_flip( ["instances_config_massUnit","instances_config_region","instances_config_clock","instances_config_paymentDueDays","instances_config_financialYearStart","instances_config_depreciationMonths","instances_config_laborMarkupPercent","instances_config_vendorReportName","instances_config_vendorReportThreshold","instances_config_vendorReportTypes","instances_config_vendorReportYearStart","instances_name","instances_address","instances_phone","instances_email","instances_website","instances_weekStartDates","instances_logo","instances_emailHeader","instances_termsAndPayment", "instances_quoteTerms", "instances_cableColours"] ) ));
echo $DBLIB->getLastError();
if (!$result) finish(false, ["code" => "UPDATE-FAIL", "message"=> "Could not update instance"]);
else {
    $bCMS->auditLog("EDIT-INSTANCE", "instances", json_encode($array), $AUTH->data['users_userid'],null, $AUTH->data['instance']["instances_id"]);
    finish(true);
}

/** @OA\Post(
 *     path="/instances/editInstance.php", 
 *     summary="Edit Instance", 
 *     description="Edit an instance  
Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:EDIT
", 
 *     operationId="editInstance", 
 *     tags={"instances"}, 
 *     @OA\Response(
 *         response="200", 
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema( 
 *                 type="object", 
 *                 @OA\Property(
 *                     property="result", 
 *                     type="boolean", 
 *                     description="Whether the request was successful",
 *                 ),
 *                 @OA\Property(
 *                     property="response", 
 *                     type="array", 
 *                     description="A null Array",
 *                 ),
 *             ),
 *         ),
 *     ), 
 *     @OA\Response(
 *         response="default", 
 *         description="Error",
 *         @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema( 
 *                 type="object", 
 *                 @OA\Property(
 *                     property="result", 
 *                     type="boolean", 
 *                     description="Whether the request was successful",
 *                 ),
 *             ),
 *         ),
 *     ), 
 *     @OA\Parameter(
 *         name="formData",
 *         in="query",
 *         description="The instance data",
 *         required="true", 
 *         @OA\Schema(
 *             type="object", 
 *             @OA\Property(
 *                 property="instances_name", 
 *                 type="string", 
 *                 description="The instance name",
 *             ),
 *             @OA\Property(
 *                 property="instances_config_region", 
 *                 type="string", 
 *                 description="The region the business writes dates, times and numbers in: US, CA, GB, IE, AU, NZ, DE, FR, NL or ISO",
 *             ),
 *             @OA\Property(
 *                 property="instances_config_clock", 
 *                 type="string", 
 *                 description="The clock the business writes times on: 12 or 24, or empty for its region's usual one",
 *             ),
 *             @OA\Property(
 *                 property="instances_config_vendorReportName", 
 *                 type="string", 
 *                 description="What the report of who may need a 1099, or a form like it, is called, or empty for the region's usual name",
 *             ),
 *             @OA\Property(
 *                 property="instances_config_vendorReportThreshold", 
 *                 type="string", 
 *                 description="The least someone was paid in a year to be on that report, or empty for 600",
 *             ),
 *             @OA\Property(
 *                 property="instances_config_vendorReportTypes", 
 *                 type="string", 
 *                 description="The types of purchase order that report counts, separated by commas: labor, service, subrental, goods",
 *             ),
 *             @OA\Property(
 *                 property="instances_config_vendorReportYearStart", 
 *                 type="number", 
 *                 description="The month that report's years start in, from 1 to 12",
 *             ),
 *             @OA\Property(
 *                 property="instances_address", 
 *                 type="string", 
 *                 description="The instance address",
 *             ),
 *             @OA\Property(
 *                 property="instances_phone", 
 *                 type="string", 
 *                 description="The instance phone number",
 *             ),
 *             @OA\Property(
 *                 property="instances_email", 
 *                 type="string", 
 *                 description="The instance email",
 *             ),
 *             @OA\Property(
 *                 property="instances_website", 
 *                 type="string", 
 *                 description="The instance website",
 *             ),
 *             @OA\Property(
 *                 property="instances_weekStartDates", 
 *                 type="string", 
 *                 description="When the Instance's calendar start dates are",
 *             ),
 *             @OA\Property(
 *                 property="instances_logo", 
 *                 type="number", 
 *                 description="The file id for the instance logo",
 *             ),
 *             @OA\Property(
 *                 property="instances_emailHeader", 
 *                 type="number", 
 *                 description="The file id for the instance email header image",
 *             ),
 *             @OA\Property(
 *                 property="instances_termsAndPayment", 
 *                 type="string", 
 *                 description="undefined",
 *             ),
 *             @OA\Property(
 *                 property="instances_quoteTerms", 
 *                 type="string", 
 *                 description="undefined",
 *             ),
 *             @OA\Property(
 *                 property="instances_cableColours", 
 *                 type="json", 
 *                 description="undefined",
 *             ),
 *             @OA\Property(
 *                 property="instances_publicConfig", 
 *                 type="json", 
 *                 description="undefined",
 *             ),
 *             @OA\Property(
 *                 property="instances_trustedDomains", 
 *                 type="json", 
 *                 description="undefined",
 *             ),
 *         ),
 *     ), 
 * )
 */