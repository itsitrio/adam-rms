<?php
// Test-only: creates (or resets) two businesses, A and B, each with its own users and one record of
// every major type, for the tenant isolation and permission tests. Never run this against a real database.
//
// Every run puts the rows back to the values below (un-deleting, un-archiving, renaming...), so it's
// idempotent and also undoes what a test did to them. Rows are found by a natural key (a name, plus the business), or
// by the ID the previous run printed when that's passed in, so their IDs stay the same between runs on the same
// database even after a test renames a record. Rows tests add (notes, payments...) are left alone.
//
// Prints the IDs as JSON for e2e/tenants.ts. Every name in business X contains the marker
// "E2E_TENANT_X_SECRET", so a test can spot X's data in any response by searching for it.
$db = new PDO(
    "mysql:host=" . getenv('DB_HOSTNAME') . ";port=" . (getenv('DB_PORT') ?: 3306) . ";dbname=" . getenv('DB_DATABASE'),
    getenv('DB_USERNAME'),
    getenv('DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
require __DIR__ . '/../../src/common/libs/Auth/instanceActions.php';

// The IDs printed by the previous run in this test run (passed back by e2e/tenants.ts), so a row is found
// again even after a test has changed the columns it would otherwise be found by
$previous = isset($argv[1]) ? json_decode($argv[1], true) : null;

/**
 * Finds the row — by the ID it had last time ($rememberedId) if it still exists, else by matching $key —
 * or inserts one, then sets $key and $values on it. Returns its ID.
 */
function upsert(string $table, string $idColumn, array $key, array $values = [], ?int $rememberedId = null): int {
    global $db;
    $id = false;
    if ($rememberedId) {
        $statement = $db->prepare("SELECT `$idColumn` FROM `$table` WHERE `$idColumn` = ?");
        $statement->execute([$rememberedId]);
        $id = $statement->fetchColumn();
        if ($id !== false) $values = $key + $values;
    }
    if ($id === false) {
        $where = implode(" AND ", array_map(fn($column) => "`$column` <=> ?", array_keys($key)));
        $statement = $db->prepare("SELECT `$idColumn` FROM `$table` WHERE $where ORDER BY `$idColumn` LIMIT 1");
        $statement->execute(array_values($key));
        $id = $statement->fetchColumn();
    }
    if ($id === false) {
        $row = $key + $values;
        $columns = implode(",", array_map(fn($column) => "`$column`", array_keys($row)));
        $db->prepare("INSERT INTO `$table` ($columns) VALUES (" . implode(",", array_fill(0, count($row), "?")) . ")")
            ->execute(array_values($row));
        return (int) $db->lastInsertId();
    }
    if ($values) {
        $set = implode(",", array_map(fn($column) => "`$column` = ?", array_keys($values)));
        $db->prepare("UPDATE `$table` SET $set WHERE `$idColumn` = ?")->execute([...array_values($values), $id]);
    }
    return (int) $id;
}

// Same salts and hash as the super admin in seed.php, so every user's password is "password!"
$credentials = [
    "users_salty1" => "8smqAFD9",
    "users_password" => "fa5a51baef12914c7f2e0e1176a030bf086d26edae298c25d5f84c90bc72ecd7",
    "users_salty2" => "uOhfrOCW",
    "users_hash" => "sha256",
    "users_changepass" => 0, "users_suspended" => 0, "users_deleted" => 0, "users_emailVerified" => 1,
];

// With DEV_MODE=true every page and API call needs the USE-DEV server permission, so give the
// tenant users a server position with only that (the super admin's position has everything)
$devGroup = upsert("positionsGroups", "positionsGroups_id", ["positionsGroups_name" => "E2E dev site access"], ["positionsGroups_actions" => "USE-DEV"]);
$devPosition = upsert("positions", "positions_id", ["positions_displayName" => "E2E tenant user"], ["positions_positionsGroups" => (string) $devGroup, "positions_rank" => 99]);

// $rememberedId is the ID the user had last time: a test may have changed their email (the SQL-injection sweep does, through
// account/basicDetails.php), and looking them up by email alone would then make a second user and leave the tests
// holding the first one's ID
function user(string $email, string $name1, string $name2, ?int $rememberedId = null): int {
    global $db, $credentials, $devPosition;
    $id = upsert("users", "users_userid", ["users_email" => $email], [
        "users_username" => strstr($email, "@", true), "users_name1" => $name1, "users_name2" => $name2,
        "users_created" => "2024-01-01 00:00:00", "users_selectedInstanceIDLast" => null, "users_assetGroupsWatching" => null,
        "users_thumbnail" => null, "users_notificationSettings" => null, "users_oauth_googleid" => null, "users_oauth_microsoftid" => null, "users_dark_mode" => 0, "users_region" => null, "users_instanceOnLogin" => "last", "users_homeInstanceID" => null, "users_widgets" => null, "users_calendarHash" => null, "users_termsAccepted" => null,
    ] + $credentials, $rememberedId);
    // Too many recent failed logins (e.g. from a manual attempt) would block the tests from logging in
    $db->prepare("DELETE FROM loginAttempts WHERE loginAttempts_textEntered = ?")->execute([$email]);
    // A test may have turned on two-step verification, which would stop the others logging in with just a password
    $db->prepare("UPDATE usersMfaTotp SET usersMfaTotp_deleted = 1 WHERE users_userid = ?")->execute([$id]);
    $db->prepare("UPDATE usersMfaRecoveryCodes SET usersMfaRecoveryCodes_deleted = 1 WHERE users_userid = ?")->execute([$id]);
    $db->prepare("UPDATE usersPasskeys SET usersPasskeys_deleted = 1 WHERE users_userid = ?")->execute([$id]);
    $db->prepare("UPDATE usersMfaDevices SET usersMfaDevices_deleted = 1 WHERE users_userid = ?")->execute([$id]);
    // Auth adds up every server position a user has, so remove any others
    $db->prepare("DELETE FROM userPositions WHERE users_userid = ? AND (positions_id IS NULL OR positions_id != ?)")->execute([$id, $devPosition]);
    upsert("userPositions", "userPositions_id", ["users_userid" => $id, "positions_id" => $devPosition], [
        "userPositions_show" => 1, "userPositions_extraPermissions" => null,
    ]);
    return $id;
}

// Permissions for the "limited" user in each business: enough to view projects and assets, nothing that changes anything
const LIMITED_PERMISSIONS = ["PROJECTS:VIEW", "ASSETS:ASSET_TYPES:VIEW", "CLIENTS:VIEW", "LOCATIONS:VIEW", "MAINTENANCE_JOBS:VIEW"];

function tenant(string $letter): array {
    global $db, $instanceActions, $previous;
    $marker = "E2E_TENANT_{$letter}_SECRET";
    $lower = strtolower($letter);
    $t = ["marker" => $marker];
    $remembered = $previous[$lower] ?? [];

    $t['instanceId'] = $instance = upsert("instances", "instances_id", ["instances_name" => "$marker Ltd"], [
        "instances_deleted" => 0, "instances_suspended" => 0, "instances_suspendedReason" => null,
        "instances_address" => "$marker address", "instances_email" => "e2e-tenant-$lower@example.com",
        "instances_config_currency" => "GBP", "instances_config_massUnit" => "kg", "instances_config_region" => "GB", "instances_mfaRequired" => 0, "instances_mfaRememberDays" => 30, "instances_config_paymentDueDays" => 30, "instances_config_documents" => null, "instances_storageLimit" => 0, "instances_storageEnabled" => 1,
        "instances_assetLimit" => 0, "instances_userLimit" => 0, "instances_projectLimit" => 0,
        "instances_calendarConfig" => '{"showProjectStatus":true,"showSubProjects":true,"useCustomWeekNumbers":true,"defaultView":"dayGridMonth"}',
        "instances_calendarHash" => "e2e-calendar-hash-$lower", "instances_publicConfig" => null, "instances_trustedDomains" => null,
        "instances_dashboardNotice" => null,
    ]);
    // Nobody in the business has arranged their dashboard, and it has no default
    $db->prepare("DELETE FROM dashboardLayouts WHERE instances_id = ?")->execute([$instance]);
    // Nor their sidebar
    $db->prepare("DELETE FROM sidebarLayouts WHERE instances_id = ?")->execute([$instance]);
    // Nor has it, or anyone in it, any beta features
    $db->prepare("DELETE FROM betaFeaturesInstances WHERE instances_id = ?")->execute([$instance]);
    $db->prepare("DELETE FROM betaFeaturesUsers WHERE instances_id = ?")->execute([$instance]);

    $fullPosition = upsert("instancePositions", "instancePositions_id", ["instances_id" => $instance, "instancePositions_displayName" => "$marker full access"], [
        "instancePositions_rank" => 1, "instancePositions_deleted" => 0, "instancePositions_actions" => implode(",", array_keys($instanceActions)), "cmsPages_id" => null,
    ]);
    $limitedPosition = upsert("instancePositions", "instancePositions_id", ["instances_id" => $instance, "instancePositions_displayName" => "$marker limited"], [
        "instancePositions_rank" => 2, "instancePositions_deleted" => 0, "instancePositions_actions" => implode(",", LIMITED_PERMISSIONS), "cmsPages_id" => null,
    ]);
    $t['positions'] = ["full" => $fullPosition, "limited" => $limitedPosition];

    $t['users'] = [];
    // "deleted" is a soft-deleted account, which (like src/api/account/softDelete.php leaves it) still has its membership
    foreach (["full" => $fullPosition, "limited" => $limitedPosition, "deleted" => $limitedPosition] as $kind => $position) {
        $email = "e2e_tenant_{$lower}_{$kind}@example.com";
        $userId = user($email, ucfirst($kind), "$marker user", $remembered['users'][$kind]['id'] ?? null);
        // Remove any other membership (another business, or another position in this one), then add the intended one
        $db->prepare("UPDATE userInstances SET userInstances_deleted = 1 WHERE users_userid = ? AND instancePositions_id != ?")
            ->execute([$userId, $position]);
        $membershipId = upsert("userInstances", "userInstances_id", ["users_userid" => $userId, "instancePositions_id" => $position], [
            "userInstances_deleted" => 0, "userInstances_archived" => null, "userInstances_extraPermissions" => null, "userInstances_documentDefaults" => null, "userInstances_label" => "$marker $kind",
        ], $kind === "deleted" ? ($remembered['deletedMembershipId'] ?? null) : null);
        // A test may have had the user leave and join again, leaving a second membership with the same role
        $db->prepare("UPDATE userInstances SET userInstances_deleted = 1 WHERE users_userid = ? AND userInstances_id != ?")->execute([$userId, $membershipId]);
        $t['users'][$kind] = ["id" => $userId, "email" => $email];
        if ($kind === "deleted") $t['deletedMembershipId'] = $membershipId;
    }
    $db->prepare("UPDATE users SET users_deleted = 1 WHERE users_userid = ?")->execute([$t['users']['deleted']['id']]);
    $manager = $t['users']['full']['id'];

    $t['clientId'] = upsert("clients", "clients_id", ["instances_id" => $instance, "clients_email" => "client-$lower@example.com"], [
        "clients_name" => "$marker client", "clients_deleted" => 0, "clients_archived" => 0, "clients_notes" => "$marker client notes",
        "clients_website" => null, "clients_address" => null, "clients_phone" => null,
    ], $remembered['clientId'] ?? null);
    $t['clientBrandId'] = upsert("clientsBrands", "clientsBrands_id", ["instances_id" => $instance, "clientsBrands_notes" => "$marker brand notes"], [
        "clients_id" => $t['clientId'], "clientsBrands_name" => "$marker brand", "clientsBrands_deleted" => 0,
    ], $remembered['clientBrandId'] ?? null);
    // A vendor that isn't linked to a client
    $t['vendorId'] = upsert("vendors", "vendors_id", ["instances_id" => $instance, "vendors_email" => "vendor-$lower@example.com"], [
        "vendors_name" => "$marker vendor", "vendors_contactName" => "$marker vendor contact", "vendors_notes" => "$marker vendor notes", "vendors_terms" => "Net 30",
        "vendors_phone" => null, "vendors_website" => null, "vendors_address" => null, "vendors_archived" => 0, "vendors_deleted" => 0,
        "clients_id" => null, "vendors_syncWithClient" => 0, "vendors_isCarrier" => 0, "users_userid" => null,
    ], $remembered['vendorId'] ?? null);
    // Only seen once a test turns vendor paperwork on (instances_config_documents)
    $t['vendorPaperworkId'] = upsert("vendorPaperwork", "vendorPaperwork_id", ["vendors_id" => $t['vendorId'], "vendorPaperwork_notes" => "$marker paperwork notes"], [
        "vendorPaperwork_type" => "other", "vendorPaperwork_label" => "$marker license", "s3files_id" => null, "vendorPaperwork_received" => "2024-01-02", "vendorPaperwork_expires" => null,
        "users_userid" => $manager, "vendorPaperwork_created" => "2024-01-02 00:00:00", "vendorPaperwork_deleted" => 0,
    ], $remembered['vendorPaperworkId'] ?? null);
    // One a test made by copying the client, or linked to it
    $db->prepare("DELETE FROM vendors WHERE instances_id = ? AND vendors_id != ? AND clients_id = ?")->execute([$instance, $t['vendorId'], $t['clientId']]);
    // An address besides the main one, which no project uses until a test chooses it
    $t['businessAddressId'] = upsert("instancesAddresses", "instancesAddresses_id", ["instances_id" => $instance, "instancesAddresses_name" => "$marker warehouse"], [
        "instancesAddresses_address" => "$marker warehouse address", "instancesAddresses_phone" => null, "instancesAddresses_email" => null, "instancesAddresses_deleted" => 0,
    ], $remembered['businessAddressId'] ?? null);
    $t['locationId'] = upsert("locations", "locations_id", ["instances_id" => $instance, "locations_notes" => "$marker location notes"], [
        "locations_name" => "$marker location", "clients_id" => $t['clientId'], "locations_deleted" => 0, "locations_archived" => 0,
        "locations_subOf" => null, "locations_address" => "$marker location address",
    ], $remembered['locationId'] ?? null);
    $t['locationBarcodeValue'] = "E2E{$letter}LOCATION0001";
    $t['locationBarcodeId'] = upsert("locationsBarcodes", "locationsBarcodes_id", ["locationsBarcodes_value" => $t['locationBarcodeValue']], [
        "locations_id" => $t['locationId'], "locationsBarcodes_type" => "CODE_128", "locationsBarcodes_notes" => "$marker location barcode",
        "locationsBarcodes_added" => "2024-01-01 00:00:00", "locationsBarcodes_deleted" => 0,
    ], $remembered['locationBarcodeId'] ?? null);
    $t['manufacturerId'] = upsert("manufacturers", "manufacturers_id", ["instances_id" => $instance, "manufacturers_notes" => "e2e-$lower"], [
        "manufacturers_name" => "$marker manufacturer", "manufacturers_website" => null,
    ], $remembered['manufacturerId'] ?? null);
    $t['categoryGroupId'] = upsert("assetCategoriesGroups", "assetCategoriesGroups_id", ["instances_id" => $instance, "assetCategoriesGroups_fontAwesome" => "e2e-$lower"], [
        "assetCategoriesGroups_name" => "$marker category group", "assetCategoriesGroups_order" => 99, "assetCategoriesGroups_deleted" => 0,
    ], $remembered['categoryGroupId'] ?? null);
    $t['categoryId'] = upsert("assetCategories", "assetCategories_id", ["instances_id" => $instance, "assetCategories_fontAwesome" => "e2e-$lower"], [
        "assetCategories_name" => "$marker category", "assetCategoriesGroups_id" => $t['categoryGroupId'], "assetCategories_rank" => 99, "assetCategories_deleted" => 0,
    ], $remembered['categoryId'] ?? null);
    $t['assetTypeId'] = upsert("assetTypes", "assetTypes_id", ["instances_id" => $instance, "assetTypes_productLink" => "https://example.com/e2e-$lower"], [
        "assetTypes_name" => "$marker asset type", "assetTypes_description" => "$marker asset type description",
        "assetCategories_id" => $t['categoryId'], "manufacturers_id" => $t['manufacturerId'], "assetTypes_definableFields" => ",,,,,,,,,",
        "assetTypes_mass" => 1, "assetTypes_value" => 10000, "assetTypes_dayRate" => 1000, "assetTypes_weekRate" => 3000, "assetTypes_inserted" => "2024-01-01 00:00:00",
    ], $remembered['assetTypeId'] ?? null);
    $t['assetGroupId'] = upsert("assetGroups", "assetGroups_id", ["instances_id" => $instance, "assetGroups_description" => "e2e-$lower"], [
        "assetGroups_name" => "$marker asset group", "assetGroups_deleted" => 0, "users_userid" => null,
    ], $remembered['assetGroupId'] ?? null);
    $t['assetTag'] = "E2E-$letter-0001";
    $t['assetId'] = upsert("assets", "assets_id", ["instances_id" => $instance, "assets_tag" => $t['assetTag']], [
        "assetTypes_id" => $t['assetTypeId'], "assets_notes" => "$marker asset notes", "assets_deleted" => 0, "assets_archived" => null,
        "assets_endDate" => null, "assets_linkedTo" => null, "assets_assetGroups" => (string) $t['assetGroupId'], "assets_storageLocation" => null,
        "assets_value" => null, "assets_dayRate" => null, "assets_weekRate" => null, "assets_mass" => null, "assets_showPublic" => 0,
        "asset_definableFields_1" => null, "assets_inserted" => "2024-01-01 00:00:00",
    ], $remembered['assetId'] ?? null);
    // Same type, not on any project: what swap.php and substitutions.php offer in place of the asset above
    $t['spareAssetTag'] = "E2E-$letter-0002";
    $t['spareAssetId'] = upsert("assets", "assets_id", ["instances_id" => $instance, "assets_tag" => $t['spareAssetTag']], [
        "assetTypes_id" => $t['assetTypeId'], "assets_notes" => "$marker spare asset notes", "assets_deleted" => 0, "assets_archived" => null,
        "assets_endDate" => null, "assets_linkedTo" => null, "assets_assetGroups" => null, "assets_storageLocation" => null,
        "assets_value" => null, "assets_dayRate" => null, "assets_weekRate" => null, "assets_mass" => null, "assets_showPublic" => 0,
        "asset_definableFields_1" => null, "assets_inserted" => "2024-01-01 00:00:00",
    ], $remembered['spareAssetId'] ?? null);
    $t['barcodeValue'] = "E2E{$letter}BARCODE0001";
    $t['barcodeId'] = upsert("assetsBarcodes", "assetsBarcodes_id", ["assetsBarcodes_value" => $t['barcodeValue']], [
        "assets_id" => $t['assetId'], "assetsBarcodes_type" => "CODE_128", "assetsBarcodes_notes" => "$marker barcode",
        "assetsBarcodes_added" => "2024-01-01 00:00:00", "assetsBarcodes_deleted" => 0,
    ], $remembered['barcodeId'] ?? null);

    // A file attached to the asset type (s3files type 3). Nothing is uploaded: the tests only read and change the row.
    $t['fileId'] = upsert("s3files", "s3files_id", ["instances_id" => $instance, "s3files_filename" => "e2e-tenant-$lower-file"], [
        "s3files_path" => "e2e", "s3files_name" => "$marker file", "s3files_extension" => "pdf", "s3files_original_name" => "e2e.pdf",
        "s3files_meta_size" => 1, "s3files_meta_public" => 0, "s3files_shareKey" => null, "s3files_meta_type" => 3,
        "s3files_meta_subType" => $t['assetTypeId'], "users_userid" => $manager, "s3files_meta_deleteOn" => null, "s3files_meta_physicallyStored" => 1,
    ], $remembered['fileId'] ?? null);
    $projectTypeDefaults = ["projectsTypes_deleted" => 0, "projectsTypes_description" => null, "projectsTypes_color" => null, "projectsTypes_startStatus" => null, "projectsTypes_default" => 0, "projectsTypes_retired" => 0];
    foreach (["finance", "files", "assets", "client", "venue", "notes", "crew", "delivery", "subrentals", "sales", "vacancies", "purchasing", "subprojects"] as $feature) $projectTypeDefaults["projectsTypes_config_$feature"] = 1;
    $t['projectTypeId'] = upsert("projectsTypes", "projectsTypes_id", ["instances_id" => $instance, "projectsTypes_name" => "$marker project type"], $projectTypeDefaults, $remembered['projectTypeId'] ?? null);
    // Those projectTypes/starters.php adds, so it adds them again
    $db->prepare("DELETE t FROM projectsTypes t LEFT JOIN projects p ON p.projectsTypes_id = t.projectsTypes_id WHERE t.instances_id = ? AND t.projectsTypes_name IN ('Full Project', 'Dry Rental', 'Talent Only', 'Asset Sale', 'Internal') AND p.projects_id IS NULL")->execute([$instance]);
    foreach (["first" => 0, "second" => 1, "spare" => 2] as $name => $rank) {
        $t['projectStatusIds'][$name] = upsert("projectsStatuses", "projectsStatuses_id", ["instances_id" => $instance, "projectsStatuses_name" => "$marker status $name"], [
            "projectsStatuses_description" => "$marker", "projectsStatuses_foregroundColour" => "#000000", "projectsStatuses_backgroundColour" => "#ffffff",
            "projectsStatuses_rank" => $rank, "projectsStatuses_assetsReleased" => 0, "projectsStatuses_default" => $name == "first" ? 1 : 0, "projectsStatuses_retired" => 0, "projectsStatuses_parent" => null, "projectsStatuses_deleted" => 0,
        ], $remembered['projectStatusIds'][$name] ?? null);
    }
    $t['assignmentStatusId'] = upsert("assetsAssignmentsStatus", "assetsAssignmentsStatus_id", ["instances_id" => $instance, "assetsAssignmentsStatus_name" => "$marker picked"], [
        "assetsAssignmentsStatus_order" => 0, "assetsAssignmentsStatus_deleted" => 0,
    ], $remembered['assignmentStatusId'] ?? null);
    // One no asset has, so it can be deleted
    $t['unusedAssignmentStatusId'] = upsert("assetsAssignmentsStatus", "assetsAssignmentsStatus_id", ["instances_id" => $instance, "assetsAssignmentsStatus_name" => "$marker unused"], [
        "assetsAssignmentsStatus_order" => 1, "assetsAssignmentsStatus_deleted" => 0,
    ], $remembered['unusedAssignmentStatusId'] ?? null);
    $project = [
        "projects_manager" => $manager, "projects_deleted" => 0, "projects_archived" => 0, "clients_id" => $t['clientId'], "clientsBrands_id" => $t['clientBrandId'], "locations_id" => $t['locationId'], "instancesAddresses_id" => null,
        "projectsStatuses_id" => $t['projectStatusIds']['first'], "projectsTypes_id" => $t['projectTypeId'], "projects_status_follow_parent" => 0,
        "projects_invoiceNotes" => "$marker invoice notes", "projects_deliveryNotes" => "$marker delivery notes", "projects_callSheetNotes" => "$marker call sheet notes",
        "projects_dates_use_start" => "2030-01-02 09:00:00", "projects_dates_use_end" => "2030-01-04 18:00:00",
        "projects_dates_deliver_start" => "2030-01-01 09:00:00", "projects_dates_deliver_end" => "2030-01-05 18:00:00",
        "projects_dates_finances_days" => null, "projects_dates_finances_weeks" => null, "projects_defaultDiscount" => 0,
        "projects_paymentDueDate" => null, "projects_collectionStatus" => null, "projects_invoiceIssueDate" => null, "projects_invoiceDueDate" => null, "projects_invoiceTermsDays" => null,
    ];
    $t['projectId'] = upsert("projects", "projects_id", ["instances_id" => $instance, "projects_description" => "$marker project description"],
        ["projects_name" => "$marker project", "projects_created" => "2024-01-01 00:00:00", "projects_parent_project_id" => null] + $project, $remembered['projectId'] ?? null);
    $t['subProjectId'] = upsert("projects", "projects_id", ["instances_id" => $instance, "projects_description" => "$marker sub-project description"],
        ["projects_name" => "$marker sub-project", "projects_created" => "2024-01-01 00:00:00", "projects_parent_project_id" => $t['projectId']] + $project, $remembered['subProjectId'] ?? null);

    // The finance cache the project page and the payment/asset endpoints read and adjust
    foreach (["projectId", "subProjectId"] as $project) {
        upsert("projectsFinanceCache", "projectsFinanceCache_id", ["projects_id" => $t[$project]], [
            "projectsFinanceCache_timestamp" => "2024-01-01 00:00:00", "projectsFinanceCache_timestampUpdated" => null,
            "projectsFinanceCache_equipmentSubTotal" => 0, "projectsFinanceCache_equiptmentDiscounts" => 0, "projectsFinanceCache_equiptmentTotal" => 0,
            "projectsFinanceCache_salesTotal" => 0, "projectsFinanceCache_staffTotal" => 0, "projectsFinanceCache_externalHiresTotal" => 0,
            "projectsFinanceCache_paymentsReceived" => 0, "projectsFinanceCache_grandTotal" => 0, "projectsFinanceCache_value" => 0, "projectsFinanceCache_mass" => 0,
        ]);
    }
    $t['assignmentId'] = upsert("assetsAssignments", "assetsAssignments_id", ["assets_id" => $t['assetId'], "projects_id" => $t['projectId']], [
        "assetsAssignments_comment" => "$marker assignment comment", "assetsAssignments_customPrice" => 0, "assetsAssignments_discount" => 0,
        "assetsAssignments_deleted" => 0, "assetsAssignmentsStatus_id" => null, "assetsAssignments_linkedTo" => null,
        // No saved rates, so it's priced at the asset's current rates until refreshRates.php saves them
        "assetsAssignments_dayRate" => null, "assetsAssignments_weekRate" => null,
    ], $remembered['assignmentId'] ?? null);
    // Tests assign the spare asset (assign.php); it starts off free
    $db->prepare("UPDATE assetsAssignments SET assetsAssignments_deleted = 1 WHERE assets_id = ? AND assetsAssignments_id != ?")->execute([$t['spareAssetId'], $t['assignmentId']]);
    // Quick comments are stored in the audit log
    upsert("auditLog", "auditLog_id", ["projects_id" => $t['projectId'], "auditLog_actionType" => "QUICKCOMMENT", "auditLog_actionData" => "$marker quick comment"], [
        "auditLog_actionTable" => "projects", "users_userid" => $manager, "auditLog_deleted" => 0, "auditLog_timestamp" => "2024-01-01 00:00:00",
    ]);
    $t['noteId'] = upsert("projectsNotes", "projectsNotes_id", ["projects_id" => $t['projectId'], "projectsNotes_title" => "$marker note"], [
        "projectsNotes_text" => "$marker note text", "projectsNotes_userid" => $manager, "projectsNotes_deleted" => 0,
    ], $remembered['noteId'] ?? null);
    $t['paymentId'] = upsert("payments", "payments_id", ["projects_id" => $t['projectId'], "payments_reference" => "$marker payment"], [
        "payments_amount" => 1234, "payments_quantity" => 1, "payments_type" => 1, "payments_date" => "2024-01-01 00:00:00",
        "payments_supplier" => null, "payments_method" => null, "payments_comment" => "$marker payment comment", "payments_deleted" => 0,
    ], $remembered['paymentId'] ?? null);
    // An overhead, dated today so it's in every report's default period
    $t['expenseId'] = upsert("expenses", "expenses_id", ["instances_id" => $instance, "expenses_reference" => "$marker expense"], [
        "expenses_date" => date("Y-m-d"), "expenses_category" => "$marker expense category", "expenses_supplier" => "$marker expense supplier",
        "expenses_description" => "$marker expense description", "expenses_amount" => 4321, "expenses_deleted" => 0,
    ], $remembered['expenseId'] ?? null);
    // A loan with a repayment against it
    $t['liabilityId'] = upsert("liabilities", "liabilities_id", ["instances_id" => $instance, "liabilities_reference" => "$marker liability"], [
        "liabilities_name" => "$marker loan", "liabilities_type" => "LOAN", "liabilities_lender" => "$marker lender", "users_userid" => null,
        "liabilities_amount" => 100000, "liabilities_startDate" => "2024-01-01", "liabilities_interestRate" => null, "liabilities_repaymentAmount" => 10000,
        "liabilities_repaymentFrequency" => "MONTHLY", "liabilities_firstRepaymentDate" => "2024-02-01", "liabilities_endDate" => null,
        "liabilities_notes" => "$marker liability notes", "liabilities_deleted" => 0,
    ], $remembered['liabilityId'] ?? null);
    $t['liabilityTransactionId'] = upsert("liabilityTransactions", "liabilityTransactions_id", ["liabilities_id" => $t['liabilityId'], "liabilityTransactions_reference" => "$marker repayment"], [
        "liabilityTransactions_date" => "2024-02-01", "liabilityTransactions_type" => "REPAYMENT", "liabilityTransactions_amount" => 10000, "liabilityTransactions_interest" => 500,
        "liabilityTransactions_notes" => "$marker repayment notes", "liabilityTransactions_deleted" => 0,
    ], $remembered['liabilityTransactionId'] ?? null);
    // A quote heading with a note line under it, and nothing placed under it yet
    // A draft purchase order for the vendor and project, with its number and a line. Number 9000000 is far from any the counter gives out
    $t['purchaseOrderId'] = upsert("purchaseOrders", "purchaseOrders_id", ["instances_id" => $instance, "purchaseOrders_internalNotes" => "$marker purchase order internal notes"], [
        "purchaseOrders_type" => "labor", "purchaseOrders_status" => "draft", "purchaseOrders_statusBefore" => null, "purchaseOrders_revision" => 1, "projects_id" => $t['projectId'],
        "vendors_id" => $t['vendorId'], "purchaseOrders_payeeUser" => null, "purchaseOrders_payeeName" => "$marker payee", "purchaseOrders_payeeContact" => null, "purchaseOrders_payeeAddress" => null,
        "purchaseOrders_payeeEmail" => null, "purchaseOrders_payeePhone" => null, "locations_id" => $t['locationId'], "purchaseOrders_shipToName" => "$marker ship-to", "purchaseOrders_shipToAddress" => null,
        "purchaseOrders_orderDate" => "2030-01-02", "purchaseOrders_requiredDate" => null, "purchaseOrders_terms" => "Net 30", "purchaseOrders_vendorNotes" => null,
        "users_userid" => $manager, "purchaseOrders_accountManager" => $manager, "purchaseOrders_taxRate" => null, "purchaseOrders_taxAmount" => null, "purchaseOrders_shipping" => 0,
        "purchaseOrders_created" => "2024-01-01 00:00:00", "purchaseOrders_deleted" => 0,
    ], $remembered['purchaseOrderId'] ?? null);
    $t['purchaseOrderDocumentId'] = upsert("documents", "documents_id", ["instances_id" => $instance, "documents_number" => 9000000, "documents_revision" => 1], [
        "documents_type" => "poLabor", "documents_prefix" => "LPO-", "projects_id" => $t['projectId'], "purchaseOrders_id" => $t['purchaseOrderId'], "s3files_id" => null,
        "users_userid" => $manager, "documents_created" => "2024-01-01 00:00:00", "documents_reserved" => 0, "documents_deleted" => 0,
        "documents_total" => 90000, "documents_searchText" => "E2E-SEEDED\n$marker purchase order line",
    ], $remembered['purchaseOrderDocumentId'] ?? null);
    $db->prepare("UPDATE purchaseOrders SET documents_id = ? WHERE purchaseOrders_id = ?")->execute([$t['purchaseOrderDocumentId'], $t['purchaseOrderId']]);
    // What tests added to it
    $db->prepare("DELETE FROM documents WHERE purchaseOrders_id = ? AND documents_id != ?")->execute([$t['purchaseOrderId'], $t['purchaseOrderDocumentId']]);
    // A quote that was imported from an old PDF and isn't locked yet, and a delivery note that is
    $imported = ["documents_reserved" => 0, "documents_deleted" => 0, "projects_id" => $t['projectId'], "purchaseOrders_id" => null, "s3files_id" => null, "users_userid" => $manager, "documents_created" => "2020-01-01 00:00:00",
        "documents_snapshot" => null, "documents_searchText" => null, "documents_dueDate" => null, "documents_imported" => "2024-01-01 00:00:00", "documents_locked" => null, "documents_lockedUser" => null, "documents_importGroup" => null, "documents_statedTotal" => null];
    $t['importedQuoteId'] = upsert("documents", "documents_id", ["instances_id" => $instance, "documents_number" => 9000003, "documents_revision" => 1], [
        "documents_type" => "quote", "documents_prefix" => "Q-", "documents_total" => 100, "documents_status" => "sent",
    ] + $imported, $remembered['importedQuoteId'] ?? null);
    $t['importedNoteId'] = upsert("documents", "documents_id", ["instances_id" => $instance, "documents_number" => 9000004, "documents_revision" => 1], [
        "documents_type" => "deliveryNote", "documents_prefix" => "DN-", "documents_total" => null, "documents_status" => null, "documents_locked" => "2024-01-01 00:00:00",
    ] + $imported, $remembered['importedNoteId'] ?? null);
    // A quote with nothing on it, which nobody has accepted
    $t['quoteDocumentId'] = upsert("documents", "documents_id", ["instances_id" => $instance, "documents_number" => 9000001, "documents_revision" => 1], [
        "documents_type" => "quote", "documents_prefix" => "Q-", "projects_id" => $t['projectId'], "purchaseOrders_id" => null, "s3files_id" => null,
        "users_userid" => $manager, "documents_created" => "2024-01-01 00:00:00", "documents_reserved" => 0, "documents_deleted" => 0,
        "documents_snapshot" => json_encode(["version" => 1, "type" => "quote", "currency" => "GBP", "date" => "2024-01-01", "projects" => [], "subProjects" => false, "options" => [], "lines" => [], "totals" => ["equipment" => 0, "subHire" => 0, "sales" => 0, "staff" => 0, "total" => 0, "received" => 0]]),
        "documents_total" => 0, "documents_basedOn" => null, "documents_status" => null, "documents_acceptedDate" => null, "documents_acceptedName" => null, "documents_acceptedNote" => null, "documents_acceptedRecorded" => null, "documents_acceptedUser" => null,
    ], $remembered['quoteDocumentId'] ?? null);
    // An invoice of the sub-project that has been sent, which bills no lines
    $t['invoiceDocumentId'] = upsert("documents", "documents_id", ["instances_id" => $instance, "documents_number" => 9000002, "documents_revision" => 1], [
        "documents_type" => "invoice", "documents_prefix" => "INV-", "projects_id" => $t['subProjectId'], "purchaseOrders_id" => null, "s3files_id" => null,
        "users_userid" => $manager, "documents_created" => "2024-01-01 00:00:00", "documents_reserved" => 0, "documents_deleted" => 0,
        "documents_snapshot" => json_encode(["version" => 1, "type" => "invoice", "currency" => "GBP", "date" => "2024-01-01", "projects" => [["id" => (int) $t['subProjectId'], "name" => "$marker sub-project"]], "subProjects" => false, "options" => [], "lines" => [], "totals" => ["equipment" => 0, "subHire" => 0, "sales" => 0, "staff" => 0, "total" => 0, "received" => 0],
            "invoice" => ["method" => "full", "percent" => null, "billed" => [], "total" => 0, "credit" => 0, "basis" => ""]]),
        "documents_total" => 0, "documents_status" => "sent", "documents_kind" => "full", "documents_dueDate" => "2024-02-01", "documents_credit" => 0, "documents_creditHeld" => 0, "documents_billsProjects" => (string) $t['subProjectId'],
        "documents_voided" => null, "documents_voidReason" => null, "documents_voidUser" => null,
    ], $remembered['invoiceDocumentId'] ?? null);
    $t['purchaseOrderLineId'] = upsert("purchaseOrderLines", "purchaseOrderLines_id", ["purchaseOrders_id" => $t['purchaseOrderId'], "purchaseOrderLines_partNumber" => "E2E-SEEDED"], [
        "purchaseOrderLines_parent" => null, "purchaseOrderLines_order" => 0, "purchaseOrderLines_quantity" => 2, "purchaseOrderLines_description" => "$marker purchase order line", "purchaseOrderLines_notes" => null,
        "purchaseOrderLines_unit" => "hour", "purchaseOrderLines_timeQuantity" => 10, "purchaseOrderLines_rate" => 4500, "purchaseOrderLines_start" => null, "purchaseOrderLines_end" => null,
        "purchaseOrderLines_receivedQuantity" => 0, "purchaseOrderLines_deleted" => 0,
        "purchaseOrderLines_sourceType" => null, "purchaseOrderLines_sourceId" => null, "purchaseOrderLines_sourcePart" => null, "purchaseOrderLines_prevailing" => 0, "purchaseOrderLines_quotedRate" => null,
    ], $remembered['purchaseOrderLineId'] ?? null);
    $db->prepare("DELETE FROM purchaseOrderLines WHERE purchaseOrders_id = ? AND purchaseOrderLines_id != ?")->execute([$t['purchaseOrderId'], $t['purchaseOrderLineId']]);
    // A subrental that has partly come, with the vendor's invoice
    $t['subrentalOrderId'] = upsert("purchaseOrders", "purchaseOrders_id", ["instances_id" => $instance, "purchaseOrders_internalNotes" => "$marker subrental internal notes"], [
        "purchaseOrders_type" => "subrental", "purchaseOrders_status" => "partReceived", "purchaseOrders_statusBefore" => null, "purchaseOrders_revision" => 1, "projects_id" => null, "vendors_id" => null, "purchaseOrders_payeeName" => "$marker rental house",
        "purchaseOrders_taxRate" => null, "purchaseOrders_taxAmount" => null, "purchaseOrders_shipping" => 0, "users_userid" => $manager, "purchaseOrders_created" => "2024-01-01 00:00:00", "purchaseOrders_deleted" => 0,
    ], $remembered['subrentalOrderId'] ?? null);
    $t['subrentalLineId'] = upsert("purchaseOrderLines", "purchaseOrderLines_id", ["purchaseOrders_id" => $t['subrentalOrderId'], "purchaseOrderLines_partNumber" => "E2E-SEEDED"], [
        "purchaseOrderLines_parent" => null, "purchaseOrderLines_order" => 0, "purchaseOrderLines_quantity" => 5, "purchaseOrderLines_description" => "$marker rented thing", "purchaseOrderLines_rate" => 1000,
        "purchaseOrderLines_end" => "2036-12-01 12:00:00", "purchaseOrderLines_receivedQuantity" => 2, "purchaseOrderLines_returnedQuantity" => 0, "purchaseOrderLines_deleted" => 0,
    ], $remembered['subrentalLineId'] ?? null);
    $t['purchaseOrderReceiptId'] = upsert("purchaseOrderReceipts", "purchaseOrderReceipts_id", ["purchaseOrders_id" => $t['subrentalOrderId'], "purchaseOrderReceipts_note" => "$marker receipt note"], [
        "purchaseOrderReceipts_type" => "receipt", "purchaseOrderReceipts_date" => "2024-01-02", "users_userid" => $manager, "purchaseOrderReceipts_created" => "2024-01-02 00:00:00", "purchaseOrderReceipts_deleted" => 0,
        "purchaseOrderReceipts_reversed" => null, "purchaseOrderReceipts_reversedBy" => null, "purchaseOrderReceipts_reversedReason" => null,
    ], $remembered['purchaseOrderReceiptId'] ?? null);
    upsert("purchaseOrderReceiptLines", "purchaseOrderReceiptLines_id", ["purchaseOrderReceipts_id" => $t['purchaseOrderReceiptId'], "purchaseOrderLines_id" => $t['subrentalLineId']], ["purchaseOrderReceiptLines_quantity" => 2]);
    $db->prepare("DELETE FROM purchaseOrderReceipts WHERE purchaseOrders_id = ? AND purchaseOrderReceipts_id != ?")->execute([$t['subrentalOrderId'], $t['purchaseOrderReceiptId']]);
    // The vendor's bill for what came, one that is approved and isn't for a purchase order, and a credit from the same vendor
    //A template for purchase orders
    $t['purchaseOrderTemplateId'] = upsert("purchaseOrderTemplates", "purchaseOrderTemplates_id", ["instances_id" => $instance, "purchaseOrderTemplates_name" => "$marker template"], [
        "users_userid" => $manager, "purchaseOrderTemplates_type" => "goods", "purchaseOrderTemplates_created" => "2024-01-01 00:00:00", "purchaseOrderTemplates_deleted" => 0,
        "purchaseOrderTemplates_content" => json_encode(["fields" => ["purchaseOrders_type" => "goods", "purchaseOrders_payeeName" => "$marker template payee"], "lines" => [["purchaseOrderLines_description" => "$marker template line", "purchaseOrderLines_quantity" => 1, "subrows" => []]]]),
    ], $remembered['purchaseOrderTemplateId'] ?? null);
    $db->prepare("DELETE FROM purchaseOrderTemplates WHERE instances_id = ? AND purchaseOrderTemplates_id != ?")->execute([$instance, $t['purchaseOrderTemplateId']]);
    foreach (["vendorBillId" => ["invoice", "awaiting", 2000, $t['subrentalOrderId']], "approvedBillId" => ["repair bill", "approved", 1500, null]] as $key => [$name, $status, $amount, $order]) {
        $t[$key] = upsert("vendorBills", "vendorBills_id", ["instances_id" => $instance, "vendorBills_number" => "$marker $name"], [
            "vendors_id" => null, "vendorBills_payeeUser" => null, "vendorBills_payeeName" => "$marker rental house", "vendorBills_status" => $status, "vendorBills_statusReason" => null, "vendorBills_date" => "2024-01-03", "vendorBills_dueDate" => "2024-02-02",
            "vendorBills_terms" => "Net 30", "vendorBills_amount" => $amount, "vendorBills_tax" => null, "vendorBills_shipping" => null, "vendorBills_note" => "$marker invoice note", "users_userid" => $manager, "vendorBills_changedBy" => $manager,
            "vendorBills_approved" => $status == "approved" ? "2024-01-04 00:00:00" : null, "vendorBills_approvedBy" => $status == "approved" ? $manager : null, "vendorBills_created" => "2024-01-03 00:00:00", "vendorBills_deleted" => 0,
        ], $remembered[$key] ?? null);
        $db->prepare("DELETE FROM vendorBillLines WHERE vendorBills_id = ?")->execute([$t[$key]]);
        $db->prepare("INSERT INTO vendorBillLines (vendorBills_id, purchaseOrders_id, vendorBillLines_description, vendorBillLines_amount, vendorBillLines_total) VALUES (?, ?, ?, ?, ?)")->execute([$t[$key], $order, "$marker bill line", $amount, $amount]);
    }
    // So that tests can use the same numbers again
    $db->prepare("UPDATE vendorBills SET vendorBills_deleted = 1 WHERE instances_id = ? AND vendorBills_id NOT IN (?, ?)")->execute([$instance, $t['vendorBillId'], $t['approvedBillId']]);
    $t['vendorCreditId'] = upsert("vendorPayments", "vendorPayments_id", ["instances_id" => $instance, "vendorPayments_reference" => "$marker credit note"], [
        "vendorPayments_type" => "credit", "vendorPayments_payeeName" => "$marker rental house", "vendorPayments_date" => "2024-01-05", "vendorPayments_amount" => 500, "vendorPayments_note" => "$marker credit", "users_userid" => $manager, "vendorPayments_created" => "2024-01-05 00:00:00",
        "vendorPayments_deleted" => 0, "vendorPayments_voided" => null, "vendorPayments_voidedBy" => null, "vendorPayments_voidedReason" => null,
    ], $remembered['vendorCreditId'] ?? null);
    $db->prepare("DELETE FROM vendorPayments WHERE instances_id = ? AND vendorPayments_payeeName = ? AND vendorPayments_id != ?")->execute([$instance, "$marker rental house", $t['vendorCreditId']]);
    $db->prepare("DELETE FROM vendorPaymentAllocations WHERE vendorPayments_id = ?")->execute([$t['vendorCreditId']]);

    $t['quoteSectionId'] = upsert("projectsQuoteSections", "projectsQuoteSections_id", ["projects_id" => $t['projectId'], "projectsQuoteSections_name" => "$marker quote section"], [
        "projectsQuoteSections_rank" => 1, "projectsQuoteSections_deleted" => 0,
    ], $remembered['quoteSectionId'] ?? null);
    $t['quoteLineId'] = upsert("projectsQuoteLines", "projectsQuoteLines_id", ["projects_id" => $t['projectId'], "projectsQuoteLines_text" => "$marker quote line"], [
        "projectsQuoteSections_id" => $t['quoteSectionId'], "projectsQuoteLines_quantity" => 1, "projectsQuoteLines_price" => 0, "projectsQuoteLines_position" => null,
        "projectsQuoteLines_rank" => 1, "projectsQuoteLines_deleted" => 0,
    ], $remembered['quoteLineId'] ?? null);
    $db->prepare("DELETE FROM projectsQuoteAllocations WHERE projectsQuoteSections_id = ?")->execute([$t['quoteSectionId']]);
    $db->prepare("DELETE FROM projectsQuotePlacements WHERE projects_id = ?")->execute([$t['projectId']]);
    // The Quote Builder's group with that heading in it, and a template for groups
    $t['quoteGroupId'] = upsert("projectsQuoteGroups", "projectsQuoteGroups_id", ["projects_id" => $t['projectId'], "projectsQuoteGroups_name" => "$marker quote group"], [
        "projectsQuoteGroups_sectionsBefore" => 0, "projectsQuoteGroups_rank" => 0, "projectsQuoteGroups_deleted" => 0,
    ], $remembered['quoteGroupId'] ?? null);
    $db->prepare("REPLACE INTO projectsQuoteSectionGroups (projectsQuoteSections_id, projectsQuoteGroups_id) VALUES (?, ?)")->execute([$t['quoteSectionId'], $t['quoteGroupId']]);
    $t['quoteGroupTemplateId'] = upsert("projectsQuoteGroupTemplates", "projectsQuoteGroupTemplates_id", ["instances_id" => $instance, "projectsQuoteGroupTemplates_name" => "$marker group template"], [
        "projectsQuoteGroupTemplates_sections" => json_encode(["$marker template heading"]), "projectsQuoteGroupTemplates_deleted" => 0,
    ], $remembered['quoteGroupTemplateId'] ?? null);
    // Equipment the Quote Builder has noted the project is short of
    $t['quoteDemandId'] = upsert("projectsQuoteDemand", "projectsQuoteDemand_id", ["projects_id" => $t['projectId'], "assetTypes_id" => $t['assetTypeId']], [
        "projectsQuoteSections_id" => $t['quoteSectionId'], "projectsQuoteDemand_quantity" => 2, "users_userid" => null, "projectsQuoteDemand_timestamp" => "2030-01-01 09:00:00", "projectsQuoteDemand_deleted" => 0,
    ], $remembered['quoteDemandId'] ?? null);
    $t['crewRateId'] = upsert("crewRates", "crewRates_id", ["instances_id" => $instance, "crewRates_name" => "$marker rate card role"], [
        "crewRates_costHour" => 2000, "crewRates_priceHour" => 3000, "crewRates_costDay" => null, "crewRates_priceDay" => null, "crewRates_costWeek" => null, "crewRates_priceWeek" => null,
        "crewRates_overtime" => null, "crewRates_rank" => 5, "crewRates_deleted" => 0,
    ], $remembered['crewRateId'] ?? null);
    $db->prepare("UPDATE instances SET instances_config_overtime = NULL WHERE instances_id = ?")->execute([$instance]);
    $t['crewAssignmentId'] = upsert("crewAssignments", "crewAssignments_id", ["projects_id" => $t['projectId'], "users_userid" => $manager], [
        "crewAssignments_role" => "$marker crew role", "crewAssignments_comment" => "$marker crew comment", "crewAssignments_deleted" => 0,
        "crewAssignments_personName" => null, "crewAssignments_rank" => 1, "crewRates_id" => null, "vendors_id" => null, "crewAssignments_muted" => 0,
    ], $remembered['crewAssignmentId'] ?? null);
    $db->prepare("DELETE FROM purchaseOrderLines WHERE purchaseOrderLines_sourceType = 'crew' AND purchaseOrderLines_sourceId = ?")->execute([$t['crewAssignmentId']]); //From purchase orders tests made for them
    $t['vacantRoleId'] = upsert("projectsVacantRoles", "projectsVacantRoles_id", ["projects_id" => $t['projectId'], "projectsVacantRoles_description" => "$marker vacancy description"], [
        "projectsVacantRoles_name" => "$marker vacancy", "projectsVacantRoles_deleted" => 0, "projectsVacantRoles_open" => 1,
        "projectsVacantRoles_showPublic" => 0, "projectsVacantRoles_added" => "2024-01-01 00:00:00", "projectsVacantRoles_deadline" => null,
        "projectsVacantRoles_slots" => 5, "projectsVacantRoles_slotsFilled" => 0, "projectsVacantRoles_privateToPM" => 0,
        "projectsVacantRoles_visibleToGroups" => null, "projectsVacantRoles_applicationVisibleToUsers" => null, "projectsVacantRoles_questions" => null,
        "projectsVacantRoles_firstComeFirstServed" => 0, "projectsVacantRoles_fileUploads" => 0, "projectsVacantRoles_collectPhone" => 0,
    ], $remembered['vacantRoleId'] ?? null);
    $t['vacancyApplicationId'] = upsert("projectsVacantRolesApplications", "projectsVacantRolesApplications_id", ["projectsVacantRoles_id" => $t['vacantRoleId'], "users_userid" => $t['users']['limited']['id']], [
        "projectsVacantRolesApplications_applicantComment" => "$marker application", "projectsVacantRolesApplications_deleted" => 0,
        "projectsVacantRolesApplications_withdrawn" => 0, "projectsVacantRolesApplications_status" => 0, "projectsVacantRolesApplications_submitted" => "2024-01-01 00:00:00",
    ], $remembered['vacancyApplicationId'] ?? null);
    // Applications made by tests (apply.php refuses a second one from the same user)
    $db->prepare("UPDATE projectsVacantRolesApplications SET projectsVacantRolesApplications_deleted = 1 WHERE projectsVacantRoles_id = ? AND projectsVacantRolesApplications_id != ?")
        ->execute([$t['vacantRoleId'], $t['vacancyApplicationId']]);

    $t['maintenanceJobId'] = upsert("maintenanceJobs", "maintenanceJobs_id", ["instances_id" => $instance, "maintenanceJobs_faultDescription" => "$marker fault"], [
        "maintenanceJobs_title" => "$marker maintenance job", "maintenanceJobs_assets" => (string) $t['assetId'], "maintenanceJobs_user_creator" => $manager,
        "maintenanceJobs_user_assignedTo" => null, "maintenanceJobs_user_tagged" => null, "maintenanceJobs_timestamp_added" => "2024-01-01 00:00:00",
        "maintenanceJobs_timestamp_due" => null, "maintenanceJobs_priority" => 5, "maintenanceJobs_deleted" => 0, "maintenanceJobsStatuses_id" => 1,
        "maintenanceJobs_flagAssets" => 0, "maintenanceJobs_blockAssets" => 0,
    ], $remembered['maintenanceJobId'] ?? null);
    //A hold that does nothing (it allows everything) so tests can change and remove it without disturbing what else uses the asset
    $t['holdId'] = upsert("assetHolds", "assetHolds_id", ["instances_id" => $instance, "assetHolds_reason" => "$marker hold"], [
        "assets_id" => $t['assetId'], "assetHolds_assignMode" => "ALLOW", "assetHolds_dispatchMode" => "ALLOW", "assetHolds_overridable" => 1,
        "users_userid" => $manager, "assetHolds_deleted" => 0,
    ], $remembered['holdId'] ?? null);
    //A purchase batch, so tests can change and remove one (the reports only use batches of unserialized assets, so it changes no figures)
    $t['purchaseBatchId'] = upsert("assetsPurchaseBatches", "assetsPurchaseBatches_id", ["assets_id" => $t['assetId'], "assetsPurchaseBatches_note" => "$marker batch"], [
        "assetsPurchaseBatches_quantity" => 2, "assetsPurchaseBatches_date" => "2024-01-01", "assetsPurchaseBatches_unitCost" => 1000,
        "users_userid" => $manager, "assetsPurchaseBatches_added" => "2024-01-01 00:00:00", "assetsPurchaseBatches_deleted" => 0,
    ], $remembered['purchaseBatchId'] ?? null);
    //Where the asset is now: somewhere typed in by hand
    $t['movementId'] = upsert("assetsMovements", "assetsMovements_id", ["instances_id" => $instance, "assetsMovements_customLocation" => "$marker custom location"], [
        "assets_id" => $t['assetId'], "assetsMovements_to" => "CUSTOM", "projects_id" => null, "locations_id" => null, "location_assets_id" => null,
        "assetsMovements_source" => "MANUAL", "users_userid" => $manager, "assetsMovements_timestamp" => "2024-01-01 00:00:00", "assetsMovements_backfilled" => 0,
    ], $remembered['movementId'] ?? null);
    $db->prepare("UPDATE assets SET assetsMovements_id = ? WHERE assets_id = ?")->execute([$t['movementId'], $t['assetId']]);
    $t['maintenanceMessageId'] = upsert("maintenanceJobsMessages", "maintenanceJobsMessages_id", ["maintenanceJobs_id" => $t['maintenanceJobId'], "maintenanceJobsMessages_text" => "$marker message"], [
        "users_userid" => $manager, "maintenanceJobsMessages_deleted" => 0, "maintenanceJobsMessages_timestamp" => "2024-01-01 00:00:00",
    ], $remembered['maintenanceMessageId'] ?? null);

    //Two saved views of the Projects page, both the full user's: one shared with the business and one only theirs
    foreach (["sharedListViewId" => ["shared view", 1, ["view" => "list"]], "privateListViewId" => ["private view", 0, ["view" => "table", "cols" => "client,total"]]] as $key => [$name, $shared, $params]) {
        $t[$key] = upsert("projectsListViews", "projectsListViews_id", ["instances_id" => $instance, "projectsListViews_name" => "$marker $name"], [
            "users_userid" => $manager, "projectsListViews_params" => json_encode($params), "projectsListViews_shared" => $shared,
            "projectsListViews_isDefault" => 0, "projectsListViews_updated" => "2024-01-01 00:00:00", "projectsListViews_deleted" => 0,
        ], $remembered[$key] ?? null);
    }
    $db->prepare("DELETE FROM projectsListViews WHERE instances_id = ? AND projectsListViews_id NOT IN (?, ?)")->execute([$instance, $t['sharedListViewId'], $t['privateListViewId']]);

    $t['cmsPageId'] = upsert("cmsPages", "cmsPages_id", ["instances_id" => $instance, "cmsPages_description" => "$marker page description"], [
        "cmsPages_name" => "$marker page", "cmsPages_showNav" => 1, "cmsPages_visibleToGroups" => null, "cmsPages_navOrder" => 99,
        "cmsPages_archived" => 0, "cmsPages_deleted" => 0, "cmsPages_subOf" => null, "cmsPages_added" => "2024-01-01 00:00:00",
    ], $remembered['cmsPageId'] ?? null);
    $t['cmsPageDraftId'] = upsert("cmsPagesDrafts", "cmsPagesDrafts_id", ["cmsPages_id" => $t['cmsPageId'], "cmsPagesDrafts_revisionID" => 1], [
        "users_userid" => $manager, "cmsPagesDrafts_timestamp" => "2024-01-01 00:00:00", "cmsPagesDrafts_changelog" => "$marker changelog",
        "cmsPagesDrafts_data" => json_encode([["type" => "html", "content" => "<p>$marker page content</p>"]]),
    ]);
    // Drafts tests add would be shown instead of the seeded one
    $db->prepare("DELETE FROM cmsPagesDrafts WHERE cmsPages_id = ? AND cmsPagesDrafts_id != ?")->execute([$t['cmsPageId'], $t['cmsPageDraftId']]);
    upsert("cmsPagesViews", "cmsPagesViews_id", ["cmsPages_id" => $t['cmsPageId'], "users_userid" => $manager, "cmsPages_type" => 1], ["cmsPagesViews_timestamp" => "2024-01-01 00:00:00"]);
    $t['moduleId'] = upsert("modules", "modules_id", ["instances_id" => $instance, "modules_learningObjectives" => "$marker objectives"], [
        "users_userid" => $manager, "modules_name" => "$marker training module", "modules_description" => "$marker module description",
        "modules_visibleToGroups" => null, "modules_deleted" => 0, "modules_show" => 1, "modules_thumbnail" => null, "modules_type" => 1,
    ], $remembered['moduleId'] ?? null);
    $t['moduleStepId'] = upsert("modulesSteps", "modulesSteps_id", ["modules_id" => $t['moduleId'], "modulesSteps_name" => "$marker step"], [
        "modulesSteps_deleted" => 0, "modulesSteps_show" => 1, "modulesSteps_type" => 1, "modulesSteps_content" => "$marker step content",
        "modulesSteps_completionTime" => 0, "modulesSteps_internalNotes" => null, "modulesSteps_order" => 1, "modulesSteps_locked" => 0,
    ], $remembered['moduleStepId'] ?? null);
    $t['certificationId'] = upsert("userModulesCertifications", "userModulesCertifications_id", ["modules_id" => $t['moduleId'], "users_userid" => $t['users']['limited']['id']], [
        "userModulesCertifications_revoked" => 0, "userModulesCertifications_approvedBy" => $manager,
        "userModulesCertifications_approvedComment" => "$marker certification", "userModulesCertifications_timestamp" => "2024-01-01 00:00:00",
    ], $remembered['certificationId'] ?? null);
    $t['signupCodeId'] = upsert("signupCodes", "signupCodes_id", ["signupCodes_name" => "e2e-tenant-$lower-signup"], [
        "instances_id" => $instance, "signupCodes_deleted" => 0, "signupCodes_valid" => 1, "signupCodes_notes" => "$marker signup code",
        "signupCodes_role" => "$marker role", "instancePositions_id" => $limitedPosition,
    ], $remembered['signupCodeId'] ?? null);
    return $t;
}

$tenants = ["password" => "password!", "a" => tenant("A"), "b" => tenant("B")];

// A user with full access to both businesses, for what happens between them, e.g. that an asset can't be
// booked in A and B at once. Its name and labels have no marker, so it doesn't look like a leak when A sees it.
$sharedEmail = "e2e_tenants_shared@example.com";
$sharedId = user($sharedEmail, "Shared", "E2E user", $previous['sharedUser']['id'] ?? null);
$sharedPositions = [$tenants['a']['positions']['full'], $tenants['b']['positions']['full']];
$db->prepare("UPDATE userInstances SET userInstances_deleted = 1 WHERE users_userid = ? AND instancePositions_id NOT IN (?, ?)")
    ->execute([$sharedId, ...$sharedPositions]);
foreach ($sharedPositions as $position) {
    upsert("userInstances", "userInstances_id", ["users_userid" => $sharedId, "instancePositions_id" => $position], [
        "userInstances_deleted" => 0, "userInstances_archived" => null, "userInstances_extraPermissions" => null, "userInstances_label" => "E2E shared user",
    ]);
}
$tenants['sharedUser'] = ["id" => $sharedId, "email" => $sharedEmail];
echo json_encode($tenants, JSON_PRETTY_PRINT) . "\n";
