<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../assets/widgets/dashboard.php';

if (!$AUTH->data['instance']) finish(false, ["code" => "AUTH-ERROR", "message" => "No business selected"]);

//The caller's own layout in the business they're using - nobody else's
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("users_userid", $AUTH->data['users_userid']);
$DBLIB->where("dashboardLayouts_deleted", 0);
$existing = $DBLIB->getValue("dashboardLayouts", "dashboardLayouts_id", null) ?: [];

if (isset($_POST['reset'])) {
    //Back to their role's or business's default (or the built-in one)
    if (count($existing) > 0) {
        $DBLIB->where("dashboardLayouts_id", $existing, "IN");
        if (!$DBLIB->update("dashboardLayouts", ["dashboardLayouts_deleted" => 1])) finish(false, ["code" => "UPDATE-ERROR", "message" => "Could not reset your dashboard"]);
    }
    finish(true);
}

if (!isset($_POST['layout'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No layout given"]);
$layout = dashboardLayout::clean($_POST['layout']);
if ($layout === false) finish(false, ["code" => "PARAM-ERROR", "message" => "The layout couldn't be read"]);
//Only widgets they may see - the dashboard would leave the others out anyway
$layout = array_values(array_filter($layout, function ($item) { return dashboardLayout::permitted($item['widget']); }));

if (count($existing) > 0) {
    $DBLIB->where("dashboardLayouts_id", $existing[0]);
    $saved = $DBLIB->update("dashboardLayouts", ["dashboardLayouts_layout" => json_encode($layout), "dashboardLayouts_updated" => date("Y-m-d H:i:s")]);
} else {
    $saved = $DBLIB->insert("dashboardLayouts", [
        "instances_id" => $AUTH->data['instance']['instances_id'],
        "users_userid" => $AUTH->data['users_userid'],
        "dashboardLayouts_layout" => json_encode($layout),
        "dashboardLayouts_updated" => date("Y-m-d H:i:s"),
    ]);
}
if (!$saved) finish(false, ["code" => "UPDATE-ERROR", "message" => "Could not save your dashboard"]);

//A widget they hid with widgetToggle.php and have now put on their dashboard is no longer hidden
$hidden = array_filter(explode(",", (string) $AUTH->data['users_widgets']), function ($widget) { return $widget !== ""; });
$stillHidden = array_values(array_diff($hidden, array_column($layout, "widget")));
if (count($stillHidden) != count($hidden)) {
    $DBLIB->where("users_userid", $AUTH->data['users_userid']);
    $DBLIB->update("users", ["users_widgets" => implode(",", $stillHidden)]);
}
finish(true, null, ["layout" => $layout]);

/**
 *  @OA\Post(
 *      path="/account/widgetLayout.php",
 *      summary="Save Dashboard Layout",
 *      description="Save the order and widths of the widgets on your dashboard in the current business, or go back to the business's default",
 *      operationId="widgetLayout",
 *      tags={"account"},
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
 *          name="reset",
 *          in="query",
 *          description="Set to go back to the business's default layout instead",
 *          required="false",
 *          @OA\Schema(
 *              type="string",
 *          ),
 *      ),
 *  )
 */
