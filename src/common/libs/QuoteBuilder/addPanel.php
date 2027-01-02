<?php
/**
 * The Quote Builder's "Add equipment" panel (project/twigIncludes/quoteBuilder/addPanel.twig): finds the business's equipment,
 * says how much of it is free for a project, and puts some on it. What is free is worked out as for the classic Add Assets page
 * (assets.php), and it is assigned by what the classic endpoint uses, so the two always agree. Needs api/apiHead.php to assign.
 */
require_once __DIR__ . '/../bCMS/projectAssets.php';
require_once __DIR__ . '/demand.php';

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
 *              also has its units free, assignment, the project's own (id and quantity) or null, bookedOn, the names of the others it is
 *              on then, and blocks and flags, what stops it being assigned and what only warns. Those linked to another asset aren't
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
        $holds = assetFlagsAndBlocks($asset['assets_id']);
        foreach (["blocks" => "BLOCK", "flags" => "FLAG"] as $key => $kind) $asset[$key] = array_map(fn($hold) => implode(": ", array_filter([trim((string) $hold['title']), trim(strip_tags((string) $hold['description']))], "strlen")), $holds[$kind]);
        $asset['assignment'] = null;
        $asset['bookedOn'] = [];
        foreach ($availability['assignments'] as $booking) {
            if ($booking['projects_id'] != $project['projects_id']) {
                $type['elsewhere'][$booking['projects_id']] = $asset['bookedOn'][] = $booking['projects_name'];
                continue;
            }
            $asset['assignment'] = ["id" => (int) $booking['assetsAssignments_id'], "quantity" => max(1, (int) $booking['assetsAssignments_quantity'])];
            $type['here'] += $asset['assignment']['quantity'];
        }
        $asset['free'] = $asset['blocks'] ? 0 : $availability['available'];
        $asset['warned'] = count($asset['flags']) > 0;
        $type['owned'] += $availability['quantity'];
        $type['free'] += $asset['free'];
        $type['assets'][] = $asset;
        unset($type);
    }
    foreach ($types as $id => $type) usort($types[$id]['assets'], fn($a, $b) => $a['warned'] <=> $b['warned']);
    return $types;
}

/** The name of an asset type, after its manufacturer's unless that is the generic one */
function quoteBuilderTypeName(array $type): string
{
    return ($type['manufacturers_id'] != 1 && $type['manufacturers_name'] !== null ? $type['manufacturers_name'] . " - " : "") . $type['assetTypes_name'];
}

/** The business's assets with exactly this tag or barcode, and the type of each: [assets_id => assetTypes_id] */
function quoteBuilderTagged(string $tag): array
{
    global $DBLIB, $AUTH;
    if ($tag === "") return [];
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("assets_deleted", 0);
    $DBLIB->where("(assets_tag = ? OR assets_id IN (SELECT assetsBarcodes.assets_id FROM assetsBarcodes WHERE assetsBarcodes_value = ? AND assetsBarcodes_deleted = 0))", [$tag, $tag]);
    return array_column($DBLIB->get("assets", 20, ["assets_id", "assetTypes_id"]) ?: [], "assetTypes_id", "assets_id");
}

/**
 * A page of the business's asset types that have every word of a search in their name, manufacturer, description or category,
 * after those with an asset whose tag or barcode it is
 *
 * @param array $project from projectForAssigning()
 * @param array $open the types whose assets are to be listed
 * @param int|null $only only this type, whatever the search
 * @return array types, each with id, name, category, dayRate, weekRate, tagged and counted (how many of its assets are), open
 *               (whether to list its assets), found (the ids of those the search is the tag of), short and shortElsewhere (units
 *               this project, and others at the same time, are short of) and what quoteBuilderFree() has. And more, whether there
 *               is another page
 */
function quoteBuilderEquipment(array $project, string $search, int $page, array $open = [], ?int $only = null): array
{
    global $DBLIB, $AUTH;
    $business = $AUTH->data['instance']['instances_id'];
    $tagged = $only === null ? quoteBuilderTagged(trim($search)) : [];
    $words = $values = [];
    foreach ($only === null ? array_slice(preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 10) : [] as $word) {
        $words[] = "(manufacturers.manufacturers_name LIKE ? OR assetTypes.assetTypes_description LIKE ? OR assetTypes.assetTypes_name LIKE ? OR assetCategories.assetCategories_name LIKE ?)";
        array_push($values, ...array_fill(0, 4, "%" . addcslashes($word, "%_\\") . "%"));
    }
    if ($only !== null) $DBLIB->where("assetTypes.assetTypes_id", $only);
    elseif ($words) $DBLIB->where("((" . implode(" AND ", $words) . ")" . ($tagged ? " OR assetTypes.assetTypes_id IN (" . implode(",", array_fill(0, count($tagged), "?")) . ")" : "") . ")", array_merge($values, array_values($tagged)));
    $DBLIB->join("assetCategories", "assetCategories.assetCategories_id=assetTypes.assetCategories_id", "LEFT");
    $DBLIB->join("manufacturers", "manufacturers.manufacturers_id=assetTypes.manufacturers_id", "LEFT");
    $DBLIB->where("(assetTypes.instances_id IS NULL OR assetTypes.instances_id = ?)", [$business]);
    $DBLIB->where("assetTypes.assetTypes_id IN (SELECT assets.assetTypes_id FROM assets WHERE assets.instances_id = ? AND assets.assets_deleted = 0 AND assets.assets_linkedTo IS NULL AND (assets.assets_endDate IS NULL OR assets.assets_endDate >= ?))", [$business, $project['projects_dates_deliver_end']]);
    if ($tagged) $DBLIB->orderBy("assetTypes.assetTypes_id", "DESC", array_values(array_unique($tagged)));
    $DBLIB->orderBy("assetTypes.assetTypes_name", "ASC");
    $DBLIB->orderBy("assetTypes.assetTypes_id", "ASC");
    $DBLIB->pageLimit = 20;
    $rows = $DBLIB->arraybuilder()->paginate("assetTypes", $page, ["assetTypes.assetTypes_id", "assetTypes.assetTypes_name", "assetTypes.assetTypes_dayRate", "assetTypes.assetTypes_weekRate", "manufacturers.manufacturers_id", "manufacturers.manufacturers_name", "assetCategories.assetCategories_name"]) ?: [];
    $more = $page < $DBLIB->totalPages;
    $free = quoteBuilderFree($project, array_column($rows, "assetTypes_id"));
    $short = quoteBuilderShortTotals($project, array_column($rows, "assetTypes_id"));
    $types = [];
    foreach ($rows as $row) {
        $type = $free[$row['assetTypes_id']];
        $own = count($type['assets']) == 1 ? $type['assets'][0] : []; //A single asset can have rates of its own
        $counted = count(array_filter($type['assets'], fn($asset) => $asset['assets_unserialized'] == 1));
        $types[] = $type + [
            "id" => $row['assetTypes_id'], "category" => $row['assetCategories_name'],
            "name" => quoteBuilderTypeName($row),
            "dayRate" => $own['assets_dayRate'] ?? $row['assetTypes_dayRate'], "weekRate" => $own['assets_weekRate'] ?? $row['assetTypes_weekRate'],
            "counted" => $counted, "tagged" => count($type['assets']) - $counted, "open" => (in_array($row['assetTypes_id'], $open) or in_array($row['assetTypes_id'], $tagged)), "found" => array_keys($tagged),
            "short" => $short[$row['assetTypes_id']]['here'], "shortElsewhere" => $short[$row['assetTypes_id']]['elsewhere'],
        ];
    }
    return ["types" => $types, "more" => $more];
}

/**
 * Puts units of an asset type on a project: these assets of it, or this many of those that are free. It is all of them or none,
 * unless what isn't free is to be noted as short. What the project was short of goes down by what is added
 *
 * @param array $project from projectForAssigning()
 * @param array $picked ids of assets. If there are any, quantity is how many of them there are
 * @param int $section the heading they are for, or 0. They still have to be put under it (projects/quote/place.php)
 * @param bool $noteShort to add what is free and note the rest
 * @return array|string what is wrong, or
 *   assignments  the ids of the new assignments, those of assets linked to these included
 *   units        how many units they have
 *   more         units still to be added to assignments the project already has, as an asset has only one on each project:
 *                [id, quantity (what setQuantity.php should make it), units (how many more that is)]
 *   settle       what the project will be short of once those are added too, for editDemand.php: [id, quantity]
 *   added        how many units of the type that is in all
 *   tags         the tags of the assets it took, without those that are counted or that came along
 *   failed       how many linked assets couldn't go with them
 *   short        how many units were noted as short
 */
function quoteBuilderAssign(array $project, int $typeId, int $quantity, array $picked = [], int $section = 0, bool $noteShort = false): array|string
{
    global $DBLIB;
    if (!assetBookingsLock()) return "Someone else is booking assets. Please try again";
    $type = quoteBuilderFree($project, [$typeId])[$typeId];
    if (!$type['assets']) return "Equipment not found";

    $tagged = $counted = $more = [];
    if ($picked) {
        $assets = array_column($type['assets'], null, "assets_id");
        foreach ($picked as $id) {
            $asset = $assets[$id] ?? null;
            if (!$asset or $asset['assets_unserialized'] == 1) return "Asset not found";
            if ($asset['assignment'] !== null) return $asset['assets_tag'] . " is already on this project";
            if ($asset['free'] < 1) return $asset['assets_tag'] . " isn't free: " . implode(", ", $asset['blocks'] ?: array_map(fn($name) => "on " . $name, $asset['bookedOn']));
            $tagged[] = $asset;
        }
        $added = count($picked);
        $short = 0;
    } else {
        if ($type['free'] < $quantity and !$noteShort) return $type['free'] > 0 ? "Only " . $type['free'] . " of the " . $type['owned'] . " held are free for this project's dates" : "None of these are free for this project's dates";
        $added = $left = min($quantity, $type['free']);
        $short = $quantity - $added;
        foreach ([true, false] as $onProject) foreach ($type['assets'] as $asset) {
            $units = min($left, $asset['free']);
            if ($units < 1 or ($asset['assignment'] !== null) !== $onProject) continue;
            $left -= $units;
            if ($onProject) $more[] = ["id" => $asset['assignment']['id'], "quantity" => $asset['assignment']['quantity'] + $units, "units" => $units];
            elseif ($units == 1) $tagged[] = $asset;
            else $counted[] = [$asset, $units];
        }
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
    //What is added here is met now, and the rest once it is
    $projectId = (int) $project['projects_id'];
    $waiting = array_sum(array_column($more, "units"));
    foreach (quoteBuilderDemandAfter($projectId, $typeId, $section, $added - $waiting) as $id => $still) quoteBuilderDemandSet($projectId, $id, $still);
    if ($short > 0 and !quoteBuilderDemandNote($projectId, $typeId, $section, $short)) {
        $DBLIB->rollback();
        return "Could not note what is short";
    }
    $settle = quoteBuilderDemandAfter($projectId, $typeId, $section, $waiting);
    if (!$DBLIB->commit()) return "Could not add the equipment";

    $DBLIB->where("projects_id", $project['projects_id']);
    $DBLIB->where("assetsAssignments_deleted", 0);
    $DBLIB->where("assetsAssignments_id", $last, ">");
    $DBLIB->orderBy("assetsAssignments_id", "ASC");
    $new = $DBLIB->get("assetsAssignments", null, ["assetsAssignments_id", "assetsAssignments_quantity"]) ?: [];
    return ["assignments" => array_map("intval", array_column($new, "assetsAssignments_id")), "units" => (int) array_sum(array_column($new, "assetsAssignments_quantity")), "more" => $more,
        "settle" => array_map(fn($id, $still) => ["id" => $id, "quantity" => $still], array_keys($settle), $settle), "added" => $added,
        "tags" => array_values(array_map(fn($asset) => $asset['assets_tag'], array_filter($tagged, fn($asset) => $asset['assets_unserialized'] != 1))), "failed" => $failed, "short" => $short];
}
