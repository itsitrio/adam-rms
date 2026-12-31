<?php
// Test-only DB access for the e2e suite, so specs can check what a request did to the database.
//   php db.php snapshot <instances_id>  - every row belonging to a business, as JSON
//   php db.php query <sql> [<params json>] - runs one statement, prints the rows (SELECT) as JSON
$db = new PDO(
    "mysql:host=" . getenv('DB_HOSTNAME') . ";port=" . (getenv('DB_PORT') ?: 3306) . ";dbname=" . getenv('DB_DATABASE'),
    getenv('DB_USERNAME'),
    getenv('DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
function rows(string $sql, array $params = []): array {
    global $db;
    $statement = $db->prepare($sql);
    $statement->execute($params);
    return $statement->columnCount() ? $statement->fetchAll() : [];
}

if ($argv[1] === "query") {
    echo json_encode(rows($argv[2], json_decode($argv[3] ?? "[]", true)));
    exit;
}
if ($argv[1] !== "snapshot") exit("Unknown command\n");

$instance = (int) $argv[2];
$byInstance = ["instancePositions", "clients", "clientsBrands", "instancesAddresses", "crewRates", "locations", "manufacturers", "assetCategoriesGroups", "assetCategories", "assetTypes",
    "assetGroups", "assets", "projectsTypes", "projectsStatuses", "assetsAssignmentsStatus", "projects", "maintenanceJobs",
    "maintenanceJobsStatuses", "assetHolds", "assetsMovements", "cmsPages", "modules", "signupCodes", "s3files", "usersPersonas", "expenses", "liabilities", "dashboardLayouts", "sidebarLayouts", "betaFeaturesInstances", "betaFeaturesUsers", "projectsListViews", "projectsQuoteGroupTemplates", "documents", "vendors", "purchaseOrders", "purchaseOrderTemplates", "vendorBills", "vendorPayments"];
$children = [ // table => SQL picking the rows that belong to the business through a parent row
    "assetsBarcodes" => "assets_id IN (SELECT assets_id FROM assets WHERE instances_id = ?)",
    "vendorPaperwork" => "vendors_id IN (SELECT vendors_id FROM vendors WHERE instances_id = ?)",
    "purchaseOrderLines" => "purchaseOrders_id IN (SELECT purchaseOrders_id FROM purchaseOrders WHERE instances_id = ?)",
    "purchaseOrderReceipts" => "purchaseOrders_id IN (SELECT purchaseOrders_id FROM purchaseOrders WHERE instances_id = ?)",
    "purchaseOrderReceiptLines" => "purchaseOrderReceipts_id IN (SELECT purchaseOrderReceipts_id FROM purchaseOrderReceipts JOIN purchaseOrders USING (purchaseOrders_id) WHERE instances_id = ?)",
    "vendorBillLines" => "vendorBills_id IN (SELECT vendorBills_id FROM vendorBills WHERE instances_id = ?)",
    "vendorPaymentAllocations" => "vendorPayments_id IN (SELECT vendorPayments_id FROM vendorPayments WHERE instances_id = ?)",
    "purchaseOrderEmails" => "purchaseOrders_id IN (SELECT purchaseOrders_id FROM purchaseOrders WHERE instances_id = ?)",
    "assetsBarcodesScans" => "assetsBarcodes_id IN (SELECT assetsBarcodes_id FROM assetsBarcodes JOIN assets USING (assets_id) WHERE instances_id = ?)",
    "assetsAssignments" => "projects_id IN (SELECT projects_id FROM projects WHERE instances_id = ?)",
    "projectsNotes" => "projects_id IN (SELECT projects_id FROM projects WHERE instances_id = ?)",
    "payments" => "projects_id IN (SELECT projects_id FROM projects WHERE instances_id = ?)",
    "liabilityTransactions" => "liabilities_id IN (SELECT liabilities_id FROM liabilities WHERE instances_id = ?)",
    "projectsQuoteSections" => "projects_id IN (SELECT projects_id FROM projects WHERE instances_id = ?)",
    "projectsQuoteGroups" => "projects_id IN (SELECT projects_id FROM projects WHERE instances_id = ?)",
    "projectsQuoteDemand" => "projects_id IN (SELECT projects_id FROM projects WHERE instances_id = ?)",
    "projectsQuoteSectionGroups" => "projectsQuoteSections_id IN (SELECT projectsQuoteSections_id FROM projectsQuoteSections JOIN projects USING (projects_id) WHERE instances_id = ?)",
    "projectsQuoteLines" => "projects_id IN (SELECT projects_id FROM projects WHERE instances_id = ?)",
    "projectsQuoteAllocations" => "projectsQuoteSections_id IN (SELECT projectsQuoteSections_id FROM projectsQuoteSections JOIN projects USING (projects_id) WHERE instances_id = ?)",
    "projectsQuotePlacements" => "projects_id IN (SELECT projects_id FROM projects WHERE instances_id = ?)",
    "projectsFinanceCache" => "projects_id IN (SELECT projects_id FROM projects WHERE instances_id = ?)",
    "crewAssignments" => "projects_id IN (SELECT projects_id FROM projects WHERE instances_id = ?)",
    "projectsVacantRoles" => "projects_id IN (SELECT projects_id FROM projects WHERE instances_id = ?)",
    "projectsVacantRolesApplications" => "projectsVacantRoles_id IN (SELECT projectsVacantRoles_id FROM projectsVacantRoles JOIN projects USING (projects_id) WHERE instances_id = ?)",
    "assetsPurchaseBatches" => "assets_id IN (SELECT assets_id FROM assets WHERE instances_id = ?)",
    "maintenanceJobsAssets" => "maintenanceJobs_id IN (SELECT maintenanceJobs_id FROM maintenanceJobs WHERE instances_id = ?)",
    "maintenanceJobsMessages" => "maintenanceJobs_id IN (SELECT maintenanceJobs_id FROM maintenanceJobs WHERE instances_id = ?)",
    "cmsPagesDrafts" => "cmsPages_id IN (SELECT cmsPages_id FROM cmsPages WHERE instances_id = ?)",
    "modulesSteps" => "modules_id IN (SELECT modules_id FROM modules WHERE instances_id = ?)",
    "userModules" => "modules_id IN (SELECT modules_id FROM modules WHERE instances_id = ?)",
    "userModulesCertifications" => "modules_id IN (SELECT modules_id FROM modules WHERE instances_id = ?)",
    "locationsBarcodes" => "locations_id IN (SELECT locations_id FROM locations WHERE instances_id = ?)",
    "userInstances" => "instancePositions_id IN (SELECT instancePositions_id FROM instancePositions WHERE instances_id = ?)",
    // The business's users, minus the columns that change when they (or anyone) logs in
    "users" => "users_userid IN (SELECT users_userid FROM userInstances JOIN instancePositions USING (instancePositions_id) WHERE instances_id = ?)",
];
// The queries below have no ORDER BY and MySQL may return the same rows in another order from one call to the next,
// so put them in a fixed one: by first column (the primary key, but for users), then by the whole row
function sorted(array $rows): array {
    usort($rows, fn($a, $b) => reset($a) <=> reset($b) ?: json_encode($a) <=> json_encode($b));
    return $rows;
}
$snapshot = ["data" => ["instances" => rows("SELECT * FROM instances WHERE instances_id = ?", [$instance])]];
foreach ($byInstance as $table) $snapshot["data"][$table] = sorted(rows("SELECT * FROM `$table` WHERE instances_id = ?", [$instance]));
foreach ($children as $table => $where) $snapshot["data"][$table] = sorted(rows("SELECT * FROM `$table` WHERE $where", [$instance]));
foreach ($snapshot["data"]["users"] as &$user) unset($user["users_selectedInstanceIDLast"]);
// History shown on the project and maintenance job pages: some requests (quick comments, re-setting a value) only show up here
$snapshot["history"] = rows("SELECT auditLog_id, auditLog_actionType, auditLog_actionData, users_userid, projects_id, auditLog_targetID FROM auditLog
    WHERE projects_id IN (SELECT projects_id FROM projects WHERE instances_id = ?)
    OR (auditLog_actionTable = 'maintenanceJobs' AND auditLog_targetID IN (SELECT maintenanceJobs_id FROM maintenanceJobs WHERE instances_id = ?))
    ORDER BY auditLog_id", [$instance, $instance]);
echo json_encode($snapshot);
