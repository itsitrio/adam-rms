<?php
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:EDIT:CLIENT") or !isset($_POST['projects_id']) or !isset($_POST['instancesAddresses_id'])) die("404");

$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("projects.projects_id", $_POST['projects_id']);
$project = $DBLIB->getone("projects", ["projects_id"]);
if (!$project) die("404");

//Which of the business's addresses the project is run from, and its documents print as ours. Empty is the main address
$address = null;
if (strlen($_POST['instancesAddresses_id']) > 0) {
    $address = businessAddress($_POST['instancesAddresses_id']);
    if (!$address) finish(false, ["code" => "PARAM-ERROR", "message" => "Address not found"]);
}

$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_id", $project['projects_id']);
if (!$DBLIB->update("projects", ["projects.instancesAddresses_id" => $address ? $address['instancesAddresses_id'] : null])) finish(false);

$bCMS->auditLog("CHANGE-BUSINESS-ADDRESS", "projects", $address ? "Set our address to " . $address['instancesAddresses_name'] : "Set our address to the main address", $AUTH->data['users_userid'], null, $project['projects_id']);
finish(true);

/** @OA\Post(
 *     path="/projects/changeBusinessAddress.php",
 *     summary="Change Our Address",
 *     description="Choose which of the business's addresses a project is run from. Its quotes, invoices and delivery notes print that address (and its phone and email, if it has its own) as the business's.
Requires Instance Permission PROJECTS:EDIT:CLIENT
",
 *     operationId="changeBusinessAddress",
 *     tags={"projects"},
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
 *             ),
 *         ),
 *     ),
 *     @OA\Response(
 *         response="404",
 *         description="Permission Error",
 *     ),
 *     @OA\Parameter(
 *         name="projects_id",
 *         in="query",
 *         description="Project ID",
 *         required="true",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="instancesAddresses_id",
 *         in="query",
 *         description="One of the business's addresses (see instances/addresses), or empty for its main address",
 *         required="true",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 * )
 */
