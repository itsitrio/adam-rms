<?php
/**
 * How a business runs the report of who it paid enough to look at for a tax form: the 1099 in the US, and others like
 * it elsewhere. The report itself is report1099Candidates() in purchasing.php.
 */

require_once __DIR__ . '/moneyInput.php';
require_once __DIR__ . '/../bCMS/purchaseOrders.php';

const VENDOR_REPORT_NAME_LENGTH = 100;
const VENDOR_REPORT_TYPES = ["labor", "service"];
const VENDOR_REPORT_THRESHOLD = "600";
const VENDOR_REPORT_THRESHOLD_MAX = 100000000000; //In minor units

/**
 * A business's settings for the report (an instances row; the current business when not given)
 *
 * @return array name, defaultName (what it's called if the business hasn't named it), threshold and defaultThreshold (in minor units),
 *               types (those of PURCHASE_ORDER_TYPES that count) and yearStart (1 to 12)
 */
function vendorReportSettings($instance = null): array
{
    global $AUTH;
    $instance = $instance ?? $AUTH->data['instance'] ?? [];
    $defaultName = regionForBusiness($instance ?: null) === "US" ? "1099 candidates" : "Vendor payments report";
    $defaultThreshold = intval(moneyInputParse(VENDOR_REPORT_THRESHOLD, $instance['instances_config_currency'] ?? "USD"));
    return [
        "name" => $instance['instances_config_vendorReportName'] ?? $defaultName,
        "defaultName" => $defaultName,
        "threshold" => intval($instance['instances_config_vendorReportThreshold'] ?? $defaultThreshold),
        "defaultThreshold" => $defaultThreshold,
        "types" => vendorReportTypes($instance['instances_config_vendorReportTypes'] ?? null) ?: VENDOR_REPORT_TYPES,
        "yearStart" => max(1, min(12, intval($instance['instances_config_vendorReportYearStart'] ?? 1))),
    ];
}

/** Types of purchase order separated by commas, as a list in the order they're shown - empty if there are none, or any isn't a type */
function vendorReportTypes($types): array
{
    if (!is_string($types) or $types === "") return [];
    $types = explode(",", $types);
    return array_diff($types, array_keys(PURCHASE_ORDER_TYPES)) ? [] : array_values(array_intersect(["labor", "service", "subrental", "goods"], $types));
}

/** The names of types of purchase order as they're written in a sentence */
function vendorReportTypeNames(array $types, string $join = "and"): string
{
    $names = array_map(fn($type) => ["labor" => "labor", "service" => "services", "subrental" => subrentalLabel("subrentals"), "goods" => "goods"][$type], array_values($types));
    $last = array_pop($names);
    return $names ? implode(", ", $names) . " " . $join . " " . $last : (string) $last;
}
