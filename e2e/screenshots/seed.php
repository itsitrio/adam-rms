<?php
/*
 * Demo data for the documentation screenshots: a made-up rental company, Wrenfold Stage Hire Ltd, with its staff,
 * clients, venues, kit, projects, crew, maintenance and training. Run by e2e/screenshots/globalSetup.ts on a database
 * that has just been migrated and seeded by Phinx (so it holds only the default super admin, the shared asset
 * categories and the manufacturers). Never run this against a real database: it takes over user 1.
 *
 * Everything is written out below; nothing is random, so two runs give the same content. Dates are relative to the
 * day it runs, so the dashboard, calendar and "going out / coming back" always have something on them.
 *
 * The names of the business, its clients, venues and people are invented. The kit is real equipment from real
 * manufacturers, at plausible UK dry hire prices.
 *
 * Prints the IDs of the records the screenshots open, as JSON.
 */
$database = getenv('DB_DATABASE');
if (!preg_match('/screenshots/', (string) $database) and getenv('SCREENSHOTS_ANY_DATABASE') !== 'true') {
    fwrite(STDERR, "Refusing to seed '$database': the demo data goes in its own database, whose name contains 'screenshots' (see e2e/screenshots/README.md)\n");
    exit(1);
}
$db = new PDO(
    "mysql:host=" . getenv('DB_HOSTNAME') . ";port=" . (getenv('DB_PORT') ?: 3306) . ";dbname=" . $database . ";charset=utf8mb4",
    getenv('DB_USERNAME'),
    getenv('DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
require __DIR__ . '/../../src/common/libs/Auth/instanceActions.php';
date_default_timezone_set('Europe/London'); // The app's default TIMEZONE, which the config below keeps
$db->exec("SET time_zone = '" . date('P') . "'");

function insert(string $table, array $row): int
{
    global $db;
    $row = array_filter($row, fn($value) => $value !== null); // Left to the column's default
    $columns = implode(",", array_map(fn($column) => "`$column`", array_keys($row)));
    $db->prepare("INSERT INTO `$table` ($columns) VALUES (" . implode(",", array_fill(0, count($row), "?")) . ")")
        ->execute(array_map(fn($value) => is_bool($value) ? (int) $value : $value, array_values($row)));
    return (int) $db->lastInsertId();
}
function value(string $sql, array $params = [])
{
    global $db;
    $statement = $db->prepare($sql);
    $statement->execute($params);
    return $statement->fetchColumn();
}
/** A date and time $days days from today (negative for the past), as MySQL wants it */
function day(float $days, string $time = "09:00"): string
{
    return date("Y-m-d", strtotime(sprintf("%+d days", (int) floor($days)))) . " $time:00";
}
function dateOnly(int $days): string
{
    return date("Y-m-d", strtotime(sprintf("%+d days", $days)));
}
/** Pounds to pence */
function p(float $pounds): int
{
    return (int) round($pounds * 100);
}

if (value("SELECT COUNT(*) FROM instances") > 0) {
    fwrite(STDERR, "This database already has a business in it: the demo data needs a freshly migrated database\n");
    exit(1);
}

// ---------------------------------------------------------------------------------------------------------------
// Server settings: what the first-run setup form would ask for, plus this installation's own name and branding
// ---------------------------------------------------------------------------------------------------------------
$config = [
    "ROOTURL" => getenv('CONFIG_ROOTURL'),
    "AUTH_JWTKey" => str_repeat("screenshotsJwtKey", 4),
    "TELEMETRY_NANOID" => "screenshotsInstall001",
    // Telemetry is sent at most once a day: marking it sent just now keeps the screenshot run from sending any
    "TELEMETRY_LAST_SENT" => (string) time(),
    "PROJECT_NAME" => "AnthroRMS",
    "TIMEZONE" => "Europe/London",
    // Files are kept in a folder (the e2e tests' driver too), so the file features show without an S3 bucket
    "FILES_ENABLED" => "Enabled",
    "FILES_STORAGE_DRIVER" => "Local",
    "FILES_LOCAL_PATH" => getenv('SCREENSHOTS_FILES_PATH') ?: sys_get_temp_dir() . "/anthrorms-screenshots-files",
    // The version number would change the login page with every release
    "BRANDING_LOGIN_VERSION" => "Hide",
];
// The user's own branding images (e2e/screenshots/branding/), stored as if uploaded on the Branding page. Each token
// is made from the image's bytes, so it is the same on every run.
$brandingDir = __DIR__ . "/branding";
$uploads = [];
foreach (["icon.png", "logo-black-text.png", "logo-white-text.png"] as $file) {
    $bytes = file_get_contents("$brandingDir/$file");
    $token = md5($bytes);
    insert("brandingImages", [
        "brandingImages_token" => $token, "brandingImages_type" => "image/png", "brandingImages_size" => strlen($bytes),
        "brandingImages_name" => $file, "brandingImages_data" => base64_encode($bytes), "brandingImages_uploaded" => day(-200, "10:00"),
        "users_userid" => 1, "brandingImages_deleted" => 0,
    ]);
    $uploads[$file] = "/api/branding/image.php?i=$token";
}
$config += [
    "BRANDING_LOGIN_LOGO" => $uploads["logo-black-text.png"], // On a white box
    "BRANDING_ICON" => $uploads["icon.png"],
    "BRANDING_ICON_DARK" => $uploads["icon.png"], // Purple square, so it reads on dark menus too
    "BRANDING_FAVICON" => $uploads["icon.png"],
    "BRANDING_APP_ICON" => $uploads["icon.png"],
    "BRANDING_EMAIL_LOGO" => $uploads["logo-white-text.png"], // On a dark grey (#222222) header
    "BRANDING_LABEL_LOGO" => $uploads["logo-black-text.png"], // Printed on white labels
];
foreach ($config as $key => $value) $db->prepare("REPLACE INTO config (config_key, config_value) VALUES (?, ?)")->execute([$key, $value]);

// ---------------------------------------------------------------------------------------------------------------
// People. User 1 (the default super admin the Phinx seed makes) becomes the owner, who also runs the server.
// Everyone's password is "password!" (the default account's salts and hash).
// ---------------------------------------------------------------------------------------------------------------
$credentials = [
    "users_salty1" => "8smqAFD9", "users_password" => "fa5a51baef12914c7f2e0e1176a030bf086d26edae298c25d5f84c90bc72ecd7",
    "users_salty2" => "uOhfrOCW", "users_hash" => "sha256", "users_changepass" => 0, "users_suspended" => 0, "users_deleted" => 0,
    "users_emailVerified" => 1, "users_theme" => "light", "users_dark_mode" => 0,
];
const DOMAIN = "wrenfoldstagehire.co.uk";
$people = [
    // key => [first name, last name, username, days since they joined]
    "rachel" => ["Rachel", "Thornbury", "rthornbury", 900],
    "daniel" => ["Daniel", "Okafor", "dokafor", 700],
    "priya" => ["Priya", "Sharma", "psharma", 640],
    "tom" => ["Tom", "Hargreaves", "thargreaves", 420],
    "megan" => ["Megan", "Lloyd", "mlloyd", 380],
    "james" => ["James", "Whitfield", "jwhitfield", 300],
    "callum" => ["Callum", "Reid", "creid", 160],
    "sophie" => ["Sophie", "Bennett", "sbennett", 120],
    "aisha" => ["Aisha", "Patel", "apatel", 45],
];
$users = [];
foreach ($people as $key => [$first, $last, $username, $joined]) {
    $row = ["users_username" => $username, "users_name1" => $first, "users_name2" => $last,
        "users_email" => strtolower($first) . "@" . DOMAIN, "users_created" => day(-$joined, "10:30")] + $credentials;
    if ($key === "rachel") {
        $set = implode(",", array_map(fn($column) => "`$column` = ?", array_keys($row)));
        $db->prepare("UPDATE users SET $set WHERE users_userid = 1")->execute(array_values($row));
        $users[$key] = 1;
    } else $users[$key] = insert("users", $row);
}
// Freelancers use their own email addresses (example.com, so none is a real person's)
$db->prepare("UPDATE users SET users_email = ? WHERE users_userid = ?")->execute(["callum.reid@example.com", $users['callum']]);
$db->prepare("UPDATE users SET users_email = ? WHERE users_userid = ?")->execute(["sophie.bennett@example.com", $users['sophie']]);
$db->prepare("UPDATE users SET users_email = ? WHERE users_userid = ?")->execute(["aisha.patel@example.com", $users['aisha']]);
$db->prepare("UPDATE positions SET positions_displayName = 'Server administrator' WHERE positions_id = 1")->execute();

// ---------------------------------------------------------------------------------------------------------------
// The business, as api/instances/new.php creates one, with its details filled in
// ---------------------------------------------------------------------------------------------------------------
$instance = insert("instances", [
    "instances_name" => "Wrenfold Stage Hire Ltd",
    "instances_address" => "Unit 7, Canal Wharf Trading Estate\nBrindley Road\nLeeds\nLS12 4QT",
    "instances_phone" => "0113 496 0418", "instances_email" => "hire@" . DOMAIN, "instances_website" => "https://www." . DOMAIN,
    "instances_config_currency" => "GBP", "instances_storageLimit" => 0, "instances_storageEnabled" => 1, "instances_suspended" => 0,
    "instances_calendarConfig" => '{"showProjectStatus":true,"showSubProjects":true,"useCustomWeekNumbers":true,"defaultView":"dayGridMonth"}',
    "instances_config_paymentDueDays" => 30,
    "instances_termsAndPayment" => "Payment is due within 30 days of the end of the hire. Please pay by bank transfer to Wrenfold Stage Hire Ltd, sort code 40-11-62, account 31926819, quoting the invoice number.",
    "instances_quoteTerms" => "This quote is valid for 30 days. Equipment is hired subject to our standard terms of hire, available on request. Delivery and collection within 25 miles of Leeds are included.",
    "instances_dashboardNotice" => "Christmas shutdown: the warehouse closes at 4pm on 23 December and reopens on 2 January. Please book returns in good time.",
]);
$addresses = [
    "warehouse" => insert("instancesAddresses", ["instances_id" => $instance, "instancesAddresses_name" => "Leeds warehouse",
        "instancesAddresses_address" => "Unit 7, Canal Wharf Trading Estate\nBrindley Road\nLeeds\nLS12 4QT", "instancesAddresses_phone" => "0113 496 0418", "instancesAddresses_email" => "warehouse@" . DOMAIN]),
    "york" => insert("instancesAddresses", ["instances_id" => $instance, "instancesAddresses_name" => "York collection point",
        "instancesAddresses_address" => "2 Foss Bank Yard\nYork\nYO31 7XH", "instancesAddresses_phone" => "01904 496 0127", "instancesAddresses_email" => null]),
];

$all = array_keys($instanceActions);
$only = fn(array $prefixes, array $except = []) => array_values(array_filter($all, function ($action) use ($prefixes, $except) {
    foreach ($except as $prefix) if (str_starts_with($action, $prefix)) return false;
    foreach ($prefixes as $prefix) if (str_starts_with($action, $prefix)) return true;
    return false;
}));
$roles = [
    "director" => ["Director", 1, $all],
    "hireManager" => ["Hire Manager", 2, $only(["PROJECTS:", "ASSETS:", "CLIENTS:", "LOCATIONS:", "MAINTENANCE_JOBS:", "FINANCE:PAYMENTS_LEDGER:VIEW", "REPORTS:VIEW", "TRAINING:VIEW", "BUSINESS:USERS:VIEW", "BUSINESS:BUSINESS_STATS:VIEW", "FILES:"], ["PROJECTS:DELETE", "PROJECTS:PROJECT_STATUSES:DELETE", "PROJECTS:PROJECT_TYPES:DELETE", "ASSETS:DELETE"])],
    "warehouse" => ["Warehouse Manager", 3, $only(["ASSETS:", "MAINTENANCE_JOBS:", "LOCATIONS:", "PROJECTS:VIEW", "PROJECTS:PROJECT_ASSETS:", "PROJECTS:PROJECT_CREW:VIEW", "TRAINING:VIEW", "TRAINING:EDIT:CERTIFY_USER", "BUSINESS:USERS:VIEW"], ["ASSETS:DELETE"])],
    "accounts" => ["Accounts", 4, $only(["FINANCE:", "REPORTS:VIEW", "PROJECTS:VIEW", "PROJECTS:PROJECT_PAYMENTS:", "PROJECTS:EDIT:PAYMENT_COLLECTION", "PROJECTS:EDIT:INVOICE_NOTES", "CLIENTS:", "BUSINESS:BUSINESS_STATS:VIEW"])],
    "technician" => ["Technician", 5, ["PROJECTS:VIEW", "PROJECTS:PROJECT_CREW:VIEW", "PROJECTS:PROJECT_CREW:VIEW:VIEW_AND_APPLY_FOR_CREW_ROLES", "PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS", "PROJECTS:PROJECT_NOTES:CREATE:NOTES", "ASSETS:ASSET_BARCODES:VIEW", "ASSETS:ASSET_BARCODES:VIEW:SCAN_IN_APP", "ASSETS:ASSET_FILE_ATTACHMENTS:VIEW", "ASSETS:ASSET_TYPE_FILE_ATTACHMENTS:VIEW", "MAINTENANCE_JOBS:VIEW", "MAINTENANCE_JOBS:EDIT:ADD_MESSAGE_TO_JOB", "MAINTENANCE_JOBS:EDIT:STATUS", "LOCATIONS:VIEW", "TRAINING:VIEW"]],
    "freelance" => ["Freelance Crew", 6, ["PROJECTS:PROJECT_CREW:VIEW:VIEW_AND_APPLY_FOR_CREW_ROLES", "TRAINING:VIEW"]],
];
$positions = [];
foreach ($roles as $key => [$name, $rank, $actions]) {
    $positions[$key] = insert("instancePositions", ["instances_id" => $instance, "instancePositions_displayName" => $name, "instancePositions_rank" => $rank, "instancePositions_actions" => implode(",", $actions)]);
}
$memberships = [
    "rachel" => ["director", "Director"], "daniel" => ["hireManager", "Hire Manager"], "priya" => ["warehouse", "Warehouse Manager"],
    "tom" => ["technician", "Lighting Technician"], "megan" => ["technician", "Sound Engineer"], "james" => ["accounts", "Accounts"],
    "callum" => ["freelance", "Freelance LX"], "sophie" => ["freelance", "Freelance Sound No. 1"], "aisha" => ["freelance", "Freelance AV"],
];
foreach ($memberships as $person => [$role, $label]) {
    insert("userInstances", ["users_userid" => $users[$person], "instancePositions_id" => $positions[$role], "userInstances_label" => $label]);
}
$db->prepare("UPDATE users SET users_selectedInstanceIDLast = ?")->execute([$instance]);
insert("signupCodes", ["signupCodes_name" => "wrenfold-crew-2026", "instances_id" => $instance, "signupCodes_valid" => 1,
    "signupCodes_notes" => "For freelancers joining the crew list", "signupCodes_role" => "Freelance Crew", "instancePositions_id" => $positions['freelance']]);

// Project types (new.php makes one, "Full Project"), statuses and asset statuses as new.php makes them
$projectTypes = [
    "full" => insert("projectsTypes", ["instances_id" => $instance, "projectsTypes_name" => "Full Production"]),
    "dry" => insert("projectsTypes", ["instances_id" => $instance, "projectsTypes_name" => "Dry Hire", "projectsTypes_config_crew" => 0]),
    "internal" => insert("projectsTypes", ["instances_id" => $instance, "projectsTypes_name" => "Internal", "projectsTypes_config_finance" => 0, "projectsTypes_config_client" => 0, "projectsTypes_config_venue" => 0]),
];
$statuses = [];
foreach ([
    ["Added to RMS", "Default", "#000000", "#F5F5F5", false, "LEAD"],
    ["Targeted", "Being targeted as a lead", "#000000", "#F5F5F5", false, "LEAD"],
    ["Quote Sent", "Waiting for client confirmation", "#000000", "#ffdd99", false, "OPPORTUNITY"],
    ["Confirmed", "Booked in with client", "#ffffff", "#66ff66", false, "WON"],
    ["Prep", "Being prepared for dispatch", "#000000", "#ffdd99", false, "WON"],
    ["Dispatched", "Sent to client", "#ffffff", "#66ff66", false, "WON"],
    ["Returned", "Waiting to be checked in ", "#000000", "#ffdd99", false, "WON"],
    ["Closed", "Pending move to Archive", "#000000", "#F5F5F5", false, "WON"],
    ["Cancelled", "Project Cancelled", "#000000", "#F5F5F5", true, "CANCELLED"],
    ["Lead Lost", "Project Cancelled", "#000000", "#F5F5F5", true, "LOST"],
] as $rank => [$name, $description, $foreground, $background, $released, $stage]) {
    $statuses[$name] = insert("projectsStatuses", ["instances_id" => $instance, "projectsStatuses_name" => $name, "projectsStatuses_description" => $description,
        "projectsStatuses_foregroundColour" => $foreground, "projectsStatuses_backgroundColour" => $background, "projectsStatuses_rank" => $rank,
        "projectsStatuses_assetsReleased" => $released, "projectsStatuses_pipelineStage" => $stage]);
}

// ---------------------------------------------------------------------------------------------------------------
// Warehouse locations, clients and their venues
// ---------------------------------------------------------------------------------------------------------------
$location = function (string $name, ?int $client = null, ?string $address = null, ?int $subOf = null, ?string $notes = null) use ($instance) {
    return insert("locations", ["locations_name" => $name, "clients_id" => $client, "instances_id" => $instance, "locations_address" => $address, "locations_subOf" => $subOf, "locations_notes" => $notes]);
};
$warehouse = $location("Leeds warehouse", null, "Unit 7, Canal Wharf Trading Estate, Brindley Road, Leeds LS12 4QT", null, "Loading bay door 3. Forklift available weekdays 8am to 5pm.");
$stores = [
    "lighting" => $location("Bay A: Lighting", null, null, $warehouse),
    "sound" => $location("Bay B: Sound", null, null, $warehouse),
    "video" => $location("Bay C: Video and comms", null, null, $warehouse),
    "staging" => $location("Yard: Staging and truss", null, null, $warehouse),
    "power" => $location("Bay D: Power and cable", null, null, $warehouse),
    "workshop" => $location("Workshop", null, null, $warehouse, "Repairs and PAT testing"),
];
$db->prepare("INSERT INTO locationsBarcodes (locations_id, locationsBarcodes_value, locationsBarcodes_type, locationsBarcodes_notes, locationsBarcodes_added, users_userid) VALUES (?, ?, 'CODE_128', ?, ?, ?)")
    ->execute([$stores['workshop'], "LOC-WORKSHOP", "Above the workshop door", day(-300), $users['priya']]);

$clientList = [
    // key => [name, email, phone, website, address, notes]
    "millbrook" => ["Millbrook Players", "productions@millbrookplayers.org.uk", "0113 496 0731", "https://www.millbrookplayers.org.uk", "c/o 14 Orchard Lane, Millbrook, Leeds LS16 9DW", "Amateur dramatic society. Two shows a year, always in the village hall."],
    "staldric" => ["St Aldric's Academy", "facilities@staldrics.sch.uk", "0113 496 0352", null, "Moor Road, Headingley, Leeds LS6 4BP", "School purchase orders needed before delivery."],
    "harbourside" => ["Harbourside Arts Centre", "technical@harboursidearts.org.uk", "01904 496 0884", "https://www.harboursidearts.org.uk", "Wharf Street, York YO1 9QA", "Two spaces: Main House (420 seats) and the Studio (90 seats). Get-in via the dock on Skeldergate."],
    "pennine" => ["Pennine Events Ltd", "ops@pennine-events.co.uk", "0161 496 0215", "https://www.pennine-events.co.uk", "3rd Floor, 22 Dale Street, Manchester M1 1EZ", null],
    "calder" => ["Calder Valley Folk Festival", "production@caldervalleyfolk.org.uk", "01422 496 0640", "https://www.caldervalleyfolk.org.uk", "The Old Mill Office, Mytholmroyd, Hebden Bridge HX7 5JS", "Three-day festival in July. Site access from Burnley Road only."],
    "northernlight" => ["Northern Light Opera Company", "stagemanager@northernlightopera.org.uk", "0113 496 0947", null, "17 Clarendon Road, Leeds LS2 9NG", null],
    "greystone" => ["Greystone Conference Centre", "events@greystonecc.co.uk", "01937 496 0170", "https://www.greystonecc.co.uk", "Greystone Park, Wetherby LS22 7RT", "Venue's own house PA is limited. Loading via service road behind the ballroom."],
    "ashworth" => ["Ashworth & Pike LLP", "office.manager@ashworthpike.co.uk", "0113 496 0569", null, "Park Row House, 9 Park Row, Leeds LS1 5HD", "Corporate client: invoices to accounts payable with PO number."],
    "riverside" => ["Riverside Methodist Church", "admin@riversidemethodist.org.uk", "0113 496 0083", null, "Kirkstall Road, Leeds LS4 2QB", null],
    "thornfield" => ["Thornfield University Students' Union", "events@thornfieldsu.ac.uk", "0113 496 0698", "https://www.thornfieldsu.ac.uk", "Union Building, Thornfield University, Leeds LS2 3AF", "Sabbatical officers change every July."],
    "brightwater" => ["Brightwater Weddings", "hello@brightwaterweddings.co.uk", "07700 900461", "https://www.brightwaterweddings.co.uk", "The Coach House, Bramham, Wetherby LS23 6LR", "Wedding planner. Usually wants uplighting and a small PA."],
    "kirkgate" => ["Kirkgate Comedy Club", "bookings@kirkgatecomedy.co.uk", "0113 496 0925", null, "41 Kirkgate, Leeds LS2 7DJ", null],
    "oakhurst" => ["Oakhurst Primary School PTA", "pta@oakhurstprimary.org.uk", "07700 900218", null, "Oakhurst Avenue, Horsforth, Leeds LS18 4HN", null],
    "meridian" => ["Meridian Productions Ltd", "production@meridianproductions.tv", "0161 496 0402", "https://www.meridianproductions.tv", "Studio 4, Media Village, Salford M50 2EQ", "TV production company. Payment on 45-day terms agreed by Rachel."],
    "sablerock" => ["Sable Rock Music Ltd", "tour@sablerockmusic.com", "07700 900784", null, "PO Box 3312, Sheffield S1 9DX", "Band management. Tour manager: contact through the office."],
    "dalesway" => ["Dalesway Freight", "bookings@daleswayfreight.co.uk", "01274 496 0350", null, "Unit 2, Euroway Estate, Bradford BD4 6SE", "Haulage we use for long-distance deliveries."],
];
$clients = [];
foreach ($clientList as $key => [$name, $email, $phone, $website, $address, $notes]) {
    $clients[$key] = insert("clients", ["clients_name" => $name, "instances_id" => $instance, "clients_email" => $email, "clients_phone" => $phone,
        "clients_website" => $website, "clients_address" => $address, "clients_notes" => $notes, "clients_isCarrier" => $key === "dalesway" ? 1 : 0]);
}
insert("clientsBrands", ["clients_id" => $clients['pennine'], "instances_id" => $instance, "clientsBrands_name" => "Northern Business Awards", "clientsBrands_notes" => "Pennine's awards brand"]);
insert("clientsBrands", ["clients_id" => $clients['meridian'], "instances_id" => $instance, "clientsBrands_name" => "Kitchen Table", "clientsBrands_notes" => "Cookery format in development"]);

$venues = [];
$venues['harbourside'] = $location("Harbourside Arts Centre", $clients['harbourside'], "Wharf Street, York YO1 9QA");
$venues['harbourMain'] = $location("Main House", $clients['harbourside'], null, $venues['harbourside'], "Grid at 11m. 32A three-phase stage left.");
$venues['harbourStudio'] = $location("The Studio", $clients['harbourside'], null, $venues['harbourside']);
$venues['millbrookHall'] = $location("Millbrook Village Hall", $clients['millbrook'], "Church Street, Millbrook, Leeds LS16 9DE", null, "No lift. Stage is 4.8m wide.");
$venues['staldricHall'] = $location("St Aldric's Academy Main Hall", $clients['staldric'], "Moor Road, Headingley, Leeds LS6 4BP");
$venues['greystone'] = $location("Greystone Conference Centre", $clients['greystone'], "Greystone Park, Wetherby LS22 7RT");
$venues['greystoneBallroom'] = $location("Ballroom", $clients['greystone'], null, $venues['greystone'], "Seats 350 for dinner. Rigging points rated 250kg.");
$venues['su'] = $location("The Union Hall", $clients['thornfield'], "Union Building, Thornfield University, Leeds LS2 3AF");
$venues['festival'] = $location("Calder Valley Festival Site", $clients['calder'], "Sutcliffe's Field, Burnley Road, Mytholmroyd HX7 5JZ", null, "Generator power only. Tracking down to the main stage.");
$venues['kirkgate'] = $location("Kirkgate Comedy Club", $clients['kirkgate'], "41 Kirkgate, Leeds LS2 7DJ");
$venues['riverside'] = $location("Riverside Methodist Church", $clients['riverside'], "Kirkstall Road, Leeds LS4 2QB");
$venues['grandHall'] = $location("Leeds Civic Assembly Rooms", null, "Portland Way, Leeds LS1 3HP", null, "Ask for the duty manager at stage door.");
$venues['hartley'] = $location("Bramham Lodge Barn", $clients['brightwater'], "Bramham Lodge, Wetherby LS23 6NA");
$venues['salford'] = $location("Media Village Studio 4", $clients['meridian'], "Media Village, Salford M50 2EQ");

// ---------------------------------------------------------------------------------------------------------------
// Kit: asset types (all the business's own, in the shared categories) and the assets of each type
// ---------------------------------------------------------------------------------------------------------------
$manufacturers = [];
function manufacturer(string $name): int
{
    global $db, $instance, $manufacturers;
    if (isset($manufacturers[$name])) return $manufacturers[$name];
    $id = value("SELECT manufacturers_id FROM manufacturers WHERE TRIM(manufacturers_name) = ? AND instances_id IS NULL ORDER BY manufacturers_id LIMIT 1", [$name]);
    if ($id === false) $id = insert("manufacturers", ["manufacturers_name" => $name, "instances_id" => $instance, "manufacturers_notes" => null]);
    return $manufacturers[$name] = (int) $id;
}
// The shared categories (AssetCategorySeeder)
const CAT = ["conventionals" => 1, "moving" => 2, "led" => 3, "lxAccessories" => 5, "desks" => 7, "amps" => 8, "mics" => 9, "soundAccessories" => 10,
    "speakers" => 11, "cables" => 12, "rigging" => 14, "dimmers" => 15, "computers" => 16, "drapes" => 17, "videoAccessories" => 19, "lxControl" => 22,
    "cases" => 23, "access" => 24, "displays" => 25, "radios" => 27, "power" => 29, "commsSystems" => 30, "cameras" => 31, "visionMixers" => 21];
// key => [manufacturer, model, category, day rate £, week rate £ (null: three days' hire), value £, mass kg, number of assets, store,
//         units (for bulk/unserialised stock: one asset holding this many), definable field names, description]
$kit = [
    "s4_26" => ["ETC", "Source Four 750 Profile 26°", "conventionals", 8, null, 640, 7.9, 12, "lighting", null, [], "750W ellipsoidal profile with 26° lens tube. Supplied with hook clamp, safety bond and colour frame."],
    "s4_36" => ["ETC", "Source Four 750 Profile 36°", "conventionals", 8, null, 640, 7.9, 8, "lighting", null, [], "750W ellipsoidal profile with 36° lens tube."],
    "s4jr" => ["ETC", "Source Four Junior Zoom 25-50°", "conventionals", 6, null, 420, 5.4, 6, "lighting", null, [], "575W zoom profile."],
    "rama" => ["Selecon", "Rama 1.2kW Fresnel", "conventionals", 7, null, 520, 6.8, 8, "lighting", null, [], "With four-leaf barn doors."],
    "cantata" => ["Strand", "Cantata PC 1.2kW", "conventionals", 6, null, 380, 7.2, 6, "lighting", null, [], null],
    "par64" => ["Showtec", "Parcan 64 Long Nose (black)", "conventionals", 3, null, 45, 2.4, 1, "lighting", 24, [], "Bulk stock. CP62 lamps fitted."],
    "colorado" => ["Chauvet", "COLORado 1-Quad Zoom", "led", 15, null, 1150, 6.6, 20, "lighting", null, [], "RGBW zoom wash, 7x15W."],
    "colorsource" => ["ETC", "ColorSource PAR", "led", 12, null, 780, 3.5, 12, "lighting", null, [], "Five-colour LED PAR with diffuser."],
    "rogue" => ["Chauvet", "Rogue R2 Wash", "moving", 45, 135, 3400, 12.0, 6, "lighting", null, ["Serial number"], "19x15W RGBW moving head wash."],
    "aura" => ["Martin", "MAC Aura XB", "moving", 55, 165, 4600, 13.0, 6, "lighting", null, ["Serial number"], null],
    "t1" => ["Robe", "Robin T1 Profile", "moving", 85, 255, 9800, 33.5, 4, "lighting", null, ["Serial number"], "Theatre-quiet LED profile with framing shutters."],
    "diablo" => ["Ayrton", "Diablo", "moving", 70, 210, 7200, 23.0, 4, "lighting", null, ["Serial number"], "Compact LED profile."],
    "ionxe" => ["ETC", "Ion Xe 20", "lxControl", 95, 285, 9500, 18.0, 1, "lighting", null, ["Serial number"], "With two monitors and a 20-fader wing."],
    "flx" => ["Zero88", "FLX S48", "lxControl", 40, 120, 2300, 9.5, 2, "lighting", null, ["Serial number"], null],
    "quartz" => ["Avolites", "Quartz", "lxControl", 75, 225, 5900, 12.0, 1, "lighting", null, ["Serial number"], null],
    "betapack" => ["Zero88", "Betapack 3", "dimmers", 15, null, 650, 7.0, 4, "lighting", null, [], "6 x 10A channels, 32A single-phase input."],
    "mvs" => ["Le Maitre", "MVS Hazer", "lxAccessories", 45, null, 1500, 18.0, 2, "lighting", null, [], "Fluid charged per use."],
    "unique" => ["Look Solutions", "Unique 2.1 Hazer", "lxAccessories", 45, null, 1650, 15.0, 2, "lighting", null, [], null],
    "sq5" => ["Allen & Heath", "SQ-5 Digital Mixer", "desks", 120, 360, 4200, 14.0, 2, "sound", null, ["Serial number"], "48 channels, with a DX168 stage box."],
    "qu16" => ["Allen & Heath", "Qu-16", "desks", 60, 180, 1800, 13.0, 2, "sound", null, ["Serial number"], null],
    "cl5" => ["Yamaha", "CL5", "desks", 250, 750, 21000, 36.0, 1, "sound", null, ["Serial number"], "With two Rio3224-D2 stage racks."],
    "m32" => ["Midas", "M32 Live", "desks", 95, 285, 3800, 21.0, 2, "sound", null, ["Serial number"], null],
    "e8" => ["d&b audiotechnik", "E8 Loudspeaker", "speakers", 30, null, 2100, 19.0, 8, "sound", null, [], "2-way passive, pairs with the D6 amplifier."],
    "b6" => ["d&b audiotechnik", "B6-SUB", "speakers", 40, null, 3200, 49.0, 4, "sound", null, [], null],
    "d6" => ["d&b audiotechnik", "D6 Amplifier", "amps", 60, null, 3900, 10.0, 4, "sound", null, ["Serial number"], "Two channels. Load E8 or B6 setups."],
    "dxr12" => ["Yamaha", "DXR12 Active Speaker", "speakers", 25, null, 690, 19.3, 8, "sound", null, [], "1100W active 12-inch."],
    "sm58" => ["Shure", "SM58 Vocal Microphone", "mics", 5, null, 99, 0.3, 1, "sound", 24, [], "Bulk stock, with clip and bag."],
    "sm57" => ["Shure", "SM57 Instrument Microphone", "mics", 5, null, 99, 0.3, 1, "sound", 16, [], "Bulk stock."],
    "beta91" => ["Shure", "Beta 91A Boundary Microphone", "mics", 10, null, 240, 0.5, 6, "sound", null, [], null],
    "e904" => ["Sennheiser", "e904 Drum Microphone", "mics", 8, null, 140, 0.2, 6, "sound", null, [], "With MZH 908 B clip."],
    "ulxd" => ["Shure", "ULX-D Wireless Handheld (SM58)", "mics", 35, 105, 1450, 1.6, 8, "sound", null, ["Serial number", "Frequency"], "Channel 38 licensed. With rack receiver."],
    "ew100" => ["Sennheiser", "ew 100 G4 Bodypack", "mics", 25, 75, 620, 0.4, 12, "sound", null, ["Serial number", "Frequency"], null],
    "dpa" => ["DPA", "4066 Headset Microphone", "mics", 20, 60, 520, 0.1, 12, "sound", null, [], "Beige. Fitted for Sennheiser bodypacks."],
    "prodi" => ["Radial Engineering", "ProDI Passive DI Box", "soundAccessories", 4, null, 95, 1.0, 1, "sound", 12, [], "Bulk stock."],
    "cs702" => ["Clear-Com", "CS-702 Master Station", "commsSystems", 45, 135, 1900, 5.0, 1, "video", null, ["Serial number"], null],
    "rs701" => ["Clear-Com", "RS-701 Beltpack", "commsSystems", 8, null, 340, 0.6, 8, "video", null, [], null],
    "cc300" => ["Clear-Com", "CC-300 Single-Ear Headset", "commsSystems", 4, null, 180, 0.3, 1, "video", 10, [], "Bulk stock."],
    "dp1400" => ["Motorola", "DP1400 Two-Way Radio", "radios", 6, 18, 320, 0.4, 12, "video", null, ["Serial number"], "With earpiece and spare battery."],
    "rz120" => ["Panasonic", "PT-RZ120 Laser Projector", "displays", 150, 450, 8900, 22.5, 2, "video", null, ["Serial number"], "12,000 lumens, WUXGA. Standard zoom lens."],
    "qm55" => ["Samsung", "QM55R 55\" Display", "displays", 60, 180, 1400, 22.0, 6, "video", null, [], "With floor stand."],
    "atem" => ["BlackMagic", "ATEM Mini Pro", "visionMixers", 35, null, 290, 1.0, 2, "video", null, [], null],
    "z190" => ["Sony", "PXW-Z190 Camcorder", "cameras", 120, 360, 3500, 2.2, 2, "video", null, ["Serial number"], "With tripod and two batteries."],
    "fastfold" => ["Da-Lite", "Fast-Fold 10ft 16:9 Screen", "displays", 45, null, 1250, 28.0, 2, "video", null, [], "Front and rear projection surfaces."],
    "macbook" => ["Apple", "MacBook Pro 14\" (QLab)", "computers", 45, 135, 2100, 1.6, 2, "video", null, ["Serial number"], "QLab 5 licence installed."],
    "h30v" => ["Prolyte", "H30V Truss 2m", "rigging", 12, null, 420, 10.5, 1, "staging", 20, [], "Bulk stock."],
    "f34" => ["Global Truss", "F34 Truss 3m", "rigging", 15, null, 390, 14.0, 12, "staging", null, [], null],
    "lodestar" => ["Columbus McKinnon", "Lodestar 1 Tonne Chain Hoist", "rigging", 60, 180, 3200, 52.0, 4, "staging", null, ["Serial number", "LOLER due"], "D8+ with 20m chain."],
    "trigger" => ["Doughty", "Trigger Clamp", "rigging", 0.5, null, 14, 0.5, 1, "staging", 100, [], "Bulk stock."],
    "bond" => ["Doughty", "Safety Bond 600mm", "rigging", 0.25, null, 6, 0.2, 1, "staging", 100, [], "Bulk stock."],
    "serge" => ["Gerriets", "Black Wool Serge Drape 6m x 3m", "drapes", 15, null, 380, 9.0, 10, "staging", null, [], "Flame-retardant, with tie lines."],
    "litedeck" => ["Litedeck", "Staging Deck 2m x 1m", "rigging", 18, null, 450, 32.0, 1, "staging", 24, [], "Bulk stock. Legs at 200, 400 and 600mm."],
    "psl63" => ["PSL", "63A Three-Phase Distro", "power", 45, null, 1800, 28.0, 3, "power", null, ["PAT due"], "Outputs: 3 x 32A single-phase, 6 x 16A."],
    "16a25" => ["Pro-Elec", "16A Extension 25m", "power", 3, null, 70, 4.5, 1, "power", 40, [], "Bulk stock."],
    "13a10" => ["Pro-Elec", "13A Extension 10m", "power", 2, null, 18, 1.4, 1, "power", 30, [], "Bulk stock."],
    "dmx10" => ["Van Damme", "5-Pin DMX Cable 10m", "cables", 1.5, null, 28, 0.8, 1, "power", 40, [], "Bulk stock."],
    "xlr10" => ["Van Damme", "XLR Microphone Cable 10m", "cables", 1.5, null, 24, 0.7, 1, "power", 60, [], "Bulk stock."],
    "peli" => ["Pelican", "1650 Protector Case", "cases", 5, null, 360, 15.0, 6, "workshop", null, [], null],
    "zarges" => ["Zarges", "Skymaster 3 x 8 Ladder", "access", 15, null, 640, 24.0, 2, "staging", null, ["Last inspected"], null],
    "genie" => ["Genie", "AWP-30S Personnel Lift", "access", 85, 255, 9800, 380.0, 1, "staging", null, ["Serial number", "LOLER due"], "9m working height. IPAF operators only."],
];
$assetTypes = [];
$assets = []; // type key => list of [id, units]
$tag = 0;
foreach ($kit as $key => [$make, $model, $category, $dayRate, $weekRate, $value, $mass, $count, $store, $units, $fields, $description]) {
    $assetTypes[$key] = insert("assetTypes", [
        "assetTypes_name" => $model, "assetCategories_id" => CAT[$category], "manufacturers_id" => manufacturer($make), "instances_id" => $instance,
        "assetTypes_description" => $description, "assetTypes_productLink" => null,
        "assetTypes_definableFields" => implode(",", array_pad($fields, 10, "")), "assetTypes_mass" => $mass,
        "assetTypes_inserted" => day(-850 + $tag, "11:00"), "assetTypes_dayRate" => p($dayRate), "assetTypes_weekRate" => p($weekRate ?? $dayRate * 3), "assetTypes_value" => p($value),
    ]);
    for ($n = 1; $n <= $count; $n++) {
        $tag++;
        $assetTag = sprintf("A-%04d", $tag);
        $definable = [];
        foreach ($fields as $i => $field) {
            $definable["asset_definableFields_" . ($i + 1)] = match ($field) {
                "Serial number" => strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $make), 0, 3)) . "-" . (17300 + $tag * 7),
                "Frequency" => sprintf("%.3f MHz", 606.000 + $n * 0.425),
                "LOLER due", "PAT due", "Last inspected" => date("M Y", strtotime(sprintf("%+d months", ($n * 2) % 7 + 1))),
                default => null,
            };
        }
        $assetId = insert("assets", [
            "assets_tag" => $assetTag, "assetTypes_id" => $assetTypes[$key], "instances_id" => $instance,
            "assets_inserted" => day(-850 + $tag, "11:30"), "assets_storageLocation" => $stores[$store],
            "assets_unserialized" => $units ? 1 : 0, "assets_quantity" => $units ?? 1,
            "assets_purchaseDate" => dateOnly(-850 + $tag), "assets_purchaseCost" => p($value * ($units ?? 1) * 0.85),
            "assets_notes" => null,
        ] + $definable);
        // As newAssetFromType.php does: every asset gets a QR code of its tag
        insert("assetsBarcodes", ["assets_id" => $assetId, "assetsBarcodes_value" => $assetTag, "assetsBarcodes_type" => "QR_CODE", "assetsBarcodes_added" => day(-850 + $tag, "11:30"), "users_userid" => $users['priya']]);
        if ($units) insert("assetsPurchaseBatches", ["assets_id" => $assetId, "assetsPurchaseBatches_quantity" => $units, "assetsPurchaseBatches_date" => dateOnly(-850 + $tag),
            "assetsPurchaseBatches_unitCost" => p($value * 0.85), "assetsPurchaseBatches_note" => "Opening stock", "users_userid" => $users['priya'], "assetsPurchaseBatches_added" => day(-850 + $tag)]);
        $assets[$key][] = ["id" => $assetId, "units" => $units ?? 1, "tag" => $assetTag];
    }
}
// The older moving lights also carry the manufacturer's own barcode
foreach ($assets['aura'] as $i => $asset) {
    insert("assetsBarcodes", ["assets_id" => $asset['id'], "assetsBarcodes_value" => "5060" . (488120 + $i * 13), "assetsBarcodes_type" => "EAN_13", "assetsBarcodes_notes" => "Manufacturer's label", "assetsBarcodes_added" => day(-400), "users_userid" => $users['priya']]);
}
$db->prepare("UPDATE assets SET assets_notes = ? WHERE assets_id = ?")->execute(["Pan motor replaced under warranty. Slightly louder than the others in fan mode.", $assets['t1'][2]['id']]);
$db->prepare("UPDATE assets SET assets_notes = ? WHERE assets_id = ?")->execute(["Ex-demo unit, small scuff on the left side panel.", $assets['qm55'][5]['id']]);
// A desk hired out at a lower rate because it is the older of the two
$db->prepare("UPDATE assets SET assets_dayRate = ?, assets_weekRate = ?, assets_notes = ? WHERE assets_id = ?")->execute([p(45), p(135), "Older unit: hired at a reduced rate.", $assets['m32'][1]['id']]);

// Groups of assets that go out together
$groups = [
    "Theatre rig A" => ["Standard theatre package: profiles, fresnels, dimming and the Ion.", ["s4_26" => 8, "rama" => 6, "betapack" => 3, "ionxe" => 1]],
    "Festival PA" => ["d&b E-series system for outdoor stages up to 1,500 people.", ["e8" => 8, "b6" => 4, "d6" => 4, "sq5" => 1]],
    "Radio mic kit" => ["Twelve channels of radio with headsets, ready to go in one case.", ["ew100" => 12, "dpa" => 12]],
];
foreach ($groups as $name => [$description, $members]) {
    $group = insert("assetGroups", ["assetGroups_name" => $name, "assetGroups_description" => $description, "instances_id" => $instance, "users_userid" => null]);
    foreach ($members as $type => $count) {
        foreach (array_slice($assets[$type], 0, $count) as $asset) $db->prepare("UPDATE assets SET assets_assetGroups = ? WHERE assets_id = ?")->execute([(string) $group, $asset['id']]);
    }
}
insert("assetGroups", ["assetGroups_name" => "Rachel's watch list", "assetGroups_description" => "Kit to replace next year", "instances_id" => $instance, "users_userid" => $users['rachel']]);

// Asset statuses, as new.php makes them, with what they do to where the kit is
$assignmentStatuses = [];
foreach (["Pending pick", "Picked", "Prepping", "Tested", "Packed", "Dispatched", "Awaiting Check-in", "Case opened", "Unpacked", "Tested", "Stored"] as $order => $name) {
    $effect = match ($name) { "Dispatched" => "LEAVES_WAREHOUSE", "Stored" => "RETURNS_TO_WAREHOUSE", default => null };
    $id = insert("assetsAssignmentsStatus", ["instances_id" => $instance, "assetsAssignmentsStatus_name" => $name, "assetsAssignmentsStatus_order" => $order, "assetsAssignmentsStatus_effect" => $effect]);
    $assignmentStatuses[$name] ??= $id; // The first "Tested"
}

// ---------------------------------------------------------------------------------------------------------------
// Projects. Days are relative to today; [deliver start, use start, use end, deliver end]
// ---------------------------------------------------------------------------------------------------------------
$projects = [];
$bookings = []; // asset id => list of [start, end, units]
function project(string $key, array $p): int
{
    global $instance, $users, $statuses, $projectTypes, $clients, $venues, $projects, $addresses;
    [$deliverStart, $useStart, $useEnd, $deliverEnd] = $p['days'];
    $row = [
        "projects_name" => $p['name'], "instances_id" => $instance, "projects_manager" => $users[$p['manager'] ?? 'daniel'],
        "projects_description" => $p['description'] ?? null, "projects_created" => day($p['created'] ?? min(-1, $deliverStart - 30), "14:20"),
        "clients_id" => isset($p['client']) ? $clients[$p['client']] : null, "projectsStatuses_id" => $statuses[$p['status']],
        "projectsTypes_id" => $projectTypes[$p['type'] ?? 'full'], "locations_id" => isset($p['venue']) ? $venues[$p['venue']] : null,
        "projects_dates_deliver_start" => day($deliverStart, $p['outTime'] ?? "09:00"), "projects_dates_use_start" => day($useStart, "18:00"),
        "projects_dates_use_end" => day($useEnd, "22:30"), "projects_dates_deliver_end" => day($deliverEnd, $p['backTime'] ?? "12:00"),
        "projects_parent_project_id" => isset($p['parent']) ? $projects[$p['parent']] : null,
        "projects_invoiceNotes" => $p['invoiceNotes'] ?? null, "projects_deliveryNotes" => $p['deliveryNotes'] ?? null,
        "projects_defaultDiscount" => $p['discount'] ?? 0,
        "projects_dates_finances_days" => $p['financeDays'] ?? null, "projects_dates_finances_weeks" => $p['financeWeeks'] ?? null,
        "projects_invoiceIssueDate" => isset($p['invoiced']) ? dateOnly($p['invoiced']) : null,
        "projects_invoiceDueDate" => isset($p['invoiced']) ? dateOnly($p['invoiced'] + ($p['terms'] ?? 30)) : null,
        "projects_invoiceTermsDays" => isset($p['invoiced']) ? ($p['terms'] ?? 30) : null,
        "instancesAddresses_id" => isset($p['address']) ? $addresses[$p['address']] : null,
        "projects_archived" => $p['archived'] ?? 0,
    ];
    return $projects[$key] = insert("projects", $row);
}
/** Books $count units of a type onto a project: whole assets for serialised kit, units of the bulk asset otherwise */
function book(string $projectKey, array $p, string $type, int $count, ?string $status, array $extra = []): array
{
    global $assets, $bookings, $projects, $assignmentStatuses;
    [$start, , , $end] = $p['days'];
    $made = [];
    foreach ($assets[$type] as $asset) {
        if ($count < 1) break;
        $used = 0;
        foreach ($bookings[$asset['id']] ?? [] as [$from, $to, $units]) if ($from <= $end and $to >= $start) $used += $units;
        $free = $asset['units'] - $used;
        if ($free < 1) continue;
        $units = min($free, $count);
        $count -= $units;
        $bookings[$asset['id']][] = [$start, $end, $units];
        $made[] = insert("assetsAssignments", [
            "assets_id" => $asset['id'], "projects_id" => $projects[$projectKey], "assetsAssignments_quantity" => $units,
            "assetsAssignments_discount" => $extra['discount'] ?? ($p['discount'] ?? 0), "assetsAssignments_customPrice" => $extra['customPrice'] ?? null,
            "assetsAssignments_comment" => $extra['comment'] ?? null, "assetsAssignmentsStatus_id" => $status ? $assignmentStatuses[$status] : null,
            "assetsAssignments_timestamp" => day($start - 10, "15:00"), "assetsAssignments_hidden" => $extra['hidden'] ?? 0,
        ]);
    }
    if ($count > 0) throw new Exception("Not enough $type for $projectKey");
    return $made;
}

$projectList = [
    // In the past
    "millbrook" => ["name" => "Millbrook Players: Calendar Girls", "client" => "millbrook", "venue" => "millbrookHall", "status" => "Closed", "days" => [-52, -47, -44, -43],
        "description" => "Spring production. Five performances.", "type" => "dry", "invoiced" => -42,
        "kit" => [["s4_26", 6, "Stored"], ["rama", 6, "Stored"], ["betapack", 2, "Stored"], ["flx", 1, "Stored"], ["dmx10", 10, "Stored"], ["16a25", 6, "Stored"]],
        "payments" => [[1, "full", -20, "BACS", "MP-CG-INV"]]],
    "ashworth" => ["name" => "Ashworth & Pike Annual Dinner", "client" => "ashworth", "venue" => "greystoneBallroom", "status" => "Closed", "days" => [-36, -35, -35, -34],
        "manager" => "rachel", "invoiced" => -33, "invoiceNotes" => "PO 4500018273",
        "kit" => [["colorsource", 10, "Stored"], ["e8", 4, "Stored"], ["d6", 2, "Stored"], ["qu16", 1, "Stored"], ["ulxd", 4, "Stored"], ["qm55", 2, "Stored"], ["macbook", 1, "Stored"]],
        "payments" => [[4, "Crew: 2 technicians x 14 hours", p(22), 28], [1, "full", -6, "BACS", "AP-4500018273"]],
        "crew" => [["tom", "Lighting technician"], ["megan", "Sound engineer"]]],
    "freshers" => ["name" => "Thornfield SU Freshers' Ball", "client" => "thornfield", "venue" => "su", "status" => "Closed", "days" => [-34, -33, -33, -32],
        "invoiced" => -31, "terms" => 14,
        "kit" => [["rogue", 6, "Stored"], ["colorado", 8, "Stored"], ["quartz", 1, "Stored"], ["unique", 1, "Stored"], ["e8", 4, "Stored"], ["b6", 2, "Stored"], ["d6", 2, "Stored"], ["m32", 1, "Stored"], ["sm58", 6, "Stored"]],
        "payments" => [[2, "Haze fluid (5 litres)", p(38), 1], [1, "half", -40, "Card", "Deposit"]],
        "crew" => [["tom", "Lighting operator"], ["sophie", "Sound engineer"], ["callum", "Lighting technician"]]],
    "kirkgate" => ["name" => "Kirkgate Comedy Club: PA while theirs is repaired", "client" => "kirkgate", "venue" => "kirkgate", "status" => "Closed", "type" => "dry", "days" => [-24, -24, -12, -11],
        "financeDays" => 0, "financeWeeks" => 2, "invoiced" => -10,
        "kit" => [["dxr12", 2, "Stored"], ["qu16", 1, "Stored"], ["sm58", 4, "Stored"], ["xlr10", 6, "Stored"]],
        "payments" => [[1, "full", -3, "BACS", "KCC-0912"]]],
    "summit" => ["name" => "Northern Retail Summit", "client" => "greystone", "venue" => "greystoneBallroom", "status" => "Returned", "days" => [-12, -11, -10, -9],
        "manager" => "rachel", "invoiced" => -8, "description" => "Two-day conference with breakout sessions.",
        "kit" => [["rz120", 2, "Unpacked"], ["fastfold", 2, "Unpacked"], ["atem", 1, "Awaiting Check-in"], ["z190", 2, "Awaiting Check-in"], ["e8", 4, "Unpacked"], ["d6", 2, "Unpacked"], ["sq5", 1, "Case opened"], ["ulxd", 6, "Awaiting Check-in"], ["dpa", 4, "Awaiting Check-in"], ["ew100", 4, "Awaiting Check-in"], ["colorsource", 12, "Unpacked"]],
        "payments" => [[3, "4 x 65\" displays, with stands", p(95), 4], [4, "Crew: vision mixer, 2 days", p(280), 2]],
        "crew" => [["aisha", "Vision mixer"], ["megan", "Sound engineer"], ["tom", "Lighting and rigging"]]],
    "pta" => ["name" => "Oakhurst PTA Summer Fair", "client" => "oakhurst", "status" => "Cancelled", "type" => "dry", "days" => [-20, -20, -20, -20], "kit" => [["dxr12", 2, null], ["sm58", 2, null]]],
    // Out now
    "carol" => ["name" => "A Christmas Carol", "client" => "harbourside", "venue" => "harbourMain", "status" => "Dispatched", "days" => [-8, -4, 12, 13], "financeDays" => 0, "financeWeeks" => 3,
        "manager" => "daniel", "description" => "Harbourside's Christmas show: 24 performances including schools matinees. Rig stays in for the run.",
        "deliveryNotes" => "Deliver to the dock on Skeldergate before 9am. Ask for Hannah, the production manager.", "discount" => 10,
        "kit" => [["s4_26", 4, "Dispatched"], ["s4_36", 8, "Dispatched"], ["s4jr", 6, "Dispatched"], ["t1", 4, "Dispatched"], ["aura", 6, "Dispatched"], ["ionxe", 1, "Dispatched"], ["betapack", 2, "Dispatched"], ["mvs", 1, "Dispatched"],
            ["ew100", 12, "Dispatched"], ["dpa", 12, "Dispatched"], ["cl5", 1, "Dispatched"], ["dmx10", 20, "Dispatched"], ["cs702", 1, "Dispatched"], ["rs701", 6, "Dispatched"], ["cc300", 6, "Dispatched"], ["peli", 2, "Dispatched"]],
        "payments" => [[1, "half", -9, "BACS", "HAC-PO-2291"], [2, "Gaffer tape 50mm black", p(9.5), 6], [2, "Lee 201 Full CT Blue, sheet", p(7.2), 10]],
        "crew" => [["tom", "Production electrician"], ["callum", "Lighting programmer"], ["megan", "Sound No. 1"], ["sophie", "Radio mic technician"]]],
    "matinees" => ["name" => "A Christmas Carol: Schools Matinees", "client" => "harbourside", "venue" => "harbourMain", "status" => "Dispatched", "days" => [-2, -1, 9, 9],
        "parent" => "carol", "financeDays" => 0, "financeWeeks" => 2, "description" => "Extra kit for the audio-described matinees.", "discount" => 10,
        "kit" => [["beta91", 2, "Dispatched"], ["dp1400", 6, "Dispatched"]]],
    "pilot" => ["name" => "Kitchen Table: TV Pilot", "client" => "meridian", "venue" => "salford", "status" => "Dispatched", "type" => "dry", "days" => [-2, -1, 2, 3],
        "invoiceNotes" => "45-day terms agreed.", "address" => "warehouse",
        "kit" => [["colorado", 4, "Dispatched"], ["qm55", 4, "Dispatched"], ["atem", 1, "Dispatched"], ["dp1400", 6, "Dispatched"], ["16a25", 8, "Dispatched"], ["13a10", 10, "Dispatched"]]],
    "tour" => ["name" => "Sable Rock UK Winter Tour", "client" => "sablerock", "status" => "Dispatched", "type" => "dry", "days" => [-10, -9, 19, 20], "financeDays" => 0, "financeWeeks" => 4,
        "description" => "Monitor package and comms for 14 dates. Collected by Dalesway Freight.", "manager" => "megan",
        "kit" => [["m32", 1, "Dispatched", ["comment" => "Older unit at the reduced rate"]], ["sm57", 8, "Dispatched"], ["sm58", 6, "Dispatched"], ["e904", 4, "Dispatched"], ["prodi", 6, "Dispatched"], ["xlr10", 24, "Dispatched"], ["peli", 2, "Dispatched", ["hidden" => 1, "comment" => "Cases: not shown on the quote"]]],
        "payments" => [[1, "full", -12, "BACS", "SRM-TOUR-WINTER"]]],
    // Going out today
    "showcase" => ["name" => "Kirkgate Christmas Showcase", "client" => "kirkgate", "venue" => "kirkgate", "status" => "Prep", "type" => "dry", "days" => [0, 0, 0, 1], "outTime" => "14:00", "backTime" => "11:00",
        "kit" => [["dxr12", 2, "Packed"], ["sm58", 3, "Packed"], ["qu16", 1, "Tested"], ["xlr10", 6, "Packed"]]],
    // Coming up
    "pirates" => ["name" => "The Pirates of Penzance", "client" => "northernlight", "venue" => "grandHall", "status" => "Prep", "days" => [2, 4, 9, 10],
        "description" => "Northern Light Opera's winter production. Six performances.", "manager" => "daniel",
        "kit" => [["s4_26", 8, "Packed"], ["rama", 2, "Picked"], ["colorado", 8, "Tested"], ["rogue", 4, "Prepping"], ["flx", 1, "Packed"], ["betapack", 2, "Picked"], ["ulxd", 2, "Pending pick"], ["beta91", 2, "Pending pick"], ["m32", 1, "Tested"], ["dxr12", 4, "Picked"], ["dmx10", 12, "Packed"], ["serge", 6, "Pending pick"]],
        "payments" => [[1, "half", -5, "BACS", "NLOC-PIRATES-DEP"]],
        "crew" => [["tom", "Lighting designer"], ["callum", "Lighting operator"], ["sophie", "Sound engineer"]],
        "vacancies" => [["Stage crew", "Get-in and get-out on the first and last days, plus running crew for the six shows.", 2]]],
    "carols" => ["name" => "Riverside Carol Service", "client" => "riverside", "venue" => "riverside", "status" => "Confirmed", "type" => "dry", "days" => [4, 5, 5, 6], "discount" => 15,
        "kit" => [["qu16", 1, null], ["dxr12", 2, null], ["sm58", 4, null], ["beta91", 1, null], ["xlr10", 8, null], ["13a10", 4, null]],
        "invoiceNotes" => "Charity discount applied."],
    "party" => ["name" => "Greystone Christmas Party Nights", "client" => "greystone", "venue" => "greystoneBallroom", "status" => "Confirmed", "days" => [5, 6, 7, 8], "manager" => "rachel",
        "kit" => [["diablo", 4, null], ["colorado", 8, null], ["quartz", 1, null], ["unique", 1, null], ["e8", 4, null], ["b6", 2, null], ["d6", 2, null], ["sq5", 1, null], ["ulxd", 2, null], ["litedeck", 8, null]],
        "crew" => [["megan", "Sound engineer"]],
        "vacancies" => [["Lighting operator", "Running the Quartz for two party nights: busking to the DJ, plus the awards walk-ups.", 1]]],
    "pat" => ["name" => "Warehouse: Annual PAT Testing", "status" => "Confirmed", "type" => "internal", "days" => [8, 8, 9, 9], "manager" => "priya",
        "description" => "Test everything in Bay D before the January rush. Book the kit onto this project so nobody hires it out.",
        "kit" => [["16a25", 20, null], ["13a10", 20, null], ["psl63", 2, null]],
        "crew" => [["priya", "Tester"], ["tom", "Tester"]]],
    "wedding" => ["name" => "Hartley & Moss Wedding", "client" => "brightwater", "venue" => "hartley", "status" => "Confirmed", "days" => [14, 15, 15, 16],
        "kit" => [["colorsource", 12, null], ["dxr12", 2, null], ["ulxd", 2, null], ["qu16", 1, null]],
        "payments" => [[1, "half", -14, "Card", "Deposit"]],
        "vacancies" => [["Sound and lighting technician", "Rig uplighting in the barn, look after the speeches and hand over to the band.", 1]]],
    "studio" => ["name" => "Meridian Studio Hire (January)", "client" => "meridian", "venue" => "salford", "status" => "Quote Sent", "type" => "dry", "days" => [24, 25, 36, 37], "financeDays" => 0, "financeWeeks" => 2,
        "kit" => [["colorado", 8, null], ["z190", 2, null], ["qm55", 4, null]]],
    "oliver" => ["name" => "Oliver!", "client" => "staldric", "venue" => "staldricHall", "status" => "Quote Sent", "days" => [58, 61, 64, 65], "created" => -6,
        "description" => "Spring school production. Quote includes a schools discount.", "discount" => 20,
        "kit" => [["s4_26", 6, null], ["rama", 6, null], ["colorsource", 6, null], ["flx", 1, null], ["betapack", 2, null], ["ew100", 12, null], ["dpa", 12, null], ["sq5", 1, null], ["e8", 2, null], ["d6", 1, null]],
        "quote" => true],
    "awards" => ["name" => "Northern Business Awards", "client" => "pennine", "venue" => "grandHall", "status" => "Targeted", "days" => [30, 31, 31, 32], "manager" => "rachel", "created" => -3,
        "description" => "Black-tie awards dinner for 400. Waiting for their brief."],
    "graduation" => ["name" => "Thornfield Graduation Ball", "client" => "thornfield", "venue" => "su", "status" => "Added to RMS", "days" => [175, 176, 176, 177], "created" => -1],
    "folk" => ["name" => "Calder Valley Folk Festival 2027", "client" => "calder", "venue" => "festival", "status" => "Quote Sent", "days" => [196, 198, 200, 201], "created" => -12, "manager" => "rachel",
        "description" => "Main stage and the Barn stage. Generator power supplied by the festival.",
        "kit" => [["e8", 8, null], ["b6", 4, null], ["d6", 4, null], ["sq5", 2, null], ["sm58", 12, null], ["sm57", 10, null], ["e904", 6, null], ["prodi", 8, null], ["rogue", 6, null], ["colorado", 12, null], ["quartz", 1, null], ["h30v", 16, null], ["lodestar", 4, null], ["psl63", 2, null]]],
    "launch" => ["name" => "Pennine Events: Product Launch", "client" => "pennine", "status" => "Lead Lost", "days" => [-3, -3, -3, -3], "created" => -40],
];
foreach ($projectList as $key => $p) {
    project($key, $p);
    foreach ($p['kit'] ?? [] as $item) {
        [$type, $count, $status] = $item;
        if ($count > 0) book($key, $p, $type, $count, $status, $item[3] ?? []);
    }
}
// A custom price: the party's staging is a package price
$db->prepare("UPDATE assetsAssignments SET assetsAssignments_customPrice = ?, assetsAssignments_comment = ? WHERE projects_id = ? AND assets_id = ?")
    ->execute([p(120), "Staging package price", $projects['party'], $assets['litedeck'][0]['id']]);

// Quote layout for Oliver!: two headings, with the kit allocated under them, and a note line
$sections = ["Lighting" => ["s4_26", "rama", "colorsource", "flx", "betapack"], "Sound and radio mics" => ["ew100", "dpa", "sq5", "e8", "d6"]];
$rank = 0;
foreach ($sections as $name => $types) {
    $section = insert("projectsQuoteSections", ["projects_id" => $projects['oliver'], "projectsQuoteSections_name" => $name, "projectsQuoteSections_rank" => ++$rank]);
    $statement = $db->prepare("SELECT assetsAssignments_id, assetsAssignments_quantity FROM assetsAssignments JOIN assets USING (assets_id) WHERE projects_id = ? AND assetTypes_id = ?");
    foreach ($types as $type) {
        $statement->execute([$projects['oliver'], $assetTypes[$type]]);
        foreach ($statement->fetchAll() as $row) insert("projectsQuoteAllocations", ["assetsAssignments_id" => $row['assetsAssignments_id'], "projectsQuoteSections_id" => $section, "projectsQuoteAllocations_quantity" => $row['assetsAssignments_quantity']]);
    }
    if ($name === "Sound and radio mics") insert("projectsQuoteLines", ["projects_id" => $projects['oliver'], "projectsQuoteSections_id" => $section, "projectsQuoteLines_text" => "Radio mic fitting session with the cast (2 hours)", "projectsQuoteLines_quantity" => 1, "projectsQuoteLines_price" => p(90), "projectsQuoteLines_rank" => 1]);
}
insert("projectsQuoteLines", ["projects_id" => $projects['oliver'], "projectsQuoteSections_id" => null, "projectsQuoteLines_text" => "Delivery and collection", "projectsQuoteLines_quantity" => 1, "projectsQuoteLines_price" => p(60), "projectsQuoteLines_rank" => 2]);

// Crew, and the vacancies and their applications
foreach ($projectList as $key => $p) {
    foreach ($p['crew'] ?? [] as $rank => [$person, $role]) {
        insert("crewAssignments", ["users_userid" => $users[$person], "projects_id" => $projects[$key], "crewAssignments_role" => $role, "crewAssignments_rank" => $rank + 1]);
    }
    foreach ($p['vacancies'] ?? [] as [$name, $description, $slots]) {
        $vacancy = insert("projectsVacantRoles", ["projects_id" => $projects[$key], "projectsVacantRoles_name" => $name, "projectsVacantRoles_description" => $description,
            "projectsVacantRoles_personSpecification" => "Experience in theatre or live events. Own transport, as the venue is outside the city centre.",
            "projectsVacantRoles_open" => 1, "projectsVacantRoles_showPublic" => 0, "projectsVacantRoles_added" => day(-6, "10:00"), "projectsVacantRoles_deadline" => day(max(1, $p['days'][0] - 2), "17:00"),
            "projectsVacantRoles_slots" => $slots, "projectsVacantRoles_slotsFilled" => 0, "projectsVacantRoles_collectPhone" => 1]);
        $vacancies[$key] = $vacancy;
    }
}
insert("crewAssignments", ["users_userid" => null, "projects_id" => $projects['party'], "crewAssignments_personName" => "Gary Whelan (DJ, booked by venue)", "crewAssignments_role" => "DJ", "crewAssignments_rank" => 2]);
insert("projectsVacantRolesApplications", ["projectsVacantRoles_id" => $vacancies['party'], "users_userid" => $users['callum'], "projectsVacantRolesApplications_phone" => "07700 900512",
    "projectsVacantRolesApplications_applicantComment" => "Free both nights. I ran the Quartz for the Freshers' Ball.", "projectsVacantRolesApplications_submitted" => day(-2, "19:42"), "projectsVacantRolesApplications_status" => 0]);
insert("projectsVacantRolesApplications", ["projectsVacantRoles_id" => $vacancies['party'], "users_userid" => $users['aisha'], "projectsVacantRolesApplications_phone" => "07700 900947",
    "projectsVacantRolesApplications_applicantComment" => "Available for the first night only.", "projectsVacantRolesApplications_submitted" => day(-1, "08:15"), "projectsVacantRolesApplications_status" => 0]);
insert("projectsVacantRolesApplications", ["projectsVacantRoles_id" => $vacancies['pirates'], "users_userid" => $users['aisha'], "projectsVacantRolesApplications_phone" => "07700 900947",
    "projectsVacantRolesApplications_applicantComment" => null, "projectsVacantRolesApplications_submitted" => day(-3, "12:05"), "projectsVacantRolesApplications_status" => 0]);

// Notes and quick comments
$notes = [
    ["carol", "Rig notes", "<p>FOH bar at 9.2m. Booms are the venue's own. Spare T1 lamp module in the Peli case.</p>", "tom"],
    ["carol", "Radio mic plot", "<p>Channels 1 to 12 as per the cast list. Scrooge (ch 1) has a spare pack on the prompt desk.</p>", "megan"],
    ["pirates", "Get-in plan", "<p>Van leaves 7.30am. Hall access from 9am. Focus from 2pm with the LD.</p>", "daniel"],
    ["summit", "Damage on return", "<p>One Fast-Fold leg bent: booked into the workshop.</p>", "priya"],
];
foreach ($notes as [$project, $title, $text, $person]) insert("projectsNotes", ["projectsNotes_title" => $title, "projectsNotes_text" => $text, "projectsNotes_userid" => $users[$person], "projects_id" => $projects[$project]]);
$comments = [
    ["carol", "Hannah confirmed the get-in time for Monday.", "daniel", -10, "16:12"], ["carol", "All radio mics tested and packed.", "megan", -9, "17:40"],
    ["carol", "Delivered and signed for at the dock.", "tom", -8, "09:05"], ["pirates", "Deposit received, thank you NLOC!", "james", -5, "11:20"],
    ["pirates", "Can we add a second follow spot? Waiting to hear.", "daniel", -1, "15:48"], ["freshers", "Chased the balance by email.", "james", -6, "10:02"],
];
foreach ($comments as [$project, $text, $person, $days, $time]) {
    insert("auditLog", ["auditLog_actionType" => "QUICKCOMMENT", "auditLog_actionTable" => "projects", "auditLog_actionData" => $text, "auditLog_timestamp" => day($days, $time), "users_userid" => $users[$person], "projects_id" => $projects[$project]]);
}

// Where the kit out on hire is: its latest movement is to the project, as the Dispatched status would record
$statement = $db->prepare("SELECT assetsAssignments_id, assets_id, projects_id, projects_dates_deliver_start FROM assetsAssignments JOIN projects USING (projects_id) WHERE projects_id IN (?, ?, ?, ?) AND assetsAssignmentsStatus_id = ?");
$statement->execute([$projects['carol'], $projects['matinees'], $projects['pilot'], $projects['tour'], $assignmentStatuses['Dispatched']]);
foreach ($statement->fetchAll() as $row) {
    $movement = insert("assetsMovements", ["instances_id" => $instance, "assets_id" => $row['assets_id'], "assetsMovements_to" => "PROJECT", "projects_id" => $row['projects_id'],
        "assetsMovements_source" => "STATUS", "assetsAssignments_id" => $row['assetsAssignments_id'], "assetsAssignmentsStatus_id" => $assignmentStatuses['Dispatched'],
        "users_userid" => $users['priya'], "assetsMovements_timestamp" => $row['projects_dates_deliver_start'], "assetsMovements_backfilled" => 0]);
    $db->prepare("UPDATE assets SET assetsMovements_id = ? WHERE assets_id = ?")->execute([$movement, $row['assets_id']]);
}

// ---------------------------------------------------------------------------------------------------------------
// Maintenance
// ---------------------------------------------------------------------------------------------------------------
$db->prepare("INSERT INTO maintenanceJobsStatuses (instances_id, maintenanceJobsStatuses_name, maintenanceJobsStatuses_order, maintenanceJobsStatuses_showJobInMainList) VALUES (?, 'Waiting for parts', 2, 1)")->execute([$instance]);
$waitingForParts = (int) $db->lastInsertId();
$jobs = [
    ["Fast-Fold leg bent", "Bent leg on the Fast-Fold frame after the Northern Retail Summit. Needs a replacement leg from Da-Lite.", [$assets['fastfold'][1]['id']], "priya", "priya", 4, $waitingForParts, -8, 6, true, true, p(85)],
    ["Robin T1 fan noise", "Fan louder than the others in quiet mode. Check and clean before the next theatre hire.", [$assets['t1'][2]['id']], "tom", "tom", 5, 1, -15, 20, true, false, null],
    ["Annual LOLER inspection: chain hoists", "Annual thorough examination of all four Lodestars by the inspector.", array_column($assets['lodestar'], 'id'), "priya", "priya", 7, 1, -2, 12, false, false, p(320)],
    ["ULX-D handheld drops out", "Reported by Megan at the summit: drops out near the stage left wall. Try a new battery door and rescan.", [$assets['ulxd'][5]['id']], "megan", "megan", 3, 1, -9, 2, true, true, null],
    ["Replace DMX connector", "Pin 3 loose on one of the 10m DMX cables.", [$assets['dmx10'][0]['id']], "callum", "tom", 6, 2, -30, null, false, false, p(4)],
];
foreach ($jobs as $i => [$title, $fault, $jobAssets, $creator, $assignee, $priority, $status, $added, $due, $flag, $block, $cost]) {
    $job = insert("maintenanceJobs", ["maintenanceJobs_assets" => implode(",", $jobAssets), "maintenanceJobs_timestamp_added" => day($added, "10:15"), "maintenanceJobs_timestamp_due" => $due === null ? null : day($due, "17:00"),
        "maintenanceJobs_user_creator" => $users[$creator], "maintenanceJobs_user_assignedTo" => $users[$assignee], "maintenanceJobs_user_tagged" => (string) $users['daniel'],
        "maintenanceJobs_title" => $title, "maintenanceJobs_faultDescription" => $fault, "maintenanceJobs_priority" => $priority, "instances_id" => $instance,
        "maintenanceJobsStatuses_id" => $status, "maintenanceJobs_flagAssets" => $flag, "maintenanceJobs_blockAssets" => $block, "maintenanceJobs_cost" => $cost]);
    $maintenanceJobs[] = $job;
    insert("auditLog", ["auditLog_actionType" => "INSERT", "auditLog_actionTable" => "maintenanceJobs", "auditLog_timestamp" => day($added, "10:15"), "users_userid" => $users[$creator], "auditLog_targetID" => $job]);
}
$messages = [
    [0, "priya", "Ordered a replacement leg from Da-Lite's UK distributor. Five working days.", -7, "11:02"],
    [0, "daniel", "We need both screens for the Meridian studio hire in January, so it needs to be back by then.", -6, "09:40"],
    [0, "priya", "Dispatch note received: the leg arrives on Monday.", -1, "14:25"],
    [1, "tom", "Cleaned the fans. Still slightly louder: will swap the fan unit if it gets worse.", -12, "16:30"],
    [4, "tom", "Re-terminated. Tested fine.", -29, "15:10"],
];
foreach ($messages as [$job, $person, $text, $days, $time]) insert("maintenanceJobsMessages", ["maintenanceJobs_id" => $maintenanceJobs[$job], "maintenanceJobsMessages_timestamp" => day($days, $time), "users_userid" => $users[$person], "maintenanceJobsMessages_text" => $text]);
// A hold: the access platform warns whoever books or sends it out that it needs a trained operator
insert("assetHolds", ["instances_id" => $instance, "assets_id" => $assets['genie'][0]['id'], "assetHolds_reason" => "IPAF-trained operator must be booked with it", "assetHolds_assignMode" => "WARN", "assetHolds_dispatchMode" => "WARN", "assetHolds_overridable" => 1, "users_userid" => $users['priya']]);

// ---------------------------------------------------------------------------------------------------------------
// Training
// ---------------------------------------------------------------------------------------------------------------
$modules = [
    ["Warehouse induction", "Everything you need before your first shift in the warehouse.", "Find your way around the warehouse\nKnow the fire exits and first aid points\nPrep, test and pack a job the Wrenfold way",
        [["Welcome", "<p>Welcome to Wrenfold Stage Hire. This module takes about 20 minutes. Work through each step and mark it complete.</p>", 2],
         ["Fire safety and first aid", "<p>Fire exits are at the loading bay and beside the workshop. The first aid kit is in the office; Priya and Tom are first aiders.</p>", 5],
         ["Prepping a job", "<p>Pick from the pick list on the project's <strong>Asset Dispatch</strong> tab, scan each item as you test it, and move it to <em>Packed</em> when it is in its case.</p>", 10],
         ["Returns and faults", "<p>Anything faulty on return gets a red tag and a maintenance job, before it goes back on the shelf.</p>", 5]]],
    ["Radio microphones", "Fitting, testing and looking after headset and handheld radio mics.", "Fit a headset microphone safely\nCheck frequencies and battery levels\nClean and store radio mic packs",
        [["Fitting a headset", "<p>Always fit the headset with the performer, never for them. Tape at the cheek and behind the ear.</p>", 10],
         ["Frequencies", "<p>Our licensed channel is 38. Scan before every show and check against the venue's own systems.</p>", 8]]],
    ["Working at height", "Ladders, access platforms and rigging from the ground.", "Choose the right access equipment\nInspect a ladder before use",
        [["Choosing access equipment", "<p>Use the Genie for anything above 4m. Ladders are for short-duration work only.</p>", 10]]],
];
foreach ($modules as $i => [$name, $description, $objectives, $steps]) {
    $module = insert("modules", ["instances_id" => $instance, "users_userid" => $users['priya'], "modules_name" => $name, "modules_description" => $description, "modules_learningObjectives" => $objectives, "modules_show" => 1, "modules_type" => 1]);
    $moduleIds[] = $module;
    $stepIds = [];
    foreach ($steps as $order => [$stepName, $content, $minutes]) {
        $stepIds[] = insert("modulesSteps", ["modules_id" => $module, "modulesSteps_show" => 1, "modulesSteps_name" => $stepName, "modulesSteps_type" => 1, "modulesSteps_content" => $content, "modulesSteps_completionTime" => $minutes, "modulesSteps_order" => $order + 1]);
    }
    if ($i === 0) {
        foreach (["tom" => count($stepIds), "megan" => count($stepIds), "callum" => count($stepIds), "sophie" => 2, "aisha" => 1] as $person => $done) {
            insert("userModules", ["modules_id" => $module, "users_userid" => $users[$person], "userModules_stepsCompleted" => implode(",", array_slice($stepIds, 0, $done)), "userModules_currentStep" => $stepIds[min($done, count($stepIds) - 1)], "userModules_started" => day(-60, "10:00"), "userModules_updated" => day(-50 + $done, "10:00")]);
        }
        foreach (["tom", "megan", "callum"] as $person) insert("userModulesCertifications", ["modules_id" => $module, "users_userid" => $users[$person], "userModulesCertifications_approvedBy" => $users['priya'], "userModulesCertifications_approvedComment" => "Completed in person", "userModulesCertifications_timestamp" => day(-45, "16:00")]);
    }
    if ($i === 1) insert("userModulesCertifications", ["modules_id" => $module, "users_userid" => $users['sophie'], "userModulesCertifications_approvedBy" => $users['megan'], "userModulesCertifications_approvedComment" => null, "userModulesCertifications_timestamp" => day(-20, "12:00")]);
}

// A page in the business's own menu
$page = insert("cmsPages", ["instances_id" => $instance, "cmsPages_showNav" => 1, "cmsPages_navOrder" => 1, "cmsPages_fontAwesome" => "fas fa-book", "cmsPages_name" => "Crew handbook", "cmsPages_description" => "How we work: timesheets, travel and kit care", "cmsPages_added" => day(-200, "09:00")]);
insert("cmsPagesDrafts", ["cmsPages_id" => $page, "users_userid" => $users['rachel'], "cmsPagesDrafts_timestamp" => day(-30, "09:00"), "cmsPagesDrafts_revisionID" => 1, "cmsPagesDrafts_changelog" => "Updated travel rates",
    "cmsPagesDrafts_data" => json_encode([["type" => "html", "content" => "<h3>Timesheets</h3><p>Submit your hours by Monday each week.</p><h3>Travel</h3><p>Mileage is paid at 45p a mile from the Leeds warehouse.</p>"]])]);

// The business's dashboard for everyone, with the widgets the docs show
insert("dashboardLayouts", ["instances_id" => $instance, "users_userid" => null, "instancePositions_id" => null, "dashboardLayouts_layout" => json_encode([
    ["widget" => "notice", "width" => "full"], ["widget" => "todayAgenda", "width" => "third"], ["widget" => "goingOut", "width" => "third"], ["widget" => "needsAttention", "width" => "third"],
    ["widget" => "myProjects", "width" => "third"], ["widget" => "moneyOwed", "width" => "third"], ["widget" => "quickActions", "width" => "third"],
    ["widget" => "projectCalendar", "width" => "full"],
])]);

// Overheads and a loan, for the finance reports
foreach ([
    [-40, "Rent", "Warehouse rent: Unit 7", "Canal Wharf Estates", "RENT-NOV", 2850], [-10, "Rent", "Warehouse rent: Unit 7", "Canal Wharf Estates", "RENT-DEC", 2850],
    [-25, "Vehicles", "Luton van service", "Kirkstall Commercials", "KC-88213", 412.6], [-18, "Consumables", "Gaffer tape and batteries", "Stage Supplies Direct", "SSD-30914", 236.4],
    [-5, "Insurance", "Equipment insurance (monthly)", "Hargreave Insurance Brokers", "HIB-2026-12", 318],
] as [$days, $category, $description, $supplier, $reference, $amount]) {
    insert("expenses", ["instances_id" => $instance, "expenses_date" => dateOnly($days), "expenses_category" => $category, "expenses_description" => $description, "expenses_supplier" => $supplier, "expenses_reference" => $reference, "expenses_amount" => p($amount), "users_userid" => $users['james']]);
}
$loan = insert("liabilities", ["instances_id" => $instance, "liabilities_name" => "Moving light finance", "liabilities_type" => "LOAN", "liabilities_lender" => "Yorkshire Asset Finance", "liabilities_amount" => p(36000),
    "liabilities_startDate" => dateOnly(-400), "liabilities_interestRate" => 6.9, "liabilities_repaymentAmount" => p(1100), "liabilities_repaymentFrequency" => "MONTHLY", "liabilities_firstRepaymentDate" => dateOnly(-370), "liabilities_reference" => "YAF-77310"]);
for ($month = 12; $month >= 1; $month--) insert("liabilityTransactions", ["liabilities_id" => $loan, "liabilityTransactions_date" => date("Y-m-d", strtotime("-$month months")), "liabilityTransactions_type" => "REPAYMENT", "liabilityTransactions_amount" => p(1100), "liabilityTransactions_interest" => p(180 - $month * 2)]);

// Sales, sub-hires and staff costs have set amounts. What the client paid depends on the project's total, so those payments
// are added by e2e/screenshots/finance.php, which works the totals out with the app's own code: write down what to add.
$paymentPlan = [];
foreach ($projectList as $key => $p) {
    foreach ($p['payments'] ?? [] as $payment) {
        if ($payment[0] === 1) {
            [, $share, $days, $method, $reference] = $payment;
            $paymentPlan[] = ["projects_id" => $projects[$key], "share" => $share, "payments_date" => day($days, "10:00"), "payments_method" => $method, "payments_reference" => $reference];
        } else {
            [$type, $description, $amount, $quantity] = $payment;
            insert("payments", ["payments_amount" => $amount, "payments_quantity" => $quantity, "payments_type" => $type, "payments_reference" => null, "payments_comment" => $description,
                "payments_date" => day(min(-1, $p['days'][0]), "12:00"), "payments_supplier" => $type === 3 ? "Aire Valley AV Ltd" : null, "projects_id" => $projects[$key]]);
        }
    }
}
$db->prepare("UPDATE projects SET carrierClients_id = ?, projects_trackingReference = ? WHERE projects_id = ?")->execute([$clients['dalesway'], "DWF-204187", $projects['tour']]);

echo json_encode([
    "instanceId" => $instance,
    "users" => $users,
    "password" => "password!",
    "projects" => $projects,
    "clients" => $clients,
    "assetTypes" => $assetTypes,
    "assets" => array_map(fn($list) => array_column($list, 'id'), $assets),
    "locations" => ["warehouse" => $warehouse] + $venues,
    "maintenanceJobs" => $maintenanceJobs,
    "vacancies" => $vacancies,
    "modules" => $moduleIds,
    "cmsPage" => $page,
    "paymentPlan" => $paymentPlan,
    "projectDays" => array_map(fn($p) => $p['days'], $projectList),
], JSON_PRETTY_PRINT) . "\n";
