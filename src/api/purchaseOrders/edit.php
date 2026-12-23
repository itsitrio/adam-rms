<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/purchaseOrders.php';

if (!$AUTH->instancePermissionCheck("PURCHASE_ORDERS:EDIT")) die("404");

$purchaseOrder = purchaseOrderById($_POST['purchaseOrders_id'] ?? null);
if (!$purchaseOrder) die("404");

$fields = purchaseOrderFieldsFromPost($purchaseOrder);
$lines = purchaseOrderLinesFromPost();
if ($lines === null and count(array_intersect_key($_POST, PURCHASE_ORDER_TEXTS + PURCHASE_ORDER_OTHER_FIELDS)) == 0) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);

$result = purchaseOrderUpdate($purchaseOrder['purchaseOrders_id'], $fields, $lines, $AUTH->instancePermissionCheck("PURCHASE_ORDERS:ISSUE"));
if (is_string($result)) finish(false, ["code" => "PARAM-ERROR", "message" => $result]);
finish(true, null, $result);

/** @OA\Post(
 *     path="/purchaseOrders/edit.php",
 *     summary="Edit Purchase Order",
 *     description="Edit a purchase order. Only the fields sent are changed. If it has been issued, changing anything but its internal notes, project, account manager or linked location makes a new revision, which also needs PURCHASE_ORDERS:ISSUE. A closed or cancelled one has to be reopened first
Requires Instance Permission PURCHASE_ORDERS:EDIT",
 *     operationId="editPurchaseOrder",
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
 *                     @OA\Property(property="changed", type="array", description="Names of what changed", @OA\Items(type="string")),
 *                     @OA\Property(property="revised", type="boolean", description="Whether this made a new revision"),
 *                     @OA\Property(property="revision", type="integer", description="Its revision now"),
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
 *         description="The purchase order's ID",
 *         required="true",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="purchaseOrders_type",
 *         in="query",
 *         description="labor, subrental, service or goods. It can't be changed once the purchase order has been issued",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="vendors_id",
 *         in="query",
 *         description="The vendor it is for. Send only one of this, purchaseOrders_payeeUser and purchaseOrders_payeeName. The vendor's details and terms are copied, unless they are sent too",
 *         required="false",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="purchaseOrders_payeeUser",
 *         in="query",
 *         description="The user of the business it is for, if that isn't a vendor",
 *         required="false",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="purchaseOrders_payeeName",
 *         in="query",
 *         description="The name of who it is for, if that is neither a vendor nor a user",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="purchaseOrders_payeeContact",
 *         in="query",
 *         description="Who to contact there",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="purchaseOrders_payeeAddress",
 *         in="query",
 *         description="The vendor's address",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="purchaseOrders_payeeEmail",
 *         in="query",
 *         description="The vendor's email address",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="purchaseOrders_payeePhone",
 *         in="query",
 *         description="The vendor's phone number",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="projects_id",
 *         in="query",
 *         description="The project it is for, or empty for none. Choosing one needs PROJECTS:VIEW",
 *         required="false",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="locations_id",
 *         in="query",
 *         description="The location it ships to, whose name and address are copied unless they are sent too. Choosing one needs LOCATIONS:VIEW",
 *         required="false",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="purchaseOrders_shipToName",
 *         in="query",
 *         description="The name of where it ships to, or the venue",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="purchaseOrders_shipToAddress",
 *         in="query",
 *         description="The address it ships to",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="purchaseOrders_orderDate",
 *         in="query",
 *         description="The order date. Issuing the purchase order sets it if it is empty",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="purchaseOrders_requiredDate",
 *         in="query",
 *         description="The date it is required by",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="purchaseOrders_terms",
 *         in="query",
 *         description="Payment terms, such as Net 30",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="purchaseOrders_vendorNotes",
 *         in="query",
 *         description="Notes printed on it",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="purchaseOrders_internalNotes",
 *         in="query",
 *         description="Notes that are never printed",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="purchaseOrders_accountManager",
 *         in="query",
 *         description="The user who is its account manager",
 *         required="false",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="purchaseOrders_taxRate",
 *         in="query",
 *         description="Sales tax as a percentage of the lines, such as 8.875. Setting it clears purchaseOrders_taxAmount",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="purchaseOrders_taxAmount",
 *         in="query",
 *         description="Sales tax as an amount, such as 12.50. Setting it clears purchaseOrders_taxRate",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="purchaseOrders_shipping",
 *         in="query",
 *         description="The cost of shipping, such as 25.00",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="lines",
 *         in="query",
 *         description="A JSON list of its lines, in order, as for lines.php: [{id, quantity, description, notes, unit, timeQuantity, rate, start, end, partNumber, subrows: [{id, description}]}]. rate is an amount such as 45.00, timeQuantity multiplies it, and subrows are notes under the line. Leave out id for a new line",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 * )
 */
