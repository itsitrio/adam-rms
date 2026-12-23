<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/vendors.php';

if (!$AUTH->instancePermissionCheck("VENDORS:EDIT")) die("404");

$vendor = vendorById($_POST['vendors_id'] ?? null);
if (!$vendor) die("404");

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("vendors_id", $vendor['vendors_id']);
if (!$DBLIB->update("vendors", ["vendors_archived" => 0])) finish(false);

$bCMS->auditLog("UNARCHIVE", "vendors", "Moved the vendor from archive", $AUTH->data['users_userid'], null, null, $vendor['vendors_id']);
finish(true);

/** @OA\Post(
 *     path="/vendors/unarchive.php",
 *     summary="Unarchive Vendor",
 *     description="Restore an archived vendor
Requires Instance Permission VENDORS:EDIT",
 *     operationId="unarchiveVendor",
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
