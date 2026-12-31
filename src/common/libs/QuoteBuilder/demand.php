<?php
/**
 * What a project in the Quote Builder is short of: units of an asset type it wants beyond those it has, as they weren't free.
 *
 * Only the Quote Builder has these (projectsQuoteDemand), and nothing is booked, priced or printed for them: the classic
 * project page, every document and every total don't know they exist. There is one for each asset type under each heading.
 * They go down as the builder puts more of the type on the project (quoteBuilderAssign()), and are never changed by classic.
 */
require_once __DIR__ . '/addPanel.php';

/** The most units that can be asked for at once, and noted for a line */
const QUOTE_BUILDER_MAX_UNITS = 100000;

/** A project's own, oldest first: [projectsQuoteDemand_id, assetTypes_id, projectsQuoteSections_id, projectsQuoteDemand_quantity], of one asset type if given. The heading is null if it has been deleted */
function quoteBuilderDemandRows(int $projectId, ?int $typeId = null): array
{
    global $DBLIB;
    $DBLIB->join("projectsQuoteSections", "projectsQuoteDemand.projectsQuoteSections_id=projectsQuoteSections.projectsQuoteSections_id AND projectsQuoteSections.projectsQuoteSections_deleted=0", "LEFT");
    $DBLIB->where("projectsQuoteDemand.projects_id", $projectId);
    $DBLIB->where("projectsQuoteDemand.projectsQuoteDemand_deleted", 0);
    if ($typeId !== null) $DBLIB->where("projectsQuoteDemand.assetTypes_id", $typeId);
    $DBLIB->orderBy("projectsQuoteDemand.projectsQuoteDemand_id", "ASC");
    return $DBLIB->get("projectsQuoteDemand", null, ["projectsQuoteDemand.projectsQuoteDemand_id", "projectsQuoteDemand.assetTypes_id", "projectsQuoteSections.projectsQuoteSections_id", "projectsQuoteDemand.projectsQuoteDemand_quantity", "projectsQuoteDemand.projectsQuoteDemand_timestamp", "projectsQuoteDemand.users_userid"]) ?: [];
}

/**
 * What a project is short of, for the Quote and Gear lenses:
 *   lines  each with id, typeId, name, category ([id, name, icon]), section (its heading's id, or 0), quantity, free (how many
 *          could be added now, or null if they can't be, as the project has no dates), by and at (who noted it and when)
 *   can    whether they can change these
 */
function quoteBuilderShort(array $project): array
{
    global $DBLIB, $AUTH;
    $short = ["lines" => [], "can" => $AUTH->instancePermissionCheck(QUOTE_BUILDER_ADD_PERMISSION)];
    $rows = $project['features']['assets'] ? quoteBuilderDemandRows((int) $project['projects_id']) : [];
    if (!$rows) return $short;
    $DBLIB->join("manufacturers", "manufacturers.manufacturers_id=assetTypes.manufacturers_id", "LEFT");
    $DBLIB->join("assetCategories", "assetCategories.assetCategories_id=assetTypes.assetCategories_id", "LEFT");
    $DBLIB->where("assetTypes.assetTypes_id", array_unique(array_column($rows, "assetTypes_id")), "IN");
    $types = array_column($DBLIB->get("assetTypes", null, ["assetTypes.assetTypes_id", "assetTypes.assetTypes_name", "manufacturers.manufacturers_id", "manufacturers.manufacturers_name", "assetCategories.assetCategories_id", "assetCategories.assetCategories_name", "assetCategories.assetCategories_fontAwesome"]) ?: [], null, "assetTypes_id");
    $users = array_unique(array_filter(array_column($rows, "users_userid")));
    if ($users) $DBLIB->where("users_userid", $users, "IN");
    $names = $users ? array_map(fn($user) => trim($user['users_name1'] . " " . $user['users_name2']), array_column($DBLIB->get("users", null, ["users_userid", "users_name1", "users_name2"]) ?: [], null, "users_userid")) : [];
    $dates = projectForAssigning($project['projects_id']);
    $free = is_string($dates) ? null : quoteBuilderFree($dates, array_keys($types));
    foreach ($rows as $row) {
        $type = $types[$row['assetTypes_id']];
        $short['lines'][] = [
            "id" => (int) $row['projectsQuoteDemand_id'], "typeId" => (int) $row['assetTypes_id'], "name" => quoteBuilderTypeName($type),
            "category" => ["id" => $type['assetCategories_id'], "name" => $type['assetCategories_name'], "icon" => $type['assetCategories_fontAwesome']],
            "section" => (int) $row['projectsQuoteSections_id'], "quantity" => (int) $row['projectsQuoteDemand_quantity'], "free" => $free === null ? null : $free[$row['assetTypes_id']]['free'],
            "by" => $names[$row['users_userid']] ?? null, "at" => $row['projectsQuoteDemand_timestamp'],
        ];
    }
    return $short;
}

/** How many units of some asset types are short, by their ids: here on a project, and elsewhere on the business's others that want them at the same time */
function quoteBuilderShortTotals(array $project, array $typeIds): array
{
    global $DBLIB, $AUTH;
    $totals = array_fill_keys($typeIds, ["here" => 0, "elsewhere" => 0]);
    if (!$totals) return [];
    $DBLIB->join("projects", "projectsQuoteDemand.projects_id=projects.projects_id", "INNER");
    $DBLIB->join("projectsStatuses", "projects.projectsStatuses_id=projectsStatuses.projectsStatuses_id", "LEFT");
    $DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects.projects_deleted", 0);
    $DBLIB->where("projectsQuoteDemand.projectsQuoteDemand_deleted", 0);
    $DBLIB->where("projectsQuoteDemand.assetTypes_id", $typeIds, "IN");
    $DBLIB->where("(projects.projects_id = ? OR (projectsStatuses.projectsStatuses_assetsReleased = 0 AND projects.projects_dates_deliver_start <= ? AND projects.projects_dates_deliver_end >= ?))", [$project['projects_id'], $project['projects_dates_deliver_end'], $project['projects_dates_deliver_start']]);
    foreach ($DBLIB->get("projectsQuoteDemand", null, ["projectsQuoteDemand.assetTypes_id", "projectsQuoteDemand.projects_id", "projectsQuoteDemand.projectsQuoteDemand_quantity"]) ?: [] as $row) {
        $totals[$row['assetTypes_id']][$row['projects_id'] == $project['projects_id'] ? "here" : "elsewhere"] += (int) $row['projectsQuoteDemand_quantity'];
    }
    return $totals;
}

/** Changes how many units one of a project's is short of, or dismisses it at 0. Returns whether it could */
function quoteBuilderDemandSet(int $projectId, int $id, int $quantity): bool
{
    global $DBLIB, $AUTH, $bCMS;
    $DBLIB->where("projects_id", $projectId);
    $DBLIB->where("projectsQuoteDemand_id", $id);
    if (!$DBLIB->update("projectsQuoteDemand", $quantity > 0 ? ["projectsQuoteDemand_quantity" => min($quantity, QUOTE_BUILDER_MAX_UNITS)] : ["projectsQuoteDemand_deleted" => 1])) return false;
    $bCMS->auditLog($quantity > 0 ? "UPDATE" : "DELETE", "projectsQuoteDemand", $id . ($quantity > 0 ? ": " . $quantity : ""), $AUTH->data['users_userid'], null, $projectId);
    return true;
}

/** Notes that a project is short of this many more units of an asset type, under one of its headings or 0 for none. Returns whether it could */
function quoteBuilderDemandNote(int $projectId, int $typeId, int $section, int $quantity): bool
{
    global $DBLIB, $AUTH, $bCMS;
    $noted = ["users_userid" => $AUTH->data['users_userid'], "projectsQuoteDemand_timestamp" => date("Y-m-d H:i:s")];
    foreach (quoteBuilderDemandRows($projectId, $typeId) as $row) {
        if ((int) $row['projectsQuoteSections_id'] !== $section) continue;
        $DBLIB->where("projectsQuoteDemand_id", $row['projectsQuoteDemand_id']);
        return $DBLIB->update("projectsQuoteDemand", $noted) and quoteBuilderDemandSet($projectId, $row['projectsQuoteDemand_id'], $row['projectsQuoteDemand_quantity'] + $quantity);
    }
    $id = $DBLIB->insert("projectsQuoteDemand", $noted + ["projects_id" => $projectId, "assetTypes_id" => $typeId, "projectsQuoteSections_id" => $section ?: null, "projectsQuoteDemand_quantity" => min($quantity, QUOTE_BUILDER_MAX_UNITS)]);
    if ($id) $bCMS->auditLog("INSERT", "projectsQuoteDemand", $id . ": " . $quantity, $AUTH->data['users_userid'], null, $projectId);
    return (bool) $id;
}

/** What a project would still be short of with this many more units of an asset type on it: [id => quantity] of those that change. What is wanted under the heading they go under is met first */
function quoteBuilderDemandAfter(int $projectId, int $typeId, int $section, int $units): array
{
    $rows = $units > 0 ? quoteBuilderDemandRows($projectId, $typeId) : [];
    usort($rows, fn($a, $b) => ((int) $b['projectsQuoteSections_id'] === $section) <=> ((int) $a['projectsQuoteSections_id'] === $section));
    $changed = [];
    foreach ($rows as $row) {
        if ($units < 1) break;
        $met = min($units, (int) $row['projectsQuoteDemand_quantity']);
        $changed[(int) $row['projectsQuoteDemand_id']] = $row['projectsQuoteDemand_quantity'] - $met;
        $units -= $met;
    }
    return $changed;
}
