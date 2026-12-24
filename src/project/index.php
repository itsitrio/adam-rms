<?php
use Money\Currencies\ISOCurrencies;
use Money\Currency;
use Money\Formatter\DecimalMoneyFormatter;
use Money\Money;

require_once __DIR__ . '/../common/headSecure.php';
if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW") or !isset($_GET['id'])) die($TWIG->render('404.twig', $PAGEDATA));
$PAGEDATA['USE_TWIG_404'] = true;
require_once __DIR__ . '/../api/projects/data.php'; //Where most of the data comes from

//Sub-projects and their totals, for the Sub-Projects tab
if ($PAGEDATA['project']['features']['subprojects'] and count($PAGEDATA['project']['subProjects']) > 0) {
    $PAGEDATA['SUBPROJECTS'] = subProjectsWithFinancials($PAGEDATA['project']['subProjects']);
    $PAGEDATA['SUBPROJECTS_SUMMARY'] = projectsSummary(array_merge([["project" => $PAGEDATA['project'], "FINANCIALS" => $PAGEDATA['FINANCIALS']]], $PAGEDATA['SUBPROJECTS']));
}

//The invoices, what is left to invoice and what has been paid on them, for the Documents tab
$PAGEDATA['projectInvoices'] = projectInvoicesForPage($PAGEDATA['project'], $PAGEDATA['FINANCIALS'], $PAGEDATA['SUBPROJECTS'] ?? []);
//The quotes, change orders and what the client has agreed to, for the Documents tab. Null, with no PDFs of quotes, for someone who can't see them
$PAGEDATA['contract'] = null;
if ($AUTH->instancePermissionCheck("PROJECTS:QUOTES:VIEW")) $PAGEDATA['contract'] = projectContractForPage($PAGEDATA['project'], $PAGEDATA['FINANCIALS'], $PAGEDATA['SUBPROJECTS'] ?? []);
else $PAGEDATA['quotes'] = [];
//Which of the project's delivery notes were imported, and which types of imported documents the user can edit until they are locked
$PAGEDATA['importedDeliveryNotes'] = documentImportNotes((int) $PAGEDATA['project']['projects_id']);
$PAGEDATA['mayDeleteImported'] = array_map(fn($type) => documentImportMayDelete($type, $PAGEDATA['project']['projectsTypes_config_finance'] == 1), array_combine(DOCUMENT_IMPORT_FILES, DOCUMENT_IMPORT_FILES));
$PAGEDATA['mayEditImported'] = array_map(fn($type) => documentImportMayEdit($type, $PAGEDATA['project']['projectsTypes_config_finance'] == 1), array_combine(DOCUMENT_IMPORT_FILES, DOCUMENT_IMPORT_FILES));
//The call sheets, for the Documents tab
if ($PAGEDATA['project']['features']['crew'] and $AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:VIEW")) {
    require_once __DIR__ . '/../common/libs/Documents/callSheet.php';
    $PAGEDATA['callSheetDays'] = array_map("strval", array_keys(callSheetDays($PAGEDATA['project']['crewAssignments'])));
    $PAGEDATA['callSheets'] = $bCMS->s3List(CALL_SHEET_FILE_TYPE, $PAGEDATA['project']['projects_id'], 's3files_meta_uploaded', 'DESC');
}

//Payment collection, for the Finance tab - worked out from the live finances rather than the cache
$PAGEDATA['COLLECTION'] = ["dueDate" => projectPaymentDueDate($PAGEDATA['project'], $AUTH->data['instance']['instances_config_paymentDueDays'])];
$PAGEDATA['COLLECTION']['state'] = projectCollectionState($PAGEDATA['project'], $PAGEDATA['FINANCIALS']['payments']['total'], $PAGEDATA['COLLECTION']['dueDate']);
$PAGEDATA['COLLECTION']['stateName'] = PROJECT_COLLECTION_STATES[$PAGEDATA['COLLECTION']['state']];
$PAGEDATA['COLLECTION']['statuses'] = PROJECT_COLLECTION_STATUSES;

//Purchase orders made for the project
if ($AUTH->instancePermissionCheck("PURCHASE_ORDERS:VIEW")) {
    $PAGEDATA['purchaseOrders'] = purchaseOrdersWithQuotes(purchaseOrdersWithTotals(purchaseOrderRows("purchaseOrders.projects_id = ?", [$PAGEDATA['project']['projects_id']])));
}
if ($PAGEDATA['project']['features']['purchasing'] and $AUTH->instancePermissionCheck("VENDOR_BILLS:VIEW") and $PAGEDATA['project']['crewMoney']['seeCost']) {
    require_once __DIR__ . '/../common/libs/bCMS/projectBudget.php';
    $PAGEDATA['projectBills'] = vendorBillsOfProject($PAGEDATA['project']['projects_id']);
    $PAGEDATA['budget'] = projectBudgets([$PAGEDATA['project']['projects_id'] => intval($PAGEDATA['FINANCIALS']['payments']['subTotal']->getAmount())])[$PAGEDATA['project']['projects_id']];
    $PAGEDATA['budgetAreas'] = budgetAreaNames();
}
//Each crew and finance line's vendor and purchase orders, and what the user can do with them
$PAGEDATA['purchaseLines'] = array_filter(purchaseOrderProjectLines($PAGEDATA['project']['projects_id'], $PAGEDATA['project']['crewMoney']['seeCost']), fn($line) => $line['type'] == "crew" ? $AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:VIEW") : $PAGEDATA['project']['crewMoney']['seePrice']);
if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:VIEW")) $PAGEDATA['purchaseLines'] = array_map(fn($line) => array_replace($line, ["purchaseOrder" => null, "differs" => false, "quotes" => []]), $PAGEDATA['purchaseLines']);
$PAGEDATA['canPurchaseLines'] = ($PAGEDATA['project']['features']['purchasing'] and $AUTH->instancePermissionCheck("PURCHASE_ORDERS:CREATE") and $PAGEDATA['project']['crewMoney']['seeCost']);
$PAGEDATA['canMuteLines'] = $PAGEDATA['project']['crewMoney']['setPrice'];

//AuditLog
$DBLIB->where("auditLog.auditLog_deleted", 0);
$DBLIB->where("auditLog.projects_id", $PAGEDATA['project']['projects_id']);
$DBLIB->where("auditLog.auditLog_actionTable", "projects"); //TODO show more in the log but for now only project stuff
$DBLIB->join("users", "auditLog.users_userid=users.users_userid", "LEFT");
$DBLIB->orderBy("auditLog.auditLog_timestamp", "DESC");
$DBLIB->orderBy("auditLog.auditLog_id", "DESC");
$PAGEDATA['project']['auditLog'] = $DBLIB->get("auditLog",null, ["auditLog.*", "users.users_name1", "users.users_name2", "users.users_email"]);

$PAGEDATA['pageConfig'] = ["TITLE" => $PAGEDATA["project"]['projects_name'], "BREADCRUMB" => false];

//Edit Options - Client List
if ($AUTH->instancePermissionCheck("PROJECTS:EDIT:CLIENT")) {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $PAGEDATA['clients'] = $DBLIB->get("clients", null, ["clients_id", "clients_name", "clients_archived", "clients_isCarrier"]);

    //Vendors that can be the carrier, besides the clients that can: those marked as carriers, and the one it has
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("vendors_deleted", 0);
    $DBLIB->where("((vendors_isCarrier = 1 AND vendors_archived = 0) OR vendors_id = ?)", [$PAGEDATA['project']['carrierVendors_id'] ?? 0]);
    $DBLIB->orderBy("vendors_name", "ASC");
    $PAGEDATA['carrierVendors'] = $DBLIB->get("vendors", null, ["vendors_id", "vendors_name"]);

    //The brands the project can have: its client's, and the shared ones
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    if ($PAGEDATA['project']['clients_id']) $DBLIB->where("(clients_id IS NULL OR clients_id = ?)", [$PAGEDATA['project']['clients_id']]);
    else $DBLIB->where("clients_id", NULL, "IS");
    $DBLIB->where("clientsBrands_deleted", 0);
    $DBLIB->orderBy("clientsBrands_name", "ASC");
    $PAGEDATA['clientBrands'] = $DBLIB->get("clientsBrands", null, ["clientsBrands_id", "clients_id", "clientsBrands_name"]);
}

//The ship-to's and carrier's address and contact details, for the overview - as the documents print them, so only the business's own clients and vendors
$PAGEDATA['projectParties'] = ["shipTo" => null, "carrier" => projectCarrier($PAGEDATA['project'])];
if ($PAGEDATA['project']['shipToClients_id']) {
    $DBLIB->where("clients_id", $PAGEDATA['project']['shipToClients_id']);
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("clients_deleted", 0);
    $PAGEDATA['projectParties']['shipTo'] = $DBLIB->getOne("clients", ["clients_name", "clients_address", "clients_email", "clients_phone", "clients_website"]);
}

//Edit Options - Locations list
if ($AUTH->instancePermissionCheck("PROJECTS:EDIT:ADDRESS")) {
    $thisProjectLocationFound = false;
    $PAGEDATA['locations'] = [];
    $DBLIB->where("locations.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("locations.locations_deleted", 0);
    $DBLIB->where("locations.locations_archived", 0);
    $DBLIB->where("(locations_subOf IS NULL)");
    $DBLIB->orderBy("locations.locations_name", "ASC");
    $locations = $DBLIB->get('locations',null,["locations.*"]);
    function linkedLocations($locationId, $tier, $locationKey)
    {
        global $DBLIB, $PAGEDATA, $AUTH, $bCMS, $thisProjectLocationFound;
        $DBLIB->where("locations_subOf", $locationId);
        $DBLIB->where("locations.instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->orderBy("locations.locations_name", "ASC");
        $DBLIB->where("locations.locations_archived", 0);
        $DBLIB->where("locations.locations_deleted", 0);
        $locations = $DBLIB->get("locations", null, ["locations.*"]);
        $tier += 1;
        foreach ($locations as $location) {
            $location['tier'] = $tier;
            if ($location['locations_id'] == $PAGEDATA['project']['locations_id']) $thisProjectLocationFound = true;
            $PAGEDATA['locations'][$locationKey]['linkedToThis'][] = $location;
            linkedLocations($location['locations_id'], $tier, $locationKey);
        }
    }
    foreach ($locations as $index => $location) {
        if ($location['locations_id'] == $PAGEDATA['project']['locations_id']) $thisProjectLocationFound = true;
        $PAGEDATA['locations'][] = $location;
        $PAGEDATA['locations'][$index]['linkedToThis'] = [];
        linkedLocations($location['locations_id'], 0, $index);
    }

    if (!$thisProjectLocationFound) {
        // The current location is presumably archived as we can't find it
        $DBLIB->where("locations.instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->where("locations.locations_id", $PAGEDATA['project']['locations_id']);
        $DBLIB->where("locations.locations_deleted", 0);
        $thisProjectLocation = $DBLIB->getOne('locations');
        if ($thisProjectLocation) $PAGEDATA['locations'][] = $thisProjectLocation;
    }
}

//The rate card and overtime rules for the crew forms, and each person's details as the edit form has them
$crewMoney = $PAGEDATA['project']['crewMoney'];
$PAGEDATA['crewRateCard'] = ["roles" => [], "overtime" => null];
if ($AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:CREATE") or $AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:EDIT")) {
    $roleRules = [];
    $typed = function ($amount) use ($AUTH) { //Minor units as someone would type them
        return $amount === null ? "" : (new DecimalMoneyFormatter(new ISOCurrencies()))->format(new Money($amount, new Currency($AUTH->data['instance']['instances_config_currency'])));
    };
    foreach (crewRateCard(array_column($PAGEDATA['project']['crewAssignments'], "crewRates_id")) as $rate) {
        $role = ["id" => (int) $rate['crewRates_id'], "name" => $rate['crewRates_name'], "deleted" => $rate['crewRates_deleted'] == 1];
        $roleRules[$role['id']] = crewRulesVisible(crewRulesDecode($rate['crewRates_overtime']), $crewMoney['seeCost']);
        if ($crewMoney['setPrice']) {
            $role += ["overtime" => crewRulesForForm($roleRules[$role['id']], $crewMoney['setCost']), "rates" => []];
            foreach (["hour", "day", "week"] as $unit) {
                $amounts = crewRateFor($rate, $unit);
                if (!$crewMoney['setCost']) $amounts['cost'] = null;
                if ($amounts['cost'] !== null or $amounts['price'] !== null) $role['rates'][$unit] = array_map($typed, $amounts);
            }
        }
        $PAGEDATA['crewRateCard']['roles'][] = $role;
    }
    $businessRules = crewRulesVisible(crewRulesDecode($AUTH->data['instance']['instances_config_overtime']), $crewMoney['seeCost']);
    if ($crewMoney['setPrice']) {
        $PAGEDATA['crewRateCard']['overtime'] = crewRulesForForm($businessRules, $crewMoney['setCost']);
        foreach ($PAGEDATA['project']['crewAssignments'] as $key => $crew) {
            $own = $crew['crewAssignments_overtimeOverride'];
            $PAGEDATA['project']['crewAssignments'][$key]['overtimeForm'] = $own === null ? "" : ($own ? crewRulesForForm($own, $crewMoney['setCost']) : "none");
            $PAGEDATA['project']['crewAssignments'][$key]['rulesChanged'] = ($crew['crewAssignments_rateUnit'] == "hour" and crewRulesResolve($own, $roleRules[$crew['crewRates_id']] ?? null, $businessRules) != ($crew['crewAssignments_overtime'] ?? []));
        }
    }
}

//Crew Recruitment
if ($PAGEDATA['project']['features']['vacancies'] and $AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:VIEW:VIEW_AND_APPLY_FOR_CREW_ROLES")) {
    $DBLIB->where("projectsVacantRoles.projectsVacantRoles_deleted",0);
    $DBLIB->where("projectsVacantRoles.projectsVacantRoles_open",1);
    $DBLIB->where("(projectsVacantRoles.projectsVacantRoles_deadline IS NULL OR projectsVacantRoles.projectsVacantRoles_deadline >= '" . date("Y-m-d H:i:s") . "')");
    $DBLIB->where("(projectsVacantRoles.projectsVacantRoles_slots > projectsVacantRoles.projectsVacantRoles_slotsFilled)");
    $DBLIB->where("projectsVacantRoles.projects_id", $PAGEDATA['project']['projects_id']);
    if ($AUTH->data['instance']["instancePositions_id"]) $DBLIB->where("(projectsVacantRoles.projectsVacantRoles_visibleToGroups IS NULL OR (FIND_IN_SET(" . $AUTH->data['instance']["instancePositions_id"] . ", projectsVacantRoles.projectsVacantRoles_visibleToGroups) > 0))"); //If the user doesn't have a position - they're server admins
    $PAGEDATA['crewRecruitment'] = $DBLIB->get("projectsVacantRoles");
}

/**
 * Variables for the board view (asset dispatch)
 */
$PAGEDATA['BOARDASSETS'] = [];
$PAGEDATA['BOARDSTATUSES'] = []; //A slimmer version of the above for loading into Javascript!
$PAGEDATA['BOARDASSETS'][$AUTH->data['instance']['instances_id']] = buildAssetsAssignmentsBoard($AUTH->data['instance']['instances_id'], $PAGEDATA['FINANCIALS']['assetsAssigned']);
$PAGEDATA['BOARDSTATUSES'][$AUTH->data['instance']['instances_id']] = stripBoardAssets($PAGEDATA['BOARDASSETS'][$AUTH->data['instance']['instances_id']]); //For the JS Array
foreach ($PAGEDATA['FINANCIALS']['assetsAssignedSUB'] as $instance) { //Go through the sub projects
    $PAGEDATA['BOARDASSETS'][$instance['instance']['instances_id']] = buildAssetsAssignmentsBoard($instance['instance']['instances_id'], $instance['assets']);
    $PAGEDATA['BOARDSTATUSES'][$instance['instance']['instances_id']] = stripBoardAssets($PAGEDATA['BOARDASSETS'][$instance['instance']['instances_id']]); //for the JS Array
}

//Edit Options - Project Statuses list
if ($AUTH->instancePermissionCheck("PROJECTS:EDIT:STATUS")) {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projectsStatuses_deleted", 0);
    $DBLIB->where("(projectsStatuses_retired = 0 OR projectsStatuses_id = ?)", [$PAGEDATA['project']['projectsStatuses_id']]);
    $DBLIB->where("NOT " . PROJECT_STATUS_IS_HEADING);
    $DBLIB->orderBy("projectsStatuses_rank", "ASC");
    $PAGEDATA['POSSIBLEPROJECTSTATUSES'] = $DBLIB->get("projectsStatuses", null, ["projectsStatuses_id", "projectsStatuses_name", PROJECT_STATUS_FULL_NAME, PROJECT_STATUS_PARENT_NAME, "projectsStatuses_description", "projectsStatuses_assetsReleased"]);
}

//Edit options - Potential project types for changing project type, without the retired ones unless it is one
$DBLIB->where("projectsTypes_deleted", 0);
$DBLIB->where("(projectsTypes_retired = 0 OR projectsTypes_id = ?)", [$PAGEDATA['project']['projectsTypes_id'] ?? 0]);
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->orderBy("projectsTypes_name", "ASC");
$PAGEDATA['potentialProjectTypes'] = $DBLIB->get("projectsTypes");

//Edit options - Potential project managers for changing manager
$DBLIB->orderBy("users.users_name1", "ASC");
$DBLIB->orderBy("users.users_name2", "ASC");
$DBLIB->orderBy("users.users_created", "ASC");
$DBLIB->where("users_deleted", 0);
$DBLIB->join("userInstances", "users.users_userid=userInstances.users_userid", "LEFT");
$DBLIB->join("instancePositions", "userInstances.instancePositions_id=instancePositions.instancePositions_id", "LEFT");
$DBLIB->where("instances_id",  $AUTH->data['instance']['instances_id']);
$DBLIB->where("userInstances.userInstances_deleted",  0);
$DBLIB->where("(userInstances.userInstances_archived IS NULL OR userInstances.userInstances_archived >= '" . date('Y-m-d H:i:s') . "')");
$PAGEDATA['potentialProjectManagers'] = $DBLIB->get('users', null, ["users.users_name1", "users.users_name2", "users.users_userid"]);

//Edit options - the manager's personas the project can show them as, plus the one it shows if that has since been deleted
$DBLIB->where("users_userid", $PAGEDATA['project']['projects_manager']);
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("(usersPersonas_deleted = 0 OR usersPersonas_id = ?)", [$PAGEDATA['project']['usersPersonas_id'] ?? 0]);
$DBLIB->orderBy("usersPersonas_name", "ASC");
$PAGEDATA['potentialManagerPersonas'] = $DBLIB->get("usersPersonas", null, ["usersPersonas_id", "usersPersonas_name", "usersPersonas_email"]);


//Edit Options - can create sub projects?
$PAGEDATA['canCreateSubProjects'] = ($PAGEDATA['project']['features']['subprojects'] and $bCMS->instanceHasProjectCapacity($AUTH->data['instance']['instances_id']));

//The Quote Layout tab: every line, where it's printed
require_once __DIR__ . '/../common/libs/bCMS/quoteLayout.php';
$PAGEDATA['quoteBoard'] = isset($_GET['list']) ? null : quoteBoard($PAGEDATA['project'], $PAGEDATA['FINANCIALS']);

if (isset($_GET['list']) and $PAGEDATA['project']['projectsTypes_config_assets'] == 1 and (count($PAGEDATA['FINANCIALS']['assetsAssigned'])>0 or count($PAGEDATA['FINANCIALS']['assetsAssignedSUB'])>0)) echo $TWIG->render('project/project_assetsPage.twig', $PAGEDATA);
else echo $TWIG->render('project/project_index.twig', $PAGEDATA);
?>
