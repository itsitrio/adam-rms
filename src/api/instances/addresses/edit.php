<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT") or !isset($_POST['instancesAddresses_id']) or !isset($_POST['instancesAddresses_name']) or !isset($_POST['instancesAddresses_address'])) die("404");

//Only this business's own addresses, and not one that has been removed
$existing = businessAddress($_POST['instancesAddresses_id']);
if (!$existing) finish(false, ["code" => "PARAM-ERROR", "message" => "Address not found"]);

$update = [
    "instancesAddresses_name" => mb_substr(trim($_POST['instancesAddresses_name']), 0, 200),
    "instancesAddresses_address" => trim($_POST['instancesAddresses_address']),
    "instancesAddresses_phone" => (isset($_POST['instancesAddresses_phone']) and trim($_POST['instancesAddresses_phone']) !== "") ? mb_substr(trim($_POST['instancesAddresses_phone']), 0, 200) : null,
    "instancesAddresses_email" => (isset($_POST['instancesAddresses_email']) and trim($_POST['instancesAddresses_email']) !== "") ? mb_substr(trim($_POST['instancesAddresses_email']), 0, 200) : null,
];
if ($update['instancesAddresses_name'] === "") finish(false, ["code" => "PARAM-ERROR", "message" => "Please give the address a name"]);
if ($update['instancesAddresses_address'] === "") finish(false, ["code" => "PARAM-ERROR", "message" => "Please enter the address"]);

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("instancesAddresses_id", $existing['instancesAddresses_id']);
if (!$DBLIB->update("instancesAddresses", $update)) finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not change the address"]);

$bCMS->auditLog("EDIT", "instancesAddresses", json_encode($update), $AUTH->data['users_userid'], null, null, $existing['instancesAddresses_id']);
finish(true);

/** @OA\Post(
 *     path="/instances/addresses/edit.php",
 *     summary="Edit Business Address",
 *     description="Change one of the business's addresses besides its main one. Documents already generated keep the address they were made with.
Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:EDIT",
 *     operationId="editBusinessAddress",
 *     tags={"instances"},
 *     @OA\Response(
 *         response="200",
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(
 *                 type="object",
 *                 @OA\Property(
 *                     property="result",
 *                     type="boolean",
 *                     description="Whether the request was successful",
 *                 ),
 *             ),
 *         ),
 *     ),
 *     @OA\Response(
 *         response="404",
 *         description="Permission Error",
 *     ),
 *     @OA\Parameter(
 *         name="instancesAddresses_id",
 *         in="query",
 *         description="Address ID",
 *         required="true",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="instancesAddresses_name",
 *         in="query",
 *         description="What the business calls the address",
 *         required="true",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="instancesAddresses_address",
 *         in="query",
 *         description="The address",
 *         required="true",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="instancesAddresses_phone",
 *         in="query",
 *         description="A phone number printed with this address instead of the business's. Empty for none",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="instancesAddresses_email",
 *         in="query",
 *         description="An email address printed with this address instead of the business's. Empty for none",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 * )
 */
