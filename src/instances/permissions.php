<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/Auth/instanceActions.php';
require_once __DIR__ . '/../common/libs/Auth/permissionsEditor.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Roles & permissions", "BREADCRUMB" => false];

if (!$AUTH->instancePermissionCheck("BUSINESS:ROLES_AND_PERMISSIONS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));


$DBLIB->orderBy("instancePositions_rank", "ASC");
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("instancePositions_deleted",0);
$positions = $DBLIB->get("instancePositions");

// How many people hold each role, counted as the Users page counts them: accounts not deleted, memberships not removed or archived
$DBLIB->join("users", "userInstances.users_userid=users.users_userid", "LEFT");
$DBLIB->join("instancePositions", "userInstances.instancePositions_id=instancePositions.instancePositions_id", "LEFT");
$DBLIB->where("instancePositions.instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->where("users.users_deleted", 0);
$DBLIB->where("userInstances.userInstances_deleted", 0);
$DBLIB->where("(userInstances.userInstances_archived IS NULL OR userInstances.userInstances_archived >= ?)", [date('Y-m-d H:i:s')]);
$DBLIB->groupBy("userInstances.instancePositions_id");
$counts = array_column($DBLIB->get("userInstances", null, ["userInstances.instancePositions_id", "COUNT(*) AS people"]), "people", "instancePositions_id");

$roles = [];
foreach ($positions as $position) {
  $roles[] = [
    "id" => $position['instancePositions_id'],
    "name" => $position['instancePositions_displayName'],
    "count" => (int) ($counts[$position['instancePositions_id']] ?? 0),
    "granted" => explode(",", (string) $position['instancePositions_actions']),
  ];
}
$PAGEDATA['editor'] = permissionsEditor($instanceActions, ["Projects", "Assets", "Clients", "Locations", "Maintenance Jobs", "Finance", "Reports", "Training", "Files", "CMS", "Business"], $roles);

// The role chosen last (kept in the address), or the first
$PAGEDATA['current'] = count($roles) ? $roles[0]['id'] : null;
foreach ($roles as $role) {
  if (isset($_GET['role']) and (string) $role['id'] === (string) $_GET['role']) $PAGEDATA['current'] = $role['id'];
}

echo $TWIG->render('instances/instances_permissions.twig', $PAGEDATA);
?>
