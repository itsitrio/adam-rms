<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/vendors.php';

if (!$AUTH->instancePermissionCheck("VENDORS:CREATE") or !isset($_POST['vendors_name'])) die("404");

$vendor = $DBLIB->insert("vendors", array_merge(vendorFieldsFromPost(), ["instances_id" => $AUTH->data['instance']['instances_id']]));
if (!$vendor) finish(false, ["code" => "CREATE-VENDOR-FAIL", "message" => "Could not create new vendor"]);

$bCMS->auditLog("INSERT", "vendors", null, $AUTH->data['users_userid'], null, null, $vendor);
finish(true, null, ["vendors_id" => $vendor]);

/** @OA\Post(
 *     path="/vendors/new.php",
 *     summary="Create Vendor",
 *     description="Create a vendor
Requires Instance Permission VENDORS:CREATE",
 *     operationId="createVendor",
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
 *         name="vendors_name",
 *         in="query",
 *         description="Name",
 *         required="true",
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
 * )
 */
