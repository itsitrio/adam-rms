<?php
require_once __DIR__ . '/../apiHeadSecure.php';
require_once __DIR__ . '/../../common/libs/Auth/instanceRoles.php';

if (!$AUTH->instancePermissionCheck("BUSINESS:ROLES_AND_PERMISSIONS:EDIT")) finish(false, ["code" => "AUTH-ERROR", "message" => "No auth for action"]);
if (!isset($_POST['position'])) finish(false, ["code" => "PARAM-ERROR", "message" => "No data for action"]);

$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("instancePositions_deleted", 0);
$positions = array_column($DBLIB->get("instancePositions"), null, "instancePositions_id");

$positionId = instanceRoleId($_POST['position']);
if ($positionId === null or !isset($positions[$positionId])) finish(false, ["code" => "PARAM-ERROR", "message" => "Role not found"]);
$position = $positions[$positionId];

$use = instanceRolesUse($AUTH->data['instance']['instances_id'], $positions);
$blocked = instanceRoleDeleteBlocked($position, $positions, $use, $AUTH->data['instance']['instancePositions_id'] ?? null);
if ($blocked) finish(false, ["code" => "ROLE-PROTECTED", "message" => $blocked]);

// Whoever holds the role, and whatever gives it to people who join, moves to another of the business's roles first
$moveTo = null;
if (instanceRoleInUse($use[$positionId])) {
    $moveTo = isset($_POST['moveTo']) ? instanceRoleId($_POST['moveTo']) : null;
    if ($moveTo === null or $moveTo === $positionId or !isset($positions[$moveTo])) finish(false, ["code" => "ROLE-IN-USE", "message" => "Choose another role for the people who hold this one"]);

    $DBLIB->where("instancePositions_id", $positionId);
    $DBLIB->where("userInstances_deleted", 0);
    if (!$DBLIB->update("userInstances", ["instancePositions_id" => $moveTo])) finish(false, ["code" => "DELETE-INSTANCE-POSITION-FAIL", "message" => "Could not move the role's people"]);

    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("instancePositions_id", $positionId);
    $DBLIB->where("signupCodes_deleted", 0);
    if (!$DBLIB->update("signupCodes", ["instancePositions_id" => $moveTo])) finish(false, ["code" => "DELETE-INSTANCE-POSITION-FAIL", "message" => "Could not move the role's signup codes"]);

    if ($use[$positionId]['trustedDomains']) {
        $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
        $trustedDomains = json_decode((string) $DBLIB->getValue("instances", "instances_trustedDomains"), true);
        $trustedDomains['instancePositions_id'] = (string) $moveTo;
        $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
        if (!$DBLIB->update("instances", ["instances_trustedDomains" => json_encode($trustedDomains)])) finish(false, ["code" => "DELETE-INSTANCE-POSITION-FAIL", "message" => "Could not move the role's trusted domains"]);
    }
}

$DBLIB->where("instancePositions_id", $positionId);
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
if (!$DBLIB->update("instancePositions", ["instancePositions_deleted" => 1])) finish(false, ["code" => "DELETE-INSTANCE-POSITION-FAIL", "message" => "Could not delete role"]);

$bCMS->auditLog("DELETE", "instancePositions", $positionId . ($moveTo !== null ? " - people, signup codes and trusted domains moved to " . $moveTo : ""), $AUTH->data['users_userid']);
finish(true, null, ["movedTo" => $moveTo]);

/** @OA\Post(
 *     path="/permissions/deleteInstancePosition.php", 
 *     summary="Delete Instance Position", 
 *     description="Delete one of the business's roles. The people who hold it, and the signup codes and trusted domains that give it, move to another role first. The role of the person asking can't be deleted, nor the only role held by anyone that can change roles & permissions.  
Requires Instance Permission BUSINESS:ROLES_AND_PERMISSIONS:EDIT
", 
 *     operationId="deleteInstancePosition", 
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
 *         name="position",
 *         in="query",
 *         description="Position id",
 *         required="true", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 *     @OA\Parameter(
 *         name="moveTo",
 *         in="query",
 *         description="Position id of the role that takes over this one's people, signup codes and trusted domains. Required when there are any",
 *         required="false", 
 *         @OA\Schema(
 *             type="number"), 
 *         ), 
 * )
 */
