<?php
require_once __DIR__ . '/../../apiHeadSecure.php';
require_once __DIR__ . '/../../../common/libs/bCMS/projectTypeSettings.php';

if (!$AUTH->instancePermissionCheck("PROJECTS:PROJECT_TYPES:CREATE")) die("404");

$added = projectTypeStartersMissing($AUTH->data['instance']['instances_id']);
foreach ($added as $name) {
    $starter = PROJECT_TYPE_STARTERS[$name];
    $fields = [
        "instances_id" => $AUTH->data['instance']['instances_id'],
        "projectsTypes_name" => $name,
        "projectsTypes_description" => $starter['description'],
        "projectsTypes_color" => $starter['color'],
    ];
    foreach (PROJECT_TYPE_FEATURES as $feature => $details) $fields[$details['column']] = ($starter['features'] === null or in_array($feature, $starter['features'])) ? 1 : 0;
    if (!$DBLIB->insert("projectsTypes", $fields)) finish(false, ["code" => "INSERT-FAIL", "message" => "Could not add " . $name]);
    $bCMS->auditLog("INSERT", "projectsTypes", json_encode($fields), $AUTH->data['users_userid']);
}
finish(true, null, ["added" => $added]);

/** @OA\Post(
 *     path="/instances/projectTypes/starters.php", 
 *     summary="Add Starter Project Types", 
 *     description="Add the ready-made project types the business has none of the same name as  
Requires Instance Permission PROJECTS:PROJECT_TYPES:CREATE
", 
 *     operationId="addStarterProjectTypes", 
 *     tags={"projectTypes"}, 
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
 *                     description="added: the names of the types added",
 *                 ),
 *             ),
 *         ),
 *     ), 
 * )
 */
