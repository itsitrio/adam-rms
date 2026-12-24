<?php
/*
 * The sidebar each person arranges for themselves: its sections, the links in each, the links that are hidden, links
 * of their own, how the list of projects is shown, and what is in the bar at the bottom on phones.
 *
 * A layout is
 *   "sections"  => ordered list of ["id" => key of SECTIONS or null, "name" => heading or null for none,
 *                  "collapsed" => whether it starts as only its heading, "items" => ordered list of
 *                  ["link" => key of LINKS] or ["custom" => ["name", "icon", "url", "newTab"]]]
 *   "hidden"    => keys of LINKS that are left out
 *   "projects"  => ["show" => "all" or "mine", "limit" => the most to list, 0 for all of them]
 *   "bottomBar" => up to BOTTOM_BAR_SIZE keys of LINKS
 *
 * Whose layout someone sees, first found wins: their own for this business, their business's default for their role,
 * their business's default for everyone, then the built-in one. Whichever it is, a link shows only to those with the
 * permissions its page asks for: the sidebar decides where links are, never what someone may open.
 *
 * HOW TO ADD A SIDEBAR LINK: add it to LINKS with the permissions its page checks. It then shows at the end of its
 * section for everyone, including in sidebars already arranged (see merge()).
 */
class sidebarLayout
{
    /** The built-in sections, in order, with their headings */
    const SECTIONS = [
        "main" => null,
        "assets" => "ASSETS",
        "business" => "BUSINESS",
        "team" => "TEAM",
        "projects" => "PROJECTS",
        "pages" => "PAGES",
        "help" => "HELP",
        "server" => "SERVER ADMIN",
    ];

    /**
     * Every built-in link, in the built-in order. "url" is under ROOTURL. "all": instance permissions the viewer needs
     * all of; "any": ones they need at least one of. "short": its name in the phone's bottom bar. "match": what the
     * address of a page in its part of the app looks like, to light it in the bottom bar (otherwise its own page).
     * "special": worked out in available() instead - the settings, support and server admin links, and the two
     * lists (the business's projects, and its CMS pages) that are placed like links.
     */
    const LINKS = [
        "dashboard" => ["name" => "Dashboard", "icon" => "fas fa-tachometer-alt", "url" => "/", "section" => "main", "match" => "^/(index\\.php)?$"],
        "calendar" => ["name" => "Calendar", "icon" => "far fa-calendar-alt", "url" => "/instances/calendar.php", "section" => "main", "all" => ["PROJECTS:VIEW"]],
        "assets" => ["name" => "Assets", "icon" => "fas fa-warehouse", "url" => "/assets.php", "section" => "assets", "match" => "^/(assets|asset|newAsset)\\.php$|^/instances/(importAssets|groups)\\.php$|^/location/|^/maintenance/(?!barcode\\.php)"],
        "newAsset" => ["name" => "New Asset", "icon" => "fas fa-plus", "url" => "/newAsset.php", "section" => "assets", "all" => ["ASSETS:CREATE"]],
        "importAssets" => ["name" => "Import Assets", "icon" => "fas fa-upload", "url" => "/instances/importAssets.php", "section" => "assets", "all" => ["ASSETS:IMPORT"], "short" => "Import"],
        "groups" => ["name" => "Groups", "icon" => "fas fa-layer-group", "url" => "/instances/groups.php", "section" => "assets"],
        "locations" => ["name" => "Locations", "icon" => "fa fa-map-marked-alt", "url" => "/location/", "section" => "assets", "all" => ["LOCATIONS:VIEW"]],
        "maintenance" => ["name" => "Maintenance", "icon" => "fas fa-paint-roller", "url" => "/maintenance/", "section" => "assets", "all" => ["MAINTENANCE_JOBS:VIEW"], "match" => "^/maintenance/(?!barcode\\.php)"],
        "barcode" => ["name" => "Barcode Scanner", "icon" => "fas fa-barcode", "url" => "/maintenance/barcode.php", "section" => "assets", "all" => ["ASSETS:ASSET_BARCODES:VIEW"], "short" => "Scan"],
        "clients" => ["name" => "Clients", "icon" => "fas fa-briefcase", "url" => "/clients.php", "section" => "business", "all" => ["CLIENTS:VIEW"]],
        "vendors" => ["name" => "Vendors", "icon" => "fas fa-store", "url" => "/vendors.php", "section" => "business", "all" => ["VENDORS:VIEW"]],
        "purchaseOrders" => ["name" => "Purchase Orders", "icon" => "fas fa-file-invoice", "url" => "/purchaseOrders.php", "section" => "business", "all" => ["PURCHASE_ORDERS:VIEW"], "short" => "Orders"],
        "documents" => ["name" => "Documents", "icon" => "fas fa-folder-open", "url" => "/documents.php", "section" => "business", "any" => ["PROJECTS:VIEW", "PURCHASE_ORDERS:VIEW", "VENDOR_BILLS:VIEW"]],
        "vendorBills" => ["name" => "Vendor Bills", "icon" => "fas fa-receipt", "url" => "/vendorBills.php", "section" => "business", "all" => ["VENDOR_BILLS:VIEW"], "short" => "Bills"],
        "payables" => ["name" => "Payables", "icon" => "fas fa-money-check-alt", "url" => "/payables.php", "section" => "business", "all" => ["VENDOR_BILLS:VIEW"]],
        "ledger" => ["name" => "Payments", "icon" => "fas fa-coins", "url" => "/ledger.php", "section" => "business", "all" => ["FINANCE:PAYMENTS_LEDGER:VIEW"]],
        "receivables" => ["name" => "Receivables", "icon" => "fas fa-hand-holding-usd", "url" => "/receivables.php", "section" => "business", "all" => ["FINANCE:PAYMENTS_LEDGER:VIEW"]],
        "reports" => ["name" => "Reports", "icon" => "fas fa-file-invoice-dollar", "url" => "/reports/", "section" => "business", "any" => ["FINANCE:REPORTS:VIEW", "REPORTS:VIEW", "FINANCE:EXPENSES:VIEW", "FINANCE:LIABILITIES:VIEW"]],
        "stats" => ["name" => "Stats", "icon" => "fas fa-chart-bar", "url" => "/instances/stats.php", "section" => "business", "all" => ["BUSINESS:BUSINESS_STATS:VIEW"]],
        "settings" => ["name" => "Settings", "icon" => "fas fa-cog", "section" => "business", "special" => true],
        "crewVacancies" => ["name" => "Crew Vacancies", "icon" => "fas fa-notes-medical", "url" => "/project/crew/vacancies.php", "section" => "team", "all" => ["PROJECTS:PROJECT_CREW:VIEW:VIEW_AND_APPLY_FOR_CREW_ROLES"], "short" => "Vacancies"],
        "training" => ["name" => "Training", "icon" => "fas fa-graduation-cap", "url" => "/training/", "section" => "team", "all" => ["TRAINING:VIEW"]],
        "newProject" => ["name" => "New Project", "icon" => "fas fa-plus", "url" => "/project/new.php", "section" => "projects", "all" => ["PROJECTS:VIEW", "PROJECTS:CREATE"]],
        "allProjects" => ["name" => "All Projects", "icon" => "fas fa-list-ol", "url" => "/project/list.php", "section" => "projects", "all" => ["PROJECTS:VIEW"], "short" => "Projects", "match" => "^/project/"],
        "projectList" => ["name" => "List of projects", "icon" => "fas fa-stream", "section" => "projects", "special" => true],
        "cmsPages" => ["name" => "CMS pages", "icon" => "far fa-newspaper", "section" => "pages", "special" => true],
        "help" => ["name" => "Help", "icon" => "fas fa-book", "url" => "/help/", "section" => "help", "match" => "^/help/"],
        "support" => ["name" => "Support", "icon" => "fas fa-question-circle", "section" => "help", "special" => true],
        "serverAdmin" => ["name" => "Server admin", "icon" => "fas fa-server", "section" => "server", "special" => true],
    ];

    /** The links that can't go in the phone's bottom bar: the two lists, and the link to an outside site */
    const NOT_IN_BOTTOM_BAR = ["projectList", "cmsPages", "support"];
    const BOTTOM_BAR_SIZE = 4;
    const BOTTOM_BAR_BUILT_IN = ["dashboard", "assets", "allProjects", "barcode"];

    /** Icons offered for a link of someone's own (any Font Awesome 5 free icon is accepted) */
    const ICONS = [
        "fas fa-link", "fas fa-external-link-alt", "fas fa-star", "fas fa-heart", "fas fa-bookmark", "fas fa-flag", "fas fa-home", "fas fa-search",
        "fas fa-filter", "fas fa-list", "fas fa-table", "fas fa-chart-line", "fas fa-calendar-day", "fas fa-clock", "fas fa-truck", "fas fa-box-open",
        "fas fa-tools", "fas fa-lightbulb", "fas fa-video", "fas fa-microphone", "fas fa-music", "fas fa-theater-masks", "fas fa-users", "fas fa-user-tie",
        "fas fa-phone", "fas fa-envelope", "fas fa-comments", "fas fa-file-alt", "fas fa-folder", "fas fa-cloud", "fas fa-map-marker-alt", "fas fa-dollar-sign",
    ];

    /**
     * Sidebars to start from, offered in the editor ("Start from"). Each is its name and its sections ("id": the
     * built-in section it stands in for, so links added later join it; "items": keys of LINKS), with "projects" and
     * "bottomBar" where they differ from the built-in ones. Every link a preset doesn't place is hidden. A preset only
     * fills the editor: nothing is saved until its user saves, and it shows nobody a link they may not open.
     */
    const PRESETS = [
        "warehouse" => [
            "name" => "Warehouse",
            "sections" => [
                ["id" => "main", "name" => null, "items" => ["dashboard", "calendar"]],
                ["id" => "assets", "name" => "KIT", "items" => ["barcode", "assets", "maintenance", "locations", "groups", "newAsset"]],
                ["id" => "projects", "name" => "PROJECTS", "items" => ["allProjects", "projectList"]],
                ["id" => "help", "name" => "HELP", "items" => ["help"]],
            ],
            "projects" => ["show" => "all", "limit" => 10],
            "bottomBar" => ["dashboard", "barcode", "assets", "maintenance"],
        ],
        "crew" => [
            "name" => "Crew",
            "sections" => [
                ["id" => "main", "name" => null, "items" => ["dashboard", "calendar"]],
                ["id" => "team", "name" => "MY WORK", "items" => ["projectList", "crewVacancies", "training"]],
                ["id" => "help", "name" => "HELP", "items" => ["help", "support"]],
            ],
            "projects" => ["show" => "mine", "limit" => 0],
            "bottomBar" => ["dashboard", "calendar", "crewVacancies", "training"],
        ],
        "projectManager" => [
            "name" => "Project manager",
            "sections" => [
                ["id" => "main", "name" => null, "items" => ["dashboard", "calendar"]],
                ["id" => "projects", "name" => "PROJECTS", "items" => ["newProject", "allProjects", "projectList"]],
                ["id" => "team", "name" => "PEOPLE", "items" => ["clients", "crewVacancies", "documents"]],
                ["id" => "assets", "name" => "KIT", "items" => ["assets", "maintenance"]],
                ["id" => "business", "name" => "MONEY", "collapsed" => true, "items" => ["ledger", "receivables", "reports"]],
            ],
            "projects" => ["show" => "mine", "limit" => 0],
            "bottomBar" => ["dashboard", "allProjects", "calendar", "clients"],
        ],
        "office" => [
            "name" => "Office and finance",
            "sections" => [
                ["id" => "main", "name" => null, "items" => ["dashboard"]],
                ["id" => "business", "name" => "MONEY IN", "items" => ["clients", "receivables", "ledger", "documents"]],
                ["id" => null, "name" => "MONEY OUT", "items" => ["vendors", "purchaseOrders", "vendorBills", "payables"]],
                ["id" => null, "name" => "REPORTING", "items" => ["reports", "stats"]],
                ["id" => "assets", "name" => "ASSETS", "collapsed" => true, "items" => ["assets", "newAsset", "importAssets", "groups", "locations", "maintenance", "barcode"]],
                ["id" => "projects", "name" => "PROJECTS", "collapsed" => true, "items" => ["newProject", "allProjects", "projectList"]],
            ],
            "bottomBar" => ["dashboard", "clients", "purchaseOrders", "vendorBills"],
        ],
    ];

    const MAX_SECTIONS = 30;
    const MAX_CUSTOM_LINKS = 40;
    const MAX_NAME_LENGTH = 40;
    const MAX_URL_LENGTH = 500;
    const MAX_PROJECTS_LIMIT = 100;

    /** The sidebar for anyone whose business hasn't chosen one and who hasn't arranged their own */
    public static function builtIn()
    {
        $sections = [];
        foreach (self::SECTIONS as $id => $name) $sections[$id] = ["id" => $id, "name" => $name, "collapsed" => false, "items" => []];
        foreach (self::LINKS as $key => $link) $sections[$link['section']]['items'][] = ["link" => $key];
        return ["sections" => array_values($sections), "hidden" => [], "projects" => ["show" => "all", "limit" => 0], "bottomBar" => self::BOTTOM_BAR_BUILT_IN];
    }

    /** The sidebars the editor offers to start from, as layouts: key => ["name", "layout"]. The built-in one is first */
    public static function presets()
    {
        $presets = ["builtIn" => ["name" => "Everything", "layout" => self::builtIn()]];
        foreach (self::PRESETS as $key => $preset) {
            $placed = [];
            $sections = [];
            foreach ($preset['sections'] as $section) {
                $placed = array_merge($placed, $section['items']);
                $sections[] = ["items" => array_map(function ($link) { return ["link" => $link]; }, $section['items'])] + $section;
            }
            $presets[$key] = ["name" => $preset['name'], "layout" => self::clean([
                "sections" => $sections, "hidden" => array_values(array_diff(array_keys(self::LINKS), $placed)),
                "projects" => $preset['projects'] ?? [], "bottomBar" => $preset['bottomBar'] ?? self::BOTTOM_BAR_BUILT_IN,
            ])];
        }
        return $presets;
    }

    /**
     * The built-in links as the logged in user gets them in the current business: key => name, icon, address,
     * whether they see it ("permitted") and, for some, the id its <a> has, whether it is lit on this page and whether
     * it opens in a new tab.
     *
     * @param int $cmsPages How many CMS pages the business has in the menu for this user
     */
    public static function available($cmsPages = 0)
    {
        global $AUTH, $CONFIG;
        $inBusiness = (bool) $AUTH->data['instance'];
        $can = function ($permission) use ($AUTH, $inBusiness) {
            return $inBusiness and $AUTH->instancePermissionCheck($permission);
        };
        $links = [];
        foreach (self::LINKS as $key => $link) {
            $item = ["name" => $link['name'], "icon" => $link['icon'], "section" => $link['section'], "type" => "link", "url" => isset($link['url']) ? $CONFIG['ROOTURL'] . $link['url'] : null, "permitted" => true];
            foreach ($link['all'] ?? [] as $permission) {
                if (!$can($permission)) $item['permitted'] = false;
            }
            if (isset($link['any']) and count(array_filter($link['any'], $can)) < 1) $item['permitted'] = false;
            $links[$key] = $item;
        }

        //Settings and Server admin open the first of their sections the user may see, and are lit on all of them
        foreach (["settings" => [settingsMenu(), "settingsLink"], "serverAdmin" => [serverMenu(), "serverAdminLink"]] as $key => [$menu, $id]) {
            $links[$key]['permitted'] = count($menu) > 0;
            $links[$key]['id'] = $id;
            if (count($menu) < 1) continue;
            $links[$key]['url'] = $key == "settings" ? $menu[0]['sections'][0]['url'] : $CONFIG['ROOTURL'] . "/server/";
            foreach ($menu as $group) foreach ($group['sections'] as $section) {
                if ($section['active']) $links[$key]['active'] = true;
            }
        }
        $links['help']['id'] = "helpMenuLink";
        $links['support']['permitted'] = strlen((string) $CONFIG['LINKS_SUPPORTURL']) > 0;
        $links['support']['url'] = $CONFIG['LINKS_SUPPORTURL'];
        $links['support']['newTab'] = true;
        $links['projectList']['type'] = "projects";
        $links['projectList']['permitted'] = $can("PROJECTS:VIEW");
        $links['cmsPages']['type'] = "pages";
        $links['cmsPages']['permitted'] = $inBusiness and $cmsPages > 0;
        return $links;
    }

    /** The address a link of someone's own goes to, or false if it isn't a page of this site ("/assets.php?q=truss") or a web address */
    public static function customUrl($url)
    {
        if (!is_string($url)) return false;
        $url = trim($url);
        if ($url === "" or strlen($url) > self::MAX_URL_LENGTH or preg_match('/[\x00-\x20\x7f"<>\\\\]/', $url)) return false;
        if (str_starts_with($url, "/")) return str_starts_with($url, "//") ? false : $url;
        if (!preg_match('#^https?://[^/]#i', $url) or filter_var($url, FILTER_VALIDATE_URL) === false) return false;
        return $url;
    }

    /**
     * A layout as sent by the browser or read from the database, made safe: known sections and links only, each link
     * once, and links of someone's own with a name, a Font Awesome icon and an address that passes customUrl().
     * Doesn't check permissions - a link is kept in its place for the day its owner may see it, and a business
     * default names links some people can't see.
     *
     * @param mixed $layout A JSON string or an array
     * @return array|false False if it isn't a layout
     */
    public static function clean($layout)
    {
        if (is_string($layout)) $layout = json_decode($layout, true);
        if (!is_array($layout) or !isset($layout['sections']) or !is_array($layout['sections']) or !array_is_list($layout['sections'])) return false;
        $clean = ["sections" => [], "hidden" => [], "projects" => ["show" => "all", "limit" => 0], "bottomBar" => []];
        $seenLinks = [];
        $seenSections = [];
        $customLinks = 0;
        foreach (array_slice($layout['sections'], 0, self::MAX_SECTIONS) as $section) {
            if (!is_array($section)) continue;
            $id = (isset($section['id']) and is_string($section['id']) and array_key_exists($section['id'], self::SECTIONS) and !isset($seenSections[$section['id']])) ? $section['id'] : null;
            if ($id !== null) $seenSections[$id] = true;
            $name = (isset($section['name']) and is_string($section['name'])) ? mb_substr(trim(preg_replace('/\s+/u', " ", $section['name'])), 0, self::MAX_NAME_LENGTH) : "";
            $items = [];
            foreach ((isset($section['items']) and is_array($section['items'])) ? $section['items'] : [] as $item) {
                if (!is_array($item)) continue;
                if (isset($item['link']) and is_string($item['link']) and isset(self::LINKS[$item['link']]) and !isset($seenLinks[$item['link']])) {
                    $seenLinks[$item['link']] = true;
                    $items[] = ["link" => $item['link']];
                } elseif (isset($item['custom']) and is_array($item['custom']) and $customLinks < self::MAX_CUSTOM_LINKS) {
                    $custom = $item['custom'];
                    $customName = (isset($custom['name']) and is_string($custom['name'])) ? mb_substr(trim(preg_replace('/\s+/u', " ", $custom['name'])), 0, self::MAX_NAME_LENGTH) : "";
                    $url = self::customUrl($custom['url'] ?? null);
                    if ($customName === "" or $url === false) continue;
                    $icon = (isset($custom['icon']) and is_string($custom['icon']) and preg_match('/^fa[srb] fa-[a-z0-9-]{1,40}$/', $custom['icon'])) ? $custom['icon'] : self::ICONS[0];
                    $items[] = ["custom" => ["name" => $customName, "icon" => $icon, "url" => $url, "newTab" => !empty($custom['newTab'])]];
                    $customLinks++;
                }
            }
            $clean['sections'][] = ["id" => $id, "name" => $name === "" ? null : $name, "collapsed" => $name !== "" and !empty($section['collapsed']), "items" => $items];
        }
        foreach ((isset($layout['hidden']) and is_array($layout['hidden'])) ? $layout['hidden'] : [] as $key) {
            if (!is_string($key) or !isset(self::LINKS[$key]) or isset($seenLinks[$key])) continue;
            $seenLinks[$key] = true;
            $clean['hidden'][] = $key;
        }
        if (isset($layout['projects']) and is_array($layout['projects'])) {
            if (($layout['projects']['show'] ?? null) === "mine") $clean['projects']['show'] = "mine";
            if (isset($layout['projects']['limit']) and is_numeric($layout['projects']['limit'])) $clean['projects']['limit'] = max(0, min(self::MAX_PROJECTS_LIMIT, intval($layout['projects']['limit'])));
        }
        //A layout from before the bottom bar could be chosen keeps the built-in one; an empty list is a choice of none
        $bottomBar = (isset($layout['bottomBar']) and is_array($layout['bottomBar'])) ? $layout['bottomBar'] : self::BOTTOM_BAR_BUILT_IN;
        foreach ($bottomBar as $key) {
            if (!is_string($key) or !isset(self::LINKS[$key]) or in_array($key, self::NOT_IN_BOTTOM_BAR, true) or in_array($key, $clean['bottomBar'], true)) continue;
            if (count($clean['bottomBar']) < self::BOTTOM_BAR_SIZE) $clean['bottomBar'][] = $key;
        }
        return $clean;
    }

    /**
     * A clean layout with the links it doesn't mention (ones added to AnthroRMS since it was saved) put at the end of
     * their built-in section, or in that section brought back at the end if the layout no longer has it
     */
    public static function merge($layout)
    {
        $placed = array_flip($layout['hidden']);
        $sectionAt = [];
        foreach ($layout['sections'] as $index => $section) {
            if ($section['id'] !== null) $sectionAt[$section['id']] = $index;
            foreach ($section['items'] as $item) {
                if (isset($item['link'])) $placed[$item['link']] = true;
            }
        }
        foreach (self::LINKS as $key => $link) {
            if (isset($placed[$key])) continue;
            if (!isset($sectionAt[$link['section']])) {
                $sectionAt[$link['section']] = count($layout['sections']);
                $layout['sections'][] = ["id" => $link['section'], "name" => self::SECTIONS[$link['section']], "collapsed" => false, "items" => []];
            }
            $layout['sections'][$sectionAt[$link['section']]]['items'][] = ["link" => $key];
        }
        return $layout;
    }

    /**
     * The layouts saved for the logged in user in the current business: their own ("own"), their role's default
     * ("role") and the business's default for everyone ("business"). Each is the row or null.
     */
    public static function saved()
    {
        global $DBLIB, $AUTH;
        $found = ["own" => null, "role" => null, "business" => null];
        if (!$AUTH->data['instance']) return $found;
        $positionId = $AUTH->data['instance']['instancePositions_id'] ?? null;
        $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->where("sidebarLayouts_deleted", 0);
        $DBLIB->where("(users_userid = ? OR (users_userid IS NULL AND (instancePositions_id IS NULL" . ($positionId ? " OR instancePositions_id = ?" : "") . ")))", $positionId ? [$AUTH->data['users_userid'], $positionId] : [$AUTH->data['users_userid']]);
        $DBLIB->orderBy("sidebarLayouts_id", "DESC");
        foreach ($DBLIB->get("sidebarLayouts", 10, ["sidebarLayouts_id", "users_userid", "instancePositions_id", "sidebarLayouts_layout"]) as $row) {
            $kind = $row['users_userid'] !== null ? "own" : ($row['instancePositions_id'] !== null ? "role" : "business");
            if ($found[$kind] === null) $found[$kind] = $row;
        }
        return $found;
    }

    /**
     * The layout the logged in user's sidebar is drawn from, complete (see merge()), and whose it is.
     *
     * @return array ["layout" => the layout, "source" => "own", "role", "business" or "builtIn"]
     */
    public static function current()
    {
        static $current = null; //The sidebar and the phone's bottom bar are both drawn from it
        if ($current !== null) return $current;
        $current = ["layout" => self::builtIn(), "source" => "builtIn"];
        foreach (self::saved() as $kind => $row) {
            if ($row === null) continue;
            $saved = self::clean($row['sidebarLayouts_layout']);
            if ($saved === false) continue;
            $current = ["layout" => self::merge($saved), "source" => $kind];
            break;
        }
        return $current;
    }

    /**
     * What the logged in user's sidebar shows: the sections that have something in them for this user, each with its
     * links, the projects to list and what the phone's bottom bar holds.
     *
     * @param array $projects The business's projects that aren't archived, sub-projects inside their parents (headSecure.php)
     * @param int $cmsPages How many CMS pages the business has in the menu for this user
     */
    public static function forUser($projects = [], $cmsPages = 0)
    {
        global $AUTH, $CONFIG, $DBLIB;
        $current = self::current();
        $layout = $current['layout'];
        $links = self::available($cmsPages);

        $sections = [];
        foreach ($layout['sections'] as $section) {
            $items = [];
            foreach ($section['items'] as $item) {
                if (isset($item['custom'])) {
                    $outside = !str_starts_with($item['custom']['url'], "/");
                    $items[] = ["type" => "link", "key" => null, "name" => $item['custom']['name'], "icon" => $item['custom']['icon'], "url" => ($outside ? "" : $CONFIG['ROOTURL']) . $item['custom']['url'], "newTab" => $item['custom']['newTab'], "outside" => $outside];
                } elseif ($links[$item['link']]['permitted']) {
                    $items[] = ["key" => $item['link']] + $links[$item['link']];
                }
            }
            if (count($items) > 0) $sections[] = ["name" => $section['name'], "collapsed" => $section['collapsed'], "items" => $items];
        }

        //The projects the list shows: all that aren't archived, or only those the user manages or is crew on (a project is kept for its sub-projects too)
        $more = 0;
        if ($layout['projects']['show'] == "mine" and count($projects) > 0) {
            $DBLIB->where("users_userid", $AUTH->data['users_userid']);
            $DBLIB->where("crewAssignments_deleted", 0);
            $crewOn = array_flip($DBLIB->getValue("crewAssignments", "projects_id", null) ?: []);
            $mine = function ($project) use ($AUTH, $crewOn) {
                return $project['projects_manager'] == $AUTH->data['users_userid'] or isset($crewOn[$project['projects_id']]);
            };
            $projects = array_values(array_filter($projects, function ($project) use ($mine) {
                return $mine($project) or count(array_filter($project['subProjects'], $mine)) > 0;
            }));
        }
        if ($layout['projects']['limit'] > 0 and count($projects) > $layout['projects']['limit']) {
            $more = count($projects) - $layout['projects']['limit'];
            $projects = array_slice($projects, 0, $layout['projects']['limit']);
        }

        $bottomBar = [];
        foreach ($layout['bottomBar'] as $key) {
            if (!$links[$key]['permitted']) continue;
            $path = self::LINKS[$key]['url'] ?? substr($links[$key]['url'], strlen($CONFIG['ROOTURL']));
            $bottomBar[] = [
                "key" => $key, "name" => self::LINKS[$key]['short'] ?? $links[$key]['name'], "icon" => $links[$key]['icon'], "url" => $links[$key]['url'],
                "match" => self::LINKS[$key]['match'] ?? ("^" . preg_quote(strtok($path, "?"), "/") . (str_ends_with($path, "/") ? "" : "$")),
            ];
        }
        return ["sections" => $sections, "projects" => $projects, "projectsMore" => $more, "bottomBar" => $bottomBar, "source" => $current['source'], "editable" => (bool) $AUTH->data['instance']];
    }

    /**
     * What the sidebar's editor needs: the user's layout in full, every built-in link with whether they may see it,
     * the icons on offer, the sidebars to start from, and for those who can edit the business's settings its roles and which have a default.
     */
    public static function editor($cmsPages = 0)
    {
        global $AUTH, $DBLIB;
        $current = self::current();
        $links = [];
        foreach (self::available($cmsPages) as $key => $link) {
            $links[$key] = ["name" => $link['name'], "icon" => $link['icon'], "section" => $link['section'], "permitted" => $link['permitted'], "list" => $link['type'] != "link", "bottomBar" => !in_array($key, self::NOT_IN_BOTTOM_BAR, true), "short" => self::LINKS[$key]['short'] ?? $link['name']];
        }
        //The CMS pages list is offered to anyone who could have pages in the menu, even while there are none
        $links['cmsPages']['permitted'] = true;
        $editor = [
            "layout" => $current['layout'], "source" => $current['source'], "links" => $links, "icons" => self::ICONS, "presets" => self::presets(),
            "sections" => self::SECTIONS, "bottomBarSize" => self::BOTTOM_BAR_SIZE, "maxNameLength" => self::MAX_NAME_LENGTH, "maxProjectsLimit" => self::MAX_PROJECTS_LIMIT,
            "canSetDefault" => $AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT"),
        ];
        if ($editor['canSetDefault']) {
            $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
            $DBLIB->where("instancePositions_deleted", 0);
            $DBLIB->orderBy("instancePositions_rank", "ASC");
            $DBLIB->orderBy("instancePositions_displayName", "ASC");
            $editor['roles'] = $DBLIB->get("instancePositions", null, ["instancePositions_id", "instancePositions_displayName"]);
            $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
            $DBLIB->where("users_userid IS NULL");
            $DBLIB->where("sidebarLayouts_deleted", 0);
            $editor['defaults'] = array_map(function ($id) { return $id === null ? "" : (string) $id; }, $DBLIB->getValue("sidebarLayouts", "instancePositions_id", null) ?: []);
        }
        return $editor;
    }
}
