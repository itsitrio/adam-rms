<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/Auth/instanceActions.php';
require_once __DIR__ . '/../common/libs/Auth/permissionsEditor.php';
require_once __DIR__ . '/../common/libs/Auth/instanceRoles.php';
require_once __DIR__ . '/../common/libs/Auth/instanceRoleTemplates.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Roles & permissions", "BREADCRUMB" => false];

if (!$AUTH->instancePermissionCheck("BUSINESS:ROLES_AND_PERMISSIONS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));


$DBLIB->orderBy("instancePositions_rank", "ASC");
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("instancePositions_deleted",0);
$positions = $DBLIB->get("instancePositions");

// What points at each role: how many people hold it (as the Users page counts them), and what would need another role if it went
$use = instanceRolesUse($AUTH->data['instance']['instances_id'], $positions);

$roles = [];
foreach ($positions as $position) {
  $roles[] = [
    "id" => $position['instancePositions_id'],
    "name" => $position['instancePositions_displayName'],
    "count" => $use[$position['instancePositions_id']]['people'],
    "granted" => explode(",", (string) $position['instancePositions_actions']),
  ];
}
$PAGEDATA['editor'] = permissionsEditor($instanceActions, ["Projects", "Assets", "Clients", "Vendors", "Purchase Orders", "Vendor Bills", "Locations", "Maintenance Jobs", "Finance", "Reports", "Training", "Files", "CMS", "Business"], $roles);

// The role chosen last (kept in the address), or the first
$PAGEDATA['current'] = count($roles) ? $roles[0]['id'] : null;
foreach ($roles as $role) {
  if (isset($_GET['role']) and (string) $role['id'] === (string) $_GET['role']) $PAGEDATA['current'] = $role['id'];
}

// For the New role, Duplicate and Delete dialogs: each role's name, what a delete would have to move and why it can't be
// deleted (if it can't), and the templates a new role can start from
$PAGEDATA['roleTools'] = ["roles" => [], "templates" => []];
foreach ($positions as $position) {
  $roleUse = $use[$position['instancePositions_id']];
  $PAGEDATA['roleTools']['roles'][] = [
    "id" => $position['instancePositions_id'],
    "name" => $position['instancePositions_displayName'],
    "people" => $roleUse['people'],
    "otherMemberships" => $roleUse['memberships'] - $roleUse['people'],
    "signupCodes" => $roleUse['signupCodes'],
    "trustedDomains" => $roleUse['trustedDomains'],
    "inUse" => instanceRoleInUse($roleUse),
    "blocked" => instanceRoleDeleteBlocked($position, $positions, $use, $AUTH->data['instance']['instancePositions_id'] ?? null),
  ];
}
foreach ($instanceRoleTemplates as $key => $template) {
  $PAGEDATA['roleTools']['templates'][] = [
    "key" => $key,
    "name" => $template['name'],
    "description" => $template['description'],
    "count" => count($template['actions'] ?? $instanceActions),
  ];
}

echo $TWIG->render('instances/instances_permissions.twig', $PAGEDATA);
?>
