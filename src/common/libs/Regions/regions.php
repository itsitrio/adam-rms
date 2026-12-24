<?php
/**
 * Regional formats: how dates, times and plain numbers are written, which day a week starts on, and the mass unit a
 * new business starts with.
 *
 * A business picks a region (instances_config_region) and each user can pick their own for their own screens
 * (users_region, NULL to follow the business). Documents, emails and public pages always use the business's
 * region. Keys are saved in the database, so a key must keep meaning the same formats once released.
 *
 * Each region gives PHP date() formats: "date", "dayMonth" (no year), "time", "timeSeconds" and "longDayMonth"
 * (weekday and day in full), "weekday" (put before a date, such as "D " or "D, "), and the document formats
 * ("documentDate", "documentTime", from DOCUMENT_DATE_FORMATS and DOCUMENT_TIME_FORMATS) that documents use unless
 * the business picks others on its document settings page. Only these letters are used, so they can be turned into
 * moment.js formats for the date pickers: d j D l F M m n Y y H G h g i s a A and the separators . , / - : and space.
 *
 * A business can also choose a 12-hour or 24-hour clock (instances_config_clock), whatever its region usually uses,
 * and so can each user for their own screens (users_clock); NULL in either follows the region.
 *
 * GB is the formats the app always used, so a business upgraded from a version without regions sees no change.
 */
const REGIONS = [
    "US" => ["name" => "United States", "date" => "M j, Y", "dayMonth" => "M j", "longDayMonth" => "l, F j", "weekday" => "D, ", "time" => "g:i A", "timeSeconds" => "g:i:s A", "documentDate" => "M j, Y", "documentTime" => "g:i A", "weekStart" => 0, "decimal" => ".", "thousands" => ",", "massUnit" => "lb"],
    "CA" => ["name" => "Canada", "date" => "M j, Y", "dayMonth" => "M j", "longDayMonth" => "l, F j", "weekday" => "D, ", "time" => "g:i A", "timeSeconds" => "g:i:s A", "documentDate" => "M j, Y", "documentTime" => "g:i A", "weekStart" => 0, "decimal" => ".", "thousands" => ",", "massUnit" => "kg"],
    "GB" => ["name" => "United Kingdom", "date" => "d M Y", "dayMonth" => "j M", "longDayMonth" => "l j F", "weekday" => "D ", "time" => "h:ia", "timeSeconds" => "h:i:sa", "documentDate" => "j M Y", "documentTime" => "h:ia", "weekStart" => 1, "decimal" => ".", "thousands" => ",", "massUnit" => "kg"],
    "IE" => ["name" => "Ireland", "date" => "j M Y", "dayMonth" => "j M", "longDayMonth" => "l j F", "weekday" => "D ", "time" => "H:i", "timeSeconds" => "H:i:s", "documentDate" => "j M Y", "documentTime" => "H:i", "weekStart" => 1, "decimal" => ".", "thousands" => ",", "massUnit" => "kg"],
    "AU" => ["name" => "Australia", "date" => "j M Y", "dayMonth" => "j M", "longDayMonth" => "l j F", "weekday" => "D ", "time" => "g:i A", "timeSeconds" => "g:i:s A", "documentDate" => "j M Y", "documentTime" => "g:i A", "weekStart" => 1, "decimal" => ".", "thousands" => ",", "massUnit" => "kg"],
    "NZ" => ["name" => "New Zealand", "date" => "j M Y", "dayMonth" => "j M", "longDayMonth" => "l j F", "weekday" => "D ", "time" => "g:i A", "timeSeconds" => "g:i:s A", "documentDate" => "j M Y", "documentTime" => "g:i A", "weekStart" => 1, "decimal" => ".", "thousands" => ",", "massUnit" => "kg"],
    "DE" => ["name" => "Germany", "date" => "d.m.Y", "dayMonth" => "d.m.", "longDayMonth" => "l j F", "weekday" => "D ", "time" => "H:i", "timeSeconds" => "H:i:s", "documentDate" => "d.m.Y", "documentTime" => "H:i", "weekStart" => 1, "decimal" => ",", "thousands" => ".", "massUnit" => "kg"],
    "FR" => ["name" => "France", "date" => "d/m/Y", "dayMonth" => "d/m", "longDayMonth" => "l j F", "weekday" => "D ", "time" => "H:i", "timeSeconds" => "H:i:s", "documentDate" => "d/m/Y", "documentTime" => "H:i", "weekStart" => 1, "decimal" => ",", "thousands" => "\u{00A0}", "massUnit" => "kg"],
    "NL" => ["name" => "Netherlands", "date" => "d-m-Y", "dayMonth" => "d-m", "longDayMonth" => "l j F", "weekday" => "D ", "time" => "H:i", "timeSeconds" => "H:i:s", "documentDate" => "d-m-Y", "documentTime" => "H:i", "weekStart" => 1, "decimal" => ",", "thousands" => ".", "massUnit" => "kg"],
    "ISO" => ["name" => "International (ISO 8601)", "date" => "Y-m-d", "dayMonth" => "m-d", "longDayMonth" => "l j F", "weekday" => "D ", "time" => "H:i", "timeSeconds" => "H:i:s", "documentDate" => "Y-m-d", "documentTime" => "H:i", "weekStart" => 1, "decimal" => ".", "thousands" => ",", "massUnit" => "kg"],
];
const REGION_DEFAULT = "GB";
// The region a new business starts in, from its currency (any other currency starts in REGION_DEFAULT)
const REGION_FROM_CURRENCY = ["USD" => "US", "CAD" => "CA", "AUD" => "AU", "NZD" => "NZ"];
// The clocks a business or a person can choose over their region's usual one, and how each writes a time when the
// region doesn't already use that clock (a region that does keeps its own way of writing it)
const REGION_CLOCKS = ["12" => ["name" => "12-hour", "time" => "g:i A", "timeSeconds" => "g:i:s A"], "24" => ["name" => "24-hour", "time" => "H:i", "timeSeconds" => "H:i:s"]];
// The ways a date can be written (localDate's style), from a region's formats
const REGION_DATE_STYLES = ["date", "time", "datetime", "datetimeSeconds", "timeSeconds", "dayMonth", "weekdayDate", "weekdayDayMonth", "weekdayDayMonthTime", "longDayMonth"];

/**
 * A region's key if it is one, otherwise null
 */
function regionKey($key): ?string
{
    return (is_string($key) and isset(REGIONS[$key])) ? $key : null;
}

/**
 * The region of a business (an instances row; the current business when not given)
 */
function regionForBusiness($instance = null): string
{
    global $AUTH;
    // A public page (public/embed) names the business it is for, whoever is signed in
    if ($instance === null and isset($GLOBALS['REGION_PUBLIC_BUSINESS'])) $instance = $GLOBALS['REGION_PUBLIC_BUSINESS'];
    if ($instance === null and isset($AUTH) and $AUTH->login and $AUTH->data['instance']) $instance = $AUTH->data['instance'];
    if (is_array($instance)) return regionKey($instance['instances_config_region'] ?? null) ?? REGION_DEFAULT;
    return REGION_DEFAULT;
}

/**
 * The region the signed-in user sees their screens in: their own choice, or else their business's
 */
function regionForViewer(): string
{
    global $AUTH;
    if (isset($AUTH) and $AUTH->login) {
        $own = regionKey($AUTH->data['users_region'] ?? null);
        if ($own !== null) return $own;
    }
    return regionForBusiness();
}

/**
 * A clock's key ("12" or "24") if it is one, otherwise null
 */
function clockKey($key): ?string
{
    return ((is_string($key) or is_int($key)) and isset(REGION_CLOCKS[(string) $key])) ? (string) $key : null;
}

/**
 * The clock a business (an instances row; the current business when not given) has chosen over its region's, or null
 */
function clockForBusiness($instance = null): ?string
{
    global $AUTH;
    if ($instance === null and isset($GLOBALS['REGION_PUBLIC_BUSINESS'])) $instance = $GLOBALS['REGION_PUBLIC_BUSINESS'];
    if ($instance === null and isset($AUTH) and $AUTH->login and $AUTH->data['instance']) $instance = $AUTH->data['instance'];
    return is_array($instance) ? clockKey($instance['instances_config_clock'] ?? null) : null;
}

/**
 * The clock the signed-in user sees their screens in, or null for their region's usual one: their own choice, or
 * else their business's, unless they chose their own region (which then brings its own clock)
 */
function clockForViewer(): ?string
{
    global $AUTH;
    if (isset($AUTH) and $AUTH->login) {
        $own = clockKey($AUTH->data['users_clock'] ?? null);
        if ($own !== null) return $own;
        if (regionKey($AUTH->data['users_region'] ?? null) !== null) return null;
    }
    return clockForBusiness();
}

/**
 * Whether a PHP date() time format is a 12-hour one
 */
function regionFormatIs12Hour(string $format): bool
{
    return (bool) preg_match('/[gh]/', $format);
}

/**
 * A region's settings (a REGIONS entry) with its time formats on the clock given ("12", "24", or null for its own)
 */
function regionWithClock(string $region, ?string $clock = null): array
{
    $r = REGIONS[regionKey($region) ?? REGION_DEFAULT];
    $clock = clockKey($clock);
    if ($clock !== null and regionFormatIs12Hour($r['time']) !== ($clock === "12")) {
        $r['time'] = $r['documentTime'] = REGION_CLOCKS[$clock]['time'];
        $r['timeSeconds'] = REGION_CLOCKS[$clock]['timeSeconds'];
    }
    return $r;
}

/**
 * The business's region settings on the clock it has chosen, as its documents, emails and public pages are written
 */
function regionSettingsForBusiness($instance = null): array
{
    return regionWithClock(regionForBusiness($instance), clockForBusiness($instance));
}

/**
 * The region a new business starts in, from its currency
 */
function regionForCurrency($currency): string
{
    return REGION_FROM_CURRENCY[$currency] ?? REGION_DEFAULT;
}

/**
 * A PHP date() format for a way of writing dates (REGION_DATE_STYLES) in a region, on a clock ("12", "24", or null
 * for the region's own)
 */
function regionFormat(string $region, string $style, ?string $clock = null): string
{
    $r = regionWithClock($region, $clock);
    switch ($style) {
        case "time": return $r['time'];
        case "timeSeconds": return $r['timeSeconds'];
        case "datetime": return $r['date'] . " " . $r['time'];
        case "datetimeSeconds": return $r['date'] . " " . $r['timeSeconds'];
        case "dayMonth": return $r['dayMonth'];
        case "weekdayDate": return $r['weekday'] . $r['date'];
        case "weekdayDayMonth": return $r['weekday'] . $r['dayMonth'];
        case "weekdayDayMonthTime": return $r['weekday'] . $r['dayMonth'] . ", " . $r['time'];
        case "longDayMonth": return $r['longDayMonth'];
        default: return $r['date'];
    }
}

/**
 * A date written in a region's style, on a clock. $value is anything Twig's date filter takes (a date string, a
 * timestamp or a DateTime); null or "" gives "". With no region, it is written as the viewer sees their screens.
 */
function regionDate($value, string $style = "date", ?string $region = null, ?string $clock = null): string
{
    if ($value === null or $value === "") return "";
    if ($value instanceof \DateTimeInterface) $timestamp = $value->getTimestamp();
    elseif (is_int($value) or (is_string($value) and ctype_digit($value))) $timestamp = (int) $value;
    else {
        $timestamp = strtotime((string) $value);
        if ($timestamp === false) return "";
    }
    if ($region === null) $clock = clockForViewer();
    return date(regionFormat($region ?? regionForViewer(), $style, $clock), $timestamp);
}

/**
 * A PHP date() format as a moment.js one (only the letters regions use)
 */
function regionMomentFormat(string $format): string
{
    $map = ["d" => "DD", "j" => "D", "D" => "ddd", "l" => "dddd", "F" => "MMMM", "M" => "MMM", "m" => "MM", "n" => "M", "Y" => "YYYY", "y" => "YY", "H" => "HH", "G" => "H", "h" => "hh", "g" => "h", "i" => "mm", "s" => "ss", "a" => "a", "A" => "A"];
    return strtr($format, $map);
}

/**
 * Text typed or picked in a date picker in the viewer's region (its "date" or "datetime" format), or anything
 * strtotime() reads, as a timestamp; false if it can't be read. Day-first dates with slashes (France) would be read
 * month-first by strtotime(), so the region's own format is tried first.
 */
function regionParseDate($text)
{
    if (!is_string($text) or trim($text) === "") return false;
    $text = trim($text);
    $region = regionForViewer();
    foreach (["datetimeSeconds", "datetime", "date"] as $style) {
        $parsed = \DateTime::createFromFormat("!" . regionFormat($region, $style, clockForViewer()), $text);
        $errors = \DateTime::getLastErrors();
        if ($parsed !== false and (!$errors or ($errors['warning_count'] == 0 and $errors['error_count'] == 0))) return $parsed->getTimestamp();
    }
    return strtotime($text);
}

/**
 * The region settings page JavaScript uses (window.REGION in assets/template.twig): moment.js formats for showing
 * dates and for the date pickers, the day weeks start on (0 Sunday, 1 Monday), whether the clock is 12-hour, and the
 * number separators.
 */
function regionForJs(?string $region = null): array
{
    $key = regionKey($region) ?? regionForViewer();
    $clock = regionKey($region) === null ? clockForViewer() : null;
    $r = regionWithClock($key, $clock);
    return [
        "key" => $key,
        "date" => regionMomentFormat(regionFormat($key, "date", $clock)),
        "time" => regionMomentFormat(regionFormat($key, "time", $clock)),
        "datetime" => regionMomentFormat(regionFormat($key, "datetime", $clock)),
        "weekStart" => $r['weekStart'],
        "hour12" => regionFormatIs12Hour($r['time']),
        "decimal" => $r['decimal'],
        "thousands" => $r['thousands'],
    ];
}

/**
 * The regions to choose from, for settings pages: key => name and an example
 */
function regionChoices(): array
{
    $choices = [];
    foreach (REGIONS as $key => $region) $choices[$key] = ["name" => $region['name'], "massUnit" => $region['massUnit'], "example" => date(regionFormat($key, "datetime"), mktime(15, 30, 0, 12, 31, 2030))];
    return $choices;
}

/**
 * The clocks to choose from, for settings pages: key => name and an example in a region
 */
function clockChoices(string $region): array
{
    $choices = [];
    foreach (REGION_CLOCKS as $key => $clock) $choices[$key] = ["name" => $clock['name'], "example" => date(regionFormat($region, "time", (string) $key), mktime(15, 30, 0, 12, 31, 2030))];
    return $choices;
}

/**
 * Plain numbers that Twig's number_format filter writes (without its own separators) use the viewer's region
 */
function regionApplyNumberFormat($twig, ?string $region = null): void
{
    $r = REGIONS[regionKey($region) ?? regionForViewer()];
    $twig->getExtension(\Twig\Extension\CoreExtension::class)->setNumberFormat(0, $r['decimal'], $r['thousands']);
}
