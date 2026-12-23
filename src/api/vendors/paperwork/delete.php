<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/vendorPaperwork.php';

if (!$AUTH->instancePermissionCheck("VENDORS:PAPERWORK:EDIT") or !vendorPaperworkOn()) die("404");

$record = vendorPaperworkById($_POST['vendorPaperwork_id'] ?? null);
if (!$record) die("404");

$DBLIB->where("vendorPaperwork_id", $record['vendorPaperwork_id']);
if (!$DBLIB->update("vendorPaperwork", ["vendorPaperwork_deleted" => 1])) finish(false);
vendorPaperworkDeleteFile($record['s3files_id']);

$bCMS->auditLog("DELETE-PAPERWORK", "vendors", "Deleted " . ($record['vendorPaperwork_label'] ?? VENDOR_PAPERWORK_TYPES[$record['vendorPaperwork_type']][0]), $AUTH->data['users_userid'], null, null, $record['vendors_id']);
finish(true);

/** @OA\Post(
 *     path="/vendors/paperwork/delete.php",
 *     summary="Delete Vendor Paperwork",
 *     description="Delete one of a vendor's forms or certificates, and its file. Only for businesses that keep vendor paperwork
Requires Instance Permission VENDORS:PAPERWORK:EDIT",
 *     operationId="deleteVendorPaperwork",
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
 *         name="vendorPaperwork_id",
 *         in="query",
 *         description="The record's ID",
 *         required="true",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 * )
 */
