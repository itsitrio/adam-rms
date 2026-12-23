<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/vendors.php';

if (!$AUTH->instancePermissionCheck("VENDORS:EDIT") or !$AUTH->instancePermissionCheck("CLIENTS:VIEW")) die("404");

$vendor = vendorById($_POST['vendors_id'] ?? null);
$client = vendorClientById($_POST['clients_id'] ?? null);
if (!$vendor or !$client) die("404");
if ($vendor['linkedClient']) finish(false, ["code" => "ALREADY-LINKED", "message" => "This vendor is already linked to a client", "clients_id" => $vendor['linkedClient']]);
requireClientHasNoVendor($client['clients_id']);

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("vendors_id", $vendor['vendors_id']);
if (!$DBLIB->update("vendors", ["clients_id" => $client['clients_id'], "vendors_syncWithClient" => 0])) finish(false);

$bCMS->auditLog("LINK", "vendors", "Linked the vendor to client " . $client['clients_id'], $AUTH->data['users_userid'], null, null, $vendor['vendors_id']);
finish(true);

/** @OA\Post(
 *     path="/vendors/link.php",
 *     summary="Link Vendor To Client",
 *     description="Link a vendor to the client that is the same company. Neither's details change, and they aren't kept in sync until that is turned on. Refused if either already has a link.
Requires Instance Permissions VENDORS:EDIT and CLIENTS:VIEW",
 *     operationId="linkVendorToClient",
 *     tags={"vendors"},
 *     @OA\Response(
 *         response="200",
 *         description="Success",
 *         @OA\MediaType(
 *             mediaType="application/json",
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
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
 *         name="clients_id",
 *         in="query",
 *         description="The client's ID",
 *         required="true",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 * )
 */
