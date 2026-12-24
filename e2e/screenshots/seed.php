<?php
/*
 * Demo data for the documentation screenshots: a made-up rental company in Chicago, Wrenfold Stage Rentals, Inc., with its staff,
 * clients, vendors, venues, kit, projects, crew, maintenance and training. Run by e2e/screenshots/globalSetup.ts on a database
 * that has just been migrated and seeded by Phinx (so it holds only the default super admin, the shared asset
 * categories and the manufacturers). Never run this against a real database: it takes over user 1.
 *
 * Everything is written out below; nothing is random, so two runs give the same content. Dates are relative to the
 * day it runs, so the dashboard, calendar and "going out / coming back" always have something on them.
 *
 * The names of the business, its clients, venues and people are invented. The kit is real equipment from real
 * manufacturers, at plausible US dry rental prices. It is a US business: it charges in US dollars, weighs in pounds
 * (the app stores kilograms and converts them for display), and its documents use US Letter paper and US dates.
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
date_default_timezone_set('America/Chicago'); // The business's time zone: the TIMEZONE config below
// The app writes and reads its TIMESTAMP columns as local wall-clock times in MySQL's own session time zone (it never
// sets one), so the seed leaves the session's time zone alone too: setting it to Chicago's offset would show every time
// six hours late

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
/** Dollars to cents */
function p(float $dollars): int
{
    return (int) round($dollars * 100);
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
    "TIMEZONE" => "America/Chicago",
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
const DOMAIN = "wrenfoldstage.com";
$people = [
    // key => [first name, last name, username, days since they joined]
    "rachel" => ["Rachel", "Thornbury", "rthornbury", 900],
    "daniel" => ["Daniel", "Okafor", "dokafor", 700],
    "priya" => ["Priya", "Sharma", "psharma", 640],
    "tom" => ["Tom", "Hendricks", "thendricks", 420],
    "megan" => ["Megan", "Lloyd", "mlloyd", 380],
    "james" => ["James", "Whitfield", "jwhitfield", 300],
    "callum" => ["Marcus", "Reid", "mreid", 160],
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
$db->prepare("UPDATE users SET users_email = ? WHERE users_userid = ?")->execute(["marcus.reid@example.com", $users['callum']]);
$db->prepare("UPDATE users SET users_email = ? WHERE users_userid = ?")->execute(["sophie.bennett@example.com", $users['sophie']]);
$db->prepare("UPDATE users SET users_email = ? WHERE users_userid = ?")->execute(["aisha.patel@example.com", $users['aisha']]);
$db->prepare("UPDATE positions SET positions_displayName = 'Server administrator' WHERE positions_id = 1")->execute();

// ---------------------------------------------------------------------------------------------------------------
// The business, as api/instances/new.php creates one, with its details filled in
// ---------------------------------------------------------------------------------------------------------------
$instance = insert("instances", [
    "instances_name" => "Wrenfold Stage Rentals, Inc.",
    "instances_address" => "2741 S Halvering Avenue\nChicago, IL 60608",
    "instances_phone" => "(312) 555-0118", "instances_email" => "rentals@" . DOMAIN, "instances_website" => "https://www." . DOMAIN,
    "instances_config_currency" => "USD", "instances_config_massUnit" => "lb", "instances_config_region" => "US", "instances_storageLimit" => 0, "instances_storageEnabled" => 1, "instances_suspended" => 0,
    "instances_calendarConfig" => '{"showProjectStatus":true,"showSubProjects":true,"useCustomWeekNumbers":true,"defaultView":"dayGridMonth"}',
    "instances_config_paymentDueDays" => 30,
    // Invoices and quotes on US Letter paper, with US dates and times, telling clients where to mail a check
    "instances_config_documents" => json_encode(["pageSize" => "LETTER", "mailPaymentsTo" => "main"]),
    "instances_termsAndPayment" => "Payment is due within 30 days of the end of the rental. Please pay by ACH (bank details on request) or by check payable to Wrenfold Stage Rentals, Inc., quoting the invoice number.",
    "instances_quoteTerms" => "This quote is valid for 30 days. Equipment is rented subject to our standard rental terms, available on request. Delivery and pickup within 25 miles of our Chicago warehouse are included.",
    "instances_dashboardNotice" => "Holiday hours: the warehouse closes at 3pm on December 24 and reopens on January 2. Please book returns in good time.",
]);
$addresses = [
    "warehouse" => insert("instancesAddresses", ["instances_id" => $instance, "instancesAddresses_name" => "Chicago warehouse",
        "instancesAddresses_address" => "2741 S Halvering Avenue\nChicago, IL 60608", "instancesAddresses_phone" => "(312) 555-0118", "instancesAddresses_email" => "warehouse@" . DOMAIN]),
    "evanston" => insert("instancesAddresses", ["instances_id" => $instance, "instancesAddresses_name" => "Evanston will-call counter",
        "instancesAddresses_address" => "814 Marlowe Court\nEvanston, IL 60201", "instancesAddresses_phone" => "(847) 555-0127", "instancesAddresses_email" => null]),
];

$all = array_keys($instanceActions);
$only = fn(array $prefixes, array $except = []) => array_values(array_filter($all, function ($action) use ($prefixes, $except) {
    foreach ($except as $prefix) if (str_starts_with($action, $prefix)) return false;
    foreach ($prefixes as $prefix) if (str_starts_with($action, $prefix)) return true;
    return false;
}));
$roles = [
    "director" => ["Director", 1, $all],
    "hireManager" => ["Rental Manager", 2, $only(["PROJECTS:", "ASSETS:", "CLIENTS:", "LOCATIONS:", "MAINTENANCE_JOBS:", "FINANCE:PAYMENTS_LEDGER:VIEW", "REPORTS:VIEW", "TRAINING:VIEW", "BUSINESS:USERS:VIEW", "BUSINESS:BUSINESS_STATS:VIEW", "FILES:"], ["PROJECTS:DELETE", "PROJECTS:PROJECT_STATUSES:DELETE", "PROJECTS:PROJECT_TYPES:DELETE", "ASSETS:DELETE"])],
    "warehouse" => ["Warehouse Manager", 3, $only(["ASSETS:", "MAINTENANCE_JOBS:", "LOCATIONS:", "PROJECTS:VIEW", "PROJECTS:PROJECT_ASSETS:", "PROJECTS:PROJECT_CREW:VIEW", "TRAINING:VIEW", "TRAINING:EDIT:CERTIFY_USER", "BUSINESS:USERS:VIEW"], ["ASSETS:DELETE"])],
    "accounts" => ["Accounts", 4, $only(["FINANCE:", "REPORTS:VIEW", "PROJECTS:VIEW", "PROJECTS:PROJECT_PAYMENTS:", "PROJECTS:QUOTES:", "PROJECTS:EDIT:PAYMENT_COLLECTION", "PROJECTS:EDIT:INVOICE_NOTES", "CLIENTS:", "BUSINESS:BUSINESS_STATS:VIEW"])],
    "technician" => ["Technician", 5, ["PROJECTS:VIEW", "PROJECTS:PROJECT_CREW:VIEW", "PROJECTS:PROJECT_CREW:VIEW:VIEW_AND_APPLY_FOR_CREW_ROLES", "PROJECTS:PROJECT_ASSETS:EDIT:ASSIGNMENT_STATUS", "PROJECTS:PROJECT_NOTES:CREATE:NOTES", "ASSETS:ASSET_BARCODES:VIEW", "ASSETS:ASSET_BARCODES:VIEW:SCAN_IN_APP", "ASSETS:ASSET_FILE_ATTACHMENTS:VIEW", "ASSETS:ASSET_TYPE_FILE_ATTACHMENTS:VIEW", "MAINTENANCE_JOBS:VIEW", "MAINTENANCE_JOBS:EDIT:ADD_MESSAGE_TO_JOB", "MAINTENANCE_JOBS:EDIT:STATUS", "LOCATIONS:VIEW", "TRAINING:VIEW"]],
    "freelance" => ["Freelance Crew", 6, ["PROJECTS:PROJECT_CREW:VIEW:VIEW_AND_APPLY_FOR_CREW_ROLES", "TRAINING:VIEW"]],
];
$positions = [];
foreach ($roles as $key => [$name, $rank, $actions]) {
    $positions[$key] = insert("instancePositions", ["instances_id" => $instance, "instancePositions_displayName" => $name, "instancePositions_rank" => $rank, "instancePositions_actions" => implode(",", $actions)]);
}
$memberships = [
    "rachel" => ["director", "Director"], "daniel" => ["hireManager", "Rental Manager"], "priya" => ["warehouse", "Warehouse Manager"],
    "tom" => ["technician", "Lighting Technician"], "megan" => ["technician", "Sound Engineer"], "james" => ["accounts", "Accounts"],
    "callum" => ["freelance", "Freelance Lighting"], "sophie" => ["freelance", "Freelance A1"], "aisha" => ["freelance", "Freelance AV"],
];
foreach ($memberships as $person => [$role, $label]) {
    insert("userInstances", ["users_userid" => $users[$person], "instancePositions_id" => $positions[$role], "userInstances_label" => $label]);
}
$db->prepare("UPDATE users SET users_selectedInstanceIDLast = ?")->execute([$instance]);
insert("signupCodes", ["signupCodes_name" => "wrenfold-crew-2026", "instances_id" => $instance, "signupCodes_valid" => 1,
    "signupCodes_notes" => "For freelancers joining the crew list", "signupCodes_role" => "Freelance Crew", "instancePositions_id" => $positions['freelance']]);

// Project types (new.php makes one, "Full Project"), statuses and asset statuses as new.php makes them
$projectTypes = [
    "full" => insert("projectsTypes", ["instances_id" => $instance, "projectsTypes_name" => "Full Production", "projectsTypes_description" => "Everything a production can need", "projectsTypes_color" => "#2563eb", "projectsTypes_default" => 1]),
    "dry" => insert("projectsTypes", ["instances_id" => $instance, "projectsTypes_name" => "Dry Rental", "projectsTypes_description" => "Equipment only, with no crew", "projectsTypes_color" => "#0d9488",
        "projectsTypes_config_crew" => 0, "projectsTypes_config_vacancies" => 0, "projectsTypes_config_subprojects" => 0]),
    "internal" => insert("projectsTypes", ["instances_id" => $instance, "projectsTypes_name" => "Internal", "projectsTypes_description" => "Our own use, with no client and nothing to bill", "projectsTypes_color" => "#64748b", "projectsTypes_config_finance" => 0, "projectsTypes_config_client" => 0, "projectsTypes_config_venue" => 0]),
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
        "projectsStatuses_assetsReleased" => $released, "projectsStatuses_default" => $rank == 0, "projectsStatuses_pipelineStage" => $stage]);
}

// ---------------------------------------------------------------------------------------------------------------
// Warehouse locations, clients and their venues
// ---------------------------------------------------------------------------------------------------------------
$location = function (string $name, ?int $client = null, ?string $address = null, ?int $subOf = null, ?string $notes = null) use ($instance) {
    return insert("locations", ["locations_name" => $name, "clients_id" => $client, "instances_id" => $instance, "locations_address" => $address, "locations_subOf" => $subOf, "locations_notes" => $notes]);
};
$warehouse = $location("Chicago warehouse", null, "2741 S Halvering Avenue, Chicago, IL 60608", null, "Loading dock door 3. Forklift available weekdays 8am to 5pm.");
$stores = [
    "lighting" => $location("Bay A: Lighting", null, null, $warehouse),
    "sound" => $location("Bay B: Sound", null, null, $warehouse),
    "video" => $location("Bay C: Video and comms", null, null, $warehouse),
    "staging" => $location("Yard: Staging and truss", null, null, $warehouse),
    "power" => $location("Bay D: Power and cable", null, null, $warehouse),
    "workshop" => $location("Workshop", null, null, $warehouse, "Repairs and electrical safety testing"),
];
$db->prepare("INSERT INTO locationsBarcodes (locations_id, locationsBarcodes_value, locationsBarcodes_type, locationsBarcodes_notes, locationsBarcodes_added, users_userid) VALUES (?, ?, 'CODE_128', ?, ?, ?)")
    ->execute([$stores['workshop'], "LOC-WORKSHOP", "Above the workshop door", day(-300), $users['priya']]);

$clientList = [
    // key => [name, email, phone, website, address, notes]
    "millbrook" => ["Millbrook Players", "productions@millbrookplayers.org", "(630) 555-0131", "https://www.millbrookplayers.org", "c/o 14 Orchard Lane, Downers Grove, IL 60515", "Community theater group. Two shows a year, always in the community center."],
    "staldric" => ["St. Aldric High School", "facilities@staldric.org", "(773) 555-0152", null, "4100 N Moorland Avenue, Chicago, IL 60641", "School purchase orders needed before delivery."],
    "harbourside" => ["Harborside Arts Center", "technical@harborsidearts.org", "(414) 555-0184", "https://www.harborsidearts.org", "212 Wharf Street, Milwaukee, WI 53204", "Two spaces: the Main Stage (420 seats) and the Studio (90 seats). Load-in via the dock on Kinnick Street."],
    "pennine" => ["Prairie Line Events LLC", "ops@prairieline-events.com", "(312) 555-0115", "https://www.prairieline-events.com", "Suite 1400, 222 W Adler Street, Chicago, IL 60606", null],
    "calder" => ["Wolf Hollow Folk Festival", "production@wolfhollowfolk.org", "(815) 555-0140", "https://www.wolfhollowfolk.org", "The Old Mill Office, 18 Mill Race Road, Galena, IL 61036", "Three-day festival in July. Site access from County Road 9 only."],
    "northernlight" => ["Calloway Light Opera Company", "stagemanager@callowaylightopera.org", "(773) 555-0147", null, "1730 W Clarendon Court, Chicago, IL 60613", null],
    "greystone" => ["Greystone Conference Center", "events@greystonecc.com", "(630) 555-0170", "https://www.greystonecc.com", "1 Greystone Drive, Oak Brook, IL 60523", "Venue's own house PA is limited. Load in via the service road behind the ballroom."],
    "ashworth" => ["Ashworth & Pike LLP", "office.manager@ashworthpike.com", "(312) 555-0169", null, "Suite 2100, 140 S Dorrance Street, Chicago, IL 60603", "Corporate client: invoices to accounts payable with PO number."],
    "riverside" => ["Elmhaven United Methodist Church", "office@elmhavenumc.org", "(773) 555-0183", null, "2250 W Elmhaven Avenue, Chicago, IL 60618", null],
    "thornfield" => ["Thornfield University Student Government", "events@thornfieldsg.edu", "(312) 555-0198", "https://www.thornfieldsg.edu", "Student Union, Thornfield University, 900 W Thornfield Avenue, Chicago, IL 60607", "Student officers change every May."],
    "brightwater" => ["Brightwater Weddings", "hello@brightwaterweddings.com", "(630) 555-0161", "https://www.brightwaterweddings.com", "The Coach House, 41 Bramble Road, St. Charles, IL 60174", "Wedding planner. Usually wants uplighting and a small PA."],
    "kirkgate" => ["Copper Kettle Comedy Club", "bookings@copperkettlecomedy.com", "(773) 555-0125", null, "1841 N Corwin Avenue, Chicago, IL 60614", null],
    "oakhurst" => ["Oakhurst Elementary School PTA", "pta@oakhurstpta.org", "(708) 555-0118", null, "600 Oakhurst Avenue, Western Springs, IL 60558", null],
    "meridian" => ["Meridian Productions LLC", "production@meridianproductions.tv", "(312) 555-0102", "https://www.meridianproductions.tv", "Stage 4, Riverbend Studios, 2400 S Kedvale Avenue, Chicago, IL 60623", "TV production company. Payment on 45-day terms agreed by Rachel."],
    "sablerock" => ["Sable Rock Music LLC", "tour@sablerockmusic.com", "(615) 555-0184", null, "PO Box 3312, Nashville, TN 37203", "Band management. Tour manager: contact through the office."],
    "dalesway" => ["Halloran Freight Lines", "bookings@halloranfreight.com", "(708) 555-0150", null, "5600 W 73rd Place, Bedford Park, IL 60638", "Trucking company we use for long-distance deliveries."],
];
$clients = [];
foreach ($clientList as $key => [$name, $email, $phone, $website, $address, $notes]) {
    $clients[$key] = insert("clients", ["clients_name" => $name, "instances_id" => $instance, "clients_email" => $email, "clients_phone" => $phone,
        "clients_website" => $website, "clients_address" => $address, "clients_notes" => $notes, "clients_isCarrier" => $key === "dalesway" ? 1 : 0]);
}

// Vendors: who it buys and rents from, some of them the suppliers of the expenses below. One that is also a client is linked
// to it, and synced has the client's own details
$vendorList = [
    // key => [name, contact, email, phone, website, address, terms, notes]
    "bridgeport" => ["Bridgeport Stage Supply", "Nadia Okafor", "orders@bridgeportstagesupply.com", "(773) 555-0136", "https://www.bridgeportstagesupply.com", "3380 S Tilden Street, Chicago, IL 60609", "Net 30", "Tape, batteries, gel and hardware. Will-call orders are ready by noon."],
    "halvering" => ["Halvering Industrial Properties LLC", "Peter Lang", "leasing@halveringproperties.com", "(312) 555-0143", null, "2700 S Halvering Avenue, Suite 5, Chicago, IL 60608", "Due on the 1st", "Our landlord at the Chicago warehouse."],
    "kessler" => ["Kessler Lane AV Rentals", "Marcus Bell", "rentals@kesslerlaneav.com", "(847) 555-0176", "https://www.kesslerlaneav.com", "1190 Kessler Lane, Elk Grove Village, IL 60007", "Net 30", "First call for displays and LED wall. Order by 2pm for next-day pickup."],
    "lindqvist" => ["Lindqvist Insurance Agency", "Karin Lindqvist", "service@lindqvistinsurance.com", "(630) 555-0109", "https://www.lindqvistinsurance.com", "77 E Garnet Street, Naperville, IL 60540", "Due on receipt", null],
    "westside" => ["Westside Fleet Service", "Luis Romero", "service@westsidefleet.com", "(708) 555-0164", null, "4815 W Harlow Street, Cicero, IL 60804", "Net 15", "Services both box trucks. Drop off before 8am."],
];
$linkedVendorList = [
    // The client's key => [contact, terms, notes, synced]
    "ashworth" => ["Eleanor Pike", "Net 30", "Our attorneys: rental terms and contracts.", false],
    "dalesway" => ["Ray Halloran", "Net 15", "Long-distance trucking.", true],
    "harbourside" => ["Hannah Reyes", "Net 30", "We rent their dance floor and drapes between their shows.", false],
];
$vendors = [];
foreach ($vendorList as $key => [$name, $contact, $email, $phone, $website, $address, $terms, $notes]) {
    $vendors[$key] = insert("vendors", ["instances_id" => $instance, "vendors_name" => $name, "vendors_contactName" => $contact, "vendors_email" => $email, "vendors_phone" => $phone,
        "vendors_website" => $website, "vendors_address" => $address, "vendors_terms" => $terms, "vendors_notes" => $notes]);
}
foreach ($linkedVendorList as $key => [$contact, $terms, $notes, $synced]) {
    [$name, $email, $phone, $website, $address] = $clientList[$key];
    $vendors[$key] = insert("vendors", ["instances_id" => $instance, "vendors_name" => $name, "vendors_contactName" => $contact, "vendors_email" => $email, "vendors_phone" => $phone,
        "vendors_website" => $website, "vendors_address" => $address, "vendors_terms" => $terms, "vendors_notes" => $notes,
        "clients_id" => $clients[$key], "vendors_syncWithClient" => $synced, "vendors_isCarrier" => $key === "dalesway"]);
}

insert("clientsBrands", ["clients_id" => $clients['pennine'], "instances_id" => $instance, "clientsBrands_name" => "Midwest Business Awards", "clientsBrands_notes" => "Prairie Line's awards brand"]);
insert("clientsBrands", ["clients_id" => $clients['meridian'], "instances_id" => $instance, "clientsBrands_name" => "Kitchen Table", "clientsBrands_notes" => "Cookery format in development"]);

$venues = [];
$venues['harbourside'] = $location("Harborside Arts Center", $clients['harbourside'], "212 Wharf Street, Milwaukee, WI 53204");
$venues['harbourMain'] = $location("Main Stage", $clients['harbourside'], null, $venues['harbourside'], "Grid at 36 ft. 200A three-phase company switch stage left.");
$venues['harbourStudio'] = $location("The Studio", $clients['harbourside'], null, $venues['harbourside']);
$venues['millbrookHall'] = $location("Millbrook Community Center", $clients['millbrook'], "500 Church Street, Downers Grove, IL 60515", null, "No elevator. Stage is 16 ft wide.");
$venues['staldricHall'] = $location("St. Aldric High School Auditorium", $clients['staldric'], "4100 N Moorland Avenue, Chicago, IL 60641");
$venues['greystone'] = $location("Greystone Conference Center", $clients['greystone'], "1 Greystone Drive, Oak Brook, IL 60523");
$venues['greystoneBallroom'] = $location("Ballroom", $clients['greystone'], null, $venues['greystone'], "Seats 350 for dinner. Rigging points rated 500 lb.");
$venues['su'] = $location("Student Union Ballroom", $clients['thornfield'], "Student Union, Thornfield University, 900 W Thornfield Avenue, Chicago, IL 60607");
$venues['festival'] = $location("Wolf Hollow Festival Site", $clients['calder'], "Hartwell Farm, County Road 9, Galena, IL 61036", null, "Generator power only. Ground protection down to the main stage.");
$venues['kirkgate'] = $location("Copper Kettle Comedy Club", $clients['kirkgate'], "1841 N Corwin Avenue, Chicago, IL 60614");
$venues['riverside'] = $location("Elmhaven United Methodist Church", $clients['riverside'], "2250 W Elmhaven Avenue, Chicago, IL 60618");
$venues['grandHall'] = $location("Halvorsen Civic Auditorium", null, "300 S Portland Way, Chicago, IL 60606", null, "Ask for the house manager at the stage door.");
$venues['hartley'] = $location("Hollis Farm Barn", $clients['brightwater'], "3N200 Lowell Road, St. Charles, IL 60175");
$venues['salford'] = $location("Riverbend Studios Stage 4", $clients['meridian'], "2400 S Kedvale Avenue, Chicago, IL 60623");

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
// key => [manufacturer, model, category, day rate $, week rate $ (null: three days' rental), value $, mass kg (the app stores
//         kilograms and shows them in pounds), number of assets, store, units (for bulk/unserialized stock: one asset holding
//         this many), definable field names, description]
$kit = [
    "s4_26" => ["ETC", "Source Four 26° Ellipsoidal", "conventionals", 15, null, 450, 7.7, 12, "lighting", null, [], "575W HPL ellipsoidal with 26° lens tube. Supplied with C-clamp, safety cable and color frame."],
    "s4_36" => ["ETC", "Source Four 36° Ellipsoidal", "conventionals", 15, null, 450, 7.7, 8, "lighting", null, [], "575W HPL ellipsoidal with 36° lens tube."],
    "s4jr" => ["ETC", "Source Four Jr Zoom 25-50°", "conventionals", 12, null, 320, 5.4, 6, "lighting", null, [], "575W zoom ellipsoidal."],
    "rama" => ["ETC", "Source Four Fresnel", "conventionals", 18, null, 520, 7.3, 8, "lighting", null, [], "575W HPL fresnel with four-leaf barn doors."],
    "cantata" => ["Altman", "65Q 6-inch Fresnel", "conventionals", 10, null, 220, 4.1, 6, "lighting", null, [], null],
    "par64" => ["Altman", "PAR 64 (black)", "conventionals", 6, null, 85, 2.4, 1, "lighting", 24, [], "Bulk stock. 1kW MFL lamps fitted."],
    "colorado" => ["Chauvet", "COLORado 1-Quad Zoom", "led", 35, null, 1100, 6.6, 20, "lighting", null, [], "RGBW zoom wash, 7x15W."],
    "colorsource" => ["ETC", "ColorSource PAR", "led", 25, null, 650, 3.5, 12, "lighting", null, [], "Five-color LED PAR with diffuser."],
    "rogue" => ["Chauvet", "Rogue R2 Wash", "moving", 85, 255, 3300, 12.0, 6, "lighting", null, ["Serial number"], "19x15W RGBW moving head wash."],
    "aura" => ["Martin", "MAC Aura XB", "moving", 125, 375, 5800, 13.0, 6, "lighting", null, ["Serial number"], null],
    "t1" => ["Robe", "Robin T1 Profile", "moving", 225, 675, 14500, 33.5, 4, "lighting", null, ["Serial number"], "Theater-quiet LED profile with framing shutters."],
    "diablo" => ["Ayrton", "Diablo", "moving", 175, 525, 9500, 23.0, 4, "lighting", null, ["Serial number"], "Compact LED profile."],
    "ionxe" => ["ETC", "Ion Xe 20", "lxControl", 275, 825, 14000, 18.0, 1, "lighting", null, ["Serial number"], "With two monitors and a 20-fader wing."],
    "flx" => ["Zero88", "FLX S48", "lxControl", 95, 285, 3500, 9.5, 2, "lighting", null, ["Serial number"], null],
    "quartz" => ["Avolites", "Quartz", "lxControl", 175, 525, 7900, 12.0, 1, "lighting", null, ["Serial number"], null],
    "betapack" => ["ETC", "SmartPack Portable 12 x 1.2kW", "dimmers", 75, null, 2600, 15.9, 4, "lighting", null, [], "Twelve 1.2kW dimmers on stage pin outlets. 50A three-phase Cam-Lok input."],
    "mvs" => ["Le Maitre", "MVS Hazer", "lxAccessories", 85, null, 2200, 18.0, 2, "lighting", null, [], "Fluid charged per use."],
    "unique" => ["Look Solutions", "Unique 2.1 Hazer", "lxAccessories", 95, null, 2400, 15.0, 2, "lighting", null, [], null],
    "sq5" => ["Allen & Heath", "SQ-5 Digital Mixer", "desks", 250, 750, 5500, 14.0, 2, "sound", null, ["Serial number"], "48 channels, with a DX168 stage box."],
    "qu16" => ["Allen & Heath", "Qu-16", "desks", 125, 375, 2500, 13.0, 2, "sound", null, ["Serial number"], null],
    "cl5" => ["Yamaha", "CL5", "desks", 650, 1950, 32000, 36.0, 1, "sound", null, ["Serial number"], "With two Rio3224-D2 stage racks."],
    "m32" => ["Midas", "M32 Live", "desks", 175, 525, 4500, 21.0, 2, "sound", null, ["Serial number"], null],
    "e8" => ["d&b audiotechnik", "E8 Loudspeaker", "speakers", 55, null, 2900, 19.0, 8, "sound", null, [], "2-way passive, pairs with the D6 amplifier."],
    "b6" => ["d&b audiotechnik", "B6-SUB", "speakers", 75, null, 4300, 49.0, 4, "sound", null, [], null],
    "d6" => ["d&b audiotechnik", "D6 Amplifier", "amps", 85, null, 5200, 10.0, 4, "sound", null, ["Serial number"], "Two channels. Drives E8 or B6 setups."],
    "dxr12" => ["Yamaha", "DXR12 Active Speaker", "speakers", 50, null, 750, 19.3, 8, "sound", null, [], "1100W active 12-inch."],
    "sm58" => ["Shure", "SM58 Vocal Microphone", "mics", 8, null, 99, 0.3, 1, "sound", 24, [], "Bulk stock, with clip and bag."],
    "sm57" => ["Shure", "SM57 Instrument Microphone", "mics", 8, null, 99, 0.3, 1, "sound", 16, [], "Bulk stock."],
    "beta91" => ["Shure", "Beta 91A Boundary Microphone", "mics", 15, null, 249, 0.5, 6, "sound", null, [], null],
    "e904" => ["Sennheiser", "e904 Drum Microphone", "mics", 12, null, 159, 0.2, 6, "sound", null, [], "With MZH 908 B clip."],
    "ulxd" => ["Shure", "ULX-D Wireless Handheld (SM58)", "mics", 65, 195, 2100, 1.6, 8, "sound", null, ["Serial number", "Frequency"], "G50 band (470-534 MHz). With rack receiver."],
    "ew100" => ["Sennheiser", "ew 100 G4 Bodypack", "mics", 45, 135, 650, 0.4, 12, "sound", null, ["Serial number", "Frequency"], "A1 band (470-516 MHz)."],
    "dpa" => ["DPA", "4066 Headset Microphone", "mics", 35, 105, 600, 0.1, 12, "sound", null, [], "Beige. Wired for Sennheiser bodypacks."],
    "prodi" => ["Radial Engineering", "ProDI Passive DI Box", "soundAccessories", 8, null, 99, 1.0, 1, "sound", 12, [], "Bulk stock."],
    "cs702" => ["Clear-Com", "CS-702 Master Station", "commsSystems", 75, 225, 2500, 5.0, 1, "video", null, ["Serial number"], null],
    "rs701" => ["Clear-Com", "RS-701 Beltpack", "commsSystems", 15, null, 450, 0.6, 8, "video", null, [], null],
    "cc300" => ["Clear-Com", "CC-300 Single-Ear Headset", "commsSystems", 8, null, 220, 0.3, 1, "video", 10, [], "Bulk stock."],
    "dp1400" => ["Motorola", "CP200d Two-Way Radio", "radios", 10, 30, 450, 0.4, 12, "video", null, ["Serial number"], "With earpiece and spare battery."],
    "rz120" => ["Panasonic", "PT-RZ120 Laser Projector", "displays", 650, 1950, 29500, 22.5, 2, "video", null, ["Serial number"], "12,000 lumens, WUXGA. Standard zoom lens."],
    "qm55" => ["Samsung", "QM55R 55\" Display", "displays", 125, 375, 1500, 22.0, 6, "video", null, [], "With floor stand."],
    "atem" => ["BlackMagic", "ATEM Mini Pro", "visionMixers", 50, null, 300, 1.0, 2, "video", null, [], null],
    "z190" => ["Sony", "PXW-Z190 Camcorder", "cameras", 175, 525, 4800, 2.2, 2, "video", null, ["Serial number"], "With tripod and two batteries."],
    "fastfold" => ["Da-Lite", "Fast-Fold 10ft 16:9 Screen", "displays", 85, null, 1500, 28.0, 2, "video", null, [], "Front and rear projection surfaces."],
    "macbook" => ["Apple", "MacBook Pro 14\" (QLab)", "computers", 95, 285, 2400, 1.6, 2, "video", null, ["Serial number"], "QLab 5 license installed."],
    "h30v" => ["Tomcat", "12in Box Truss 10ft", "rigging", 25, null, 550, 13.6, 1, "staging", 20, [], "Bulk stock."],
    "f34" => ["Global Truss", "F34 Truss 8ft", "rigging", 20, null, 420, 11.8, 12, "staging", null, [], null],
    "lodestar" => ["Columbus McKinnon", "Lodestar 1 Ton Chain Hoist", "rigging", 85, 255, 3800, 52.0, 4, "staging", null, ["Serial number", "Inspection due"], "With 60 ft of chain."],
    "trigger" => ["Altman", "C-Clamp", "rigging", 1, null, 18, 0.5, 1, "staging", 100, [], "Bulk stock."],
    "bond" => ["City Theatrical", "Safety Cable 24in", "rigging", 0.5, null, 9, 0.2, 1, "staging", 100, [], "Bulk stock."],
    "serge" => ["Rosebrand", "Black Velour Drape 20ft x 10ft", "drapes", 30, null, 650, 9.0, 10, "staging", null, [], "Inherently flame-retardant, with tie lines."],
    "litedeck" => ["StageRight", "Staging Deck 4ft x 8ft", "rigging", 45, null, 900, 41.0, 1, "staging", 24, [], "Bulk stock. Legs at 8, 16 and 24 inches."],
    "psl63" => ["Motion Labs", "100A Three-Phase Distro", "power", 150, null, 3800, 30.0, 3, "power", null, ["Inspection due"], "Cam-Lok input. Outputs: 6 x L21-20, 12 x 20A Edison."],
    "16a25" => ["Lex", "Stage Pin Extension 50ft", "power", 5, null, 85, 5.4, 1, "power", 40, [], "Bulk stock. 12/3 SO cable."],
    "13a10" => ["Lex", "Edison Extension 25ft", "power", 3, null, 35, 2.0, 1, "power", 30, [], "Bulk stock."],
    "dmx10" => ["Whirlwind", "5-Pin DMX Cable 25ft", "cables", 3, null, 45, 0.9, 1, "power", 40, [], "Bulk stock."],
    "xlr10" => ["Whirlwind", "XLR Microphone Cable 25ft", "cables", 3, null, 35, 0.8, 1, "power", 60, [], "Bulk stock."],
    "peli" => ["Pelican", "1650 Protector Case", "cases", 10, null, 400, 15.0, 6, "workshop", null, [], null],
    "zarges" => ["Werner", "8ft Fiberglass Stepladder", "access", 20, null, 350, 12.0, 2, "staging", null, ["Last inspected"], null],
    "genie" => ["Genie", "AWP-30S Personnel Lift", "access", 175, 525, 13500, 380.0, 1, "staging", null, ["Serial number", "Inspection due"], "30 ft platform height. Trained, authorized operators only."],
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
                "Frequency" => sprintf("%.3f MHz", 482.125 + $n * 0.425),
                "Inspection due", "Last inspected" => date("M Y", strtotime(sprintf("%+d months", ($n * 2) % 7 + 1))),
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
// A desk rented out at a lower rate because it is the older of the two
$db->prepare("UPDATE assets SET assets_dayRate = ?, assets_weekRate = ?, assets_notes = ? WHERE assets_id = ?")->execute([p(125), p(375), "Older unit: rented at a reduced rate.", $assets['m32'][1]['id']]);

// Groups of assets that go out together
$groups = [
    "Theater rig A" => ["Standard theater package: ellipsoidals, fresnels, dimming and the Ion.", ["s4_26" => 8, "rama" => 6, "betapack" => 3, "ionxe" => 1]],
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
        "payments" => [[1, "full", -20, "Check", "Check #1042"]]],
    "ashworth" => ["name" => "Ashworth & Pike Annual Dinner", "client" => "ashworth", "venue" => "greystoneBallroom", "status" => "Closed", "days" => [-36, -35, -35, -34],
        "manager" => "rachel", "invoiced" => -33, "invoiceNotes" => "PO 4500018273",
        "kit" => [["colorsource", 10, "Stored"], ["e8", 4, "Stored"], ["d6", 2, "Stored"], ["qu16", 1, "Stored"], ["ulxd", 4, "Stored"], ["qm55", 2, "Stored"], ["macbook", 1, "Stored"]],
        "payments" => [[4, "Crew: 2 technicians x 14 hours", p(45), 28], [1, "full", -6, "ACH", "AP-4500018273"]],
        "crew" => [["tom", "Lighting technician"], ["megan", "Sound engineer"]]],
    "freshers" => ["name" => "Thornfield Welcome Week Ball", "client" => "thornfield", "venue" => "su", "status" => "Closed", "days" => [-34, -33, -33, -32],
        "invoiced" => -31, "terms" => 14,
        "kit" => [["rogue", 6, "Stored"], ["colorado", 8, "Stored"], ["quartz", 1, "Stored"], ["unique", 1, "Stored"], ["e8", 4, "Stored"], ["b6", 2, "Stored"], ["d6", 2, "Stored"], ["m32", 1, "Stored"], ["sm58", 6, "Stored"]],
        "payments" => [[2, "Haze fluid (1 gallon)", p(55), 1], [1, "half", -40, "Card", "Deposit"]],
        "crew" => [["tom", "Lighting operator"], ["sophie", "Sound engineer"], ["callum", "Lighting technician"]]],
    "kirkgate" => ["name" => "Copper Kettle Comedy Club: PA while theirs is repaired", "client" => "kirkgate", "venue" => "kirkgate", "status" => "Closed", "type" => "dry", "days" => [-24, -24, -12, -11],
        "financeDays" => 0, "financeWeeks" => 2, "invoiced" => -10,
        "kit" => [["dxr12", 2, "Stored"], ["qu16", 1, "Stored"], ["sm58", 4, "Stored"], ["xlr10", 6, "Stored"]],
        "payments" => [[1, "full", -3, "ACH", "CKC-0912"]]],
    "summit" => ["name" => "Midwest Retail Summit", "client" => "greystone", "venue" => "greystoneBallroom", "status" => "Returned", "days" => [-12, -11, -10, -9],
        "manager" => "rachel", "invoiced" => -8, "description" => "Two-day conference with breakout sessions.",
        "kit" => [["rz120", 2, "Unpacked"], ["fastfold", 2, "Unpacked"], ["atem", 1, "Awaiting Check-in"], ["z190", 2, "Awaiting Check-in"], ["e8", 4, "Unpacked"], ["d6", 2, "Unpacked"], ["sq5", 1, "Case opened"], ["ulxd", 6, "Awaiting Check-in"], ["dpa", 4, "Awaiting Check-in"], ["ew100", 4, "Awaiting Check-in"], ["colorsource", 12, "Unpacked"]],
        "payments" => [[3, "4 x 65\" displays, with stands", p(175), 4], [4, "Crew: video switcher operator, 2 days", p(650), 2]],
        "crew" => [["aisha", "Video switcher operator"], ["megan", "Sound engineer"], ["tom", "Lighting and rigging"]]],
    "pta" => ["name" => "Oakhurst PTA Summer Fair", "client" => "oakhurst", "status" => "Cancelled", "type" => "dry", "days" => [-20, -20, -20, -20], "kit" => [["dxr12", 2, null], ["sm58", 2, null]]],
    // Out now
    "carol" => ["name" => "A Christmas Carol", "client" => "harbourside", "venue" => "harbourMain", "status" => "Dispatched", "days" => [-8, -4, 12, 13], "financeDays" => 0, "financeWeeks" => 3,
        "manager" => "daniel", "description" => "Harborside's holiday show: 24 performances including student matinees. Rig stays in for the run.",
        "deliveryNotes" => "Deliver to the dock on Kinnick Street before 9am. Ask for Hannah, the production manager.", "discount" => 10,
        "kit" => [["s4_26", 4, "Dispatched"], ["s4_36", 8, "Dispatched"], ["s4jr", 6, "Dispatched"], ["t1", 4, "Dispatched"], ["aura", 6, "Dispatched"], ["ionxe", 1, "Dispatched"], ["betapack", 2, "Dispatched"], ["mvs", 1, "Dispatched"],
            ["ew100", 12, "Dispatched"], ["dpa", 12, "Dispatched"], ["cl5", 1, "Dispatched"], ["dmx10", 20, "Dispatched"], ["cs702", 1, "Dispatched"], ["rs701", 6, "Dispatched"], ["cc300", 6, "Dispatched"], ["peli", 2, "Dispatched"]],
        "payments" => [[1, "half", -9, "ACH", "HAC-PO-2291"], [2, "Gaffer tape 2in black", p(24), 6], [2, "Lee 201 Full CT Blue, sheet", p(9), 10]],
        "crew" => [["tom", "Production electrician"], ["callum", "Lighting programmer"], ["megan", "A1"], ["sophie", "A2 / RF technician"]]],
    "matinees" => ["name" => "A Christmas Carol: Student Matinees", "client" => "harbourside", "venue" => "harbourMain", "status" => "Dispatched", "days" => [-2, -1, 9, 9],
        "parent" => "carol", "financeDays" => 0, "financeWeeks" => 2, "description" => "Extra gear for the audio-described matinees.", "discount" => 10,
        "kit" => [["beta91", 2, "Dispatched"], ["dp1400", 6, "Dispatched"]]],
    "pilot" => ["name" => "Kitchen Table: TV Pilot", "client" => "meridian", "venue" => "salford", "status" => "Dispatched", "type" => "dry", "days" => [-2, -1, 2, 3],
        "invoiceNotes" => "45-day terms agreed.", "address" => "warehouse",
        "kit" => [["colorado", 4, "Dispatched"], ["qm55", 4, "Dispatched"], ["atem", 1, "Dispatched"], ["dp1400", 6, "Dispatched"], ["16a25", 8, "Dispatched"], ["13a10", 10, "Dispatched"]]],
    "tour" => ["name" => "Sable Rock Midwest Winter Tour", "client" => "sablerock", "status" => "Dispatched", "type" => "dry", "days" => [-10, -9, 19, 20], "financeDays" => 0, "financeWeeks" => 4,
        "description" => "Monitor package and comms for 14 dates. Picked up by Halloran Freight Lines.", "manager" => "megan",
        "kit" => [["m32", 1, "Dispatched", ["comment" => "Older unit at the reduced rate"]], ["sm57", 8, "Dispatched"], ["sm58", 6, "Dispatched"], ["e904", 4, "Dispatched"], ["prodi", 6, "Dispatched"], ["xlr10", 24, "Dispatched"], ["peli", 2, "Dispatched", ["hidden" => 1, "comment" => "Cases: not shown on the quote"]]],
        "payments" => [[1, "full", -12, "ACH", "SRM-TOUR-WINTER"]]],
    // Going out today
    "showcase" => ["name" => "Copper Kettle Holiday Showcase", "client" => "kirkgate", "venue" => "kirkgate", "status" => "Prep", "type" => "dry", "days" => [0, 0, 0, 1], "outTime" => "14:00", "backTime" => "11:00",
        "kit" => [["dxr12", 2, "Packed"], ["sm58", 3, "Packed"], ["qu16", 1, "Tested"], ["xlr10", 6, "Packed"]]],
    // Coming up
    "pirates" => ["name" => "The Pirates of Penzance", "client" => "northernlight", "venue" => "grandHall", "status" => "Prep", "days" => [2, 4, 9, 10],
        "description" => "Calloway Light Opera's winter production. Six performances.", "manager" => "daniel",
        "kit" => [["s4_26", 8, "Packed"], ["rama", 2, "Picked"], ["colorado", 8, "Tested"], ["rogue", 4, "Prepping"], ["flx", 1, "Packed"], ["betapack", 2, "Picked"], ["ulxd", 2, "Pending pick"], ["beta91", 2, "Pending pick"], ["m32", 1, "Tested"], ["dxr12", 4, "Picked"], ["dmx10", 12, "Packed"], ["serge", 6, "Pending pick"]],
        "payments" => [[1, "half", -5, "ACH", "CLOC-PIRATES-DEP"]],
        "crew" => [["tom", "Lighting designer"], ["callum", "Lighting operator"], ["sophie", "Sound engineer"]],
        "vacancies" => [["Stage crew", "Load-in and load-out on the first and last days, plus running crew for the six shows.", 2]]],
    "carols" => ["name" => "Elmhaven Christmas Carol Service", "client" => "riverside", "venue" => "riverside", "status" => "Confirmed", "type" => "dry", "days" => [4, 5, 5, 6], "discount" => 15,
        "kit" => [["qu16", 1, null], ["dxr12", 2, null], ["sm58", 4, null], ["beta91", 1, null], ["xlr10", 8, null], ["13a10", 4, null]],
        "invoiceNotes" => "Charity discount applied."],
    "party" => ["name" => "Greystone Holiday Party Nights", "client" => "greystone", "venue" => "greystoneBallroom", "status" => "Confirmed", "days" => [5, 6, 7, 8], "manager" => "rachel",
        "kit" => [["diablo", 4, null], ["colorado", 8, null], ["quartz", 1, null], ["unique", 1, null], ["e8", 4, null], ["b6", 2, null], ["d6", 2, null], ["sq5", 1, null], ["ulxd", 2, null], ["litedeck", 8, null]],
        "crew" => [["megan", "Sound engineer"]],
        "vacancies" => [["Lighting operator", "Running the Quartz for two party nights: busking to the DJ, plus the awards walk-ups.", 1]]],
    "pat" => ["name" => "Warehouse: Annual Electrical Safety Testing", "status" => "Confirmed", "type" => "internal", "days" => [8, 8, 9, 9], "manager" => "priya",
        "description" => "Test everything in Bay D before the January rush. Book the gear onto this project so nobody rents it out.",
        "kit" => [["16a25", 20, null], ["13a10", 20, null], ["psl63", 2, null]],
        "crew" => [["priya", "Tester"], ["tom", "Tester"]]],
    "wedding" => ["name" => "Hartley & Moss Wedding", "client" => "brightwater", "venue" => "hartley", "status" => "Confirmed", "days" => [14, 15, 15, 16],
        "kit" => [["colorsource", 12, null], ["dxr12", 2, null], ["ulxd", 2, null], ["qu16", 1, null]],
        "payments" => [[1, "half", -14, "Card", "Deposit"]],
        "vacancies" => [["Sound and lighting technician", "Rig uplighting in the barn, look after the speeches and hand over to the band.", 1]]],
    "studio" => ["name" => "Meridian Studio Rental (January)", "client" => "meridian", "venue" => "salford", "status" => "Quote Sent", "type" => "dry", "days" => [24, 25, 36, 37], "financeDays" => 0, "financeWeeks" => 2,
        "kit" => [["colorado", 8, null], ["z190", 2, null], ["qm55", 4, null]]],
    "oliver" => ["name" => "Oliver!", "client" => "staldric", "venue" => "staldricHall", "status" => "Quote Sent", "days" => [58, 61, 64, 65], "created" => -6,
        "description" => "Spring school production. Quote includes a schools discount.", "discount" => 20,
        "kit" => [["s4_26", 6, null], ["rama", 6, null], ["colorsource", 6, null], ["flx", 1, null], ["betapack", 2, null], ["ew100", 12, null], ["dpa", 12, null], ["sq5", 1, null], ["e8", 2, null], ["d6", 1, null]],
        "quote" => true],
    "awards" => ["name" => "Midwest Business Awards", "client" => "pennine", "venue" => "grandHall", "status" => "Targeted", "days" => [30, 31, 31, 32], "manager" => "rachel", "created" => -3,
        "description" => "Black-tie awards dinner for 400. Waiting for their brief."],
    "graduation" => ["name" => "Thornfield Commencement Ball", "client" => "thornfield", "venue" => "su", "status" => "Added to RMS", "days" => [175, 176, 176, 177], "created" => -1],
    "folk" => ["name" => "Wolf Hollow Folk Festival 2027", "client" => "calder", "venue" => "festival", "status" => "Quote Sent", "days" => [196, 198, 200, 201], "created" => -12, "manager" => "rachel",
        "description" => "Main stage and the Barn stage. Generator power supplied by the festival.",
        "kit" => [["e8", 8, null], ["b6", 4, null], ["d6", 4, null], ["sq5", 2, null], ["sm58", 12, null], ["sm57", 10, null], ["e904", 6, null], ["prodi", 8, null], ["rogue", 6, null], ["colorado", 12, null], ["quartz", 1, null], ["h30v", 16, null], ["lodestar", 4, null], ["psl63", 2, null]]],
    "launch" => ["name" => "Prairie Line Events: Product Launch", "client" => "pennine", "status" => "Lead Lost", "days" => [-3, -3, -3, -3], "created" => -40],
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
    ->execute([p(350), "Staging package price", $projects['party'], $assets['litedeck'][0]['id']]);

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
    if ($name === "Sound and radio mics") insert("projectsQuoteLines", ["projects_id" => $projects['oliver'], "projectsQuoteSections_id" => $section, "projectsQuoteLines_text" => "Radio mic fitting session with the cast (2 hours)", "projectsQuoteLines_quantity" => 1, "projectsQuoteLines_price" => p(175), "projectsQuoteLines_rank" => 1]);
}
insert("projectsQuoteLines", ["projects_id" => $projects['oliver'], "projectsQuoteSections_id" => null, "projectsQuoteLines_text" => "Delivery and pickup", "projectsQuoteLines_quantity" => 1, "projectsQuoteLines_price" => p(150), "projectsQuoteLines_rank" => 2]);

// Crew, and the vacancies and their applications
foreach ($projectList as $key => $p) {
    foreach ($p['crew'] ?? [] as $rank => [$person, $role]) {
        insert("crewAssignments", ["users_userid" => $users[$person], "projects_id" => $projects[$key], "crewAssignments_role" => $role, "crewAssignments_rank" => $rank + 1]);
    }
    foreach ($p['vacancies'] ?? [] as [$name, $description, $slots]) {
        $vacancy = insert("projectsVacantRoles", ["projects_id" => $projects[$key], "projectsVacantRoles_name" => $name, "projectsVacantRoles_description" => $description,
            "projectsVacantRoles_personSpecification" => "Experience in theater or live events. Own car, as the venue is outside downtown.",
            "projectsVacantRoles_open" => 1, "projectsVacantRoles_showPublic" => 0, "projectsVacantRoles_added" => day(-6, "10:00"), "projectsVacantRoles_deadline" => day(max(1, $p['days'][0] - 2), "17:00"),
            "projectsVacantRoles_slots" => $slots, "projectsVacantRoles_slotsFilled" => 0, "projectsVacantRoles_collectPhone" => 1]);
        $vacancies[$key] = $vacancy;
    }
}
insert("crewAssignments", ["users_userid" => null, "projects_id" => $projects['party'], "crewAssignments_personName" => "Gary Whelan (DJ, booked by venue)", "crewAssignments_role" => "DJ", "crewAssignments_rank" => 2]);
insert("projectsVacantRolesApplications", ["projectsVacantRoles_id" => $vacancies['party'], "users_userid" => $users['callum'], "projectsVacantRolesApplications_phone" => "(773) 555-0112",
    "projectsVacantRolesApplications_applicantComment" => "Free both nights. I ran the Quartz for the Welcome Week Ball.", "projectsVacantRolesApplications_submitted" => day(-2, "19:42"), "projectsVacantRolesApplications_status" => 0]);
insert("projectsVacantRolesApplications", ["projectsVacantRoles_id" => $vacancies['party'], "users_userid" => $users['aisha'], "projectsVacantRolesApplications_phone" => "(773) 555-0194",
    "projectsVacantRolesApplications_applicantComment" => "Available for the first night only.", "projectsVacantRolesApplications_submitted" => day(-1, "08:15"), "projectsVacantRolesApplications_status" => 0]);
insert("projectsVacantRolesApplications", ["projectsVacantRoles_id" => $vacancies['pirates'], "users_userid" => $users['aisha'], "projectsVacantRolesApplications_phone" => "(773) 555-0194",
    "projectsVacantRolesApplications_applicantComment" => null, "projectsVacantRolesApplications_submitted" => day(-3, "12:05"), "projectsVacantRolesApplications_status" => 0]);

// Notes and quick comments
$notes = [
    ["carol", "Rig notes", "<p>FOH pipe at 30 ft. Booms are the venue's own. Spare DMX terminators and a T1 fan unit in the Pelican case.</p>", "tom"],
    ["carol", "Radio mic plot", "<p>Channels 1 to 12 as per the cast list. Scrooge (ch 1) has a spare pack on the prompt desk.</p>", "megan"],
    ["pirates", "Load-in plan", "<p>Truck leaves at 7:30am. Auditorium access from 9am. Focus from 2pm with the LD.</p>", "daniel"],
    ["summit", "Damage on return", "<p>One Fast-Fold leg bent: booked into the workshop.</p>", "priya"],
];
foreach ($notes as [$project, $title, $text, $person]) insert("projectsNotes", ["projectsNotes_title" => $title, "projectsNotes_text" => $text, "projectsNotes_userid" => $users[$person], "projects_id" => $projects[$project]]);
$comments = [
    ["carol", "Hannah confirmed the load-in time for Monday.", "daniel", -10, "16:12"], ["carol", "All radio mics tested and packed.", "megan", -9, "17:40"],
    ["carol", "Delivered and signed for at the dock.", "tom", -8, "09:05"], ["pirates", "Deposit received, thank you CLOC!", "james", -5, "11:20"],
    ["pirates", "Can we add a second follow spot? Waiting to hear.", "daniel", -1, "15:48"], ["freshers", "Chased the balance by email.", "james", -6, "10:02"],
];
foreach ($comments as [$project, $text, $person, $days, $time]) {
    insert("auditLog", ["auditLog_actionType" => "QUICKCOMMENT", "auditLog_actionTable" => "projects", "auditLog_actionData" => $text, "auditLog_timestamp" => day($days, $time), "users_userid" => $users[$person], "projects_id" => $projects[$project]]);
}

// Where the kit out on rental is: its latest movement is to the project, as the Dispatched status would record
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
    ["Fast-Fold leg bent", "Bent leg on the Fast-Fold frame after the Midwest Retail Summit. Needs a replacement leg from Da-Lite.", [$assets['fastfold'][1]['id']], "priya", "priya", 4, $waitingForParts, -8, 6, true, true, p(145)],
    ["Robin T1 fan noise", "Fan louder than the others in quiet mode. Check and clean before the next theater rental.", [$assets['t1'][2]['id']], "tom", "tom", 5, 1, -15, 20, true, false, null],
    ["Annual inspection: chain hoists", "Annual periodic inspection of all four Lodestars by the certified inspector.", array_column($assets['lodestar'], 'id'), "priya", "priya", 7, 1, -2, 12, false, false, p(450)],
    ["ULX-D handheld drops out", "Reported by Megan at the summit: drops out near the stage left wall. Try a new battery door and rescan.", [$assets['ulxd'][5]['id']], "megan", "megan", 3, 1, -9, 2, true, true, null],
    ["Replace DMX connector", "Pin 3 loose on one of the 25ft DMX cables.", [$assets['dmx10'][0]['id']], "callum", "tom", 6, 2, -30, null, false, false, p(8)],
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
    [0, "priya", "Ordered a replacement leg from Da-Lite. Five business days.", -7, "11:02"],
    [0, "daniel", "We need both screens for the Meridian studio rental in January, so it needs to be back by then.", -6, "09:40"],
    [0, "priya", "Dispatch note received: the leg arrives on Monday.", -1, "14:25"],
    [1, "tom", "Cleaned the fans. Still slightly louder: will swap the fan unit if it gets worse.", -12, "16:30"],
    [4, "tom", "Re-terminated. Tested fine.", -29, "15:10"],
];
foreach ($messages as [$job, $person, $text, $days, $time]) insert("maintenanceJobsMessages", ["maintenanceJobs_id" => $maintenanceJobs[$job], "maintenanceJobsMessages_timestamp" => day($days, $time), "users_userid" => $users[$person], "maintenanceJobsMessages_text" => $text]);
// A hold: the access platform warns whoever books or sends it out that it needs a trained operator
insert("assetHolds", ["instances_id" => $instance, "assets_id" => $assets['genie'][0]['id'], "assetHolds_reason" => "A trained aerial lift operator must be booked with it", "assetHolds_assignMode" => "WARN", "assetHolds_dispatchMode" => "WARN", "assetHolds_overridable" => 1, "users_userid" => $users['priya']]);

// ---------------------------------------------------------------------------------------------------------------
// Training
// ---------------------------------------------------------------------------------------------------------------
$modules = [
    ["Warehouse induction", "Everything you need before your first shift in the warehouse.", "Find your way around the warehouse\nKnow the fire exits and first aid points\nPrep, test and pack a job the Wrenfold way",
        [["Welcome", "<p>Welcome to Wrenfold Stage Rentals. This module takes about 20 minutes. Work through each step and mark it complete.</p>", 2],
         ["Fire safety and first aid", "<p>Fire exits are at the loading bay and beside the workshop. The first aid kit is in the office; Priya and Tom are trained in first aid and CPR.</p>", 5],
         ["Prepping a job", "<p>Pick from the pick list on the project's <strong>Asset Dispatch</strong> tab, scan each item as you test it, and move it to <em>Packed</em> when it is in its case.</p>", 10],
         ["Returns and faults", "<p>Anything faulty on return gets a red tag and a maintenance job, before it goes back on the shelf.</p>", 5]]],
    ["Radio microphones", "Fitting, testing and looking after headset and handheld radio mics.", "Fit a headset microphone safely\nCheck frequencies and battery levels\nClean and store radio mic packs",
        [["Fitting a headset", "<p>Always fit the headset with the performer, never for them. Tape at the cheek and behind the ear.</p>", 10],
         ["Frequencies", "<p>Coordinate frequencies in the 470-608 MHz range, clear of the local TV channels. Scan before every show and check against the venue's own systems.</p>", 8]]],
    ["Working at height", "Ladders, access platforms and rigging from the ground.", "Choose the right access equipment\nInspect a ladder before use",
        [["Choosing access equipment", "<p>Use the Genie for anything above 12 ft. Ladders are for short-duration work only.</p>", 10]]],
];
foreach ($modules as $i => [$name, $description, $objectives, $steps]) {
    $module = insert("modules", ["instances_id" => $instance, "users_userid" => $users['priya'], "modules_name" => $name, "modules_description" => $description, "modules_learningObjectives" => $objectives, "modules_show" => 1, "modules_type" => $i === 1 ? 2 : 1]); // Radio mics is hybrid: online, then certified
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
// Its content is a list of cards, as the page editor (cms/edit.php) saves it
$handbook = fn(string $mileage) => json_encode(["cards" => [
    ["width" => 6, "type" => "custom", "title" => "Timesheets", "color" => "primary", "outline" => true, "content" => "<p>Submit your hours in the crew app by <strong>Monday at noon</strong> each week. Overtime starts after 10 hours on site.</p>"],
    ["width" => 6, "type" => "custom", "title" => "Travel", "color" => "info", "outline" => true, "content" => "<p>Mileage is paid at $mileage a mile from the Chicago warehouse. Parking and tolls are paid back with a receipt.</p>"],
    ["width" => 12, "type" => "custom", "title" => "Kit care", "color" => "warning", "outline" => true, "content" => "<p>Anything damaged on a job gets a red tag and a maintenance job before it goes back on the shelf. Never coil cable around your elbow.</p>"],
]]);
insert("cmsPagesDrafts", ["cmsPages_id" => $page, "users_userid" => $users['rachel'], "cmsPagesDrafts_timestamp" => day(-90, "09:00"), "cmsPagesDrafts_revisionID" => 1, "cmsPagesDrafts_changelog" => "First version", "cmsPagesDrafts_data" => $handbook("65 cents")]);
insert("cmsPagesDrafts", ["cmsPages_id" => $page, "users_userid" => $users['rachel'], "cmsPagesDrafts_timestamp" => day(-30, "09:00"), "cmsPagesDrafts_revisionID" => 2, "cmsPagesDrafts_changelog" => "Updated travel rates", "cmsPagesDrafts_data" => $handbook("70 cents")]);
foreach (["tom" => -20, "megan" => -12, "callum" => -3, "sophie" => -1] as $person => $days) insert("cmsPagesViews", ["cmsPages_id" => $page, "users_userid" => $users[$person], "cmsPagesViews_timestamp" => day($days, "08:30"), "cmsPages_type" => 1]);
// Freelance crew see the handbook in place of the dashboard (Settings > Dashboards by role)
$db->prepare("UPDATE instancePositions SET cmsPages_id = ? WHERE instancePositions_id = ?")->execute([$page, $positions['freelance']]);
// The public site is on, with the crew vacancies on it, so they can be embedded in the business's website
$db->prepare("UPDATE instances SET instances_publicConfig = ? WHERE instances_id = ?")->execute([json_encode(["enabled" => true, "enableVacancies" => true, "showVacancyClients" => true]), $instance]);
$db->prepare("UPDATE projectsVacantRoles SET projectsVacantRoles_showPublic = 1")->execute();

// The business's dashboard for everyone, with the widgets the docs show
insert("dashboardLayouts", ["instances_id" => $instance, "users_userid" => null, "instancePositions_id" => null, "dashboardLayouts_layout" => json_encode([
    ["widget" => "notice", "width" => "full"], ["widget" => "todayAgenda", "width" => "third"], ["widget" => "goingOut", "width" => "third"], ["widget" => "needsAttention", "width" => "third"],
    ["widget" => "myProjects", "width" => "third"], ["widget" => "moneyOwed", "width" => "third"], ["widget" => "quickActions", "width" => "third"],
    ["widget" => "projectCalendar", "width" => "full"],
])]);

// Overheads and a loan, for the finance reports
foreach ([
    [-40, "Rent", "Warehouse rent: 2741 S Halvering", "Halvering Industrial Properties LLC", "RENT-NOV", 6800], [-10, "Rent", "Warehouse rent: 2741 S Halvering", "Halvering Industrial Properties LLC", "RENT-DEC", 6800],
    [-25, "Vehicles", "Box truck service", "Westside Fleet Service", "WFS-88213", 685.4], [-18, "Consumables", "Gaffer tape and batteries", "Bridgeport Stage Supply", "BSS-30914", 412.8],
    [-5, "Insurance", "Equipment insurance (monthly)", "Lindqvist Insurance Agency", "LIA-2026-12", 540],
] as [$days, $category, $description, $supplier, $reference, $amount]) {
    insert("expenses", ["instances_id" => $instance, "expenses_date" => dateOnly($days), "expenses_category" => $category, "expenses_description" => $description, "expenses_supplier" => $supplier, "expenses_reference" => $reference, "expenses_amount" => p($amount), "users_userid" => $users['james']]);
}
$loan = insert("liabilities", ["instances_id" => $instance, "liabilities_name" => "Moving light finance", "liabilities_type" => "LOAN", "liabilities_lender" => "Lakefront Equipment Finance", "liabilities_amount" => p(48000),
    "liabilities_startDate" => dateOnly(-400), "liabilities_interestRate" => 7.4, "liabilities_repaymentAmount" => p(1450), "liabilities_repaymentFrequency" => "MONTHLY", "liabilities_firstRepaymentDate" => dateOnly(-370), "liabilities_reference" => "LEF-77310"]);
for ($month = 12; $month >= 1; $month--) insert("liabilityTransactions", ["liabilities_id" => $loan, "liabilityTransactions_date" => date("Y-m-d", strtotime("-$month months")), "liabilityTransactions_type" => "REPAYMENT", "liabilityTransactions_amount" => p(1450), "liabilityTransactions_interest" => p(300 - $month * 3)]);

// Sales, subrentals and staff costs have set amounts. What the client paid depends on the project's total, so those payments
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
                "payments_date" => day(min(-1, $p['days'][0]), "12:00"), "payments_supplier" => $type === 3 ? "Kessler Lane AV Rentals" : null, "projects_id" => $projects[$key]]);
        }
    }
}
$db->prepare("UPDATE projects SET carrierClients_id = ?, projects_trackingReference = ? WHERE projects_id = ?")->execute([$clients['dalesway'], "HFL-204187", $projects['tour']]);

// Two subrentals from Kessler Lane: the summit's displays, which came, went back and have been billed, and an LED wall that is booked
// for the holiday party
$kesslerOrders = [
    // [number, project, status, ordered, line, quantity, rate, [picked up, due back]]
    [1001, "summit", "closed", -20, "65\" display with floor stand", 4, p(120), [-12, -9]],
    [1002, "party", "confirmed", -4, "LED wall panel, 2.6 mm pitch, 500 x 500 mm", 24, p(38), [5, 8]],
];
[$kesslerName, $kesslerContact, $kesslerEmail, $kesslerPhone, , $kesslerAddress, $kesslerTerms] = $vendorList['kessler'];
foreach ($kesslerOrders as [$number, $project, $status, $ordered, $description, $quantity, $rate, [$from, $until]]) {
    $came = $status === "closed";
    $order = insert("purchaseOrders", ["instances_id" => $instance, "purchaseOrders_type" => "subrental", "purchaseOrders_status" => $status, "purchaseOrders_statusBefore" => $came ? "received" : null,
        "projects_id" => $projects[$project], "vendors_id" => $vendors['kessler'], "purchaseOrders_payeeName" => $kesslerName, "purchaseOrders_payeeContact" => $kesslerContact,
        "purchaseOrders_payeeAddress" => $kesslerAddress, "purchaseOrders_payeeEmail" => $kesslerEmail, "purchaseOrders_payeePhone" => $kesslerPhone, "locations_id" => $warehouse,
        "purchaseOrders_orderDate" => dateOnly($ordered), "purchaseOrders_requiredDate" => dateOnly($from), "purchaseOrders_terms" => $kesslerTerms, "users_userid" => $users['daniel'],
        "purchaseOrders_accountManager" => $users['daniel'], "purchaseOrders_created" => day($ordered, "11:20")]);
    $line = insert("purchaseOrderLines", ["purchaseOrders_id" => $order, "purchaseOrderLines_quantity" => $quantity, "purchaseOrderLines_description" => $description, "purchaseOrderLines_unit" => "each",
        "purchaseOrderLines_rate" => $rate, "purchaseOrderLines_start" => day($from), "purchaseOrderLines_end" => day($until, "17:00"),
        "purchaseOrderLines_receivedQuantity" => $came ? $quantity : 0, "purchaseOrderLines_returnedQuantity" => $came ? $quantity : 0]);
    $document = insert("documents", ["instances_id" => $instance, "documents_type" => "poSubrental", "documents_prefix" => "SPO-", "documents_number" => $number, "documents_revision" => 1,
        "projects_id" => $projects[$project], "purchaseOrders_id" => $order, "users_userid" => $users['daniel'], "documents_created" => day($ordered, "11:20"), "documents_reserved" => 0, "documents_total" => $quantity * $rate]);
    $db->prepare("UPDATE purchaseOrders SET documents_id = ? WHERE purchaseOrders_id = ?")->execute([$document, $order]);
    if (!$came) continue;
    foreach (["receipt" => $from, "return" => $until] as $type => $date) {
        $receipt = insert("purchaseOrderReceipts", ["purchaseOrders_id" => $order, "purchaseOrderReceipts_type" => $type, "purchaseOrderReceipts_date" => dateOnly($date), "users_userid" => $users['priya'], "purchaseOrderReceipts_created" => day($date, "15:10")]);
        insert("purchaseOrderReceiptLines", ["purchaseOrderReceipts_id" => $receipt, "purchaseOrderLines_id" => $line, "purchaseOrderReceiptLines_quantity" => $quantity]);
    }
    $bill = insert("vendorBills", ["instances_id" => $instance, "vendors_id" => $vendors['kessler'], "vendorBills_payeeName" => $kesslerName, "vendorBills_status" => "approved", "vendorBills_number" => "KL-20418",
        "vendorBills_date" => dateOnly($until), "vendorBills_dueDate" => dateOnly($until + 30), "vendorBills_terms" => $kesslerTerms, "vendorBills_amount" => $quantity * $rate, "users_userid" => $users['james'],
        "vendorBills_changedBy" => $users['james'], "vendorBills_approved" => day($until + 2, "10:30"), "vendorBills_approvedBy" => $users['rachel'], "vendorBills_created" => day($until + 1, "09:40")]);
    insert("vendorBillLines", ["vendorBills_id" => $bill, "purchaseOrders_id" => $order, "vendorBillLines_description" => $description, "vendorBillLines_amount" => $quantity * $rate, "vendorBillLines_total" => $quantity * $rate]);
}
$db->prepare("UPDATE instances SET instances_documentCounter = ? WHERE instances_id = ?")->execute([max(array_column($kesslerOrders, 0)), $instance]);

echo json_encode([
    "instanceId" => $instance, "projectTypes" => $projectTypes, "statuses" => $statuses,
    "users" => $users,
    "password" => "password!",
    "projects" => $projects,
    "clients" => $clients,
    "vendors" => $vendors,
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
