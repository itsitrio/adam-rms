<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/vendors.php';

if (!$AUTH->instancePermissionCheck("VENDORS:VIEW")) die("404");

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("vendors_deleted", 0);
$DBLIB->where("vendors_archived", 0);
if (($_POST['unlinked'] ?? "") === "1") $DBLIB->where("clients_id", null, "IS");
if (isset($_POST['term']) and is_string($_POST['term']) and strlen($_POST['term']) > 0) {
    $DBLIB->where("(vendors_name LIKE ? OR vendors_contactName LIKE ?)", array_fill(0, 2, "%" . $_POST['term'] . "%"));
}
$DBLIB->orderBy("vendors_name", "ASC");
$DBLIB->orderBy("vendors_id", "ASC");
finish(true, null, $DBLIB->get("vendors", 20, ["vendors_id", "vendors_name", "vendors_terms"]));

/** @OA\Post(
 *     path="/vendors/search.php",
 *     summary="Search Vendors",
 *     description="The business's vendors whose name or contact's name contains the term, for a picker: the first 20 by name, leaving out archived ones
Requires Instance Permission VENDORS:VIEW",
 *     operationId="searchVendors",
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
 *                     type="array",
 *                     description="The vendors",
 *                     @OA\Items(
 *                         type="object",
 *                         @OA\Property(property="vendors_id", type="integer"),
 *                         @OA\Property(property="vendors_name", type="string"),
 *                         @OA\Property(property="vendors_terms", type="string", nullable=true),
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
 *         name="term",
 *         in="query",
 *         description="What to look for. All vendors if left out.",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="unlinked",
 *         in="query",
 *         description="1 for only the vendors that aren't linked to a client",
 *         required="false",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 * )
 */
