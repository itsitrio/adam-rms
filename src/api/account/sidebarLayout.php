<?php
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->data['instance']) finish(false, ["code" => "AUTH-ERROR", "message" => "No business selected"]);

//The caller's own sidebar in the business they're using - nobody else's
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("users_userid", $AUTH->data['users_userid']);
$DBLIB->where("sidebarLayouts_deleted", 0);
$existing = $DBLIB->getValue("sidebarLayouts", "sidebarLayouts_id", null) ?: [];

if (isset($_POST['reset'])) {
    //Back to their role's or business's default (or the built-in one)
    if (count($existing) > 0) {
        $DBLIB->where("sidebarLayouts_id", $existing, "IN");
        if (!$DBLIB->update("sidebarLayouts", ["sidebarLayouts_deleted" => 1])) finish(false, ["code" => "UPDATE-ERROR", "message" => "Could not reset your sidebar"]);
    }
    finish(true);
}

//With nothing to save, what the sidebar's editor needs to show the sidebar as it is now
if (!isset($_POST['layout'])) finish(true, null, sidebarLayout::editor());

//Not filtered by what they may open: a link they can't see keeps its place, and the sidebar leaves it out
$layout = sidebarLayout::clean($_POST['layout']);
if ($layout === false) finish(false, ["code" => "PARAM-ERROR", "message" => "The sidebar couldn't be read"]);

if (count($existing) > 0) {
    $DBLIB->where("sidebarLayouts_id", $existing[0]);
    $saved = $DBLIB->update("sidebarLayouts", ["sidebarLayouts_layout" => json_encode($layout), "sidebarLayouts_updated" => date("Y-m-d H:i:s")]);
} else {
    $saved = $DBLIB->insert("sidebarLayouts", [
        "instances_id" => $AUTH->data['instance']['instances_id'],
        "users_userid" => $AUTH->data['users_userid'],
        "sidebarLayouts_layout" => json_encode($layout),
        "sidebarLayouts_updated" => date("Y-m-d H:i:s"),
    ]);
}
if (!$saved) finish(false, ["code" => "UPDATE-ERROR", "message" => "Could not save your sidebar"]);
finish(true, null, ["layout" => $layout]);

/**
 *  @OA\Post(
 *      path="/account/sidebarLayout.php",
 *      summary="Get or Save Sidebar Layout",
 *      description="Save how your sidebar is arranged in the current business (sections, links, hidden links, links of your own, the list of projects and the phone's bottom bar), go back to the business's default, or, with no parameters, get the current arrangement and what can go in it",
 *      operationId="sidebarLayout",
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
 *          description="JSON object: sections (list of {id, name, collapsed, items} where an item is {link: key} or {custom: {name, icon, url, newTab}}), hidden (list of link keys), projects ({show: all or mine, limit}) and bottomBar (up to four link keys)",
 *          required="false",
 *          @OA\Schema(
 *              type="string",
 *          ),
 *      ),
 *      @OA\Parameter(
 *          name="reset",
 *          in="query",
 *          description="Set to go back to the business's default sidebar instead",
 *          required="false",
 *          @OA\Schema(
 *              type="string",
 *          ),
 *      ),
 *  )
 */
