<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/vendors.php';

if (!$AUTH->instancePermissionCheck("VENDORS:CREATE") or !$AUTH->instancePermissionCheck("CLIENTS:VIEW")) die("404");

$client = vendorClientById($_POST['clients_id'] ?? null);
if (!$client) die("404");
$sync = ($_POST['vendors_syncWithClient'] ?? "") === "1" ? 1 : 0;
if ($sync) requireVendorSyncPermission();
requireClientHasNoVendor($client['clients_id']);

$vendor = $DBLIB->insert("vendors", array_merge(vendorSharedDetails($client, "clients", "vendors"), [
    "instances_id" => $AUTH->data['instance']['instances_id'],
    "clients_id" => $client['clients_id'],
    "vendors_syncWithClient" => $sync,
]));
if (!$vendor) finish(false, ["code" => "CREATE-VENDOR-FAIL", "message" => "Could not create new vendor"]);

$bCMS->auditLog("INSERT", "vendors", "Copied from client " . $client['clients_id'], $AUTH->data['users_userid'], null, null, $vendor);
finish(true, null, ["vendors_id" => $vendor]);

/** @OA\Post(
 *     path="/vendors/copyFromClient.php",
 *     summary="Copy Client To Vendor",
 *     description="Create a vendor with a client's name, address, phone, email and website, and link the two. Refused if the client already has a vendor.
Requires Instance Permissions VENDORS:CREATE and CLIENTS:VIEW",
 *     operationId="copyClientToVendor",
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
 *                     description="The new vendor",
 *                     @OA\Property(
 *                         property="vendors_id",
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
 *         name="clients_id",
 *         in="query",
 *         description="The client's ID",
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
