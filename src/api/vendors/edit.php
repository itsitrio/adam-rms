<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/vendors.php';

if (!$AUTH->instancePermissionCheck("VENDORS:EDIT")) die("404");

$vendor = vendorById($_POST['vendors_id'] ?? null);
if (!$vendor) die("404");

$update = vendorFieldsFromPost();
$syncChange = vendorSyncChange($vendor['linkedClient'] ? $vendor : null, $_POST['vendors_syncWithClient'] ?? null);
if (count($update) == 0 and $syncChange === null) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);

if (count($update) > 0) {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("vendors_id", $vendor['vendors_id']);
    if (!$DBLIB->update("vendors", $update)) finish(false);
    $bCMS->auditLog("EDIT", "vendors", json_encode($update), $AUTH->data['users_userid'], null, null, $vendor['vendors_id']);
}
finishVendorSync($vendor['vendors_id'], "vendors", $syncChange);
finish(true);

/** @OA\Post(
 *     path="/vendors/edit.php",
 *     summary="Edit Vendor",
 *     description="Edit a vendor. Only the fields sent are changed. If the vendor is kept in sync with its linked client, its name, address, phone, email and website are written to the client too.
Requires Instance Permission VENDORS:EDIT",
 *     operationId="editVendor",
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
 *         name="vendors_name",
 *         in="query",
 *         description="Name",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="vendors_contactName",
 *         in="query",
 *         description="Who to contact there",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="vendors_email",
 *         in="query",
 *         description="Email address",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="vendors_phone",
 *         in="query",
 *         description="Phone number",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="vendors_website",
 *         in="query",
 *         description="Website",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="vendors_address",
 *         in="query",
 *         description="Address",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="vendors_terms",
 *         in="query",
 *         description="Payment terms, such as Net 30",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="vendors_notes",
 *         in="query",
 *         description="Notes",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="vendors_syncWithClient",
 *         in="query",
 *         description="1 to keep the vendor and its linked client in sync, which first overwrites the client's details with the vendor's; 0 to stop. Changing it needs CLIENTS:EDIT as well.",
 *         required="false",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 * )
 */
