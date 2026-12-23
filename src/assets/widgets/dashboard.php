<?php
/*
 * The dashboard each person arranges for themselves: which widgets it shows, in what order and how wide.
 *
 * A layout is an ordered list of ["widget" => key of dashboardLayout::WIDGETS, "width" => key of dashboardLayout::WIDTHS].
 * Whose layout someone sees, first found wins: their own for this business, their business's default for their role,
 * their business's default for everyone, then BUILT_IN (today's dashboard). Whichever it is, widgets they aren't
 * allowed to see are left out, and so are the ones they hid with api/account/widgetToggle.php (users_widgets) -
 * the mobile app and the business stats page still use that.
 *
 * HOW TO ADD A DASHBOARD WIDGET: add it to WIDGETS (with the permissions it needs), add a .twig file of the same name
 * (or the "template" given) in this folder, and, if it needs data, a method in statsWidgets.php that checks the same
 * permissions again.
 */
class dashboardLayout
{
    /**
     * Widths a widget can take on the 12 column grid. On a phone a quarter is half the width, so small figures sit two
     * to a row, and every other width is full width.
     */
    const WIDTHS = [
        "quarter" => ["name" => "A quarter", "class" => "col-6 col-md-3"],
        "third" => ["name" => "A third", "class" => "col-12 col-md-6 col-lg-4"],
        "half" => ["name" => "Half", "class" => "col-12 col-lg-6"],
        "twothirds" => ["name" => "Two thirds", "class" => "col-12 col-lg-8"],
        "full" => ["name" => "Full width", "class" => "col-12"],
    ];

    /**
     * Every widget. "permissions": instance permissions the viewer needs all of. The business-wide figures need
     * BUSINESS:BUSINESS_STATS:VIEW, as on the business stats page and custom (CMS) dashboards. "any": instance
     * permissions they need at least one of (for widgets made of sections that each need their own).
     */
    const WIDGETS = [
        "notice" => ["name" => "Pinned notice", "description" => "A short message from your business", "width" => "full", "permissions" => []],
        "quickActions" => ["name" => "Quick actions", "description" => "Buttons for the things you do most", "width" => "third", "permissions" => [],
            "any" => ["PROJECTS:CREATE", "ASSETS:CREATE", "ASSETS:ASSET_BARCODES:VIEW", "CLIENTS:CREATE", "MAINTENANCE_JOBS:VIEW", "PROJECTS:PROJECT_CREW:VIEW:VIEW_AND_APPLY_FOR_CREW_ROLES"]],
        "todayAgenda" => ["name" => "Today", "description" => "What starts, ends, goes out or comes back today, and maintenance due today", "width" => "third", "permissions" => [],
            "any" => ["PROJECTS:VIEW", "MAINTENANCE_JOBS:VIEW"]],
        "myProjects" => ["name" => "My projects", "description" => "Current and upcoming projects you manage or are crew on", "width" => "third", "permissions" => ["PROJECTS:VIEW"]],
        "goingOut" => ["name" => "Going out and coming back", "description" => "Projects whose kit leaves or returns in the next 7 days", "width" => "third", "permissions" => ["PROJECTS:VIEW"]],
        "needsAttention" => ["name" => "Needs attention", "description" => "Overdue returns, quotes awaiting a reply and booked kit with open maintenance", "width" => "third", "permissions" => ["PROJECTS:VIEW"]],
        "moneyOwed" => ["name" => "Money owed", "description" => "What clients owe and what is overdue", "width" => "third", "permissions" => ["FINANCE:PAYMENTS_LEDGER:VIEW"]],
        "purchaseOrdersToDo" => ["name" => "Purchase orders", "description" => "What is still to be received, subrentals to give back and old drafts", "width" => "third", "permissions" => ["PURCHASE_ORDERS:VIEW"]],
        "vendorBillsToDo" => ["name" => "Vendor bills", "description" => "Bills to approve and pay, and what has been received but not billed", "width" => "third", "permissions" => ["VENDOR_BILLS:VIEW"]],
        "myShifts" => ["name" => "My shifts and crew vacancies", "description" => "Your upcoming crew roles, and vacancies you could apply for", "width" => "third", "permissions" => []],
        "inventoryTotal" => ["name" => "Assets", "description" => "The total value and mass of your assets", "width" => "quarter", "permissions" => ["BUSINESS:BUSINESS_STATS:VIEW"]],
        "storageUsage" => ["name" => "Storage usage", "description" => "How much file storage your business has used", "width" => "quarter", "permissions" => ["BUSINESS:BUSINESS_STATS:VIEW"]],
        "userCount" => ["name" => "Users", "description" => "How many users your business has", "width" => "quarter", "permissions" => ["BUSINESS:BUSINESS_STATS:VIEW"]],
        "maintenanceOutstanding" => ["name" => "Maintenance jobs outstanding", "description" => "How many maintenance jobs are open", "width" => "quarter", "permissions" => ["BUSINESS:BUSINESS_STATS:VIEW"]],
        "myMaintenance" => ["name" => "My maintenance jobs", "description" => "Maintenance jobs assigned to you", "width" => "third", "permissions" => []],
        "myCalendar" => ["name" => "My calendar", "description" => "The projects you are crew on", "width" => "third", "permissions" => []],
        "projectCalendar" => ["name" => "Project calendar", "description" => "Every project in your business", "width" => "full", "permissions" => ["PROJECTS:VIEW"]],
    ];

    /**
     * The dashboard for anyone whose business hasn't chosen one and who hasn't arranged their own: the business's
     * figures as small tiles in one row, their maintenance jobs, and the project calendar. "My calendar" (the
     * projects they're crew on) isn't in it, as the project calendar below shows those too, but anyone can add it.
     */
    const BUILT_IN = [
        ["widget" => "inventoryTotal", "width" => "quarter"],
        ["widget" => "storageUsage", "width" => "quarter"],
        ["widget" => "userCount", "width" => "quarter"],
        ["widget" => "maintenanceOutstanding", "width" => "quarter"],
        ["widget" => "myMaintenance", "width" => "full"],
        ["widget" => "projectCalendar", "width" => "full"],
    ];

    /** Whether the logged in user may see a widget in the current business */
    public static function permitted($widget)
    {
        global $AUTH;
        if (!isset(self::WIDGETS[$widget]) or !$AUTH->data['instance']) return false;
        foreach (self::WIDGETS[$widget]['permissions'] as $permission) {
            if (!$AUTH->instancePermissionCheck($permission)) return false;
        }
        if (isset(self::WIDGETS[$widget]['any'])) {
            foreach (self::WIDGETS[$widget]['any'] as $permission) {
                if ($AUTH->instancePermissionCheck($permission)) return true;
            }
            return false;
        }
        return true;
    }

    /** The widgets the logged in user may add, with their names, descriptions and default widths */
    public static function available()
    {
        $available = [];
        foreach (self::WIDGETS as $key => $widget) {
            if (self::permitted($key)) $available[$key] = ["name" => $widget['name'], "description" => $widget['description'], "width" => $widget['width']];
        }
        return $available;
    }

    /**
     * A layout as sent by the browser or read from the database, made safe: known widgets only, each once, with a
     * width it can take. Doesn't check permissions - a business default names widgets some people can't see.
     *
     * @param mixed $layout A JSON string or an array
     * @return array|false False if it isn't a list
     */
    public static function clean($layout)
    {
        if (is_string($layout)) $layout = json_decode($layout, true);
        if (!is_array($layout) or !array_is_list($layout)) return false;
        $clean = [];
        $seen = [];
        foreach ($layout as $item) {
            if (!is_array($item) or !isset($item['widget']) or !is_string($item['widget']) or !isset(self::WIDGETS[$item['widget']])) continue;
            if (isset($seen[$item['widget']])) continue;
            $seen[$item['widget']] = true;
            $width = (isset($item['width']) and is_string($item['width']) and isset(self::WIDTHS[$item['width']])) ? $item['width'] : self::WIDGETS[$item['widget']]['width'];
            $clean[] = ["widget" => $item['widget'], "width" => $width];
        }
        return $clean;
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
        $DBLIB->where("dashboardLayouts_deleted", 0);
        $DBLIB->where("(users_userid = ? OR (users_userid IS NULL AND (instancePositions_id IS NULL" . ($positionId ? " OR instancePositions_id = ?" : "") . ")))", $positionId ? [$AUTH->data['users_userid'], $positionId] : [$AUTH->data['users_userid']]);
        $DBLIB->orderBy("dashboardLayouts_id", "DESC");
        foreach ($DBLIB->get("dashboardLayouts", 10, ["dashboardLayouts_id", "users_userid", "instancePositions_id", "dashboardLayouts_layout"]) as $row) {
            $kind = $row['users_userid'] !== null ? "own" : ($row['instancePositions_id'] !== null ? "role" : "business");
            if ($found[$kind] === null) $found[$kind] = $row;
        }
        return $found;
    }

    /**
     * What the logged in user's dashboard shows, with the widgets they can't see or have hidden taken out.
     *
     * @return array ["layout" => list of widgets, "source" => "own", "role", "business" or "builtIn"]
     */
    public static function forUser()
    {
        global $AUTH;
        $source = "builtIn";
        $layout = self::BUILT_IN;
        foreach (self::saved() as $kind => $row) {
            if ($row === null) continue;
            $saved = self::clean($row['dashboardLayouts_layout']);
            if ($saved === false) continue;
            $source = $kind;
            $layout = $saved;
            break;
        }
        $hidden = explode(",", (string) $AUTH->data['users_widgets']);
        $shown = [];
        foreach ($layout as $item) {
            if (!self::permitted($item['widget']) or in_array($item['widget'], $hidden, true)) continue;
            $item['name'] = self::WIDGETS[$item['widget']]['name'];
            $item['template'] = self::WIDGETS[$item['widget']]['template'] ?? $item['widget'];
            $item['class'] = self::WIDTHS[$item['width']]['class'];
            $shown[] = $item;
        }
        return ["layout" => $shown, "source" => $source];
    }
}
