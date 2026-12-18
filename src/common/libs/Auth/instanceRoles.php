<?php
/**
 * Deleting one of a business's roles (api/permissions/deleteInstancePosition.php, offered on instances/permissions.php):
 * what still points at each role, and why a role can't be deleted.
 */

/** A role's id from a request, or null if it isn't a whole number */
function instanceRoleId($value): ?int
{
    return ((is_string($value) or is_int($value)) and ctype_digit((string) $value)) ? (int) $value : null;
}

/**
 * What points at each of a business's roles.
 *
 * @param array $positions The business's roles (instancePositions rows that aren't deleted)
 * @return array Role id => [
 *   people: who holds it, counted as the Users page counts them (accounts not deleted, memberships not removed or archived),
 *   memberships: every membership not removed, so also archived ones and deleted accounts, which keep their role,
 *   signupCodes: signup codes not deleted that give it,
 *   trustedDomains: whether the business's trusted domains give it]
 */
function instanceRolesUse($instanceId, array $positions): array
{
    global $DBLIB;
    $use = [];
    foreach ($positions as $position) $use[$position['instancePositions_id']] = ["people" => 0, "memberships" => 0, "signupCodes" => 0, "trustedDomains" => false];
    if (count($use) < 1) return $use;

    $DBLIB->join("users", "userInstances.users_userid=users.users_userid", "LEFT");
    $DBLIB->join("instancePositions", "userInstances.instancePositions_id=instancePositions.instancePositions_id", "LEFT");
    $DBLIB->where("instancePositions.instances_id", $instanceId);
    $DBLIB->where("users.users_deleted", 0);
    $DBLIB->where("userInstances.userInstances_deleted", 0);
    $DBLIB->where("(userInstances.userInstances_archived IS NULL OR userInstances.userInstances_archived >= ?)", [date('Y-m-d H:i:s')]);
    $DBLIB->groupBy("userInstances.instancePositions_id");
    foreach ($DBLIB->get("userInstances", null, ["userInstances.instancePositions_id", "COUNT(*) AS total"]) as $row) {
        if (isset($use[$row['instancePositions_id']])) $use[$row['instancePositions_id']]['people'] = (int) $row['total'];
    }

    $DBLIB->where("instancePositions_id", array_keys($use), "IN");
    $DBLIB->where("userInstances_deleted", 0);
    $DBLIB->groupBy("instancePositions_id");
    foreach ($DBLIB->get("userInstances", null, ["instancePositions_id", "COUNT(*) AS total"]) as $row) {
        $use[$row['instancePositions_id']]['memberships'] = (int) $row['total'];
    }

    $DBLIB->where("instances_id", $instanceId);
    $DBLIB->where("instancePositions_id", array_keys($use), "IN");
    $DBLIB->where("signupCodes_deleted", 0);
    $DBLIB->groupBy("instancePositions_id");
    foreach ($DBLIB->get("signupCodes", null, ["instancePositions_id", "COUNT(*) AS total"]) as $row) {
        $use[$row['instancePositions_id']]['signupCodes'] = (int) $row['total'];
    }

    $DBLIB->where("instances_id", $instanceId);
    $trustedDomains = json_decode((string) $DBLIB->getValue("instances", "instances_trustedDomains"), true);
    $trustedRole = is_array($trustedDomains) ? instanceRoleId($trustedDomains['instancePositions_id'] ?? null) : null;
    if ($trustedRole !== null and isset($use[$trustedRole])) $use[$trustedRole]['trustedDomains'] = true;

    return $use;
}

/** Whether something would be left pointing at the role, so that deleting it needs another role to take them */
function instanceRoleInUse(array $use): bool
{
    return $use['memberships'] > 0 or $use['signupCodes'] > 0 or $use['trustedDomains'];
}

/**
 * Why a role can't be deleted, in words for the person asking, or null if it can be.
 *
 * @param array $position The role
 * @param array $positions The business's roles
 * @param array $use What points at each of them, from instanceRolesUse()
 * @param mixed $ownPositionId The role the person asking holds in the business (none for a server administrator who is only visiting)
 */
function instanceRoleDeleteBlocked(array $position, array $positions, array $use, $ownPositionId): ?string
{
    if ($ownPositionId and $position['instancePositions_id'] == $ownPositionId) return "You hold this role yourself, so you can't delete it.";

    // The business must be left with someone who can change its roles
    $managesRoles = fn ($role) => in_array("BUSINESS:ROLES_AND_PERMISSIONS:EDIT", array_map('trim', explode(",", (string) $role['instancePositions_actions'])));
    if ($managesRoles($position)) {
        foreach ($positions as $other) {
            if ($other['instancePositions_id'] != $position['instancePositions_id'] and $managesRoles($other) and $use[$other['instancePositions_id']]['people'] > 0) return null;
        }
        return "Nobody in another role can change roles & permissions, so this role can't be deleted.";
    }
    return null;
}
