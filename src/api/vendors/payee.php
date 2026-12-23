<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/vendorPaperwork.php';

if (!$AUTH->instancePermissionCheck("VENDORS:VIEW")) die("404");

$payee = vendorPayee($_POST['vendors_id'] ?? null, $_POST['users_userid'] ?? null);
if (!$payee) die("404");
finish(true, null, $payee);

/** @OA\Post(
 *     path="/vendors/payee.php",
 *     summary="Get Vendor Payee",
 *     description="What to know about a vendor, or a user of the business, before making out a purchase order to them: the vendor and user that are the same person, and required paperwork that is missing or has expired
Requires Instance Permission VENDORS:VIEW",
 *     operationId="getVendorPayee",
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
 *                     @OA\Property(
 *                         property="vendor",
 *                         type="object",
 *                         description="The vendor's vendors_id, vendors_name and vendors_terms, or null if the user isn't linked to one",
 *                     ),
 *                     @OA\Property(
 *                         property="user",
 *                         type="object",
 *                         description="The user's users_userid and name, or null if the vendor isn't linked to one",
 *                     ),
 *                     @OA\Property(
 *                         property="paperwork",
 *                         type="array",
 *                         description="What is wrong with the vendor's required paperwork, such as W-9 missing",
 *                         @OA\Items(type="string"),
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
 *         required="false",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="users_userid",
 *         in="query",
 *         description="The user's ID, if vendors_id isn't sent",
 *         required="false",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 * )
 */
