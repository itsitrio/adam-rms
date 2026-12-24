<?php
use Money\Currency;
use Money\Money;
/*
 * HOW TO ADD A NEW STATS WIDGET
 * - Duplicate & edit one of the .twig files (maintenanceOutstanding.twig is a good one to start)
 * - Create a class for it here - whatever name you give the class set in the top of the twig file
 * - Add it to the "$widgetsList" variable at the top of this class
 * - Add it to instances/instances_stats.twig
 */
class statsWidgets
{
    /*
     * Designed to be accessed by Twig
     */
    protected $widgetsArray = [];
    protected $userWidgetsExcludeArray = [];
    protected $showAll = false;
    protected $widgetsList = ["inventoryValueGraph", "inventoryTotal", "storageUsage", "userCount", "maintenanceOutstanding", "myMaintenance", "myCalendar"];
    public function __construct($userWidgetsExcludeArray = [],$showAll=false) {
        $this->showAll = $showAll;
        foreach ($userWidgetsExcludeArray as $widgetName) {
            //Get a list of widgets the user wants to hide from the dashboard
            if (method_exists($this, $widgetName)) $this->userWidgetsExcludeArray[] = $widgetName;
        }
        foreach ($this->widgetsList as $widgetName) {
            //Add all the requested widgets
            if (method_exists($this, $widgetName) and (!in_array($widgetName,$this->userWidgetsExcludeArray) or $showAll)) $this->widgetsArray[] = $widgetName;
        }
    }
    public function getAllDashboard() {
        return $this->widgetsArray;
    }
    public function checkUser($widgetName) {
        if (in_array($widgetName, $this->userWidgetsExcludeArray)) return false;
        else return true;
    }
    public function widget($widgetName, $arguments = []) {
        if(method_exists($this, $widgetName)) return $this->$widgetName($arguments);
        else return false;
    }

    /*
     * ACTUAL WIDGETS GO BELOW - TWIG CALLS EM
     */
    private function userCount($arguments = []) {
        global $DBLIB;
        if (!$arguments['instanceid']) return [];

        $DBLIB->join("instancePositions","instancePositions.instancePositions_id=userInstances.instancePositions_id","LEFT");
        $DBLIB->where("instancePositions.instances_id", $arguments['instanceid']);
        $DBLIB->where("userInstances.userInstances_deleted",  0);
        $DBLIB->where("(userInstances.userInstances_archived IS NULL OR userInstances.userInstances_archived >= '" . date('Y-m-d H:i:s') . "')");
        return ["COUNT" => $DBLIB->getValue ("userInstances", "count(*)")];
    }
    private function inventoryValueGraph($arguments = []) {
        global $DBLIB,$AUTH;
        if (!$arguments['instanceid']) return [];

        $DBLIB->where("assets.instances_id", $arguments['instanceid']);
        $DBLIB->orderBy("assets_inserted", "ASC");
        $DBLIB->where("assets_deleted", 0);
        $DBLIB->where("(assets.assets_endDate IS NULL OR assets.assets_endDate >= CURRENT_TIMESTAMP())");
        $DBLIB->join("assetTypes", "assets.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
        $assets= $DBLIB->get("assets", null, ["assets_inserted", "assets_value", "assetTypes_value", "assetTypes_mass"]);
        if (!$assets) return [];

        $timeSeriesDataValue = [];
        $timeSeriesDataMass = [];
        $first = $assets[0];
        $last = end($assets);
        reset($assets);

        $difference = (strtotime($last["assets_inserted"])-strtotime($first['assets_inserted']));
        /*
         * Get first and last element to decide how much to break down the data - we're aiming for upto 30 data points
         */

        if ((10*365*24*3600) < $difference) { //10 years
            //Years
            $timeSeries = function ($date) {
                return date("Y", strtotime($date));
            };
        } elseif (94608000 < $difference) {//3 years
            //Quarters
            $timeSeries = function ($date) {
                $quarter = ceil(date("n", strtotime($date)) / 3);
                $year = date("Y", strtotime($date));
                return "Q" . $quarter . " " . $year;
            };
        } elseif (31536000 < $difference) { //1 year
            //Months
            $timeSeries = function ($date) {
                return date("M Y", strtotime($date));
            };
        } else {
            //Weeks
            $timeSeries = function ($date) {
                return "w" . date("W Y", strtotime($date));
            };
        }

        $totalValue = new Money(null, new Currency($AUTH->data['instance']['instances_config_currency']));
        foreach ($assets as $asset) {
            $asset['timeSeries'] = $timeSeries($asset['assets_inserted']);
            if (!isset($timeSeriesDataValue[$asset['timeSeries']])) $timeSeriesDataValue[$asset['timeSeries']] = new Money(null, new Currency($AUTH->data['instance']['instances_config_currency']));
            $timeSeriesDataValue[$asset['timeSeries']] = $totalValue->add(new Money(($asset['assets_value'] === null ? $asset['assetTypes_value'] : $asset['assets_value']),new Currency($AUTH->data['instance']['instances_config_currency'])));
            $totalValue=$timeSeriesDataValue[$asset['timeSeries']];
            if (!isset($timeSeriesDataMass[$asset['timeSeries']])) $timeSeriesDataMass[$asset['timeSeries']] = 0.0;
            $timeSeriesDataMass[$asset['timeSeries']] += $asset['assetTypes_mass'];
        }

        return ["timeSeriesValue" => $timeSeriesDataValue, "timeSeriesMass" => $timeSeriesDataMass];
    }
    private function inventoryTotal($arguments = []) {
        global $DBLIB,$AUTH;
        if (!$arguments['instanceid']) return [];

        $DBLIB->where("assets.instances_id", $arguments['instanceid']);
        $DBLIB->orderBy("assets_inserted", "ASC");
        $DBLIB->where("assets_deleted", 0);
        $DBLIB->where("(assets.assets_endDate IS NULL OR assets.assets_endDate >= CURRENT_TIMESTAMP())");
        $DBLIB->join("assetTypes", "assets.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
        $assets= $DBLIB->get("assets", null, ["assets_inserted", "assets_value","assetTypes_value", "assetTypes_mass"]);
        if (!$assets) return [];

        $return = ["VALUE" => new Money(null, new Currency($AUTH->data['instance']['instances_config_currency'])),"MASS" => 0.0];
        foreach ($assets as $asset) {
            $return['VALUE'] = $return['VALUE']->add(new Money(($asset['assets_value'] === null ? $asset['assetTypes_value'] : $asset['assets_value']),new Currency($AUTH->data['instance']['instances_config_currency'])));
            $return['MASS'] += $asset['assetTypes_mass'];
        }
        return $return;
    }
    private function storageUsage($arguments = []) {
        global $DBLIB, $bCMS;
        if (!$arguments['instanceid']) return [];

        $return = ["USED" => 0.0, "CAPACITY" => 0];

        $DBLIB->where("instances_id", $arguments['instanceid']);
        $return['CAPACITY'] = $DBLIB->getvalue("instances", "instances_storageLimit");

        $return['USED'] = $bCMS->s3StorageUsed($arguments['instanceid']);
        return $return;
    }
    private function maintenanceOutstanding($arguments = []) {
        global $DBLIB;
        if (!$arguments['instanceid']) return [];
        if (!$arguments['userid']) return [];

        $DBLIB->where("maintenanceJobs.instances_id", $arguments['instanceid']);
        $DBLIB->where("maintenanceJobs.maintenanceJobs_deleted", 0);
        $DBLIB->join("maintenanceJobsStatuses", "maintenanceJobs.maintenanceJobsStatuses_id=maintenanceJobsStatuses.maintenanceJobsStatuses_id", "LEFT");
        $DBLIB->where("(maintenanceJobsStatuses.maintenanceJobsStatuses_showJobInMainList = 1 OR maintenanceJobs.maintenanceJobsStatuses_id IS NULL)");
        $totalJobCount = $DBLIB->getValue("maintenanceJobs", "COUNT(*)");

        $DBLIB->where("maintenanceJobs.instances_id", $arguments['instanceid']);
        $DBLIB->where("maintenanceJobs.maintenanceJobs_deleted", 0);
        $DBLIB->join("maintenanceJobsStatuses", "maintenanceJobs.maintenanceJobsStatuses_id=maintenanceJobsStatuses.maintenanceJobsStatuses_id", "LEFT");
        $DBLIB->where("(maintenanceJobsStatuses.maintenanceJobsStatuses_showJobInMainList = 1 OR maintenanceJobs.maintenanceJobsStatuses_id IS NULL)");
        $DBLIB->where("maintenanceJobs_user_assignedTo",$arguments['userid']);
        $myJobCount = $DBLIB->getValue("maintenanceJobs", "COUNT(*)");

        return ["TOTAL" => $totalJobCount, "MY" => $myJobCount];
    }
    private function myMaintenance($arguments = []) {
        global $DBLIB;
        if (!$arguments['instanceid']) return [];
        if (!$arguments['userid']) return [];

        $DBLIB->where("maintenanceJobs.instances_id", $arguments['instanceid']);
        $DBLIB->where("maintenanceJobs.maintenanceJobs_deleted", 0);
        $DBLIB->join("maintenanceJobsStatuses", "maintenanceJobs.maintenanceJobsStatuses_id=maintenanceJobsStatuses.maintenanceJobsStatuses_id", "LEFT");
        $DBLIB->where("(maintenanceJobsStatuses.maintenanceJobsStatuses_showJobInMainList = 1 OR maintenanceJobs.maintenanceJobsStatuses_id IS NULL)");
        $DBLIB->where("maintenanceJobs_user_assignedTo",$arguments['userid']);
        $DBLIB->orderBy("maintenanceJobsStatuses.maintenanceJobsStatuses_order", "ASC");
        $DBLIB->orderBy("maintenanceJobs.maintenanceJobs_priority", "ASC");
        $DBLIB->orderBy("maintenanceJobs.maintenanceJobs_timestamp_due", "ASC");
        $DBLIB->orderBy("maintenanceJobs.maintenanceJobs_timestamp_added", "ASC");
        $jobs = $DBLIB->get('maintenanceJobs', null, ["maintenanceJobs.*", "maintenanceJobsStatuses.maintenanceJobsStatuses_name"]);
        return $jobs;
    }

    private function myCalendar($arguments = [])
    {
        global $DBLIB;
        if (!$arguments['instanceid']) return [];
        if (!$arguments['userid']) return [];

        $DBLIB->join("crewAssignments", "crewAssignments.projects_id=projects.projects_id", "LEFT");
        $DBLIB->join("projectsStatuses", "projects.projectsStatuses_id=projectsStatuses.projectsStatuses_id", "LEFT");
        $DBLIB->join("clients", "projects.clients_id=clients.clients_id", "LEFT");
        $DBLIB->where("crewAssignments.users_userid", $arguments['userid']);
        $DBLIB->where("crewAssignments.crewAssignments_deleted", 0);
        $DBLIB->where("projectsStatuses.projectsStatuses_assetsReleased", 0);
        $DBLIB->where("projects.instances_id",  $arguments['instanceid']);
        $DBLIB->orderBy("projects.projects_dates_use_start", "ASC");
        $DBLIB->orderBy(
            "projects.projects_dates_use_end",
            "ASC"
        );
        $DBLIB->orderBy("projects.projects_name", "ASC");
        return $DBLIB->get("projects", null, ["crewAssignments.*", "projects.projects_dates_use_start", "projects.projects_dates_use_end", "projects.projects_name", "clients.clients_name", "projects.projects_id", "projectsStatuses.projectsStatuses_name", PROJECT_STATUS_FULL_NAME, "projectsStatuses.projectsStatuses_foregroundColour", "projectsStatuses.projectsStatuses_backgroundColour"]);
    }

    /*
     * Dashboard widgets (see dashboard.php). Each works on the business the user is in, checks the permissions its
     * widget needs again, and reads a bounded number of rows in a fixed number of queries.
     */

    /** The columns the project lists show */
    const DASHBOARD_PROJECT_COLUMNS = ["projects.projects_id", "projects.projects_name", "projects.projects_dates_use_start", "projects.projects_dates_use_end", "projects.projects_dates_deliver_start", "projects.projects_dates_deliver_end", "clients.clients_name", "projectsStatuses.projectsStatuses_name", PROJECT_STATUS_FULL_NAME];

    /** Projects in the business that are live: not deleted, archived, lost or cancelled */
    private function liveProjects()
    {
        global $DBLIB, $AUTH;
        $DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->where("projects.projects_deleted", 0);
        $DBLIB->where("projects.projects_archived", 0);
        $DBLIB->join("projectsStatuses", "projects.projectsStatuses_id=projectsStatuses.projectsStatuses_id", "LEFT");
        $DBLIB->join("clients", "projects.clients_id=clients.clients_id", "LEFT");
        $DBLIB->where("(projectsStatuses.projectsStatuses_pipelineStage IS NULL OR projectsStatuses.projectsStatuses_pipelineStage NOT IN ('LOST', 'CANCELLED'))");
    }

    /** Projects I manage or am crew on that haven't finished */
    private function myProjects($arguments = [])
    {
        global $DBLIB, $AUTH;
        if (!$AUTH->data['instance'] or !$AUTH->instancePermissionCheck("PROJECTS:VIEW")) return [];
        $this->liveProjects();
        $DBLIB->where("(projects.projects_manager = ? OR projects.projects_id IN (SELECT crewAssignments.projects_id FROM crewAssignments WHERE crewAssignments.users_userid = ? AND crewAssignments.crewAssignments_deleted = 0))", [$AUTH->data['users_userid'], $AUTH->data['users_userid']]);
        $DBLIB->where("(COALESCE(projects.projects_dates_deliver_end, projects.projects_dates_use_end) IS NULL OR COALESCE(projects.projects_dates_deliver_end, projects.projects_dates_use_end) >= ?)", [date("Y-m-d H:i:s")]);
        $DBLIB->orderBy("projects.projects_dates_use_start IS NULL", "ASC");
        $DBLIB->orderBy("projects.projects_dates_use_start", "ASC");
        $DBLIB->orderBy("projects.projects_name", "ASC");
        return $DBLIB->get("projects", 8, array_merge(self::DASHBOARD_PROJECT_COLUMNS, ["projects.projects_manager"]));
    }

    /** Projects whose kit goes out, or comes back, in the next 7 days (their delivery dates) */
    private function goingOut($arguments = [])
    {
        global $DBLIB, $AUTH;
        if (!$AUTH->data['instance'] or !$AUTH->instancePermissionCheck("PROJECTS:VIEW")) return [];
        $from = date("Y-m-d 00:00:00");
        $to = date("Y-m-d 00:00:00", strtotime("+8 days")); //Today and the next 7 days
        $return = [];
        foreach (["OUT" => "projects.projects_dates_deliver_start", "BACK" => "projects.projects_dates_deliver_end"] as $key => $column) {
            $this->liveProjects();
            $DBLIB->where($column, $from, ">=");
            $DBLIB->where($column, $to, "<");
            $DBLIB->orderBy($column, "ASC");
            $return[$key] = $DBLIB->get("projects", 8, self::DASHBOARD_PROJECT_COLUMNS);
        }
        return $return;
    }

    /**
     * Three things to chase, each counted, with the first few:
     *  - OVERDUE: assets still out on a project (their latest movement is to it) whose dates have ended
     *  - QUOTES: projects on a status in the Opportunity stage of the pipeline (a quote that's been sent)
     *  - MAINTENANCE: assets booked on a project that hasn't finished which an open maintenance job flags or blocks
     */
    private function needsAttention($arguments = [])
    {
        global $DBLIB, $AUTH;
        if (!$AUTH->data['instance'] or !$AUTH->instancePermissionCheck("PROJECTS:VIEW")) return [];
        $instanceId = $AUTH->data['instance']['instances_id'];
        $now = date("Y-m-d H:i:s");
        $return = [];

        $DBLIB->where("assets.instances_id", $instanceId);
        $DBLIB->where("assets.assets_deleted", 0);
        $DBLIB->join("assetsMovements", "assets.assetsMovements_id=assetsMovements.assetsMovements_id", "INNER");
        $DBLIB->join("projects", "assetsMovements.projects_id=projects.projects_id", "INNER");
        $DBLIB->join("clients", "projects.clients_id=clients.clients_id", "LEFT");
        $DBLIB->where("assetsMovements.assetsMovements_to", "PROJECT");
        $DBLIB->where("projects.instances_id", $instanceId);
        $DBLIB->where("projects.projects_deleted", 0);
        $DBLIB->where("COALESCE(projects.projects_dates_deliver_end, projects.projects_dates_use_end)", $now, "<");
        $DBLIB->groupBy("projects.projects_id");
        $DBLIB->orderBy("COALESCE(projects.projects_dates_deliver_end, projects.projects_dates_use_end)", "ASC");
        $overdue = $DBLIB->get("assets", 50, ["projects.projects_id", "projects.projects_name", "clients.clients_name", "COALESCE(projects.projects_dates_deliver_end, projects.projects_dates_use_end) AS projects_end", "COUNT(*) AS assetCount"]);
        $return['OVERDUE'] = ["COUNT" => array_sum(array_column($overdue, "assetCount")), "PROJECTS" => array_slice($overdue, 0, 5), "MORE" => count($overdue) > 5];

        $this->liveProjects();
        $DBLIB->where("projectsStatuses.projectsStatuses_pipelineStage", "OPPORTUNITY");
        $DBLIB->orderBy("projects.projects_dates_use_start IS NULL", "ASC");
        $DBLIB->orderBy("projects.projects_dates_use_start", "ASC");
        $quotes = $DBLIB->get("projects", 50, self::DASHBOARD_PROJECT_COLUMNS);
        $return['QUOTES'] = ["COUNT" => count($quotes), "PROJECTS" => array_slice($quotes, 0, 5), "MORE" => count($quotes) > 5];

        if ($AUTH->instancePermissionCheck("MAINTENANCE_JOBS:VIEW")) {
            $DBLIB->where("maintenanceJobs.instances_id", $instanceId);
            $DBLIB->where("maintenanceJobs.maintenanceJobs_deleted", 0);
            $DBLIB->where("(maintenanceJobs.maintenanceJobs_flagAssets = 1 OR maintenanceJobs.maintenanceJobs_blockAssets = 1)");
            $DBLIB->join("maintenanceJobsStatuses", "maintenanceJobs.maintenanceJobsStatuses_id=maintenanceJobsStatuses.maintenanceJobsStatuses_id", "LEFT");
            $DBLIB->where("(maintenanceJobsStatuses.maintenanceJobsStatuses_showJobInMainList = 1 OR maintenanceJobs.maintenanceJobsStatuses_id IS NULL)");
            $assetIds = [];
            foreach ($DBLIB->get("maintenanceJobs", 200, ["maintenanceJobs.maintenanceJobs_assets"]) as $job) {
                foreach (explode(",", (string) $job['maintenanceJobs_assets']) as $assetId) if (intval($assetId) > 0) $assetIds[intval($assetId)] = true;
            }
            $booked = [];
            if (count($assetIds) > 0) {
                $this->liveProjects();
                $DBLIB->join("assetsAssignments", "assetsAssignments.projects_id=projects.projects_id", "INNER");
                $DBLIB->where("assetsAssignments.assetsAssignments_deleted", 0);
                $DBLIB->where("assetsAssignments.assets_id", array_keys($assetIds), "IN");
                $DBLIB->where("(COALESCE(projects.projects_dates_deliver_end, projects.projects_dates_use_end) IS NULL OR COALESCE(projects.projects_dates_deliver_end, projects.projects_dates_use_end) >= ?)", [$now]);
                $DBLIB->groupBy("projects.projects_id");
                $DBLIB->orderBy("projects.projects_dates_use_start IS NULL", "ASC");
                $DBLIB->orderBy("projects.projects_dates_use_start", "ASC");
                $booked = $DBLIB->get("projects", 50, array_merge(self::DASHBOARD_PROJECT_COLUMNS, ["COUNT(DISTINCT assetsAssignments.assets_id) AS assetCount"]));
            }
            $return['MAINTENANCE'] = ["COUNT" => array_sum(array_column($booked, "assetCount")), "PROJECTS" => array_slice($booked, 0, 5), "MORE" => count($booked) > 5];
        }
        return $return;
    }

    /**
     * What clients owe on won work that has ended or fallen due - the same projects and figures as the Receivables
     * page, from each project's finance cache. Written-off amounts aren't counted.
     */
    private function moneyOwed($arguments = [])
    {
        global $DBLIB, $AUTH;
        if (!$AUTH->data['instance'] or !$AUTH->instancePermissionCheck("FINANCE:PAYMENTS_LEDGER:VIEW")) return [];
        $currency = new Currency($AUTH->data['instance']['instances_config_currency']);
        $DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->where("projects.projects_deleted", 0);
        $DBLIB->where("projectsStatuses.projectsStatuses_pipelineStage", "WON");
        $DBLIB->where("projectsTypes.projectsTypes_config_finance", 1);
        $DBLIB->where("(" . projectLatestDateSql() . " < '" . date("Y-m-d H:i:s") . "' OR projects.projects_paymentDueDate < '" . date("Y-m-d") . "' OR projects.projects_invoiceDueDate < '" . date("Y-m-d") . "')");
        $DBLIB->join("projectsStatuses", "projects.projectsStatuses_id=projectsStatuses.projectsStatuses_id", "LEFT");
        $DBLIB->join("projectsTypes", "projects.projectsTypes_id=projectsTypes.projectsTypes_id", "LEFT");
        $DBLIB->join("clients", "projects.clients_id=clients.clients_id", "LEFT");
        //Each project's latest finance cache, as projectBalance() reads it
        $DBLIB->join("projectsFinanceCache", "projectsFinanceCache.projectsFinanceCache_id = (SELECT latest.projectsFinanceCache_id FROM projectsFinanceCache AS latest WHERE latest.projects_id = projects.projects_id ORDER BY latest.projectsFinanceCache_timestamp DESC, latest.projectsFinanceCache_id DESC LIMIT 1)", "INNER");
        $DBLIB->where("projectsFinanceCache.projectsFinanceCache_grandTotal", 0, ">");
        $projects = $DBLIB->get("projects", null, ["projects.projects_id", "projects.projects_name", "projects.projects_dates_deliver_end", "projects.projects_dates_deliver_start", "projects.projects_dates_use_start", "projects.projects_dates_use_end", "projects.projects_paymentDueDate", "projects.projects_invoiceDueDate", "projects.projects_collectionStatus", "clients.clients_name", "projectsFinanceCache.projectsFinanceCache_grandTotal"]);

        $return = ["OUTSTANDING" => new Money(0, $currency), "OVERDUE" => new Money(0, $currency), "PROJECTS" => [], "OVERDUECOUNT" => 0];
        foreach ($projects as $project) {
            $project['outstanding'] = new Money($project['projectsFinanceCache_grandTotal'], $currency);
            $project['dueDate'] = projectPaymentDueDate($project, $AUTH->data['instance']['instances_config_paymentDueDays']);
            $project['state'] = projectCollectionState($project, $project['outstanding'], $project['dueDate']);
            if (!in_array($project['state'], ["NOT_DUE", "PAST_DUE", "COLLECTIONS"])) continue;
            $return['OUTSTANDING'] = $return['OUTSTANDING']->add($project['outstanding']);
            if ($project['state'] == "NOT_DUE") continue;
            $return['OVERDUE'] = $return['OVERDUE']->add($project['outstanding']);
            $return['OVERDUECOUNT']++;
            $project['stateName'] = PROJECT_COLLECTION_STATES[$project['state']];
            $return['PROJECTS'][] = $project;
        }
        usort($return['PROJECTS'], function ($a, $b) { return $b['projectsFinanceCache_grandTotal'] <=> $a['projectsFinanceCache_grandTotal']; }); //Largest first
        $return['PROJECTS'] = array_slice($return['PROJECTS'], 0, 5);
        return $return;
    }

    //What there is to do about purchase orders. Each links to the list of them narrowed to the same ones
    private function purchaseOrdersToDo($arguments = [])
    {
        global $AUTH;
        if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:VIEW")) return ["ROWS" => []];
        require_once __DIR__ . '/../../common/libs/bCMS/purchaseOrderReceiving.php';
        $orders = [];
        foreach (array_keys(PURCHASE_ORDER_SHOWS) as $show) $orders[$show] = purchaseOrderRows(...purchaseOrdersShow($show)); //Newest first
        $oldest = fn($show) => count($orders[$show]) > 0 ? end($orders[$show]) : null;
        $due = array_filter(array_map(fn($order) => $order['toReturn']['due'] ?? null, purchaseOrdersWithReceiving($orders['toReturn'])), fn($date) => $date !== null and $date >= date("Y-m-d"));
        $receive = $oldest("toReceive");
        $draft = $oldest("oldDrafts");
        return ["ROWS" => [
            ["show" => "toReceive", "name" => "To receive", "count" => count($orders['toReceive']), "text" => $receive ? "Oldest is " . $receive['number'] . " from" : null, "date" => $receive ? $receive['purchaseOrders_orderDate'] ?? $receive['purchaseOrders_created'] : null, "badge" => "info"],
            ["show" => "toReturn", "name" => subrentalLabel("Subrentals") . " to give back", "count" => count($orders['toReturn']), "text" => count($due) > 0 ? "Next is due back" : null, "date" => count($due) > 0 ? min($due) : null, "badge" => "info"],
            ["show" => "overdue", "name" => subrentalLabel("Subrentals") . " overdue back", "count" => count($orders['overdue']), "text" => null, "date" => null, "badge" => "danger"],
            ["show" => "oldDrafts", "name" => "Drafts older than " . documentSettingsStored()['poDraftDays'] . " days", "count" => count($orders['oldDrafts']), "text" => $draft ? "Oldest is from" : null, "date" => $draft['purchaseOrders_created'] ?? null, "badge" => "warning"],
        ]];
    }

    //What there is to do about vendors' bills. Amounts are what is still owed, in minor units
    private function vendorBillsToDo($arguments = [])
    {
        global $AUTH;
        if (!$AUTH->instancePermissionCheck("VENDOR_BILLS:VIEW")) return ["ROWS" => []];
        require_once __DIR__ . '/../../common/libs/bCMS/vendorBills.php';
        $rows = [];
        foreach ([["To approve", ["status" => "awaiting"], "warning"], ["Overdue", ["due" => "overdue"], "danger"], ["Due in the next 7 days", ["due" => "week"], "warning"]] as [$name, $filter, $badge]) {
            $bills = vendorBillsList($filter, null)['bills'];
            $rows[] = ["name" => $name, "query" => http_build_query($filter), "count" => count($bills), "amount" => array_sum(array_column($bills, "balance")), "badge" => $badge];
        }
        $unbilled = vendorBillsUnbilled();
        $rows[] = ["name" => "Received but not billed", "query" => "view=unbilled", "count" => count($unbilled), "amount" => array_sum(array_column($unbilled, "unbilled")), "badge" => "info"];
        return ["ROWS" => $rows];
    }

    /** My upcoming crew roles, and open vacancies I could apply for */
    private function myShifts($arguments = [])
    {
        global $DBLIB, $AUTH;
        if (!$AUTH->data['instance']) return [];
        $now = date("Y-m-d H:i:s");
        $this->liveProjects();
        $DBLIB->join("crewAssignments", "crewAssignments.projects_id=projects.projects_id", "INNER");
        $DBLIB->where("crewAssignments.users_userid", $AUTH->data['users_userid']);
        $DBLIB->where("crewAssignments.crewAssignments_deleted", 0);
        $DBLIB->where("(projects.projects_dates_use_end IS NULL OR projects.projects_dates_use_end >= ?)", [$now]);
        $DBLIB->orderBy("projects.projects_dates_use_start IS NULL", "ASC");
        $DBLIB->orderBy("projects.projects_dates_use_start", "ASC");
        $return = ["SHIFTS" => $DBLIB->get("projects", 6, array_merge(self::DASHBOARD_PROJECT_COLUMNS, ["crewAssignments.crewAssignments_role"])), "VACANCIES" => false];

        if ($AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:VIEW:VIEW_AND_APPLY_FOR_CREW_ROLES")) {
            //The same vacancies as project/crew/vacancies.php lists
            $DBLIB->where("projectsVacantRoles.projectsVacantRoles_deleted", 0);
            $DBLIB->where("projectsVacantRoles.projectsVacantRoles_open", 1);
            if ($AUTH->data['instance']["instancePositions_id"]) $DBLIB->where("(projectsVacantRoles.projectsVacantRoles_visibleToGroups IS NULL OR (FIND_IN_SET(" . intval($AUTH->data['instance']["instancePositions_id"]) . ", projectsVacantRoles.projectsVacantRoles_visibleToGroups) > 0))");
            $DBLIB->where("(projectsVacantRoles.projectsVacantRoles_deadline IS NULL OR projectsVacantRoles.projectsVacantRoles_deadline >= ?)", [$now]);
            $DBLIB->where("(projectsVacantRoles.projectsVacantRoles_slots > projectsVacantRoles.projectsVacantRoles_slotsFilled)");
            $DBLIB->join("projects", "projectsVacantRoles.projects_id=projects.projects_id", "LEFT");
            $DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
            $DBLIB->where("projects.projects_deleted", 0);
            $DBLIB->where("projects.projects_archived", 0);
            $DBLIB->where("(projects.projects_dates_use_end IS NULL OR projects.projects_dates_use_end >= ?)", [$now]);
            //Not ones they've already applied for
            $DBLIB->where("projectsVacantRoles.projectsVacantRoles_id NOT IN (SELECT projectsVacantRolesApplications.projectsVacantRoles_id FROM projectsVacantRolesApplications WHERE projectsVacantRolesApplications.users_userid = ? AND projectsVacantRolesApplications.projectsVacantRolesApplications_deleted = 0 AND projectsVacantRolesApplications.projectsVacantRolesApplications_withdrawn = 0)", [$AUTH->data['users_userid']]);
            $DBLIB->orderBy("projects.projects_dates_use_start", "ASC");
            $DBLIB->orderBy("projectsVacantRoles.projectsVacantRoles_deadline", "ASC");
            $return['VACANCIES'] = $DBLIB->get("projectsVacantRoles", 5, ["projectsVacantRoles.projectsVacantRoles_id", "projectsVacantRoles.projectsVacantRoles_name", "projectsVacantRoles.projectsVacantRoles_deadline", "projects.projects_id", "projects.projects_name", "projects.projects_dates_use_start", "projects.projects_dates_use_end"]);
        }
        return $return;
    }

    /** What starts, ends, goes out or comes back today, and maintenance jobs due today */
    private function todayAgenda($arguments = [])
    {
        global $DBLIB, $AUTH;
        if (!$AUTH->data['instance']) return [];
        $from = date("Y-m-d 00:00:00");
        $to = date("Y-m-d 00:00:00", strtotime("+1 day"));
        $return = ["EVENTS" => false, "MAINTENANCE" => false];
        if ($AUTH->instancePermissionCheck("PROJECTS:VIEW")) {
            $columns = ["projects_dates_deliver_start" => "Goes out", "projects_dates_use_start" => "Starts", "projects_dates_use_end" => "Ends", "projects_dates_deliver_end" => "Comes back"];
            $this->liveProjects();
            $DBLIB->where("(" . implode(" OR ", array_map(function ($column) { return "(projects." . $column . " >= ? AND projects." . $column . " < ?)"; }, array_keys($columns))) . ")", array_merge(...array_fill(0, count($columns), [$from, $to])));
            $DBLIB->orderBy("projects.projects_name", "ASC");
            $return['EVENTS'] = [];
            foreach ($DBLIB->get("projects", 20, self::DASHBOARD_PROJECT_COLUMNS) as $project) {
                foreach ($columns as $column => $label) {
                    if ($project[$column] !== null and $project[$column] >= $from and $project[$column] < $to) $return['EVENTS'][] = ["time" => $project[$column], "what" => $label, "project" => $project];
                }
            }
            usort($return['EVENTS'], function ($a, $b) { return strcmp($a['time'], $b['time']); });
        }
        if ($AUTH->instancePermissionCheck("MAINTENANCE_JOBS:VIEW")) {
            $DBLIB->where("maintenanceJobs.instances_id", $AUTH->data['instance']['instances_id']);
            $DBLIB->where("maintenanceJobs.maintenanceJobs_deleted", 0);
            $DBLIB->join("maintenanceJobsStatuses", "maintenanceJobs.maintenanceJobsStatuses_id=maintenanceJobsStatuses.maintenanceJobsStatuses_id", "LEFT");
            $DBLIB->where("(maintenanceJobsStatuses.maintenanceJobsStatuses_showJobInMainList = 1 OR maintenanceJobs.maintenanceJobsStatuses_id IS NULL)");
            $DBLIB->where("maintenanceJobs.maintenanceJobs_timestamp_due", $from, ">=");
            $DBLIB->where("maintenanceJobs.maintenanceJobs_timestamp_due", $to, "<");
            $DBLIB->orderBy("maintenanceJobs.maintenanceJobs_timestamp_due", "ASC");
            $return['MAINTENANCE'] = $DBLIB->get("maintenanceJobs", 10, ["maintenanceJobs.maintenanceJobs_id", "maintenanceJobs.maintenanceJobs_title", "maintenanceJobs.maintenanceJobs_timestamp_due"]);
        }
        return $return;
    }
}