<?php
/**
 * The Quote Builder's "Add equipment" panel (project/twigIncludes/quoteBuilder/addPanel.twig): finds the business's equipment,
 * says how much of it is free for a project, and puts some on it. What is free is worked out as for the classic Add Assets page
 * (assets.php), and it is assigned by what the classic endpoint uses, so the two always agree. Needs api/apiHead.php to assign.
 */
require_once __DIR__ . '/../bCMS/projectAssets.php';

const QUOTE_BUILDER_ADD_PERMISSION = "PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN";

/** What the panel is drawn from, or null if they can't add equipment to this project: problem is why nothing can be added yet, or null */
function quoteBuilderAddPanel(array $project): ?array
{
    global $AUTH;
    if (!$project['features']['assets'] or !$AUTH->instancePermissionCheck(QUOTE_BUILDER_ADD_PERMISSION)) return null;
    $dates = projectForAssigning($project['projects_id']);
    return ["problem" => is_string($dates) ? $dates : null, "layout" => $AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:EDIT:QUOTE_SECTIONS_AND_LINES")];
}

/**
 * How much of some asset types is free for a project, by their ids:
 *   assets     its assets that could go on the project, as assignAssetsToProject() takes them, those with a warning on them last. Each
 *              also has its units free, and assignment, the project's own (id and quantity) or null. Those linked to another asset aren't
 *              here, as they go with it
 *   owned, free, here     units: of these assets, free for the project's dates, and on the project already
 *   elsewhere  names of the other projects they are booked on then
 *
 * @param array $project from projectForAssigning()
 */
function quoteBuilderFree(array $project, array $typeIds): array
{
    global $DBLIB, $AUTH;
    $types = array_fill_keys($typeIds, ["assets" => [], "owned" => 0, "free" => 0, "here" => 0, "elsewhere" => []]);
    if (!$types) return [];
    $DBLIB->join("assetTypes", "assets.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
    $DBLIB->where("assets.assetTypes_id", $typeIds, "IN");
    $DBLIB->where("assets.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("assets.assets_deleted", 0);
    $DBLIB->where("assets.assets_linkedTo", null, "IS");
    $DBLIB->where("(assets.assets_endDate IS NULL OR assets.assets_endDate >= ?)", [$project['projects_dates_deliver_end']]);
    $DBLIB->orderBy("assets.assets_tag", "ASC");
    foreach ($DBLIB->get("assets", null, array_merge(["assets.assetTypes_id"], PROJECT_ASSIGN_ASSET_FIELDS)) ?: [] as $asset) {
        $type = &$types[$asset['assetTypes_id']];
        $availability = assetAvailableQuantity($asset, $project['projects_dates_deliver_start'], $project['projects_dates_deliver_end'], $project['projects_id']);
        $holds = assetFlagsAndBlocks($asset['assets_id'])['COUNT'];
        $asset['assignment'] = null;
        foreach ($availability['assignments'] as $booking) {
            if ($booking['projects_id'] != $project['projects_id']) {
                $type['elsewhere'][$booking['projects_id']] = $booking['projects_name'];
                continue;
            }
            $asset['assignment'] = ["id" => (int) $booking['assetsAssignments_id'], "quantity" => max(1, (int) $booking['assetsAssignments_quantity'])];
            $type['here'] += $asset['assignment']['quantity'];
        }
        $asset['free'] = $holds['BLOCK'] > 0 ? 0 : $availability['available'];
        $asset['warned'] = $holds['FLAG'] > 0;
        $type['owned'] += $availability['quantity'];
        $type['free'] += $asset['free'];
        $type['assets'][] = $asset;
        unset($type);
    }
    foreach ($types as $id => $type) usort($types[$id]['assets'], fn($a, $b) => $a['warned'] <=> $b['warned']);
    return $types;
}

/**
 * A page of the business's asset types that have every word of a search in their name, manufacturer, description or category
 *
 * @param array $project from projectForAssigning()
 * @return array types, each with id, name, category, dayRate, weekRate, counted (its assets are counted, not tagged) and what
 *               quoteBuilderFree() has, and more, whether there is another page
 */
function quoteBuilderEquipment(array $project, string $search, int $page): array
{
    global $DBLIB, $AUTH;
    $business = $AUTH->data['instance']['instances_id'];
    foreach (array_slice(preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 10) as $word) {
        $DBLIB->where("(manufacturers.manufacturers_name LIKE ? OR assetTypes.assetTypes_description LIKE ? OR assetTypes.assetTypes_name LIKE ? OR assetCategories.assetCategories_name LIKE ?)", array_fill(0, 4, "%" . addcslashes($word, "%_\\") . "%"));
    }
    $DBLIB->join("assetCategories", "assetCategories.assetCategories_id=assetTypes.assetCategories_id", "LEFT");
    $DBLIB->join("manufacturers", "manufacturers.manufacturers_id=assetTypes.manufacturers_id", "LEFT");
    $DBLIB->where("(assetTypes.instances_id IS NULL OR assetTypes.instances_id = ?)", [$business]);
    $DBLIB->where("assetTypes.assetTypes_id IN (SELECT assets.assetTypes_id FROM assets WHERE assets.instances_id = ? AND assets.assets_deleted = 0 AND assets.assets_linkedTo IS NULL AND (assets.assets_endDate IS NULL OR assets.assets_endDate >= ?))", [$business, $project['projects_dates_deliver_end']]);
    $DBLIB->orderBy("assetTypes.assetTypes_name", "ASC");
    $DBLIB->orderBy("assetTypes.assetTypes_id", "ASC");
    $DBLIB->pageLimit = 20;
    $rows = $DBLIB->arraybuilder()->paginate("assetTypes", $page, ["assetTypes.assetTypes_id", "assetTypes.assetTypes_name", "assetTypes.assetTypes_dayRate", "assetTypes.assetTypes_weekRate", "manufacturers.manufacturers_id", "manufacturers.manufacturers_name", "assetCategories.assetCategories_name"]) ?: [];
    $more = $page < $DBLIB->totalPages;
    $free = quoteBuilderFree($project, array_column($rows, "assetTypes_id"));
    $types = [];
    foreach ($rows as $row) {
        $type = $free[$row['assetTypes_id']];
        $own = count($type['assets']) == 1 ? $type['assets'][0] : []; //A single asset can have rates of its own
        $types[] = $type + [
            "id" => $row['assetTypes_id'], "category" => $row['assetCategories_name'],
            "name" => ($row['manufacturers_id'] != 1 && $row['manufacturers_name'] !== null ? $row['manufacturers_name'] . " - " : "") . $row['assetTypes_name'],
            "dayRate" => $own['assets_dayRate'] ?? $row['assetTypes_dayRate'], "weekRate" => $own['assets_weekRate'] ?? $row['assetTypes_weekRate'],
            "counted" => in_array(1, array_column($type['assets'], "assets_unserialized")),
        ];
    }
    return ["types" => $types, "more" => $more];
}

/**
 * Puts this many units of an asset type on a project, or none if there aren't that many free
 *
 * @param array $project from projectForAssigning()
 * @return array|string what is wrong, or
 *   assignments  the ids of the new assignments, those of assets linked to these included
 *   units        how many units they have
 *   more         units still to be added to assignments the project already has, as an asset has only one on each project:
 *                [id, quantity (what setQuantity.php should make it), units (how many more that is)]
 *   failed       how many linked assets couldn't go with them
 */
function quoteBuilderAssign(array $project, int $typeId, int $quantity): array|string
{
    global $DBLIB;
    if (!assetBookingsLock()) return "Someone else is booking assets. Please try again";
    $type = quoteBuilderFree($project, [$typeId])[$typeId];
    if (!$type['assets']) return "Equipment not found";
    if ($type['free'] < $quantity) return $type['free'] > 0 ? "Only " . $type['free'] . " of the " . $type['owned'] . " held are free for this project's dates" : "None of these are free for this project's dates";

    $left = $quantity;
    $tagged = $counted = $more = [];
    foreach ([true, false] as $onProject) foreach ($type['assets'] as $asset) {
        $units = min($left, $asset['free']);
        if ($units < 1 or ($asset['assignment'] !== null) !== $onProject) continue;
        $left -= $units;
        if ($onProject) $more[] = ["id" => $asset['assignment']['id'], "quantity" => $asset['assignment']['quantity'] + $units, "units" => $units];
        elseif ($units == 1) $tagged[] = $asset;
        else $counted[] = [$asset, $units];
    }

    $DBLIB->where("projects_id", $project['projects_id']);
    $last = (int) $DBLIB->getValue("assetsAssignments", "MAX(assetsAssignments_id)");
    $DBLIB->startTransaction();
    $failed = 0;
    $calls = $tagged ? [[$tagged, null, 1]] : [];
    foreach ($counted as [$asset, $units]) $calls[] = [[$asset], $asset['assets_id'], $units];
    foreach ($calls as [$assets, $assetId, $units]) {
        $result = assignAssetsToProject($project, $assets, $assetId, $units);
        if (is_string($result)) {
            $DBLIB->rollback();
            return $result;
        }
        $failed += count($result['failed']);
    }
    if (!$DBLIB->commit()) return "Could not add the equipment";

    $DBLIB->where("projects_id", $project['projects_id']);
    $DBLIB->where("assetsAssignments_deleted", 0);
    $DBLIB->where("assetsAssignments_id", $last, ">");
    $DBLIB->orderBy("assetsAssignments_id", "ASC");
    $new = $DBLIB->get("assetsAssignments", null, ["assetsAssignments_id", "assetsAssignments_quantity"]) ?: [];
    return ["assignments" => array_map("intval", array_column($new, "assetsAssignments_id")), "units" => (int) array_sum(array_column($new, "assetsAssignments_quantity")), "more" => $more, "failed" => $failed];
}
