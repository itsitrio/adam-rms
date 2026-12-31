<?php
use Money\Currency;
use Money\Money;
use Money\Currencies\ISOCurrencies;
use Money\Formatter\IntlMoneyFormatter;
use Money\Formatter\DecimalMoneyFormatter;

require_once __DIR__ . '/BetaFeatures/BetaFeatures.php';

$TWIG->addFilter(new \Twig\TwigFilter('timeago', function ($datetime) {
    $time = time() - strtotime($datetime);
    $units = array (
        31536000 => 'year',
        2592000 => 'month',
        604800 => 'week',
        86400 => 'day',
        3600 => 'hour',
        60 => 'minute',
        1 => 'second'
    );
    foreach ($units as $unit => $val) {
        if ($time < $unit) continue;
        $numberOfUnits = floor($time / $unit);
        return ($val == 'second')? 'a few seconds ago' :
            (($numberOfUnits>1) ? $numberOfUnits : 'a')
            .' '.$val.(($numberOfUnits>1) ? 's' : '').' ago';
    }
}));
$TWIG->addFilter(new \Twig\TwigFilter('formatsize', function ($var) {
    global $bCMS;
    return $bCMS->formatSize($var);
}));
$TWIG->addFilter(new \Twig\TwigFilter('cleanString', function ($var) {
    global $bCMS;
    return $bCMS->cleanString($var);
}));
$TWIG->addFilter(new \Twig\TwigFilter('serverPermissions', function ($permissionid) {
    global $AUTH;
    if (!$AUTH->login) return false;
    else return $AUTH->serverPermissionCheck($permissionid);
}));
$TWIG->addFilter(new \Twig\TwigFilter('instancePermissions', function ($permissionid) {
    global $AUTH;
    if (!$AUTH->login) return false;
    else return $AUTH->instancePermissionCheck($permissionid);
}));
$TWIG->addFilter(new \Twig\TwigFilter('modifyGet', function ($array) {
    global $bCMS;
    return http_build_query(($bCMS->modifyGet($array)));
}));
$TWIG->addFilter(new \Twig\TwigFilter('randomString', function ($characters) {
    global $bCMS;
    return $bCMS->randomString($characters);
}));
$TWIG->addFilter(new \Twig\TwigFilter('s3URL', function ($fileid, $size = null) {
    global $CONFIG;
    $url = $CONFIG['ROOTURL'] . "/api/file/index.php?r&f=" . $fileid;
    if ($size !== null) $url .= "&s=" . rawurlencode((string)$size);
    return $url;
}));
$TWIG->addFilter(new \Twig\TwigFilter('jsonDecode', function ($raw) {
    if ($raw == null) return [];
    $data = json_decode($raw,true);
    return $data;
}));
$TWIG->addFilter(new \Twig\TwigFilter('cableColourParse', function ($raw,$length = 1,$text = false) {
    if ($raw == null) return "";
    $data = json_decode($raw,true);
    if (isset($data[$length])) return $data[$length][($text ? "text":"background")];
    else {
        $closest = null;
        foreach ($data as $key=>$item) {
            if ($closest === null || abs($length - $closest) > abs($key - $length)) {
                $closest = $key;
            }
        }
        if ($closest != null) return $data[$closest][($text ? "text":"background")];
        else return ($text ? "white":"black");
    }
}));
$TWIG->addFilter(new \Twig\TwigFilter('fontAwesomeFile', function ($extension) {
    switch (strtolower($extension)) {
        case "gif":
            return 'fa-file-image';
            break;

        case "jpeg":
            return 'fa-file-image';
            break;

        case "jpg":
            return 'fa-file-image';
            break;

        case "png":
            return 'fa-file-image';
            break;

        case "pdf":
            return 'fa-file-pdf';
            break;

        case "doc":
            return 'fa-file-word';
            break;

        case "docx":
            return 'fa-file-word';
            break;

        case "ppt":
            return 'fa-file-powerpoint';
            break;

        case "pptx":
            return 'fa-file-powerpoint';
            break;

        case "xls":
            return 'fa-file-excel';
            break;

        case "xlsx":
            return 'fa-file-excel';
            break;

        case "csv":
            return 'fa-file-csv';
            break;

        case "aac":
            return 'fa-file-audio';
            break;

        case "mp3":
            return 'fa-file-audio';
            break;

        case "ogg":
            return 'fa-file-audio';
            break;

        case "avi":
            return 'fa-file-video';
            break;

        case "flv":
            return 'fa-file-video';
            break;

        case "mkv":
            return 'fa-file-video';
            break;

        case "mp4":
            return 'fa-file-video';
            break;

        case "gz":
            return 'fa-file-archive';
            break;

        case "zip":
            return 'fa-file-archive';
            break;

        case "css":
            return 'fa-file-code';
            break;

        case "html":
            return 'fa-file-code';
            break;

        case "js":
            return 'fa-file-code';
            break;

        case "txt":
            return 'fa-file-alt';
            break;
        default:
            return 'fa-file';
            break;

    }
}));

$TWIG->addFilter(new \Twig\TwigFilter('aTag', function ($id) {
    global $bCMS;
    return $bCMS->aTag($id);
}));
$TWIG->addFilter(new \Twig\TwigFilter('md5', function ($id) {
    return md5($id);
}));


$TWIG->addFilter(new \Twig\TwigFilter('money', function ($variable,$currency = false) {
    global $AUTH;
    if (!is_object($variable)) $variable = new Money($variable, new Currency(($currency ?: $AUTH->data['instance']['instances_config_currency'])));
    $currencies = new ISOCurrencies();
    $numberFormatter = new NumberFormatter(moneyLocale($variable->getCurrency()->getCode()), NumberFormatter::CURRENCY);
    $moneyFormatter = new IntlMoneyFormatter($numberFormatter, $currencies);
    return $moneyFormatter->format($variable);
}));
//A difference in minor units, with its sign: +£10.00
$TWIG->addFilter(new \Twig\TwigFilter('moneyChange', function ($amount) {
    return moneyChange((int) $amount);
}));
$TWIG->addFilter(new \Twig\TwigFilter('moneyDecimal', function ($variable,$currency = false) {
    global $AUTH;
    if ($variable === null) return null;
    if (!is_object($variable)) $variable = new Money($variable, new Currency(($currency ?: $AUTH->data['instance']['instances_config_currency'])));
    $currencies = new ISOCurrencies();
    $moneyFormatter = new DecimalMoneyFormatter($currencies);
    return $moneyFormatter->format($variable);
}));
$TWIG->addFilter(new \Twig\TwigFilter('moneyPositive', function ($variable) {
    //TO BE USED WITH CAUTION - ONLY NORMALLY FOR CHECKING GREATER THAN 0
    if (!is_object($variable)) return ($variable > 0);
    return $variable->isPositive(); //False when 0
}));
$TWIG->addFunction(new \Twig\TwigFunction('moneySymbol', function ($currency = false) {
    global $AUTH;
    $currencyCode = $currency ?: $AUTH->data['instance']['instances_config_currency'];
    $numberFormatter = new NumberFormatter(moneyLocale($currencyCode) . "@currency=$currencyCode", NumberFormatter::CURRENCY);
    $symbol = $numberFormatter->getSymbol(NumberFormatter::CURRENCY_SYMBOL);
    return $symbol;
}));
$TWIG->addFilter(new \Twig\TwigFilter('mass', function ($variable) {
    return formatMass($variable);
}));
$TWIG->addFilter(new \Twig\TwigFilter('massValue', function ($variable) {
    return massValue($variable);
}));
// A decimal from the database ("7.500") without the zeros it doesn't need, as the business's region writes it: 7.5
$TWIG->addFilter(new \Twig\TwigFilter('quantity', function ($value) {
    if ($value === null or $value === "") return "";
    return str_replace(".", REGIONS[regionForBusiness()]['decimal'], (string) round(floatval($value), 3));
}));
// Dates as the viewer's region writes them (their own choice, or their business's): {{ value|localDate('datetime') }}. Styles are REGION_DATE_STYLES
$TWIG->addFilter(new \Twig\TwigFilter('localDate', function ($value, $style = "date") {
    return regionDate($value, $style);
}));
// Dates as the business's region writes them, whatever the viewer has chosen: for documents, emails and public pages
$TWIG->addFilter(new \Twig\TwigFilter('businessDate', function ($value, $style = "date") {
    return regionDate($value, $style, regionForBusiness(), clockForBusiness());
}));
// How the browser uploads a file of this kind (an s3files_meta_type) to the current business: see FileStorage::uploadRoute
$TWIG->addFunction(new \Twig\TwigFunction('fileUploadRoute', function ($kind = null) {
    global $AUTH;
    return FileStorage::uploadRoute($kind, (isset($AUTH) and $AUTH->login and $AUTH->data['instance']) ? $AUTH->data['instance']['instances_id'] : null);
}));
// The sizes in bytes of the largest file a browser sends in one request ("single"), and of the largest it can send through this server at all ("total"): see PartUpload
$TWIG->addFunction(new \Twig\TwigFunction('fileUploadLimits', function () {
    return ["single" => PartUpload::singleBytes(), "total" => PartUpload::maxBytes()];
}));
$TWIG->addFunction(new \Twig\TwigFunction('regionChoices', function () {
    return regionChoices();
}));
$TWIG->addFunction(new \Twig\TwigFunction('regionForBusiness', function () {
    return regionForBusiness();
}));
// The 12-hour and 24-hour clocks to choose from, with an example in a region (the business's when not given)
$TWIG->addFunction(new \Twig\TwigFunction('clockChoices', function ($region = null) {
    return clockChoices(regionKey($region) ?? regionForBusiness());
}));
// The clock the business chose over its region's ("12" or "24"), or null
$TWIG->addFunction(new \Twig\TwigFunction('clockForBusiness', function () {
    return clockForBusiness();
}));
// The date and time formats documents use when the business's document settings follow its region
$TWIG->addFunction(new \Twig\TwigFunction('regionDocumentFormats', function () {
    $region = regionSettingsForBusiness();
    return ["date" => $region['documentDate'], "time" => $region['documentTime']];
}));
$TWIG->addFunction(new \Twig\TwigFunction('regionForJs', function () {
    return regionForJs();
}));
$TWIG->addFunction(new \Twig\TwigFunction('massUnit', function () {
    return massUnit();
}));
$TWIG->addFunction(new \Twig\TwigFunction('documentName', function ($type, $fallback) {
    return documentName($type, $fallback);
}));
$TWIG->addFunction(new \Twig\TwigFunction('subrentalLabel', function ($default = "Subrental", $settings = null) {
    return subrentalLabel($default, $settings);
}));
$TWIG->addFunction(new \Twig\TwigFunction('documentParties', function ($project = null, $type = null, $settings = null) {
    if ($project === null) return DOCUMENT_PARTIES; //the parties a document can print, for the settings page
    return documentParties($project, $type, $settings);
}));
$TWIG->addFunction(new \Twig\TwigFunction('documentPartyBoxes', function ($project, $type, $settings, $showVenue, $mailPaymentsTo = null) {
    return documentPartyBoxes($project, $type, $settings, $showVenue, $mailPaymentsTo);
}));
$TWIG->addFunction(new \Twig\TwigFunction('documentReference', function ($settings, $type, $projectId, $version, $document = null) {
    return documentReference($settings, $type, $projectId, $version, $document);
}));
$TWIG->addFunction(new \Twig\TwigFunction('documentLayouts', function () {
    return DOCUMENT_LAYOUTS;
}));
$TWIG->addFunction(new \Twig\TwigFunction('documentSettings', function () {
    return documentSettings();
}));
$TWIG->addFunction(new \Twig\TwigFunction('documentSettingsStored', function () {
    return documentSettingsStored();
}));
$TWIG->addFunction(new \Twig\TwigFunction('documentDateFormats', function () {
    return DOCUMENT_DATE_FORMATS;
}));
$TWIG->addFunction(new \Twig\TwigFunction('documentTimeFormats', function () {
    return DOCUMENT_TIME_FORMATS;
}));
$TWIG->addFunction(new \Twig\TwigFunction('documentLabels', function () {
    return DOCUMENT_LABELS;
}));
//What an invoice for a project is stamped with to show where its payment is up to, or null - see invoicePaymentStamp()
$TWIG->addFunction(new \Twig\TwigFunction('invoicePaymentStamp', function ($project, $financials) {
    global $AUTH;
    return invoicePaymentStamp($project, $financials, projectPaymentDueDate($project, $AUTH->data['instance']['instances_config_paymentDueDays']));
}));
$TWIG->addFunction(new \Twig\TwigFunction('documentUserDefaults', function () {
    return documentUserDefaults();
}));
//The business settings sections this user may open, by group - see settingsMenu()
$TWIG->addFunction(new \Twig\TwigFunction('settingsMenu', function () {
    return settingsMenu();
}));
//The server admin sections this user may open, by group - see serverMenu()
$TWIG->addFunction(new \Twig\TwigFunction('serverMenu', function () {
    return serverMenu();
}));
//The sidebar as this user has arranged it (or their business has), with only what they may open - see sidebarLayout
$TWIG->addFunction(new \Twig\TwigFunction('sidebarMenu', function ($projects = [], $cmsPages = []) {
    return sidebarLayout::forUser(is_array($projects) ? $projects : [], is_array($cmsPages) ? count($cmsPages) : 0);
}));
//A beta feature, if the current user is offered it: whether they are using it, can switch back and are to be invited to try it - see BetaFeatures
$TWIG->addFunction(new \Twig\TwigFunction('betaFeature', function ($id) {
    return BetaFeatures::forTemplates($id);
}));
//Every one they are offered
$TWIG->addFunction(new \Twig\TwigFunction('betaFeatures', function () {
    return array_values(array_filter(array_map([BetaFeatures::class, "forTemplates"], array_keys(BetaFeatures::all()))));
}));
//The business's addresses besides its main one - see businessAddresses()
$TWIG->addFunction(new \Twig\TwigFunction('businessAddresses', function () {
    return businessAddresses();
}));
//The address to link a website someone has typed in to, or null if it isn't one and should be shown as plain text. A
//bare domain (example.com/shop) gets https://
$TWIG->addFilter(new \Twig\TwigFilter('websiteURL', function ($website) {
    $website = trim((string) $website);
    if (preg_match('#^https?://[^\s/]#i', $website)) return $website;
    if (preg_match('~^[\p{L}\p{N}-]+(\.[\p{L}\p{N}-]+)*\.\p{L}[\p{L}\p{N}-]+(:\d+)?([/?#]\S*)?$~u', $website)) return "https://" . $website;
    return null;
}));
//A string as a JavaScript string literal, quotes included, that reads the same in the page's source
$TWIG->addFilter(new \Twig\TwigFilter('jsString', function ($string) {
    return json_encode((string) $string, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);
}, ['is_safe' => ['html', 'js']]));
$TWIG->addFilter(new \Twig\TwigFilter('nbsp', function ($string) {
    return str_replace(" ","&nbsp;", $string);
}, [
    'pre_escape' => 'html',
    'is_safe' => ['html'],
]));
// The in-app help (libs/Help/Help.php): the address of the help for the page being shown, or of a given help page
$TWIG->addFunction(new \Twig\TwigFunction('helpForThisPage', function () {
    return Help::urlForAppPage(Help::currentAppPath());
}));
$TWIG->addFunction(new \Twig\TwigFunction('helpUrl', function ($page, $anchor = null) {
    return Help::url((string) $page, $anchor === null ? null : (string) $anchor);
}));
//The theme a user has chosen and what's shown for it, and every theme they can choose - see libs/Themes/themes.php
$TWIG->addFunction(new \Twig\TwigFunction('themeForUser', function ($user) {
    return themeForUser(is_array($user) ? $user : null);
}));
$TWIG->addFunction(new \Twig\TwigFunction('themeChoices', function () {
    return themeChoices();
}));
$TWIG->addFunction(new \Twig\TwigFunction('themeColours', function () {
    return themeColours();
}));
// The themes and the "Match my device" choices, for the page's own scripts
$TWIG->addFunction(new \Twig\TwigFunction('themeList', function () {
    return ["themes" => THEMES, "devices" => THEME_DEVICES];
}));
// White-label branding - see libs/Branding/branding.php. brandingImage() is a full address, or null if there's no image
$TWIG->addFunction(new \Twig\TwigFunction('brandingImage', function ($key) {
    return brandingImage($key);
}));
$TWIG->addFunction(new \Twig\TwigFunction('brandingIsCustom', function ($key) {
    return brandingIsCustom($key);
}));
$TWIG->addFunction(new \Twig\TwigFunction('branding', function ($key) {
    return brandingSetting($key);
}));
$TWIG->addFunction(new \Twig\TwigFunction('brandingLoginLayout', function () {
    return brandingLoginLayout();
}));
