<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/vendors.php';

if (!$AUTH->instancePermissionCheck("CLIENTS:CREATE") or !$AUTH->instancePermissionCheck("VENDORS:VIEW")) die("404");

$vendor = vendorById($_POST['vendors_id'] ?? null);
if (!$vendor) die("404");
$sync = ($_POST['vendors_syncWithClient'] ?? "") === "1" ? 1 : 0;
if ($sync) requireVendorSyncPermission();
$alreadyLinked = ["code" => "ALREADY-LINKED", "message" => "This vendor is already linked to a client", "clients_id" => $vendor['linkedClient']];
if ($vendor['linkedClient']) finish(false, $alreadyLinked);

$DBLIB->startTransaction();
$client = $DBLIB->insert("clients", array_merge(vendorSharedDetails($vendor, "vendors", "clients"), ["instances_id" => $AUTH->data['instance']['instances_id']]));
if (!$client) {
    $DBLIB->rollback();
    finish(false, ["code" => "CREATE-CLIENT-FAIL", "message" => "Could not create new client"]);
}
//Only if the link is still as it was read, so clicking twice doesn't make two clients
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("vendors_id", $vendor['vendors_id']);
$DBLIB->where("clients_id <=> ?", [$vendor['clients_id']]);
if (!$DBLIB->update("vendors", ["clients_id" => $client, "vendors_syncWithClient" => $sync]) or $DBLIB->count != 1) {
    $DBLIB->rollback();
    finish(false, $alreadyLinked);
}
$DBLIB->commit();

$bCMS->auditLog("INSERT", "clients", "Copied from vendor " . $vendor['vendors_id'], $AUTH->data['users_userid'], null, null, $client);
$bCMS->auditLog("LINK", "vendors", "Linked the vendor to client " . $client, $AUTH->data['users_userid'], null, null, $vendor['vendors_id']);
finish(true, null, ["clients_id" => $client]);

/** @OA\Post(
 *     path="/vendors/copyToClient.php",
 *     summary="Copy Vendor To Client",
 *     description="Create a client with a vendor's name, address, phone, email and website, and link the two. Refused if the vendor already has a client.
Requires Instance Permissions CLIENTS:CREATE and VENDORS:VIEW",
 *     operationId="copyVendorToClient",
 *     tags={"vendors"},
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
 *                     description="The new client",
 *                     @OA\Property(
 *                         property="clients_id",
 *                         type="integer",
 *                         description="The new record's ID",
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
 *         name="vendors_id",
 *         in="query",
 *         description="The vendor's ID",
 *         required="true",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="vendors_syncWithClient",
 *         in="query",
 *         description="1 to keep the two records' name, address, phone, email and website the same from now on (needs VENDORS:EDIT and CLIENTS:EDIT). Off if left out.",
 *         required="false",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 * )
 */
