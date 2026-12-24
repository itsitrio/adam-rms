<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/bCMS/projectsListViews.php';

use Money\Currency;
use Money\Money;

if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['pageConfig'] = ["TITLE" => "Projects", "BREADCRUMB" => false];
$instanceId = (int) $AUTH->data['instance']['instances_id'];
$now = time();

//The person's saved views and the ones shared with them. The page on its own opens the one they've chosen to open by default, if any
$savedViews = projectsListViews();
if (!$_GET) foreach ($savedViews as $savedView) if ($savedView['default']) {
    header("Location: " . $CONFIG['ROOTURL'] . "/project/list.php?" . http_build_query($savedView['params'] + ["saved" => $savedView['id']]));
    exit;
}

//The view: the one asked for, which is remembered for this person on this browser, or else the one they had last
$viewCookie = "projectsView_" . $AUTH->data['users_userid'];
$views = ["list" => "List", "table" => "Table", "board" => "Board"];
$view = $_GET['view'] ?? null;
if (is_string($view) and isset($views[$view])) {
    if (($_COOKIE[$viewCookie] ?? null) !== $view) setcookie($viewCookie, $view, [
        "expires" => $now + 365 * 86400,
        "path" => parse_url($CONFIG['ROOTURL'], PHP_URL_PATH) ?: "/",
        "secure" => parse_url($CONFIG['ROOTURL'], PHP_URL_SCHEME) === "https",
        "httponly" => true,
        "samesite" => "Lax",
    ]);
} else {
    $view = $_COOKIE[$viewCookie] ?? null;
    if (!is_string($view) or !isset($views[$view])) $view = "list";
}
$PAGEDATA['view'] = $view;
$PAGEDATA['views'] = $views;

/*
 * Filters. Each one in use is in $params, which the page's links are made from, and $chips, which each remove one. An id
 * that isn't one of this business's matches no projects, rather than being ignored and listing them all.
 */
$params = [];
$chips = [];
$unknownFilter = false;
$filterId = fn($value) => is_scalar($value) && $value !== "" ? intval($value) : null; //Null for a filter that's not in use
$addFilter = function (string $name, string $label, ?int $id, ?string $found) use (&$params, &$chips, &$unknownFilter) {
    if ($id === null) return;
    $params[$name] = $id;
    $chips[] = ["name" => $name, "label" => $label . ": " . ($found ?? "not found")];
    if ($found === null) $unknownFilter = true;
};

$PAGEDATA['search'] = (isset($_GET['q']) and is_string($_GET['q'])) ? trim($_GET['q']) : "";
if ($PAGEDATA['search'] !== "") $params['q'] = $PAGEDATA['search'];

$clientId = $filterId($_GET['client'] ?? null);
$DBLIB->where("clients.clients_deleted", 0);
$DBLIB->where("clients.instances_id", $instanceId);
//The clients to choose from are the ones with projects
$DBLIB->where("(clients.clients_id = ? OR clients.clients_id IN (SELECT clientProjects.clients_id FROM projects clientProjects WHERE clientProjects.instances_id = ? AND clientProjects.projects_deleted = 0))", [$clientId ?? 0, $instanceId]);
$DBLIB->orderBy("clients.clients_name", "ASC");
$PAGEDATA['CLIENTS'] = array_column($DBLIB->get("clients", null, ["clients_id", "clients_name", "clients_archived"]) ?: [], null, "clients_id");
$PAGEDATA['CLIENT'] = $PAGEDATA['CLIENTS'][$clientId] ?? null;
$addFilter("client", "Client", $clientId, $PAGEDATA['CLIENT']['clients_name'] ?? null);

$locationId = $filterId($_GET['location'] ?? null);
$PAGEDATA['LOCATION'] = null;
if ($locationId !== null) {
    $DBLIB->where("locations_deleted", 0);
    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("locations_id", $locationId);
    $PAGEDATA['LOCATION'] = $DBLIB->getOne("locations", ["locations_id", "locations_name", "locations_archived"]);
}
$addFilter("location", "Venue", $locationId, $PAGEDATA['LOCATION']['locations_name'] ?? null);

//Every status of the business in its order, deleted ones too, as projects can still be on them
$DBLIB->where("instances_id", $instanceId);
$DBLIB->orderBy("projectsStatuses_rank", "ASC");
$DBLIB->orderBy("projectsStatuses_id", "ASC");
$statuses = array_column($DBLIB->get("projectsStatuses", null, ["projectsStatuses_id", "projectsStatuses_name", PROJECT_STATUS_FULL_NAME, PROJECT_STATUS_IS_HEADING . " AS isHeading", "projectsStatuses_parent", "projectsStatuses_backgroundColour", "projectsStatuses_assetsReleased", "projectsStatuses_retired", "projectsStatuses_deleted"]) ?: [], null, "projectsStatuses_id");
//A sub-status's heading, or the status itself
$topStatus = fn($id) => isset($statuses[$statuses[$id]['projectsStatuses_parent'] ?? 0]) ? $statuses[$id]['projectsStatuses_parent'] : $id;
$statusId = $filterId($_GET['status'] ?? null);
$PAGEDATA['STATUS'] = $statuses[$statusId] ?? null;
$addFilter("status", "Status", $statusId, $PAGEDATA['STATUS']['projectsStatuses_fullName'] ?? null);

$typeId = $filterId($_GET['type'] ?? null);
$DBLIB->where("projectsTypes_deleted", 0);
$DBLIB->where("instances_id", $instanceId);
$DBLIB->orderBy("projectsTypes_retired", "ASC");
$DBLIB->orderBy("projectsTypes_name", "ASC");
$PAGEDATA['TYPES'] = array_column($DBLIB->get("projectsTypes", null, ["projectsTypes_id", "projectsTypes_name"]) ?: [], null, "projectsTypes_id");
$PAGEDATA['TYPE'] = $PAGEDATA['TYPES'][$typeId] ?? null;
$addFilter("type", "Type", $typeId, $PAGEDATA['TYPE']['projectsTypes_name'] ?? null);

//The managers to choose from are the people who manage one of the business's projects, and you
$managerId = $filterId($_GET['manager'] ?? null);
$DBLIB->where("(users.users_userid = ? OR users.users_userid IN (SELECT managedProjects.projects_manager FROM projects managedProjects WHERE managedProjects.instances_id = ? AND managedProjects.projects_deleted = 0))", [$AUTH->data['users_userid'], $instanceId]);
$DBLIB->orderBy("users.users_name1", "ASC");
$DBLIB->orderBy("users.users_name2", "ASC");
$PAGEDATA['MANAGERS'] = array_column($DBLIB->get("users", null, ["users.users_userid", "users.users_name1", "users.users_name2"]) ?: [], null, "users_userid");
$PAGEDATA['MANAGER'] = $PAGEDATA['MANAGERS'][$managerId] ?? null;
$addFilter("manager", "Manager", $managerId, $PAGEDATA['MANAGER'] ? trim($PAGEDATA['MANAGER']['users_name1'] . " " . $PAGEDATA['MANAGER']['users_name2']) : null);

if ($PAGEDATA['TYPE']) $PAGEDATA['pageConfig']['TITLE'] = $PAGEDATA['TYPE']['projectsTypes_name'] . " Projects";
elseif ($PAGEDATA['LOCATION']) $PAGEDATA['pageConfig']['TITLE'] = $PAGEDATA['LOCATION']['locations_name'] . " Projects";
elseif ($PAGEDATA['CLIENT']) $PAGEDATA['pageConfig']['TITLE'] = $PAGEDATA['CLIENT']['clients_name'] . " Projects";
elseif ($PAGEDATA['STATUS']) $PAGEDATA['pageConfig']['TITLE'] = "Projects with status " . $PAGEDATA['STATUS']['projectsStatuses_fullName'];

//The table's columns that can be hidden, and the ones it has until others are chosen. The other views only pass the choice on
$optionalColumns = ["type", "client", "manager", "start", "end", "status", "total", "paid", "balance"];
$defaultColumns = ["client", "start", "end", "status", "total", "paid", "balance"];
$shownColumns = $defaultColumns;
if (isset($_GET['cols']) and is_string($_GET['cols'])) {
    $chosenColumns = array_values(array_intersect($optionalColumns, explode(",", $_GET['cols'])));
    if ($chosenColumns or $_GET['cols'] === "none") $shownColumns = $chosenColumns;
}
if ($shownColumns !== $defaultColumns) $params['cols'] = implode(",", $shownColumns) ?: "none";

//The saved view that was opened stays in the links, so that what's changed since can be saved to it
$savedView = null;
foreach ($savedViews as $candidate) if ($candidate['id'] === $filterId($_GET['saved'] ?? null)) $savedView = $candidate;
if ($savedView) $params['saved'] = $savedView['id'];

//Archived projects: "0" leaves them out, "1" shows only them, and the table can show "all". The board is for active projects only
$archived = $_GET['archived'] ?? "0";
if (!in_array($archived, $view == "table" ? ["0", "1", "all"] : ($view == "list" ? ["0", "1"] : ["0"]), true)) $archived = "0";
$sharedParams = $params + ($archived === "1" ? ["archived" => "1"] : []); //What stays in use when the view changes
if ($archived !== "0") $params['archived'] = $archived;
//The table can also be narrowed to projects that haven't ended and to ones with something left to pay
$upcoming = ($view == "table" and ($_GET['when'] ?? null) === "upcoming");
$balanceDue = ($view == "table" and ($_GET['balance'] ?? null) === "due");
if ($upcoming) {
    $params['when'] = "upcoming";
    $chips[] = ["name" => "when", "label" => "Not ended"];
}
if ($balanceDue) {
    $params['balance'] = "due";
    $chips[] = ["name" => "balance", "label" => "Balance due"];
}
if ($archived === "all") $chips[] = ["name" => "archived", "label" => "Archived: shown"];
$params['view'] = $view; //Always, as the page with no parameters may open a saved view
$PAGEDATA['archived'] = $archived;
$PAGEDATA['chips'] = $chips;
$PAGEDATA['viewParams'] = array_map(fn($name) => ["view" => $name] + $sharedParams, array_combine(array_keys($views), array_keys($views)));
unset($PAGEDATA['viewParams']['board']['archived']);

/*
 * The queries
 */
$startSql = "COALESCE(projects.projects_dates_use_start, projects.projects_dates_use_end)";
$endSql = "COALESCE(projects.projects_dates_use_end, projects.projects_dates_use_start)";
$sqlDate = fn(int $timestamp) => "'" . date("Y-m-d H:i:s", $timestamp) . "'";

/**
 * Joins `money`: what's been paid and what's still due from the latest finance cache, for each project on its own, or
 * with its sub-projects' added to it as they're folded under it. A project whose type has finance off adds nothing.
 */
$joinMoney = function (bool $withSubProjects) use ($DBLIB, $instanceId) {
    $project = $withSubProjects ? "COALESCE(moneyProjects.projects_parent_project_id, moneyProjects.projects_id)" : "moneyProjects.projects_id";
    $money = $DBLIB->subQuery("money");
    $money->join("projectsTypes moneyTypes", "moneyProjects.projectsTypes_id=moneyTypes.projectsTypes_id AND moneyTypes.projectsTypes_config_finance=1", "INNER");
    $money->join("projectsFinanceCache moneyCache", "moneyCache.projectsFinanceCache_id=(SELECT latestCache.projectsFinanceCache_id FROM projectsFinanceCache latestCache WHERE latestCache.projects_id=moneyProjects.projects_id ORDER BY latestCache.projectsFinanceCache_timestamp DESC, latestCache.projectsFinanceCache_id DESC LIMIT 1)", "LEFT");
    $money->where("moneyProjects.instances_id", $instanceId);
    $money->where("moneyProjects.projects_deleted", 0);
    $money->groupBy($project);
    $money->get("projects moneyProjects", null, [
        $project . " AS moneyProject",
        "SUM(COALESCE(moneyCache.projectsFinanceCache_grandTotal, 0)) AS balance", //The grand total already has the payments taken off
        "SUM(COALESCE(moneyCache.projectsFinanceCache_paymentsReceived, 0)) AS paid",
        "SUM(moneyProjects.projects_id != " . $project . ") AS subProjects",
    ]);
    $DBLIB->join($money, "money.moneyProject=projects.projects_id", "LEFT");
};
$joinTables = function () use ($DBLIB) {
    $DBLIB->join("clients", "projects.clients_id=clients.clients_id", "LEFT");
    $DBLIB->join("users", "projects.projects_manager=users.users_userid", "LEFT");
    $DBLIB->join("projectsTypes", "projects.projectsTypes_id=projectsTypes.projectsTypes_id", "LEFT");
    $DBLIB->join("projectsStatuses", "projects.projectsStatuses_id=projectsStatuses.projectsStatuses_id", "LEFT");
    $DBLIB->join("projectsStatuses headings", "projectsStatuses.projectsStatuses_parent=headings.projectsStatuses_id", "LEFT");
};
/** The projects that match the filters. Sub-projects are only listed under their parent, so a search or type that finds one brings its parent into the list */
$matching = function (bool $allStatusesAndArchived = false) use ($DBLIB, $PAGEDATA, $instanceId, $unknownFilter, $managerId, $archived, $upcoming, $balanceDue, $endSql, $sqlDate, $now, $joinTables, $joinMoney) {
    $DBLIB->where("projects.instances_id", $instanceId);
    $DBLIB->where("projects.projects_deleted", 0);
    $DBLIB->where("projects.projects_parent_project_id IS NULL");
    if ($unknownFilter) $DBLIB->where("1 = 0");
    if ($PAGEDATA['search'] !== "") {
        $like = "%" . addcslashes($PAGEDATA['search'], "%_\\") . "%";
        $number = preg_match('/^#?(\d{1,10})$/D', $PAGEDATA['search'], $digits) ? (int) $digits[1] : 0;
        $DBLIB->where("(projects.projects_name LIKE ? OR projects.projects_id = ? OR (projectsTypes.projectsTypes_config_client = 1 AND clients.clients_name LIKE ?)
            OR projects.projects_id IN (SELECT sub.projects_parent_project_id FROM projects sub WHERE sub.instances_id = ? AND sub.projects_deleted = 0 AND sub.projects_parent_project_id IS NOT NULL AND (sub.projects_name LIKE ? OR sub.projects_id = ?)))", [$like, $number, $like, $instanceId, $like, $number]);
    }
    if ($PAGEDATA['CLIENT']) $DBLIB->where("projects.clients_id", $PAGEDATA['CLIENT']['clients_id']);
    if ($PAGEDATA['LOCATION']) $DBLIB->where("projects.locations_id", $PAGEDATA['LOCATION']['locations_id']);
    if ($PAGEDATA['MANAGER']) $DBLIB->where("projects.projects_manager", $managerId);
    if ($PAGEDATA['TYPE']) $DBLIB->where("(projects.projectsTypes_id = ? OR projects.projects_id IN (SELECT sub.projects_parent_project_id FROM projects sub WHERE sub.projectsTypes_id = ? AND sub.projects_deleted = 0 AND sub.projects_parent_project_id IS NOT NULL))", [$PAGEDATA['TYPE']['projectsTypes_id'], $PAGEDATA['TYPE']['projectsTypes_id']]);
    if ($upcoming) $DBLIB->where("(" . $endSql . " IS NULL OR " . $endSql . " >= " . $sqlDate($now) . ")");
    if ($balanceDue) $DBLIB->where("money.balance > 0");
    if (!$allStatusesAndArchived) {
        if ($PAGEDATA['STATUS']) $DBLIB->where("(projects.projectsStatuses_id = ? OR projectsStatuses.projectsStatuses_parent = ?)", [$PAGEDATA['STATUS']['projectsStatuses_id'], $PAGEDATA['STATUS']['projectsStatuses_id']]); //A heading's projects are on its sub-statuses
        if ($archived !== "all") $DBLIB->where("projects.projects_archived", (int) $archived);
    }
    $joinTables();
    $joinMoney(true);
};
$columns = ["projects.projects_id", "projects.projects_parent_project_id", "projects.projects_name", "projects.projects_archived", "projects.projects_dates_use_start", "projects.projects_dates_use_end", "projects.projects_manager", "projects.clients_id", "clients.clients_name", "users.users_name1", "users.users_name2", "users.users_email", "users.users_thumbnail",
    "projectsTypes.projectsTypes_name", "projectsTypes.projectsTypes_color", "projectsTypes.projectsTypes_config_finance", "projectsTypes.projectsTypes_config_client",
    "projects.projectsStatuses_id", "projectsStatuses.projectsStatuses_name", PROJECT_STATUS_FULL_NAME, "projectsStatuses.projectsStatuses_foregroundColour", "projectsStatuses.projectsStatuses_backgroundColour", "projectsStatuses.projectsStatuses_assetsReleased",
    "money.balance", "money.paid", "money.subProjects AS moneySubProjects"];

/** "In 7 days", "6 weeks ago": how far off a project is, and whether it's a week or less away or happening now */
$relative = function (?string $start, ?string $end) use ($now) {
    $start = strtotime($start ?? $end ?? "");
    $end = strtotime($end ?? "") ?: $start;
    if (!$start) return ["text" => "", "soon" => false, "finished" => false];
    //In calendar days, whatever the time of day
    $days = fn(int $timestamp) => (int) date_create(date("Y-m-d", $now))->diff(date_create(date("Y-m-d", $timestamp)))->format("%r%a");
    $amount = function (int $days) {
        foreach ([[14, 1, "day"], [61, 7, "week"], [730, 30.44, "month"], [PHP_INT_MAX, 365.25, "year"]] as [$below, $length, $unit]) if ($days < $below) {
            $number = (int) round($days / $length);
            return $number . " " . $unit . ($number == 1 ? "" : "s");
        }
    };
    if ($start > $now) {
        $away = $days($start);
        return ["text" => $away == 0 ? "Today" : ($away == 1 ? "Tomorrow" : "In " . $amount($away)), "soon" => $away <= 7, "finished" => false];
    } elseif ($end >= $now) {
        $left = $days($end);
        return ["text" => $left == 0 ? "Ends today" : ($left == 1 ? "Ends tomorrow" : "Ends in " . $amount($left)), "soon" => true, "finished" => false];
    }
    $ago = -$days($end);
    return ["text" => $ago == 0 ? "Ended today" : ($ago == 1 ? "Yesterday" : $amount($ago) . " ago"), "soon" => false, "finished" => true];
};
$currency = new Currency($AUTH->data['instance']['instances_config_currency']);
/** Adds what the views show of a project to its row */
$forDisplay = function (array $project) use ($currency, $relative) {
    $project['subProjects'] = [];
    $project['relative'] = $relative($project['projects_dates_use_start'], $project['projects_dates_use_end']);
    $project['managerName'] = trim($project['users_name1'] . " " . $project['users_name2']);
    //Hidden where the type has finance off, unless it's the total of sub-projects whose types have it on
    $project['money'] = null;
    if ($project['projectsTypes_config_finance'] == 1 or $project['moneySubProjects'] > 0) {
        $balance = new Money($project['balance'] ?? 0, $currency);
        $paid = new Money($project['paid'] ?? 0, $currency);
        $total = $balance->add($paid);
        $project['money'] = [
            "balance" => $balance, "paid" => $paid, "total" => $total,
            "percent" => $total->isPositive() ? max(0, min(100, intdiv((int) $paid->getAmount() * 100, (int) $total->getAmount()))) : 0,
            "includesSubProjects" => $project['moneySubProjects'] > 0,
        ];
    }
    //Finished work: it has ended, its status has let go of its assets, and nothing is owed on it
    $project['canArchive'] = ($project['projects_archived'] == 0 and $project['relative']['finished'] and $project['projectsStatuses_assetsReleased'] == 1 and (!$project['money'] or !$project['money']['balance']->isPositive()));
    return $project;
};

//How many projects match on each status, and how many of those are archived: what the status filter and Active / Archived would show
$PAGEDATA['archivedCounts'] = ["0" => 0, "1" => 0];
$statusCounts = [];
$matching(true);
$DBLIB->groupBy("projects.projectsStatuses_id");
$DBLIB->groupBy("projects.projects_archived");
foreach ($DBLIB->get("projects", null, ["projects.projectsStatuses_id", "projects.projects_archived", "COUNT(*) AS count"]) ?: [] as $row) {
    if (!isset($statuses[$row['projectsStatuses_id']])) continue;
    $top = $topStatus($row['projectsStatuses_id']);
    if ($archived === "all" or $row['projects_archived'] == $archived) $statusCounts[$top] = ($statusCounts[$top] ?? 0) + $row['count'];
    if (!$PAGEDATA['STATUS'] or in_array($PAGEDATA['STATUS']['projectsStatuses_id'], [$row['projectsStatuses_id'], $top])) $PAGEDATA['archivedCounts'][$row['projects_archived']] += $row['count'];
}
$PAGEDATA['statusChips'] = [];
foreach ($statuses as $id => $status) if ($topStatus($id) == $id and (isset($statusCounts[$id]) or $statusId === $id)) $PAGEDATA['statusChips'][] = $status + ["count" => $statusCounts[$id] ?? 0];
$PAGEDATA['statusTotal'] = array_sum($statusCounts);

//The projects themselves
$page = max(1, $filterId($_GET['page'] ?? null) ?? 1);
$DBLIB->pageLimit = max(1, $filterId($_GET['pageLimit'] ?? null) ?? 30);
if (isset($_GET['pageLimit'])) $params['pageLimit'] = $DBLIB->pageLimit;
$PAGEDATA['pagination'] = ["page" => $page, "total" => 1];
if ($view == "list") {
    $PAGEDATA['groups'] = ["Happening now", "Next 30 days", "Later", "No dates yet", "Recently finished", "Earlier"];
    $month = 30 * 86400;
    $group = "(CASE WHEN " . $startSql . " IS NULL THEN 3 WHEN " . $endSql . " < " . $sqlDate($now - $month) . " THEN 5 WHEN " . $endSql . " < " . $sqlDate($now) . " THEN 4 WHEN " . $startSql . " <= " . $sqlDate($now) . " THEN 0 WHEN " . $startSql . " <= " . $sqlDate($now + $month) . " THEN 1 ELSE 2 END) AS listGroup";
    $matching();
    $DBLIB->groupBy("listGroup");
    $PAGEDATA['groupCounts'] = array_column($DBLIB->get("projects", null, [$group, "COUNT(*) AS count"]) ?: [], "count", "listGroup");

    $matching();
    //What's coming up starts with the soonest, and what's over with the latest
    $DBLIB->orderBy("listGroup", "ASC");
    $DBLIB->orderBy("upcomingStart", "ASC");
    $DBLIB->orderBy("listStart", "DESC");
    $DBLIB->orderBy("projects.projects_name", "ASC");
    $DBLIB->orderBy("projects.projects_id", "ASC");
    $columns = [...$columns, $group, $startSql . " AS listStart", "IF(" . $endSql . " >= " . $sqlDate($now) . ", " . $startSql . ", NULL) AS upcomingStart"];
    $projects = $DBLIB->arraybuilder()->paginate("projects", $page, $columns);
    $PAGEDATA['pagination']['total'] = $DBLIB->totalPages;
} elseif ($view == "table") {
    //What each heading sorts by, and the way it sorts when first clicked
    $sorts = [
        "id" => ["label" => "#", "by" => ["projects.projects_id"], "first" => "asc"],
        "name" => ["label" => "Project", "by" => ["projects.projects_name"], "first" => "asc"],
        "type" => ["label" => "Type", "by" => ["projectsTypes.projectsTypes_name"], "first" => "asc"],
        "client" => ["label" => "Client", "by" => ["clientShown"], "first" => "asc"],
        "manager" => ["label" => "Manager", "by" => ["users.users_name1", "users.users_name2"], "first" => "asc"],
        "start" => ["label" => "Starts", "by" => ["projects.projects_dates_use_start"], "first" => "desc"],
        "end" => ["label" => "Ends", "by" => ["projects.projects_dates_use_end"], "first" => "desc"],
        "status" => ["label" => "Status", "by" => ["topRank", "topStatus", "projectsStatuses.projectsStatuses_rank"], "first" => "asc"], //In the business's order
        "total" => ["label" => "Total", "by" => ["total"], "first" => "desc", "money" => true],
        "paid" => ["label" => "Paid", "by" => ["money.paid"], "first" => "desc", "money" => true],
        "balance" => ["label" => "Balance", "by" => ["money.balance"], "first" => "desc", "money" => true],
    ];
    $sort = $_GET['sort'] ?? null;
    if (is_string($sort) and isset($sorts[$sort])) $params['sort'] = $sort;
    else $sort = "start";
    $dir = $_GET['dir'] ?? null;
    if (in_array($dir, ["asc", "desc"], true)) $params['dir'] = $dir;
    else $dir = $sorts[$sort]['first'];
    $PAGEDATA['sorts'] = $sorts;
    $PAGEDATA['optionalColumns'] = $optionalColumns;
    $PAGEDATA['shownColumns'] = ["id", "name", ...$shownColumns];
    $PAGEDATA['sort'] = $sort;
    $PAGEDATA['dir'] = $dir;

    $matching();
    $totals = $DBLIB->getOne("projects", ["COUNT(*) AS count", "SUM(money.balance) AS balance", "SUM(money.paid) AS paid"]);
    $PAGEDATA['totals'] = ["count" => $totals['count'], "balance" => new Money($totals['balance'] ?? 0, $currency), "paid" => new Money($totals['paid'] ?? 0, $currency)];
    $PAGEDATA['totals']['total'] = $PAGEDATA['totals']['balance']->add($PAGEDATA['totals']['paid']);

    $matching();
    $DBLIB->orderBy("(" . $sorts[$sort]['by'][0] . " IS NULL)", "ASC"); //Ones with nothing in the column are last, whichever way it's sorted
    foreach ($sorts[$sort]['by'] as $by) $DBLIB->orderBy($by, $dir);
    $DBLIB->orderBy("projects.projects_id", "DESC");
    $columns = [...$columns, "IF(projectsTypes.projectsTypes_config_client = 1, clients.clients_name, NULL) AS clientShown", "COALESCE(headings.projectsStatuses_rank, projectsStatuses.projectsStatuses_rank) AS topRank", "COALESCE(headings.projectsStatuses_id, projectsStatuses.projectsStatuses_id) AS topStatus", "(money.balance + money.paid) AS total"];
    $projects = $DBLIB->arraybuilder()->paginate("projects", $page, $columns);
    $PAGEDATA['pagination'] += ["first" => ($page - 1) * $DBLIB->pageLimit + 1];
    $PAGEDATA['pagination']['total'] = $DBLIB->totalPages;

    //The presets are links that set these, and leave the other filters as they are
    $me = (int) $AUTH->data['users_userid'];
    $presets = [
        "Upcoming" => ["when" => "upcoming", "sort" => "start", "dir" => "asc"],
        "Unpaid balances" => ["balance" => "due", "archived" => "all", "sort" => "balance", "dir" => "desc"],
        "My projects" => ["manager" => $me],
        "Everything" => ["archived" => "all"],
    ];
    $presetFilters = array_flip(["when", "balance", "archived", "manager"]);
    $PAGEDATA['presets'] = [];
    foreach ($presets as $name => $preset) $PAGEDATA['presets'][] = [
        "name" => $name,
        "params" => $preset + array_diff_key($params, $presetFilters, ["sort" => 1, "dir" => 1, "saved" => 1]),
        "active" => array_intersect_key($params, $presetFilters) == array_intersect_key($preset, $presetFilters),
    ];
} else {
    $matching();
    $DBLIB->orderBy("(projects.projects_dates_use_start IS NULL)", "ASC");
    $DBLIB->orderBy("projects.projects_dates_use_start", "ASC");
    $DBLIB->orderBy("projects.projects_name", "ASC");
    $DBLIB->orderBy("projects.projects_id", "ASC");
    $projects = $DBLIB->get("projects", null, $columns);
}
$PAGEDATA['params'] = $params;

//The saved view the page is showing: the one that was opened, or else one that's the same as the page is now
$comparable = function (array $params) {
    unset($params['saved']);
    $params = array_map("strval", $params);
    ksort($params);
    return $params;
};
$isShown = fn(array $savedView) => $comparable($savedView['params']) === $comparable($params);
if (!$savedView) foreach ($savedViews as $candidate) if ($isShown($candidate)) {
    $savedView = $candidate;
    break;
}
$PAGEDATA['savedViews'] = $savedViews;
$PAGEDATA['savedView'] = $savedView;
$PAGEDATA['savedViewChanged'] = ($savedView and !$isShown($savedView));
$PAGEDATA['canShareViews'] = $AUTH->instancePermissionCheck(PROJECTS_LIST_VIEW_SHARE_PERMISSION);

//Their sub-projects, all in one query
$PAGEDATA['PROJECTSLIST'] = [];
foreach ($projects ?: [] as $project) $PAGEDATA['PROJECTSLIST'][$project['projects_id']] = $forDisplay($project) + ["expanded" => false];
if ($PAGEDATA['PROJECTSLIST']) {
    $DBLIB->where("projects.projects_parent_project_id", array_keys($PAGEDATA['PROJECTSLIST']), "IN");
    $DBLIB->where("projects.instances_id", $instanceId);
    $DBLIB->where("projects.projects_deleted", 0);
    $joinTables();
    $joinMoney(false);
    $DBLIB->orderBy("projects.projects_dates_use_start", "ASC");
    $DBLIB->orderBy("projects.projects_name", "ASC");
    $DBLIB->orderBy("projects.projects_created", "ASC");
    $found = fn($project) => $PAGEDATA['search'] !== "" && (mb_stripos($project['projects_name'], $PAGEDATA['search']) !== false || ltrim($PAGEDATA['search'], "#") === (string) $project['projects_id']);
    foreach ($DBLIB->get("projects", null, array_slice($columns, 0, array_search("money.subProjects AS moneySubProjects", $columns) + 1)) ?: [] as $subProject) {
        $parent = &$PAGEDATA['PROJECTSLIST'][$subProject['projects_parent_project_id']];
        $parent['subProjects'][] = $forDisplay($subProject);
        if ($found($subProject) and !$found($parent)) $parent['expanded'] = true; //Show what the search found
        unset($parent);
    }
}

if ($view == "board") {
    //A column for each status, with a heading's sub-statuses together in it. Ones no longer used are only there for the projects still on them
    $PAGEDATA['columns'] = [];
    foreach ($statuses as $id => $status) if ($topStatus($id) == $id) $PAGEDATA['columns'][$id] = $status + ["projects" => [], "targets" => []];
    foreach ($statuses as $id => $status) {
        if ($status['projectsStatuses_retired'] == 1 or $status['projectsStatuses_deleted'] == 1 or $status['isHeading'] == 1) continue;
        $column = &$PAGEDATA['columns'][$topStatus($id)];
        //A heading's own color isn't used, so it has its first sub-status's
        if ($column['isHeading'] == 1 and !$column['targets']) $column['projectsStatuses_backgroundColour'] = $status['projectsStatuses_backgroundColour'];
        $column['targets'][] = ["id" => $id, "name" => $status['projectsStatuses_name'], "fullName" => $status['projectsStatuses_fullName'], "releases" => $status['projectsStatuses_assetsReleased'] == 1];
        unset($column);
    }
    foreach ($PAGEDATA['PROJECTSLIST'] as $project) if (isset($statuses[$project['projectsStatuses_id']])) $PAGEDATA['columns'][$topStatus($project['projectsStatuses_id'])]['projects'][] = $project;
    $PAGEDATA['columns'] = array_values(array_filter($PAGEDATA['columns'], fn($column) => $column['projects'] or $column['targets']));
}
echo $TWIG->render('project/project_list.twig', $PAGEDATA);
