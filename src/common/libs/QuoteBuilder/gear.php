<?php
/**
 * The Quote Builder's Gear lens (project/twigIncludes/quoteBuilder/gearLens.twig): the quote's equipment opened up to the
 * assets on it. It has what the classic Assets List has and is changed with the same endpoints (api/projects/assets and
 * api/projects/quote/allocate.php), so it has none of its own.
 */

use Money\Currency;
use Money\Money;

/**
 * What the lens needs, from the page data of api/projects/data.php, or null for a type of project without equipment:
 *   groups   the project's quote headings with equipment under them, in order, then the rest by category as the quote prints it,
 *            this business's before others'. Each has id, name, heading (whether it is one), icon, types, quantity, mass and statuses
 *            short      what is wanted there that wasn't free (demand.php), which is no part of the rest
 *            types      asset types: key (no other type row has it), name, business (null for this one), assets, quantity, mass, price, discountPrice and statuses
 *            assets     as FINANCIALS has them, with instanceId, statusName and fields (those filled in, [name, value] each)
 *            statuses   how many units are at each dispatch status (name => units)
 *   total    Money: what the equipment is charged at, without the quote's note lines
 *   blocked  the assets with something stopping them going out: asset and blocks
 *
 * An assignment of several units can be split between headings. It is one row here, as its price and status are for all of it,
 * under the first of them.
 */
function quoteBuilderGear(array $page): ?array
{
    global $AUTH;
    if (!$page['project']['features']['assets']) return null;
    $headings = [];
    foreach ($page['FINANCIALS']['quote']['sections'] as $section) $headings[$section['projectsQuoteSections_id']] = quoteBuilderGearGroup("heading" . $section['projectsQuoteSections_id'], $section['projectsQuoteSections_name'], true);
    $categories = [];
    $blocked = [];
    $total = new Money(0, new Currency($AUTH->data['instance']['instances_config_currency']));

    $businesses = [["instance" => ["instances_id" => $AUTH->data['instance']['instances_id'], "instances_name" => null], "assets" => $page['FINANCIALS']['assetsAssigned']]];
    foreach ($page['FINANCIALS']['assetsAssignedSUB'] as $business) $businesses[] = $business;
    foreach ($businesses as ["instance" => $business, "assets" => $types]) {
        $firstStatus = assetStatuses($business['instances_id'])[0]['assetsAssignmentsStatus_name'] ?? ""; //Where Asset Dispatch has those without one
        foreach ($types as $type) foreach ($type['assets'] as $asset) {
            $asset['instanceId'] = $business['instances_id'];
            $asset['statusName'] = $asset['assetsAssignmentsStatus_name'] ?? $firstStatus;
            $asset['fields'] = [];
            foreach (explode(",", (string) $asset['assetTypes_definableFields']) as $index => $field) if ($field !== "" and (string) ($asset['asset_definableFields_' . ($index + 1)] ?? "") !== "") $asset['fields'][] = [$field, $asset['asset_definableFields_' . ($index + 1)]];
            if ($asset['flagsblocks']['BLOCK']) $blocked[] = ["asset" => $asset, "blocks" => $asset['flagsblocks']['BLOCK']];

            $heading = array_column(array_filter($asset['quoteAllocations'], fn($allocation) => $allocation['projectsQuoteAllocations_quantity'] > 0), "projectsQuoteSections_id")[0] ?? null;
            if ($heading !== null and isset($headings[$heading])) $group = &$headings[$heading];
            else {
                $key = $business['instances_id'] . "-" . $asset['assetCategories_id'];
                $categories[$key] ??= quoteBuilderGearGroup("category" . $key, ($business['instances_name'] === null ? "" : $business['instances_name'] . " Equipment: ") . $asset['assetCategories_name'], false, $asset['assetCategories_fontAwesome']);
                $group = &$categories[$key];
            }
            $typeKey = $business['instances_id'] . "-" . $asset['assetTypes_id'];
            $group['types'][$typeKey] ??= [
                "key" => $group['id'] . "-type" . $typeKey, "name" => ($asset['manufacturers_id'] != 1 ? $asset['manufacturers_name'] . " - " : "") . $asset['assetTypes_name'],
                "business" => $business['instances_name'], "assets" => [], "quantity" => 0, "mass" => 0.0, "statuses" => [],
                "price" => new Money(0, new Currency($AUTH->data['instance']['instances_config_currency'])), "discountPrice" => new Money(0, new Currency($AUTH->data['instance']['instances_config_currency'])),
            ];
            $row = &$group['types'][$typeKey];
            $row['assets'][] = $asset;
            $row['price'] = $row['price']->add($asset['price']);
            $row['discountPrice'] = $row['discountPrice']->add($asset['discountPrice']);
            $total = $total->add($asset['discountPrice']);
            foreach ([&$group, &$row] as &$sum) {
                $sum['quantity'] += $asset['assetsAssignments_quantity'];
                $sum['mass'] += $asset['mass'];
                $sum['statuses'][$asset['statusName']] = ($sum['statuses'][$asset['statusName']] ?? 0) + $asset['assetsAssignments_quantity'];
            }
            unset($group, $row, $sum);
        }
    }
    foreach ($page['quoteLens']['short'] ?? [] as $line) {
        if (isset($headings[$line['section']])) {
            $headings[$line['section']]['short'][] = $line;
            continue;
        }
        $key = $AUTH->data['instance']['instances_id'] . "-" . $line['category']['id'];
        $categories[$key] ??= quoteBuilderGearGroup("category" . $key, (string) $line['category']['name'], false, $line['category']['icon']);
        $categories[$key]['short'][] = $line;
    }
    return ["groups" => array_values(array_filter(array_merge($headings, $categories), fn($group) => $group['types'] or $group['short'])), "total" => $total, "blocked" => $blocked];
}

function quoteBuilderGearGroup(string $id, string $name, bool $heading, ?string $icon = null): array
{
    return ["id" => $id, "name" => $name, "heading" => $heading, "icon" => $icon, "types" => [], "short" => [], "quantity" => 0, "mass" => 0.0, "statuses" => []];
}
