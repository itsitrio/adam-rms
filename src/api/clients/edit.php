<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/bCMS/vendors.php';

if (!$AUTH->instancePermissionCheck("CLIENTS:EDIT")) die("404");

$array = [];
foreach ($_POST['formData'] as $item) {
    $array[$item['name']] = $item['value'];
}
if (strlen($array['clients_id']) <1) finish(false, ["code" => "PARAM-ERROR", "message"=> "No data for action"]);
//The switch to keep a client in sync with its linked vendor is the vendor's
$vendor = vendorsOfClients([intval($array['clients_id'])])[intval($array['clients_id'])] ?? null;
$syncChange = vendorSyncChange($vendor, $array['vendors_syncWithClient'] ?? null);
$update = array_intersect_key($array, array_flip(["clients_name", "clients_address", "clients_website", "clients_phone", "clients_email", "clients_isCarrier", "clients_notes"]));
if (count($update) == 0 and !isset($array['vendors_syncWithClient'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No changes to save"]);

if (count($update) > 0) {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("clients_deleted", 0);
    $DBLIB->where("clients_id", $array['clients_id']);
    if (!$DBLIB->update("clients", $update)) finish(false);

    $bCMS->auditLog("EDIT", "clients", json_encode(["clients_id" => $array['clients_id']] + $update), $AUTH->data['users_userid']);
}
if ($vendor) finishVendorSync($vendor['vendors_id'], "clients", $syncChange);
finish(true);

/** @OA\Post(
 *     path="/clients/edit.php", 
 *     summary="Edit Client", 
 *     description="Edit a client. Only the fields listed below are saved, and it is an error to send none of them. If it is kept in sync with its linked vendor, its name, address, phone, email and website are written to the vendor too.
Requires Instance Permission CLIENTS:EDIT", 
 *     operationId="editClient", 
 *     tags={"clients"}, 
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
 *                     description="A null Array",
 *                 ),
 *             ),
 *         ),
 *     ), 
 *     @OA\Response(
 *         response="default", 
 *         description="Error",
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
 *                     property="error", 
 *                     type="array", 
 *                     description="An Array containing an error code and a message",
 *                 ),
 *             ),
 *         ),
 *     ), 
 *     @OA\Parameter(
 *         name="formData",
 *         in="query",
 *         description="The client data",
 *         required="true", 
 *         @OA\Schema(
 *             type="object", 
 *             @OA\Property(
 *                 property="clients_id", 
 *                 type="integer", 
 *                 description="The ID of the client",
 *             ),
 *             @OA\Property(
 *                 property="clients_name", 
 *                 type="string", 
 *                 description="The name of the client",
 *             ),
 *             @OA\Property(
 *                 property="clients_address", 
 *                 type="string", 
 *                 description="The address of the client",
 *             ),
 *             @OA\Property(
 *                 property="clients_phone", 
 *                 type="string", 
 *                 description="The phone number of the client",
 *             ),
 *             @OA\Property(
 *                 property="clients_email", 
 *                 type="string", 
 *                 description="The email of the client",
 *             ),
 *             @OA\Property(
 *                 property="clients_website", 
 *                 type="string", 
 *                 description="The website of the client",
 *             ),
 *             @OA\Property(
 *                 property="clients_notes", 
 *                 type="string", 
 *                 description="The notes of the client",
 *             ),
 *             @OA\Property(
 *                 property="clients_isCarrier", 
 *                 type="number", 
 *                 description="1 if the client is a carrier, which can be chosen to deliver a project; 0 if not",
 *             ),
 *             @OA\Property(
 *                 property="vendors_syncWithClient", 
 *                 type="number", 
 *                 description="1 to keep the client and its linked vendor in sync, which first overwrites the vendor's details with the client's; 0 to stop. Changing it needs VENDORS:EDIT as well.",
 *             ),
 *         ),
 *     ), 
 * )
 */