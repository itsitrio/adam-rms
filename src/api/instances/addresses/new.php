<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT") or !isset($_POST['instancesAddresses_name']) or !isset($_POST['instancesAddresses_address'])) die("404");

//A name and the address are needed; the phone and email are used instead of the main ones when the address is printed, if it has them
$address = [
    "instances_id" => $AUTH->data['instance']['instances_id'],
    "instancesAddresses_name" => mb_substr(trim($_POST['instancesAddresses_name']), 0, 200),
    "instancesAddresses_address" => trim($_POST['instancesAddresses_address']),
    "instancesAddresses_phone" => (isset($_POST['instancesAddresses_phone']) and trim($_POST['instancesAddresses_phone']) !== "") ? mb_substr(trim($_POST['instancesAddresses_phone']), 0, 200) : null,
    "instancesAddresses_email" => (isset($_POST['instancesAddresses_email']) and trim($_POST['instancesAddresses_email']) !== "") ? mb_substr(trim($_POST['instancesAddresses_email']), 0, 200) : null,
];
if ($address['instancesAddresses_name'] === "") finish(false, ["code" => "PARAM-ERROR", "message" => "Please give the address a name"]);
if ($address['instancesAddresses_address'] === "") finish(false, ["code" => "PARAM-ERROR", "message" => "Please enter the address"]);

$id = $DBLIB->insert("instancesAddresses", $address);
if (!$id) finish(false, ["code" => "INSERT-FAIL", "message" => "Could not add the address"]);

$bCMS->auditLog("INSERT", "instancesAddresses", json_encode($address), $AUTH->data['users_userid'], null, null, $id);
finish(true, null, ["instancesAddresses_id" => $id]);

/** @OA\Post(
 *     path="/instances/addresses/new.php",
 *     summary="Add Business Address",
 *     description="Add an address to the business besides its main one, such as another warehouse or where payments are sent. Projects can be run from it, and invoices can say to mail payments to it.
Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:EDIT",
 *     operationId="newBusinessAddress",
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
 *                 @OA\Property(
 *                     property="response",
 *                     type="object",
 *                     @OA\Property(
 *                         property="instancesAddresses_id",
 *                         type="number",
 *                         description="The new address's ID",
 *                     ),
 *                 ),
 *             ),
 *         ),
 *     ),
 *     @OA\Response(
 *         response="404",
 *         description="Permission Error",
 *     ),
 *     @OA\Parameter(
 *         name="instancesAddresses_name",
 *         in="query",
 *         description="What the business calls the address, such as North warehouse",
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
 *         description="A phone number printed with this address instead of the business's",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="instancesAddresses_email",
 *         in="query",
 *         description="An email address printed with this address instead of the business's",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 * )
 */
