<?php
require_once __DIR__ . '/../common/headSecure.php';
require_once __DIR__ . '/../common/libs/Auth/serverActions.php';
require_once __DIR__ . '/../common/libs/Auth/permissionsEditor.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Permissions", "BREADCRUMB" => false];

if (!$AUTH->serverPermissionCheck("PERMISSIONS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$positions = $DBLIB->get("positionsGroups");
$PAGEDATA['positions'] = [];
foreach ($positions as $position) {
    $PAGEDATA['positions'][$position['positionsGroups_id']] = $position;
}


$DBLIB->orderBy("positions_rank", "ASC");
$actualPositions = $DBLIB->get("positions");
$PAGEDATA['actualPositions'] = [];
foreach ($actualPositions as $position) {
    $position['positions_positionsGroups'] = explode(",", $position['positions_positionsGroups']);
    $position['group'] = [];
    foreach ($position['positions_positionsGroups'] as $group) {
        $position['group'][] = $PAGEDATA['positions'][$group];
    }
    $PAGEDATA['actualPositions'][] = $position;
}

$groups = [];
foreach ($PAGEDATA['positions'] as $group) {
    $groups[] = [
        "id" => $group['positionsGroups_id'],
        "name" => $group['positionsGroups_name'],
        "count" => null,
        "granted" => explode(",", (string) $group['positionsGroups_actions']),
    ];
}
$PAGEDATA['editor'] = permissionsEditor($serverActions, ["User Management", "Businesses", "Permissions Management", "Assets", "Server administration"], $groups);

// The group chosen last (kept in the address), or the first
$PAGEDATA['current'] = count($groups) ? $groups[0]['id'] : null;
foreach ($groups as $group) {
    if (isset($_GET['group']) and (string) $group['id'] === (string) $_GET['group']) $PAGEDATA['current'] = $group['id'];
}

echo $TWIG->render('server/permissions.twig', $PAGEDATA);
?>
