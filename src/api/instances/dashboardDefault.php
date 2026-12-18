<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../assets/widgets/dashboard.php';

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
$instanceId = $AUTH->data['instance']['instances_id'];

//Empty for everyone in the business, otherwise one of the business's roles
$positionId = null;
if (isset($_POST['instancePositions_id']) and $_POST['instancePositions_id'] !== "") {
    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("instancePositions_deleted", 0);
    $DBLIB->where("instancePositions_id", intval($_POST['instancePositions_id']));
    $positionId = $DBLIB->getValue("instancePositions", "instancePositions_id");
    if (!$positionId) finish(false, ["code" => "PARAM-ERROR", "message" => "Role not found"]);
}

$DBLIB->where("instances_id", $instanceId);
$DBLIB->where("users_userid IS NULL");
if ($positionId) $DBLIB->where("instancePositions_id", $positionId);
else $DBLIB->where("instancePositions_id IS NULL");
$DBLIB->where("dashboardLayouts_deleted", 0);
$existing = $DBLIB->getValue("dashboardLayouts", "dashboardLayouts_id", null) ?: [];

if (isset($_POST['remove'])) {
    //People without a layout of their own go back to the business's default, or the built-in one
    if (count($existing) > 0) {
        $DBLIB->where("dashboardLayouts_id", $existing, "IN");
        if (!$DBLIB->update("dashboardLayouts", ["dashboardLayouts_deleted" => 1])) finish(false, ["code" => "UPDATE-ERROR", "message" => "Could not remove the default"]);
        $bCMS->auditLog("EDIT-INSTANCE", "instances", "Dashboard default removed" . ($positionId ? " for role " . $positionId : ""), $AUTH->data['users_userid'], null, null, $instanceId);
    }
    finish(true);
}

if (!isset($_POST['layout'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No layout given"]);
//Not filtered by the caller's own permissions: each person only sees the widgets in it they're allowed to
$layout = dashboardLayout::clean($_POST['layout']);
if ($layout === false) finish(false, ["code" => "PARAM-ERROR", "message" => "The layout couldn't be read"]);

if (count($existing) > 0) {
    $DBLIB->where("dashboardLayouts_id", $existing[0]);
    $saved = $DBLIB->update("dashboardLayouts", ["dashboardLayouts_layout" => json_encode($layout), "dashboardLayouts_updated" => date("Y-m-d H:i:s")]);
} else {
    $saved = $DBLIB->insert("dashboardLayouts", [
        "instances_id" => $instanceId,
        "instancePositions_id" => $positionId,
        "dashboardLayouts_layout" => json_encode($layout),
        "dashboardLayouts_updated" => date("Y-m-d H:i:s"),
    ]);
}
if (!$saved) finish(false, ["code" => "UPDATE-ERROR", "message" => "Could not save the default"]);
$bCMS->auditLog("EDIT-INSTANCE", "instances", "Dashboard default" . ($positionId ? " for role " . $positionId : "") . " - " . json_encode($layout), $AUTH->data['users_userid'], null, null, $instanceId);
finish(true, null, ["layout" => $layout]);

/**
 *  @OA\Post(
 *      path="/instances/dashboardDefault.php",
 *      summary="Set Default Dashboard",
 *      description="Set the dashboard layout people in the business see until they arrange their own, for everyone or for one role. Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:EDIT",
 *      operationId="dashboardDefault",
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
 *          name="layout",
 *          in="query",
 *          description="JSON list of {widget, width}, in the order they show. Width is third, half, twothirds or full",
 *          required="false",
 *          @OA\Schema(
 *              type="string",
 *          ),
 *      ),
 *      @OA\Parameter(
 *          name="instancePositions_id",
 *          in="query",
 *          description="The role the default is for - empty for everyone in the business",
 *          required="false",
 *          @OA\Schema(
 *              type="number",
 *          ),
 *      ),
 *      @OA\Parameter(
 *          name="remove",
 *          in="query",
 *          description="Set to remove the default instead",
 *          required="false",
 *          @OA\Schema(
 *              type="string",
 *          ),
 *      ),
 *  )
 */
