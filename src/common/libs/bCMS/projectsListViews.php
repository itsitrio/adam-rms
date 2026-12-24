<?php
/**
 * Saved views of the Projects page (project/list.php): its query parameters, kept under a name.
 *
 * A view belongs to the person who saved it, in the business they saved it in, and only they see it unless it's shared
 * with everyone in the business. Sharing one, and changing or deleting one somebody else shared, needs the permission
 * that setting the business's default sidebar does.
 */

const PROJECTS_LIST_VIEW_NAME_LENGTH = 100;
const PROJECTS_LIST_VIEW_SHARE_PERMISSION = "BUSINESS:BUSINESS_SETTINGS:EDIT";
/** The parameters a view can hold, and what the value of each looks like. The page checks them again when it's opened */
const PROJECTS_LIST_VIEW_PARAMS = [
    "view" => '/^(list|table|board)$/D',
    "q" => '/^.{1,255}$/Dsu',
    "client" => '/^-?\d{1,19}$/D',
    "location" => '/^-?\d{1,19}$/D',
    "status" => '/^-?\d{1,19}$/D',
    "type" => '/^-?\d{1,19}$/D',
    "manager" => '/^-?\d{1,19}$/D',
    "archived" => '/^(1|all)$/D',
    "when" => '/^upcoming$/D',
    "balance" => '/^due$/D',
    "sort" => '/^[a-z]{1,20}$/D',
    "dir" => '/^(asc|desc)$/D',
    "pageLimit" => '/^\d{1,19}$/D',
    "cols" => '/^[a-z,]{1,100}$/D',
];

/** The parameters of a view from JSON, all as strings and always with its "view", or null if one of them isn't valid. Any others are left out */
function projectsListViewParams($json): ?array
{
    $given = is_string($json) ? json_decode($json, true, 2) : null;
    if (!is_array($given)) return null;
    $params = [];
    foreach (PROJECTS_LIST_VIEW_PARAMS as $name => $pattern) {
        $value = $given[$name] ?? "";
        if (!is_string($value) and !is_int($value)) return null;
        if ($value === "") continue;
        if (!preg_match($pattern, (string) $value)) return null;
        $params[$name] = (string) $value;
    }
    return $params + ["view" => "list"];
}

/** The views the person can open in the business they're using: their own first, then the ones others share */
function projectsListViews(): array
{
    global $DBLIB, $AUTH;
    $me = (int) $AUTH->data['users_userid'];
    $canShare = $AUTH->instancePermissionCheck(PROJECTS_LIST_VIEW_SHARE_PERMISSION);
    $DBLIB->where("projectsListViews.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projectsListViews.projectsListViews_deleted", 0);
    $DBLIB->where("(projectsListViews.users_userid = ? OR projectsListViews.projectsListViews_shared = 1)", [$me]);
    $DBLIB->join("users", "projectsListViews.users_userid=users.users_userid", "LEFT");
    $DBLIB->orderBy("projectsListViews.projectsListViews_name", "ASC");
    $DBLIB->orderBy("projectsListViews.projectsListViews_id", "ASC");
    $views = [];
    foreach ($DBLIB->get("projectsListViews", null, ["projectsListViews.*", "users.users_name1", "users.users_name2"]) ?: [] as $view) {
        $params = projectsListViewParams($view['projectsListViews_params']);
        if ($params === null) continue;
        $own = $view['users_userid'] == $me;
        $views[] = [
            "id" => (int) $view['projectsListViews_id'],
            "name" => $view['projectsListViews_name'],
            "params" => $params,
            "shared" => $view['projectsListViews_shared'] == 1,
            "default" => $own && $view['projectsListViews_isDefault'] == 1,
            "own" => $own,
            "owner" => trim($view['users_name1'] . " " . $view['users_name2']),
            "canEdit" => $own || $canShare,
        ];
    }
    usort($views, fn($a, $b) => $b['own'] <=> $a['own']); //Keeps the order of names
    return $views;
}

/** For an endpoint that changes a saved view: the view, if it's one the person may change. Otherwise finishes with an error */
function projectsListViewToChange($id): array
{
    global $DBLIB, $AUTH;
    $DBLIB->where("projectsListViews_id", is_scalar($id) ? intval($id) : 0);
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projectsListViews_deleted", 0);
    $DBLIB->where("(users_userid = ? OR projectsListViews_shared = 1)", [$AUTH->data['users_userid']]);
    $view = $DBLIB->getOne("projectsListViews");
    if (!$view) finish(false, ["code" => "NOT-FOUND", "message" => "Saved view not found"]);
    if ($view['users_userid'] != $AUTH->data['users_userid'] and !$AUTH->instancePermissionCheck(PROJECTS_LIST_VIEW_SHARE_PERMISSION)) finish(false, ["code" => "AUTH-ERROR", "message" => "Only the person who shared this view can change it"]);
    return $view;
}
