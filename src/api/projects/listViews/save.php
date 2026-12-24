<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/projectsListViews.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$instanceId = $AUTH->data['instance']['instances_id'];

//The view to change, or none to save a new one. Only what's sent is changed
$view = isset($_POST['projectsListViews_id']) ? projectsListViewToChange($_POST['projectsListViews_id']) : null;
$changes = [];

if (isset($_POST['name']) or !$view) {
    $name = is_string($_POST['name'] ?? null) ? trim($_POST['name']) : "";
    if ($name === "" or !mb_check_encoding($name, "UTF-8")) finish(false, ["code" => "PARAM-ERROR", "message" => "Give the view a name"]);
    if (mb_strlen($name) > PROJECTS_LIST_VIEW_NAME_LENGTH) finish(false, ["code" => "PARAM-ERROR", "message" => "The name can be up to " . PROJECTS_LIST_VIEW_NAME_LENGTH . " characters"]);
    $changes['projectsListViews_name'] = $name;
}
if (isset($_POST['params']) or !$view) {
    $params = projectsListViewParams($_POST['params'] ?? null);
    if ($params === null) finish(false, ["code" => "PARAM-ERROR", "message" => "The filters of this view couldn't be saved"]);
    $changes['projectsListViews_params'] = json_encode($params);
}
$wasShared = ($view and $view['projectsListViews_shared'] == 1);
if (isset($_POST['shared'])) {
    $shared = filter_var($_POST['shared'], FILTER_VALIDATE_BOOLEAN);
    //Its owner can always stop sharing it
    if ($shared and !$wasShared and !$AUTH->instancePermissionCheck(PROJECTS_LIST_VIEW_SHARE_PERMISSION)) finish(false, ["code" => "AUTH-ERROR", "message" => "You can't share views with everyone in the business"]);
    $changes['projectsListViews_shared'] = $shared ? 1 : 0;
}
$default = isset($_POST['isDefault']) ? filter_var($_POST['isDefault'], FILTER_VALIDATE_BOOLEAN) : null;
if ($default !== null and $view and $view['users_userid'] != $AUTH->data['users_userid']) finish(false, ["code" => "PARAM-ERROR", "message" => "Only a view of your own can open by default"]);
if ($default === false) $changes['projectsListViews_isDefault'] = 0;

$changes['projectsListViews_updated'] = date("Y-m-d H:i:s");
if ($view) {
    $id = $view['projectsListViews_id'];
    $DBLIB->where("projectsListViews_id", $id);
    $DBLIB->where("instances_id", $instanceId);
    $saved = $DBLIB->update("projectsListViews", $changes);
} else {
    $saved = $id = $DBLIB->insert("projectsListViews", $changes + ["instances_id" => $instanceId, "users_userid" => $AUTH->data['users_userid']]);
}
if (!$saved) finish(false, ["code" => "UPDATE-ERROR", "message" => "Could not save the view"]);

if ($default) {
    //In one go, so that there's only ever one
    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("users_userid", $AUTH->data['users_userid']);
    $DBLIB->where("projectsListViews_deleted", 0);
    if (!$DBLIB->update("projectsListViews", ["projectsListViews_isDefault" => $DBLIB->func("(projectsListViews_id = ?)", [$id])])) finish(false, ["code" => "UPDATE-ERROR", "message" => "The view was saved, but couldn't be made the one that opens by default"]);
}

//What everyone in the business sees is logged. Someone's own views are only their business
if ($wasShared or ($changes['projectsListViews_shared'] ?? 0)) $bCMS->auditLog($view ? "EDIT" : "INSERT", "projectsListViews", json_encode($changes), $AUTH->data['users_userid'], null, null, $id);
finish(true, null, ["projectsListViews_id" => (int) $id]);

/**
 *  @OA\Post(
 *      path="/projects/listViews/save.php",
 *      summary="Save Projects List View",
 *      description="Save a view of the Projects page (its view, filters, sorting and columns) under a name, or change one. Without an ID a new one is saved, which needs a name and params; with one, only what is sent is changed. Requires Instance Permission PROJECTS:VIEW, and BUSINESS:BUSINESS_SETTINGS:EDIT to share a view or to change one somebody else shared",
 *      operationId="saveProjectsListView",
 *      tags={"projects"},
 *      @OA\Response(
 *          response="200",
 *          description="Success",
 *          @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
 *         ),
 *      ),
 *      @OA\Parameter(
 *          name="projectsListViews_id",
 *          in="query",
 *          description="The saved view to change - leave out to save a new one",
 *          required="false",
 *          @OA\Schema(
 *              type="number",
 *          ),
 *      ),
 *      @OA\Parameter(
 *          name="name",
 *          in="query",
 *          description="Its name, up to 100 characters",
 *          required="false",
 *          @OA\Schema(
 *              type="string",
 *          ),
 *      ),
 *      @OA\Parameter(
 *          name="params",
 *          in="query",
 *          description="JSON object of the page's query parameters: view, q, client, location, status, type, manager, archived, when, balance, sort, dir, pageLimit and cols. Any others are left out",
 *          required="false",
 *          @OA\Schema(
 *              type="string",
 *          ),
 *      ),
 *      @OA\Parameter(
 *          name="shared",
 *          in="query",
 *          description="Whether everyone in the business can open it",
 *          required="false",
 *          @OA\Schema(
 *              type="boolean",
 *          ),
 *      ),
 *      @OA\Parameter(
 *          name="isDefault",
 *          in="query",
 *          description="Whether the Projects page opens with it, for its owner. Any other default they had stops being one",
 *          required="false",
 *          @OA\Schema(
 *              type="boolean",
 *          ),
 *      ),
 *  )
 */
