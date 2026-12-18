<?php
require_once __DIR__ . '/../../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("BUSINESS:BUSINESS_SETTINGS:EDIT") or !isset($_POST['instancesAddresses_id'])) die("404");

//Only this business's own addresses, and not one that has already been removed
$address = businessAddress($_POST['instancesAddresses_id']);
if (!$address) finish(false, ["code" => "PARAM-ERROR", "message" => "Address not found"]);

//Projects and the invoice settings keep pointing at it, and go back to the main address (or to saying nothing about where to mail payments) while it's removed
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects_deleted", 0);
$DBLIB->where("instancesAddresses_id", $address['instancesAddresses_id']);
$projects = $DBLIB->getValue("projects", "COUNT(*)");
$mailPaymentsTo = documentSettingsStored()['mailPaymentsTo'] === (int) $address['instancesAddresses_id'];

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("instancesAddresses_id", $address['instancesAddresses_id']);
if (!$DBLIB->update("instancesAddresses", ["instancesAddresses_deleted" => 1])) finish(false, ["code" => "UPDATE-FAIL", "message" => "Could not remove the address"]);

$bCMS->auditLog("DELETE", "instancesAddresses", "Removed the address " . $address['instancesAddresses_name'], $AUTH->data['users_userid'], null, null, $address['instancesAddresses_id']);
finish(true, null, ["projects" => (int) $projects, "mailPaymentsTo" => $mailPaymentsTo]);

/** @OA\Post(
 *     path="/instances/addresses/delete.php",
 *     summary="Remove Business Address",
 *     description="Remove one of the business's addresses besides its main one. Projects run from it go back to the main address, and invoices that said to mail payments to it no longer say where to.
Requires Instance Permission BUSINESS:BUSINESS_SETTINGS:EDIT",
 *     operationId="deleteBusinessAddress",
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
 *                         property="projects",
 *                         type="number",
 *                         description="How many projects were run from the address, and now use the main address",
 *                     ),
 *                     @OA\Property(
 *                         property="mailPaymentsTo",
 *                         type="boolean",
 *                         description="Whether invoices said to mail payments to the address",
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
 *         name="instancesAddresses_id",
 *         in="query",
 *         description="Address ID",
 *         required="true",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 * )
 */
