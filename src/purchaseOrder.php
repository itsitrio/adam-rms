<?php
require_once __DIR__ . '/common/headSecure.php';
require_once __DIR__ . '/common/libs/bCMS/purchaseOrders.php';
require_once __DIR__ . '/common/libs/bCMS/vendorPaperwork.php';
require_once __DIR__ . '/common/libs/bCMS/purchaseOrderEmails.php';
require_once __DIR__ . '/common/libs/bCMS/vendorBills.php';
require_once __DIR__ . '/common/libs/bCMS/purchaseOrderTemplates.php';
require_once __DIR__ . '/common/libs/bCMS/purchaseOrderToProject.php';
//One purchase order, or without an id, a new one: from a template, or for a project, a vendor or of a type, if those are given

if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));
$instanceId = $AUTH->data['instance']['instances_id'];

//The projects it can be for. Archived ones and those of a type without purchasing aren't offered, but one it is already for is
function purchaseOrderProjects(?int $current): array
{
    global $DBLIB, $AUTH;
    $withoutVenue = projectTypesWithout("venue", (int) $AUTH->data['instance']['instances_id']);
    projectTypeWhere("purchasing", (int) $AUTH->data['instance']['instances_id'], [$current]);
    $DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects.projects_deleted", 0);
    if ($AUTH->instancePermissionCheck("PROJECTS:VIEW")) $DBLIB->where("(projects.projects_archived = 0 OR projects.projects_id = ?)", [$current ?? 0]);
    else $DBLIB->where("projects.projects_id", $current ?? 0);
    $DBLIB->orderBy("projects.projects_name", "ASC");
    $projects = $DBLIB->get("projects", null, ["projects.projects_id", "projects.projects_name", "projects.locations_id", "projects.projectsTypes_id"]);
    foreach ($projects as &$project) if (in_array($project['projectsTypes_id'], $withoutVenue)) $project['locations_id'] = null; //So it isn't offered as the ship-to
    unset($project);
    return $projects;
}

if (isset($_GET['id'])) {
    $purchaseOrder = purchaseOrderById($_GET['id']);
    if (!$purchaseOrder) die($TWIG->render('404.twig', $PAGEDATA));
    $id = $purchaseOrder['purchaseOrders_id'];
    $PAGEDATA['lines'] = purchaseOrderLines($id);
    $PAGEDATA['sources'] = purchaseOrderSourcesForPage($purchaseOrder, $PAGEDATA['lines']);
    if ($PAGEDATA['sources']['quote'] !== null) {
        $hasCrew = count(array_filter(array_keys($PAGEDATA['sources']['labels']), fn($source) => str_starts_with($source, "crew:"))) > 0;
        $PAGEDATA['canChoose'] = ($AUTH->instancePermissionCheck("PURCHASE_ORDERS:EDIT") and purchaseOrderCostAccess(intval($purchaseOrder['projects_id']))['setCost'] and (!$hasCrew or $AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:EDIT")));
    }
    $PAGEDATA['next'] = [];
    foreach (purchaseOrderNextStatuses($purchaseOrder) as $status) {
        if (in_array($status, ["partReceived", "received"]) and !purchaseOrderCanReopen($purchaseOrder)) continue; //Receiving it sets these
        if ($AUTH->instancePermissionCheck(purchaseOrderStatusPermission($purchaseOrder, $status))) $PAGEDATA['next'][$status] = (purchaseOrderCanReopen($purchaseOrder) ? "Reopen as " : "") . PURCHASE_ORDER_STATUSES[$status]['name'];
    }
    $PAGEDATA['SEND'] = $AUTH->instancePermissionCheck("PURCHASE_ORDERS:ISSUE") ? purchaseOrderSendDialog($purchaseOrder) : null;
    $PAGEDATA['lastSent'] = purchaseOrdersLastSent([$id])[$id] ?? null;
    $PAGEDATA['lastResponse'] = purchaseOrderLastResponse($id);
    if ($purchaseOrder['status']['issued']) {
        $PAGEDATA['receiving'] = purchaseOrderReceivingForPage($purchaseOrder, $PAGEDATA['lines']);
        $PAGEDATA['canReceive'] = (in_array($purchaseOrder['purchaseOrders_status'], PURCHASE_ORDER_RECEIVABLE, true) and $AUTH->instancePermissionCheck("PURCHASE_ORDERS:RECEIVE"));
        if ($PAGEDATA['canReceive'] and $purchaseOrder['purchaseOrders_type'] == "goods" and $AUTH->instancePermissionCheck("ASSETS:CREATE")) {
            $PAGEDATA['assetChoices'] = purchaseOrderAssetChoices();
            $project = purchaseOrderAssignProject($purchaseOrder);
            if (is_array($project) and $AUTH->instancePermissionCheck("PROJECTS:PROJECT_ASSETS:CREATE:ASSIGN_AND_UNASSIGN")) $PAGEDATA['assignProject'] = $project;
        }
        if ($AUTH->instancePermissionCheck("VENDOR_BILLS:VIEW")) {
            $PAGEDATA['bills'] = vendorBillsOfOrder($id);
            $PAGEDATA['billing'] = vendorBillsOfOrders([$purchaseOrder])[$id];
            $PAGEDATA['billing'] += ["tolerance" => vendorBillTolerance($PAGEDATA['billing']['received']['total']), "done" => vendorBillOrderDone($purchaseOrder, $PAGEDATA['billing'])];
        }
    }
    $PAGEDATA['firstDate'] = purchaseOrderFirstDate($purchaseOrder, $PAGEDATA['lines']); //For duplicating it
    $PAGEDATA['history'] = purchaseOrderHistory($id);
    $PAGEDATA['revisions'] = purchaseOrderRevisions($id);
    $PAGEDATA['files'] = $bCMS->s3List(PURCHASE_ORDER_FILE_TYPE, $id, 's3files_meta_uploaded', 'DESC');
    $PAGEDATA['projects'] = purchaseOrderProjects($purchaseOrder['projects_id']);
    //What it says can't be changed by someone who may edit but not issue, once it has been issued
    $PAGEDATA['canEdit'] = ($purchaseOrder['status']['editable'] and $AUTH->instancePermissionCheck("PURCHASE_ORDERS:EDIT"));
    $PAGEDATA['canEditPrinted'] = ($PAGEDATA['canEdit'] and (!$purchaseOrder['status']['issued'] or $AUTH->instancePermissionCheck("PURCHASE_ORDERS:ISSUE")));
    $PAGEDATA['toProject'] = purchaseOrderToProjectForPage($purchaseOrder, $PAGEDATA['lines']);
    $PAGEDATA['toProjectHint'] = ($PAGEDATA['canEditPrinted'] and $purchaseOrder['projects_name'] === null and count($PAGEDATA['lines']) > 0 and $AUTH->instancePermissionCheck("PROJECTS:VIEW") and crewMoneyAccess(true)['setCost']);
} else {
    if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:CREATE")) die($TWIG->render('404.twig', $PAGEDATA));
    $purchaseOrder = array_fill_keys(array_keys(PURCHASE_ORDER_TEXTS + PURCHASE_ORDER_OTHER_FIELDS), null);
    $purchaseOrder['purchaseOrders_type'] = (isset($_GET['type']) and is_string($_GET['type']) and isset(PURCHASE_ORDER_TYPES[$_GET['type']])) ? $_GET['type'] : "labor";
    $purchaseOrder['purchaseOrders_orderDate'] = date("Y-m-d");
    $purchaseOrder['purchaseOrders_accountManager'] = $AUTH->data['users_userid'];
    $purchaseOrder['accountManagerName'] = trim($AUTH->data['users_name1'] . " " . $AUTH->data['users_name2']);
    $PAGEDATA['projects'] = purchaseOrderProjects(null);
    if (isset($_GET['project']) and is_string($_GET['project']) and in_array($_GET['project'], array_column($PAGEDATA['projects'], "projects_id"))) $purchaseOrder['projects_id'] = $_GET['project'];
    if (isset($_GET['vendor']) and $AUTH->instancePermissionCheck("VENDORS:VIEW") and vendorById($_GET['vendor'])) $purchaseOrder = array_replace($purchaseOrder, purchaseOrderPayee($_GET['vendor'], null, null));
    $PAGEDATA['lines'] = [];
    if (isset($_GET['template'])) {
        $template = purchaseOrderTemplateById($_GET['template']);
        if (!$template) die($TWIG->render('404.twig', $PAGEDATA));
        ["fields" => $fields, "lines" => $PAGEDATA['lines']] = purchaseOrderFromTemplate($template);
        $purchaseOrder = array_replace($purchaseOrder, $fields);
        $PAGEDATA['templateName'] = $template['purchaseOrderTemplates_name'];
    }
    $PAGEDATA['canEdit'] = $PAGEDATA['canEditPrinted'] = true;
}
$PAGEDATA['purchaseOrder'] = $purchaseOrder;
//The vendor or user that is the same person as who it is for, and what is wrong with their paperwork (twigIncludes/purchaseOrderPayee.twig)
if ($AUTH->instancePermissionCheck("VENDORS:VIEW")) $PAGEDATA['payee'] = vendorPayee($purchaseOrder['vendors_id'], $purchaseOrder['purchaseOrders_payeeUser']);

//Where the ship-to can be copied from: the business's locations and its own addresses
$PAGEDATA['locations'] = [];
if ($AUTH->instancePermissionCheck("LOCATIONS:VIEW")) {
    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("locations_deleted", 0);
    $DBLIB->where("locations_archived", 0);
    $DBLIB->orderBy("locations_name", "ASC");
    $PAGEDATA['locations'] = $DBLIB->get("locations", null, ["locations_id", "locations_name", "locations_address"]);
}
$PAGEDATA['moneyLocale'] = str_replace("_", "-", moneyLocale());
$PAGEDATA['types'] = PURCHASE_ORDER_TYPES;
$PAGEDATA['filesStored'] = ($CONFIG['FILES_ENABLED'] == "Enabled" and $AUTH->data['instance']['instances_storageEnabled'] == 1);

$PAGEDATA['pageConfig'] = ["TITLE" => isset($_GET['id']) ? $purchaseOrder['numberPrinted'] : "New Purchase Order", "BREADCRUMB" => false];
echo $TWIG->render('purchaseOrder.twig', $PAGEDATA);
