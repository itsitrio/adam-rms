<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/vendors.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:EDIT:CLIENT") or !isset($_POST['projects_id'])) die("404");

$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->where("projects.projects_id", $_POST['projects_id']);
$project = $DBLIB->getone("projects", ["projects_id"]);
if (!$project) die("404");

//Each field that's sent is changed, and an empty value clears it. A ship-to must be a client of this business. A carrier can be a client or a vendor, and must be marked as one
$update = [];
$described = [];
foreach (["shipToClients_id" => ["Ship-to", false], "carrierClients_id" => ["Carrier", true]] as $field => [$label, $mustBeCarrier]) {
    if (!isset($_POST[$field])) continue;
    if (strlen($_POST[$field]) < 1) {
        $update["projects." . $field] = null;
        $described[] = "removed the " . $label;
        continue;
    }
    $DBLIB->where("clients.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("clients.clients_id", $_POST[$field]);
    $DBLIB->where("clients.clients_deleted", 0);
    if ($mustBeCarrier) $DBLIB->where("clients.clients_isCarrier", 1);
    $client = $DBLIB->getone("clients", ["clients_id", "clients_name"]);
    if (!$client) finish(false, ["code" => "PARAM-ERROR", "message" => $label . " client not found" . ($mustBeCarrier ? " (a carrier has to be marked as one on its client page)" : "")]);
    $update["projects." . $field] = $client['clients_id'];
    $described[] = "set the " . $label . " to " . $client['clients_name'];
}
//A project has one carrier, so choosing a vendor takes off a client and the other way round, and an empty value for either clears both
if (isset($_POST['carrierVendors_id'])) {
    if ($_POST['carrierVendors_id'] !== "") {
        if (!empty($_POST['carrierClients_id'])) finish(false, ["code" => "PARAM-ERROR", "message" => "Choose a client or a vendor as the carrier, not both"]);
        $vendor = vendorById($_POST['carrierVendors_id']);
        if (!$vendor or !$vendor['vendors_isCarrier']) finish(false, ["code" => "PARAM-ERROR", "message" => "Carrier vendor not found (a carrier has to be marked as one on its vendor page)"]);
        $update["projects.carrierVendors_id"] = $vendor['vendors_id'];
        $update["projects.carrierClients_id"] = null;
        $described = array_values(array_diff($described, ["removed the Carrier"]));
        $described[] = "set the Carrier to " . $vendor['vendors_name'];
    } elseif (!isset($_POST['carrierClients_id'])) {
        $update["projects.carrierClients_id"] = null;
        $described[] = "removed the Carrier";
    }
}
if (array_key_exists("projects.carrierClients_id", $update)) $update += ["projects.carrierVendors_id" => null];
if (isset($_POST['projects_trackingReference'])) {
    $reference = trim($_POST['projects_trackingReference']);
    if (strlen($reference) > 200) finish(false, ["code" => "PARAM-ERROR", "message" => "The tracking reference is too long"]);
    $update["projects.projects_trackingReference"] = $reference === "" ? null : $reference;
    $described[] = $reference === "" ? "removed the tracking reference" : "set the tracking reference to " . $reference;
}
//Delivering to the venue: the ship-to client (or the client, without one) becomes who it's delivered on behalf of
if (isset($_POST['projects_shipToVenue'])) {
    if ($_POST['projects_shipToVenue'] !== "1" and $_POST['projects_shipToVenue'] !== "0") finish(false, ["code" => "PARAM-ERROR", "message" => "Deliver to the venue has to be 1 or 0"]);
    $update["projects.projects_shipToVenue"] = (int) $_POST['projects_shipToVenue'];
    $described[] = $_POST['projects_shipToVenue'] === "1" ? "set the ship-to to the venue" : "stopped shipping to the venue";
}
if (count($update) == 0) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);
if (array_filter($update)) projectTypeRefuse($project['projects_id'], "delivery"); //Clearing them is always allowed

$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("projects.projects_id", $project['projects_id']);
if (!$DBLIB->update("projects", $update)) finish(false);

$bCMS->auditLog("CHANGE-SHIPPING", "projects", ucfirst(implode(", ", $described)), $AUTH->data['users_userid'], null, $project['projects_id']);
finish(true);

/** @OA\Post(
 *     path="/projects/changeShipping.php",
 *     summary="Change Shipping",
 *     description="Set or clear a project's ship-to client, carrier and tracking reference, and whether it delivers to its venue. Only the fields sent are changed; an empty value clears one.
Requires Instance Permission PROJECTS:EDIT:CLIENT
",
 *     operationId="changeShipping",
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
 *         name="shipToClients_id",
 *         in="query",
 *         description="Client ID of where the gear is going. Empty to remove.",
 *         required="false",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="carrierClients_id",
 *         in="query",
 *         description="Client ID of the carrier, which must be marked as a carrier. It takes the place of a vendor. Empty for no carrier.",
 *         required="false",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="carrierVendors_id",
 *         in="query",
 *         description="Vendor ID of the carrier, which must be marked as a carrier, if it is a vendor rather than a client. It takes the place of a client. Empty for no carrier.",
 *         required="false",
 *         @OA\Schema(
 *             type="number"),
 *         ),
 *     @OA\Parameter(
 *         name="projects_trackingReference",
 *         in="query",
 *         description="Waybill or tracking reference. Empty to remove.",
 *         required="false",
 *         @OA\Schema(
 *             type="string"),
 *         ),
 *     @OA\Parameter(
 *         name="projects_shipToVenue",
 *         in="query",
 *         description="1 to deliver to the project's venue, on behalf of the ship-to client (or the client, without one); 0 to stop. Has no effect while the project has no venue or its type doesn't use venues.",
 *         required="false",
 *         @OA\Schema(
 *             type="number",
 *             enum={0, 1}),
 *         ),
 * )
 */
