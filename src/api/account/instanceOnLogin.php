<?php
require_once __DIR__ . '/../apiHeadSecure.php';

//Which business the current user starts in when they log in: the one they used last, a home business, or one they pick each time
if (!isset($_POST['users_instanceOnLogin']) or !in_array($_POST['users_instanceOnLogin'], ["last", "home", "pick"], true)) finish(false, ["code" => "PARAM-ERROR", "message" => "Choose last, home or pick"]);

$data = ["users_instanceOnLogin" => $_POST['users_instanceOnLogin'], "users_homeInstanceID" => null];
if ($_POST['users_instanceOnLogin'] == "home") {
    //Only a business they're a member of
    $home = array_values(array_filter($AUTH->memberInstances(), fn($instance) => isset($_POST['users_homeInstanceID']) and $instance['instances_id'] == $_POST['users_homeInstanceID']));
    if (count($home) != 1) finish(false, ["code" => "PARAM-ERROR", "message" => "Choose one of your businesses"]);
    $data['users_homeInstanceID'] = $home[0]['instances_id'];
}

$DBLIB->where("users_userid", $AUTH->data['users_userid']);
if (!$DBLIB->update("users", $data)) finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not save"]);
$bCMS->auditLog("UPDATE", "users", json_encode($data), $AUTH->data['users_userid'], $AUTH->data['users_userid']);
finish(true);

/** @OA\Post(
 *     path="/account/instanceOnLogin.php",
 *     summary="Business on Login",
 *     description="Choose which business the current user starts in when they log in",
 *     operationId="instanceOnLogin",
 *     tags={"account"},
 *     @OA\Response(response="200", description="OK or Error", @OA\MediaType(mediaType="application/json", @OA\Schema(ref="#/components/schemas/SimpleResponse"))),
 *     @OA\Parameter(name="users_instanceOnLogin", in="query", description="last (the one used last), home (always users_homeInstanceID) or pick (choose from a list each time)", required="true", @OA\Schema(type="string")),
 *     @OA\Parameter(name="users_homeInstanceID", in="query", description="With home: one of the user's businesses", required="false", @OA\Schema(type="integer")),
 * )
 */
