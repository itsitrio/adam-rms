<?php
require_once __DIR__ . '/../common/headSecure.php';

// Every project in the business, and the address of its calendar feed (which shows them without logging in)
if (!$AUTH->instancePermissionCheck("PROJECTS:VIEW")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['pageConfig'] = ["TITLE" => "Business Calendar", "BREADCRUMB" => false];

if ($AUTH->data['instance']['instances_calendarHash'] == null) {
   // The feed's key: anyone who has it can read the business's projects, so it comes from a secure random source
   $characters = 'abcdefghijklmnopqrstuvwxyz';
   $charactersLength = strlen($characters);
   $randomString = '';
   for ($i = 0; $i < 50; $i++) {
      $randomString .= $characters[random_int(0, $charactersLength - 1)];
   }
   $DBLIB->where("instances.instances_id", $AUTH->data['instance']['instances_id']);
   $DBLIB->update("instances", ['instances_calendarHash' => $randomString]);
   //Generate a calendar hash
   $AUTH->data['instance']['instances_calendarHash'] = $randomString;
   $PAGEDATA['USERDATA']['instance']['instances_calendarHash'] = $randomString; //Update it here so twig uses the new value
}

if (isset($_GET['location'])) {
    $DBLIB->where("locations_deleted", 0);
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("locations_id", $_GET['location']);
    $PAGEDATA['LOCATION'] = $DBLIB->getone("locations", ["locations_id", "locations_name"]);
    if ($PAGEDATA['LOCATION']) $PAGEDATA['pageConfig']['TITLE'] = $PAGEDATA['LOCATION']['locations_name'] . " Project Calendar";
} else $PAGEDATA['LOCATION'] = false;

//The types to choose from (also the key to the calendar's type colors), and the one it's narrowed to
$DBLIB->where("projectsTypes_deleted", 0);
$DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
$DBLIB->orderBy("projectsTypes_retired", "ASC");
$DBLIB->orderBy("projectsTypes_name", "ASC");
$PAGEDATA['TYPES'] = $DBLIB->get("projectsTypes", null, ["projectsTypes_id", "projectsTypes_name", "projectsTypes_color"]);
$PAGEDATA['TYPE'] = null;
foreach ($PAGEDATA['TYPES'] as $type) if (isset($_GET['type']) and $type['projectsTypes_id'] == intval($_GET['type'])) $PAGEDATA['TYPE'] = $type;

$DBLIB->where("projects.instances_id", $AUTH->data['instance']['instances_id']);
if ($PAGEDATA['TYPE']) $DBLIB->where("projects.projectsTypes_id", $PAGEDATA['TYPE']['projectsTypes_id']);
if ($PAGEDATA['LOCATION']) $DBLIB->where("projects.locations_id", $PAGEDATA['LOCATION']['locations_id']);
else $DBLIB->where("projects.projects_archived", 0);
$DBLIB->where("projects.projects_deleted", 0);
$DBLIB->join("clients", "projects.clients_id=clients.clients_id", "LEFT");
$DBLIB->join("projectsStatuses", "projects.projectsStatuses_id=projectsStatuses.projectsStatuses_id", "LEFT");
$DBLIB->join("projectsTypes", "projects.projectsTypes_id=projectsTypes.projectsTypes_id", "LEFT");
$PAGEDATA['calendarProjects'] = $DBLIB->get("projects", null, ["projects_id", "projectsTypes.*","projects_archived", "projects_name", "clients_name", "projects_dates_deliver_start", "projects_dates_deliver_end","projects_dates_use_start", "projects_dates_use_end", "projects_manager", "projectsStatuses.projectsStatuses_name", PROJECT_STATUS_FULL_NAME, "projectsStatuses.projectsStatuses_foregroundColour","projectsStatuses.projectsStatuses_backgroundColour"]);

echo $TWIG->render('instances/business_calendar.twig', $PAGEDATA);
?>
