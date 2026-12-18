<?php
require_once __DIR__ . '/../apiHeadSecure.php';

if (!$AUTH->instancePermissionCheck("BUSINESS:ROLES_AND_PERMISSIONS:CREATE") or !isset($_POST['name'])) die("404");

// The role can start with another role's permissions, or a template's (common/libs/Auth/instanceRoleTemplates.php).
// Either sets what a role may do, so it also needs the permission to change that.
$actions = null;
$copyFrom = (isset($_POST['copyFrom']) and $_POST['copyFrom'] !== "") ? $_POST['copyFrom'] : null;
$template = (isset($_POST['template']) and $_POST['template'] !== "") ? $_POST['template'] : null;
if ($copyFrom !== null or $template !== null) {
    if (!$AUTH->instancePermissionCheck("BUSINESS:ROLES_AND_PERMISSIONS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
    if ($copyFrom !== null) {
        if (!$bCMS->positionIsInInstance($copyFrom, $AUTH->data['instance']['instances_id'])) finish(false, ["code" => "PARAM-ERROR", "message" => "Role not found"]);
        $DBLIB->where("instancePositions_id", $copyFrom);
        $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
        $actions = array_map('trim', explode(",", (string) $DBLIB->getValue("instancePositions", "instancePositions_actions")));
    } else {
        require_once __DIR__ . '/../../common/libs/Auth/instanceRoleTemplates.php';
        if (!is_string($template) or !isset($instanceRoleTemplates[$template])) finish(false, ["code" => "PARAM-ERROR", "message" => "Template not found"]);
        $actions = $instanceRoleTemplates[$template]['actions'] ?? array_keys($instanceActions);
    }
    $actions = array_values(array_intersect(array_keys($instanceActions), $actions)); //Only permissions that exist, in the order they're defined
}

$newPosition = [
    "instances_id" => $AUTH->data['instance']['instances_id'],
    "instancePositions_displayName" => $_POST['name'],
];
if ($actions !== null) $newPosition["instancePositions_actions"] = implode(",", $actions);
$instance = $DBLIB->insert("instancePositions", $newPosition);
if ($instance) {
    if ($actions !== null) $bCMS->auditLog("INSERT", "instancePositions", $instance . " - " . ($copyFrom !== null ? "copy of " . $copyFrom : "template " . $template) . " - " . implode(",", $actions), $AUTH->data['users_userid']);
    finish(true, null, ["instancePositions_id" => $instance]);
}
else finish(false, ["code" => "CREATE-INSTANCE-POSITION-FAIL", "message"=> "Could not create new instance position"]);

/** @OA\Post(
 *     path="/permissions/newInstancePermission.php", 
 *     summary="New Instance Permission", 
 *     description="Create a new permission group, with no permissions or starting with those of another role or of a template  
Requires Instance Permission BUSINESS:ROLES_AND_PERMISSIONS:CREATE, and BUSINESS:ROLES_AND_PERMISSIONS:EDIT to start with permissions
", 
 *     operationId="newInstancePermission", 
 *     tags={"permissions"}, 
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
 *             ),
 *         ),
 *     ), 
 *     @OA\Parameter(
 *         name="name",
 *         in="query",
 *         description="Permission Group name",
 *         required="true", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="copyFrom",
 *         in="query",
 *         description="Position id of one of the business's roles, whose permissions the new one starts with",
 *         required="false", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="template",
 *         in="query",
 *         description="A template whose permissions the new one starts with: administrator, project-manager, warehouse, crew, finance or view-only. Ignored when copyFrom is given",
 *         required="false", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 * )
 */