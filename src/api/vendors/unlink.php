<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/vendors.php';

if (!$AUTH->instancePermissionCheck("VENDORS:EDIT")) die("404");

$vendor = vendorById($_POST['vendors_id'] ?? null);
if (!$vendor) die("404");
if ($vendor['clients_id'] === null) finish(false, ["code" => "NOT-LINKED", "message" => "This vendor isn't linked to a client"]);

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("vendors_id", $vendor['vendors_id']);
if (!$DBLIB->update("vendors", ["clients_id" => null, "vendors_syncWithClient" => 0])) finish(false);

$bCMS->auditLog("UNLINK", "vendors", "Unlinked the vendor from client " . $vendor['clients_id'], $AUTH->data['users_userid'], null, null, $vendor['vendors_id']);
finish(true);

/** @OA\Post(
 *     path="/vendors/unlink.php",
 *     summary="Unlink Vendor From Client",
 *     description="Remove the link between a vendor and its client, and stop keeping them in sync. Both records stay as they are.
Requires Instance Permission VENDORS:EDIT",
 *     operationId="unlinkVendorFromClient",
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
 * )
 */
