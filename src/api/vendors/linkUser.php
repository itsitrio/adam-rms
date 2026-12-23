<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/vendors.php';

if (!$AUTH->instancePermissionCheck("VENDORS:EDIT") or !isset($_POST['users_userid'])) die("404");

$vendor = vendorById($_POST['vendors_id'] ?? null);
if (!$vendor) die("404");

$user = null;
if ($_POST['users_userid'] !== "") {
    $user = $_POST['users_userid'];
    if (!is_string($user) or !ctype_digit($user) or !$bCMS->userIsInInstance($user, $AUTH->data['instance']['instances_id'])) die("404");
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("users_userid", $user);
    $DBLIB->where("vendors_id", $vendor['vendors_id'], "!=");
    $existing = $DBLIB->getOne("vendors", ["vendors_id", "vendors_name", "vendors_deleted"]);
    if ($existing and !$existing['vendors_deleted']) finish(false, ["code" => "ALREADY-LINKED", "message" => "They are already linked to another vendor", "vendors_id" => $existing['vendors_id']]);
    if ($existing) { //One that's been deleted no longer counts
        $DBLIB->where("vendors_id", $existing['vendors_id']);
        $DBLIB->update("vendors", ["users_userid" => null]);
    }
} elseif ($vendor['users_userid'] === null) finish(false, ["code" => "NOT-LINKED", "message" => "This vendor isn't linked to a team member"]);

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("vendors_id", $vendor['vendors_id']);
if (!$DBLIB->update("vendors", ["users_userid" => $user])) finish(false);

$bCMS->auditLog($user ? "LINK-USER" : "UNLINK-USER", "vendors", $user ? "Linked the vendor to a user" : "Unlinked the vendor from a user", $AUTH->data['users_userid'], $user ?? $vendor['users_userid'], null, $vendor['vendors_id']);
finish(true);

/** @OA\Post(
 *     path="/vendors/linkUser.php",
 *     summary="Link Vendor to User",
 *     description="Link a vendor to the user of the business who is the same person, or remove the link. A user can be linked to one vendor. Purchase orders already made don't change
Requires Instance Permission VENDORS:EDIT",
 *     operationId="linkVendorUser",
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
 *         name="users_userid",
 *         in="query",
 *         description="The user's ID, or empty to remove the link",
 *         required="true",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 * )
 */
