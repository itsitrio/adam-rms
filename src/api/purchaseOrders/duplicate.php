<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/purchaseOrderTemplates.php';

if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:VIEW") or !$AUTH->instancePermissionCheck("PURCHASE_ORDERS:CREATE")) die("404");

$purchaseOrder = purchaseOrderById($_POST['purchaseOrders_id'] ?? null);
if (!$purchaseOrder) die("404");

$firstDate = purchaseOrderDate($_POST['firstDate'] ?? "", "Y-m-d");
if ($firstDate === false) finish(false, ["code" => "PARAM-ERROR", "message" => "The first date isn't a date"]);
$project = null;
if (($_POST['projects_id'] ?? "") !== "") {
    if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW")) finish(false, ["code" => "AUTH-ERROR", "message" => "You don't have permission to see projects"]);
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("projects_deleted", 0);
    $DBLIB->where("projects_id", is_scalar($_POST['projects_id']) ? (string) $_POST['projects_id'] : "");
    $project = $DBLIB->getOne("projects", ["projects_id"]);
    if (!$project) finish(false, ["code" => "PARAM-ERROR", "message" => "Project not found"]);
    projectTypeRefuse($project['projects_id'], "purchasing");
}

$id = purchaseOrderDuplicate($purchaseOrder, $project ? intval($project['projects_id']) : null, $firstDate);
if (is_string($id)) finish(false, ["code" => "PARAM-ERROR", "message" => $id]);
finish(true, null, ["purchaseOrders_id" => $id, "number" => purchaseOrderById($id)['number']]);

/** @OA\Post(
 *     path="/purchaseOrders/duplicate.php",
 *     summary="Duplicate Purchase Order",
 *     description="Make a new draft, with the next number, that is for the same vendor and has the same lines, terms, tax, shipping and notes to the vendor. Its receipts, bills, internal notes and links to a project's lines aren't copied
Requires Instance Permissions PURCHASE_ORDERS:VIEW and PURCHASE_ORDERS:CREATE",
 *     operationId="duplicatePurchaseOrder",
 *     tags={"purchaseOrders"},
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
 *                     @OA\Property(property="purchaseOrders_id", type="integer", description="The new one's ID"),
 *                     @OA\Property(property="number", type="string", description="Its number, such as LPO-1043"),
 *                 ),
 *             ),
 *         ),
 *     ),
 *     @OA\Response(
 *         response="404",
 *         description="Permission Error",
 *     ),
 *     @OA\Parameter(
 *         name="purchaseOrders_id",
 *         in="query",
 *         description="The ID of the purchase order to copy",
 *         required="true",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="projects_id",
 *         in="query",
 *         description="The project the new one is for, or empty for none. Choosing one needs PROJECTS:VIEW. Its lines aren't put on the project",
 *         required="false",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="firstDate",
 *         in="query",
 *         description="Moves the dates it is required by and its lines have, so that the first is on this one. Without it they are left out",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 * )
 */
