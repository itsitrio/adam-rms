<?php
/**
 * Holding projects to what their type includes (projectTypes.php), and what they hold that a type doesn't include
 */

//How to say that a project doesn't have a feature: "Projects of this type don't have ..."
const PROJECT_TYPE_LACKS = [
    "client" => "a client", "venue" => "a venue", "delivery" => "delivery or shipping", "assets" => "rental assets", "subrentals" => "subrentals", "sales" => "sales", "crew" => "crew",
    "vacancies" => "crew vacancies", "finance" => "finances", "purchasing" => "purchase orders", "files" => "files", "notes" => "notes", "subprojects" => "sub-projects",
];
//The feature each type of finance line belongs to (payments_type): payments received, sales, subrentals, staff and discounts on the project
const PROJECT_TYPE_PAYMENTS = [1 => "finance", 2 => "sales", 3 => "subrentals", 4 => "finance", 5 => "finance"];
//Data that affects money or bookings, so a type can't just hide it
const PROJECT_TYPE_BLOCKING = ["assets", "subrentals", "sales", "crew", "purchasing", "finance"];

/** What to tell someone about a feature that projects of a type don't have */
function projectTypeLacks(string $feature): string
{
    return "Projects of this type don't have " . ($feature == "subrentals" ? lcfirst(subrentalLabel("subrentals")) : PROJECT_TYPE_LACKS[$feature]);
}

/**
 * The features of a project of one of the user's businesses, or null if there isn't one with that ID
 */
function projectTypeFeaturesOf($projectId): ?array
{
    global $DBLIB, $AUTH;
    if (!is_scalar($projectId)) return null;
    $DBLIB->join("projectsTypes", "projects.projectsTypes_id=projectsTypes.projectsTypes_id", "LEFT");
    $DBLIB->where("projects.projects_id", (string) $projectId);
    $DBLIB->where("projects.instances_id", $AUTH->data['instance_ids'], "IN");
    $project = $DBLIB->getOne("projects", ["projects.projects_id", "projectsTypes.*"]);
    return $project ? projectTypeFeatures($project) : null;
}

/**
 * Why something can't be added to or changed on a project, or null if its type allows it. It doesn't check that the
 * project is one the user may change, and a project that isn't found is allowed: that's for the endpoint to refuse
 *
 * @param string|array $features the feature it is part of, or several if any one of them is enough
 */
function projectTypeProblem($projectId, $features): ?string
{
    $features = (array) $features;
    $has = projectTypeFeaturesOf($projectId);
    if ($has === null) return null;
    foreach ($features as $feature) if ($has[$feature]) return null;
    return projectTypeLacks($features[0]);
}

/** Ends the request if a project's type doesn't have what is being added or changed: see projectTypeProblem(). Adding and editing need this. Removing and muting don't, so that what a type has stopped including can be cleared away */
function projectTypeRefuse($projectId, $features): void
{
    $problem = projectTypeProblem($projectId, $features);
    if ($problem !== null) finish(false, ["code" => "TYPE-ERROR", "message" => $problem]);
}

/** Ends the request if a file (s3files_meta_type and s3files_meta_subType) can't be attached to its project, for the kinds that are part of a feature */
function projectTypeRefuseFile($fileType, $projectId): void
{
    $kinds = [7 => "files", 20 => "finance", 21 => "finance", 22 => "delivery", CHANGE_ORDER_FILE_TYPE => "finance", CALL_SHEET_FILE_TYPE => "crew"];
    $feature = is_scalar($fileType) ? ($kinds[(int) $fileType] ?? null) : null;
    if ($feature !== null) projectTypeRefuse($projectId, $feature);
}

/** The IDs of the business's project types that don't have a feature, to leave their projects out of a list */
function projectTypesWithout(string $feature, int $instanceId): array
{
    global $DBLIB;
    $DBLIB->where("instances_id", $instanceId);
    return array_map("intval", array_column(array_filter($DBLIB->get("projectsTypes") ?: [], fn($type) => !projectTypeHas($type, $feature)), "projectsTypes_id"));
}

/** Leaves the projects whose type doesn't have a feature out of the next query, which has to have projects in it. It looks the types up first, so call it before the query's other where()s. $keep are projects to leave in, such as the one already chosen */
function projectTypeWhere(string $feature, int $instanceId, array $keep = []): void
{
    global $DBLIB;
    $without = implode(",", projectTypesWithout($feature, $instanceId));
    if ($without === "") return;
    $keep = implode(",", array_map("intval", [0, ...$keep]));
    $DBLIB->where("(projects.projectsTypes_id IS NULL OR projects.projectsTypes_id NOT IN ($without) OR projects.projects_id IN ($keep))");
}

/** What a document needs its project's type to have before it can be made, or null if it can be: the type of document as projectInvoice.php takes it */
function projectTypeDocumentProblem(array $features, string $type): ?string
{
    if ($type == "callSheet") return $features['crew'] ? null : projectTypeLacks("crew");
    if ($type != "deliveryNote") return $features['finance'] ? null : projectTypeLacks("finance");
    if (!$features['delivery']) return projectTypeLacks("delivery");
    return ($features['assets'] or $features['subrentals'] or $features['sales']) ? null : "Projects of this type don't have anything to deliver";
}

/** A project (from projectDetails()) without the client, shipping and delivery dates that its type doesn't include, for a document to print. The templates ask about its other features */
function projectTypeForPrinting(array $project): array
{
    if (!projectTypeHas($project, "client")) $project = array_replace($project, array_fill_keys(["clients_name", "clients_address", "clients_website", "clients_email", "clients_phone"], null));
    if (!projectTypeHas($project, "delivery")) $project = array_replace($project, ["projects_shipToVenue" => 0] + array_fill_keys([
        "shipToClients_id", "carrierClients_id", "carrierVendors_id", "carrier_name", "carrier_address", "projects_trackingReference", "projects_dates_deliver_start", "projects_dates_deliver_end",
    ], null));
    return $project;
}

/**
 * How much projects hold for each feature: feature => ["projects" => how many have any, "items" => how many there are]
 * for those that have some. A canceled purchase order and a void bill count as gone, as they can't be taken off a project
 */
function projectTypeDataCounts(int $instanceId, ?int $typeId = null, ?int $projectId = null): array
{
    global $DBLIB;
    //Each lists projects_id once for every item
    $lists = [
        "client" => "SELECT projects_id FROM projects WHERE clients_id IS NOT NULL",
        "venue" => "SELECT projects_id FROM projects WHERE locations_id IS NOT NULL",
        "delivery" => "SELECT projects_id FROM projects WHERE shipToClients_id IS NOT NULL OR carrierClients_id IS NOT NULL OR carrierVendors_id IS NOT NULL OR projects_shipToVenue = 1 OR COALESCE(projects_trackingReference, '') != ''",
        "assets" => "SELECT projects_id FROM assetsAssignments WHERE assetsAssignments_deleted = 0",
        "subrentals" => "SELECT projects_id FROM payments WHERE payments_deleted = 0 AND payments_type = 3",
        "sales" => "SELECT projects_id FROM payments WHERE payments_deleted = 0 AND payments_type = 2",
        "crew" => "SELECT projects_id FROM crewAssignments WHERE crewAssignments_deleted = 0",
        "vacancies" => "SELECT projects_id FROM projectsVacantRoles WHERE projectsVacantRoles_deleted = 0",
        "finance" => "SELECT projects_id FROM payments WHERE payments_deleted = 0 AND payments_type = 1",
        "purchasing" => "SELECT projects_id FROM purchaseOrders WHERE purchaseOrders_deleted = 0 AND purchaseOrders_status != 'cancelled' AND projects_id IS NOT NULL
            UNION ALL SELECT vendorBillLines.projects_id FROM vendorBillLines JOIN vendorBills USING (vendorBills_id) WHERE vendorBills_deleted = 0 AND vendorBills_status != 'void' AND vendorBillLines.projects_id IS NOT NULL",
        "files" => "SELECT s3files_meta_subType AS projects_id FROM s3files WHERE s3files_meta_type = 7 AND s3files_meta_physicallyStored = 1 AND (s3files_meta_deleteOn IS NULL OR s3files_meta_deleteOn > NOW())",
        "notes" => "SELECT projects_id FROM projectsNotes WHERE projectsNotes_deleted = 0",
        "subprojects" => "SELECT child.projects_id FROM projects AS child JOIN projects AS parent ON child.projects_parent_project_id = parent.projects_id WHERE child.projects_deleted = 0 AND parent.projects_deleted = 0
            UNION ALL SELECT projects_parent_project_id FROM projects WHERE projects_deleted = 0 AND projects_parent_project_id IS NOT NULL",
    ];
    $where = "projects.instances_id = ? AND projects.projects_deleted = 0";
    $params = [$instanceId];
    foreach (["projectsTypes_id" => $typeId, "projects_id" => $projectId] as $column => $id) {
        if ($id === null) continue;
        $where .= " AND projects." . $column . " = ?";
        $params[] = $id;
    }
    $counts = [];
    foreach ($lists as $feature => $list) {
        $count = $DBLIB->rawQueryOne("SELECT COUNT(DISTINCT held.projects_id) AS projects, COUNT(*) AS items FROM (" . $list . ") AS held JOIN projects ON held.projects_id = projects.projects_id WHERE " . $where, $params);
        if ($count and $count['projects'] > 0) $counts[$feature] = ["projects" => intval($count['projects']), "items" => intval($count['items'])];
    }
    return $counts;
}

/** Data that projects hold per feature, whatever the type's switches say.
 *  Scope: all non-deleted projects of $typeId, or the one $projectId (always within $instanceId).
 *  Returns only features with data: feature => ["projects" => int, "blocks" => bool]
 *  blocks = true for data that affects money or bookings (assets, subrentals, sales, crew, purchasing), and for finance, which is there only for payments received. */
function projectTypeHiddenData(int $instanceId, ?int $typeId = null, ?int $projectId = null): array
{
    $data = [];
    foreach (projectTypeDataCounts($instanceId, $typeId, $projectId) as $feature => $count) $data[$feature] = ["projects" => $count['projects'], "blocks" => in_array($feature, PROJECT_TYPE_BLOCKING)];
    return $data;
}

/**
 * What a project would lose sight of as another type, in words. What its type already doesn't include isn't counted, as the change makes no difference to it
 *
 * @param array $type the projectsTypes row
 * @return array ["blocks" => what stops the change, "hides" => what would only be hidden], each like "3 notes and a venue", or null if there isn't any
 */
function projectTypeChangeHides(int $instanceId, int $projectId, array $type): array
{
    $subrentals = lcfirst(subrentalLabel("subrental"));
    $words = [ //One and several, with the number in place of %d
        "client" => ["a client", "a client"], "venue" => ["a venue", "a venue"], "delivery" => ["shipping details", "shipping details"],
        "assets" => ["1 asset", "%d assets"], "subrentals" => ["1 " . $subrentals . " line", "%d " . $subrentals . " lines"], "sales" => ["1 sales line", "%d sales lines"],
        "crew" => ["1 crew assignment", "%d crew assignments"], "vacancies" => ["1 crew vacancy", "%d crew vacancies"], "finance" => ["1 payment received", "%d payments received"],
        "purchasing" => ["1 purchase order or vendor bill line", "%d purchase orders and vendor bill lines"], "files" => ["1 file", "%d files"], "notes" => ["1 note", "%d notes"],
        "subprojects" => ["a link to another project", "links to %d other projects"],
    ];
    $features = projectTypeFeatures($type);
    $current = projectTypeFeaturesOf($projectId) ?? projectTypeFeatures(null);
    $found = ["blocks" => [], "hides" => []];
    foreach (projectTypeDataCounts($instanceId, null, $projectId) as $feature => $count) {
        if ($current[$feature] and !$features[$feature]) $found[in_array($feature, PROJECT_TYPE_BLOCKING) ? "blocks" : "hides"][] = $count['items'] == 1 ? $words[$feature][0] : str_replace("%d", (string) $count['items'], $words[$feature][1]);
    }
    return array_map(fn($things) => count($things) == 0 ? null : (count($things) == 1 ? $things[0] : implode(", ", array_slice($things, 0, -1)) . " and " . end($things)), $found);
}
