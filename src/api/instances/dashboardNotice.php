<?php
require_once __DIR__ . '/../apiHeadSecure.php';

//Whoever may set the business's default dashboard may set the notice pinned to it
if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
if (!isset($_POST['notice']) or !is_string($_POST['notice'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No notice given"]);

//Plain text, shown escaped. Empty takes it down.
$notice = trim(str_replace("\r\n", "\n", $_POST['notice']));
if (mb_strlen($notice) > 1000) finish(false, ["code" => "PARAM-ERROR", "message" => "The notice can be up to 1000 characters long"]);
$notice = $notice === "" ? null : $notice;

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
if (!$DBLIB->update("instances", ["instances_dashboardNotice" => $notice])) finish(false, ["code" => "UPDATE-ERROR", "message" => "Could not save the notice"]);
$bCMS->auditLog("EDIT-INSTANCE", "instances", "Dashboard notice - " . ($notice ?? "removed"), $AUTH->data['users_userid'], null, null, $AUTH->data['instance']['instances_id']);
finish(true);

/**
 *  @OA\Post(
 *      path="/instances/dashboardNotice.php",
 *      summary="Set Dashboard Notice",
 *      description="Set the short message pinned to the business's dashboards. Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:EDIT",
 *      operationId="dashboardNotice",
 *      tags={"instances"},
 *      @OA\Response(
 *          response="200",
 *          description="Success",
 *          @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
 *         ),
 *      ),
 *      @OA\Parameter(
 *          name="notice",
 *          in="query",
 *          description="Plain text, up to 1000 characters. Empty to take the notice down",
 *          required="true",
 *          @OA\Schema(
 *              type="string",
 *          ),
 *      ),
 *  )
 */
