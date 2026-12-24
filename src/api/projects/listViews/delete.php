<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/projectsListViews.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
if (!isset($_POST['projectsListViews_id'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
$view = projectsListViewToChange($_POST['projectsListViews_id']);

$DBLIB->where("projectsListViews_id", $view['projectsListViews_id']);
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
if (!$DBLIB->update("projectsListViews", ["projectsListViews_deleted" => 1, "projectsListViews_isDefault" => 0])) finish(false, ["code" => "UPDATE-ERROR", "message" => "Could not delete the view"]);
if ($view['projectsListViews_shared'] == 1) $bCMS->auditLog("DELETE", "projectsListViews", "Deleted the shared view " . $view['projectsListViews_name'], $AUTH->data['users_userid'], null, null, $view['projectsListViews_id']);
finish(true);

/**
 *  @OA\Post(
 *      path="/projects/listViews/delete.php",
 *      summary="Delete Projects List View",
 *      description="Delete a saved view of the Projects page. Requires Instance Permission PROJECTS:VIEW, and BUSINESS:BUSINESS_SETTINGS:EDIT to delete one somebody else shared",
 *      operationId="deleteProjectsListView",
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
 *          description="The saved view",
 *          required="true",
 *          @OA\Schema(
 *              type="number",
 *          ),
 *      ),
 *  )
 */
