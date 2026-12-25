<?php
require_once __DIR__ . '/../common/headSecure.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "File storage", "BREADCRUMB" => false];

if (!$AUTH->serverPermissionCheck("CONFIG:SET")) die($TWIG->render('404.twig', $PAGEDATA));

// Every storage location, by the name settings have for it: "S3" and "Local" for the built-in ones, or its id
$locations = [];
$problems = [];
foreach (FileStorage::locations() as $location) {
	$locations[$location->reference()] = $location;
	$problems[$location->reference()] = $location->problem();
}

// The rules that send some new files elsewhere: the config's "File Storage Rules" group, and each business's own location
$PAGEDATA['errors'] = [];
if (isset($_POST['savingStorageRules']) and $_POST['savingStorageRules'] == "true") {
	$kinds = [];
	foreach (is_array($_POST['kind'] ?? null) ? $_POST['kind'] : [] as $kind => $driver) {
		if (isset(FileStorage::KINDS[$kind]) and is_string($driver) and isset($locations[$driver])) $kinds[$kind] = $driver;
	}
	$businesses = [];
	foreach (is_array($_POST['business'] ?? null) ? $_POST['business'] : [] as $instanceId => $driver) {
		if (is_int($instanceId) and is_string($driver) and ($driver === "" or isset($locations[$driver]))) $businesses[$instanceId] = $driver === "" ? null : $driver;
	}
	$size = is_string($_POST['FILES_STORAGE_LARGE_MB'] ?? null) ? trim($_POST['FILES_STORAGE_LARGE_MB']) : "0";
	$input = [
		"FILES_STORAGE_KINDS" => json_encode((object) $kinds),
		"FILES_STORAGE_LARGE_MB" => $size === "" ? "0" : $size,
		"FILES_STORAGE_LARGE_DRIVER" => is_string($_POST['FILES_STORAGE_LARGE_DRIVER'] ?? null) ? $_POST['FILES_STORAGE_LARGE_DRIVER'] : "",
	];
	// The default location is a setting of the configuration page's, offered here too as that page only knows the built-in ones
	$default = is_string($_POST['FILES_STORAGE_DRIVER'] ?? null) ? $_POST['FILES_STORAGE_DRIVER'] : null;
	if (!isset($locations[$default ?? ""]) or $default === FileStorage::configured()->reference()) $default = null; // As it is
	// A rule can't send files to a location that isn't set up
	$used = array_merge(array_values($kinds), array_values(array_filter($businesses)), (is_numeric($input['FILES_STORAGE_LARGE_MB']) and $input['FILES_STORAGE_LARGE_MB'] > 0) ? [$input['FILES_STORAGE_LARGE_DRIVER']] : [], $default === null ? [] : [$default]);
	foreach ($problems as $name => $problem) {
		if ($problem !== null and in_array((string) $name, $used, true)) $PAGEDATA['errors']['rules'] = $problem . ", so no files can be sent there";
	}
	// Nor to a read-only one, or the one for backup copies
	foreach ($locations as $name => $location) {
		if ($location->whyNoNewFiles() !== null and in_array((string) $name, $used, true)) $PAGEDATA['errors']['rules'] = $location->whyNoNewFiles();
	}
	// Nor to a public one, except the kinds of file that are shown without a login
	foreach ($locations as $name => $location) {
		if (!$location->isPublic()) continue;
		$private = array_filter($kinds, fn($driver, $kind) => $driver === (string) $name and !$location->accepts($kind), ARRAY_FILTER_USE_BOTH);
		if (count($private) > 0) $PAGEDATA['errors']['rules'] = $location->name() . " has public links, so it can't be used for files that need a login: " . implode(", ", array_intersect_key(FileStorage::KINDS, $private));
		elseif (in_array((string) $name, array_slice($used, count($kinds)), true)) $PAGEDATA['errors']['rules'] = $location->name() . " has public links, so only a rule for a kind of file shown without a login can send files there";
	}
	if (count($PAGEDATA['errors']) === 0) {
		$update = $CONFIGCLASS->formArrayProcess($input, "File Storage Rules");
		if (is_array($update)) $PAGEDATA['errors'] = $update;
		else {
			if ($default !== null) {
				$update = $CONFIGCLASS->formArrayProcess(["FILES_STORAGE_DRIVER" => $default], "File Storage");
				if ($update !== true) throw new Exception("Couldn't save the default storage location");
			}
			foreach ($businesses as $instanceId => $driver) {
				$DBLIB->where("instances_id", $instanceId);
				$DBLIB->where("instances_deleted", 0);
				$DBLIB->update("instances", ["instances_storageLocation" => $driver === null ? null : $locations[$driver]->id(), "instances_storageDriver" => $driver === null ? null : $locations[$driver]->type()]);
			}
			$bCMS->auditLog("EDIT-FILE-STORAGE-RULES", "config", json_encode($input + ($default === null ? [] : ["FILES_STORAGE_DRIVER" => $default]) + ["businesses" => array_filter($businesses)]), $AUTH->data['users_userid']);
			header("Location: " . $CONFIG['ROOTURL'] . "/server/fileStorage.php?saved");
			die();
		}
	}
}
$PAGEDATA['saved'] = isset($_GET['saved']);

$PAGEDATA['enabled'] = $CONFIGCLASS->get('FILES_ENABLED') === "Enabled";
$PAGEDATA['configured'] = FileStorage::configured()->reference();
$PAGEDATA['drivers'] = [];
foreach ($locations as $name => $location) {
	$location->whereHeld();
	$held = $DBLIB->getOne("s3files", ["COUNT(*) AS files", "COALESCE(SUM(s3files_meta_size), 0) AS size", "COALESCE(SUM(s3files_meta_type IN (" . implode(", ", FileStorage::PUBLIC_KINDS) . ")), 0) AS publicFiles"]);
	$PAGEDATA['drivers'][$name] = [
		"name" => $name,
		"type" => $location->type(),
		"label" => $location->name(),
		"inText" => ($location->isBuiltIn() and $location->type() === "Local") ? lcfirst($location->name()) : $location->name(),
		"where" => $location->where(),
		"files" => (int) $held['files'],
		"size" => (int) $held['size'],
		"publicFiles" => (int) $held['publicFiles'], // Those that a move to a public location would take
		"problem" => $problems[$name],
		"id" => $location->id(),
		"builtIn" => $location->isBuiltIn(),
		"public" => $location->isPublic(),
		"readOnly" => $location->isReadOnly(),
		"backup" => $location->isBackup(),
		"takesFiles" => $location->whyNoNewFiles() === null,
		"warning" => $location->warning(),
		"delivery" => $location->delivery(),
		"upload" => $location->uploadMethod(),
		// For the form that edits it. This is in the page, so formValues() leaves out secrets
		"form" => ["storageLocations_id" => $location->id(), "builtIn" => $location->isBuiltIn(), "type" => $location->type(), "name" => $location->name(), "files" => (int) $held['files'], "delivery" => (string) $location->chosen("delivery"), "upload" => (string) $location->chosen("upload"), "publicUrl" => (string) $location->chosen("publicUrl"), "readOnly" => $location->isReadOnly()] + $location->formValues(),
	];
}

$PAGEDATA['presets'] = S3FileStorage::PRESETS;
$PAGEDATA['types'] = FileStorage::TYPE_NAMES;
$PAGEDATA['transferMode'] = $CONFIGCLASS->get('FILES_TRANSFER_MODE') === "Server" ? "Server" : "Direct"; // What a location that makes no choice of its own follows
$PAGEDATA['publicKinds'] = FileStorage::PUBLIC_KINDS;
$PAGEDATA['default'] = $PAGEDATA['configured'];

$rules = FileStorage::rules();
$referenceOf = fn($id) => $id === null ? null : FileStorage::byId($id)->reference();
$PAGEDATA['rules'] = ["kinds" => array_map($referenceOf, $rules['kinds']), "largeDriver" => $referenceOf($rules['largeLocation'])];
$PAGEDATA['largeMegabytes'] = (float) $CONFIGCLASS->get('FILES_STORAGE_LARGE_MB');
$PAGEDATA['kinds'] = FileStorage::KINDS;
$DBLIB->where("instances_deleted", 0);
$DBLIB->orderBy("instances_name", "ASC");
$PAGEDATA['businesses'] = $DBLIB->get("instances", null, ["instances_id", "instances_name", "instances_storageLocation"]);
foreach ($PAGEDATA['businesses'] as $key => $business) $PAGEDATA['businesses'][$key]['location'] = FileStorage::find($business['instances_storageLocation'])?->reference();
// After a refused save, the form keeps what was chosen, so it can be corrected (nothing was saved)
if (count($PAGEDATA['errors']) > 0) {
	$PAGEDATA['rules']['kinds'] = $kinds;
	$PAGEDATA['rules']['largeDriver'] = $input['FILES_STORAGE_LARGE_DRIVER'];
	if ($default !== null) $PAGEDATA['default'] = $default;
	$PAGEDATA['largeMegabytes'] = $input['FILES_STORAGE_LARGE_MB'];
	foreach ($PAGEDATA['businesses'] as $key => $business) {
		if (array_key_exists($business['instances_id'], $businesses)) $PAGEDATA['businesses'][$key]['location'] = $businesses[$business['instances_id']];
	}
}

// The files that aren't where the rules would now put them
$PAGEDATA['misplaced'] = 0;
$PAGEDATA['usable'] = array_filter($PAGEDATA['drivers'], fn($driver) => $driver['problem'] === null);
$PAGEDATA['writable'] = array_filter($PAGEDATA['usable'], fn($driver) => $driver['takesFiles']); // Where files can be sent
if (count($PAGEDATA['usable']) > 1) {
	FileStorage::whereToMove("rules");
	$PAGEDATA['misplaced'] = (int) $DBLIB->getValue("s3files", "COUNT(*)");
}

// What there is to do to the files already stored: see api/server/fileStorageTask.php
Thumbnails::whereMissing();
$PAGEDATA['withoutThumbnails'] = (int) $DBLIB->getValue("s3files", "COUNT(*)");

// Backup copies, and the files that weren't where they should be when they were last looked for
$backup = FileBackup::location();
$PAGEDATA['backup'] = $backup === null ? null : ["id" => $backup->id(), "label" => $backup->name(), "problem" => $backup->problem()];
$PAGEDATA['backupChoices'] = array_filter(FileStorage::locations(), fn($location) => $location->isBackup() or $location->whyNotBackup() === null);
if ($backup !== null) {
	$made = FileBackup::madeSql();
	FileBackup::whereWanted();
	$PAGEDATA['backup'] += $DBLIB->getOne("s3files", ["COALESCE(SUM(" . $made . "), 0) AS made", "COALESCE(SUM(NOT " . $made . "), 0) AS needed", "COALESCE(SUM(NOT " . $made . " AND s3files_backupError IS NOT NULL), 0) AS failed", "MAX(s3files_backupTime) AS latest"]);
	FileBackup::whereNeeded();
	$DBLIB->where("s3files_backupError", null, "IS NOT");
	$DBLIB->orderBy("s3files_id", "DESC");
	$PAGEDATA['backup']['failures'] = $DBLIB->get("s3files", 5, ["s3files_id", "s3files_name", "s3files_extension", "s3files_backupError"]);
}
FileBackup::whereWanted();
$DBLIB->where("s3files_missingSince", null, "IS NOT");
$PAGEDATA['missing'] = $DBLIB->getOne("s3files", ["COUNT(*) AS files", "COALESCE(SUM(s3files_backupTime IS NOT NULL), 0) AS copies"]);
FileBackup::whereWanted();
$DBLIB->where("s3files_missingSince", null, "IS NOT");
$DBLIB->orderBy("s3files_id", "DESC");
$PAGEDATA['missing']['list'] = $DBLIB->get("s3files", 20, ["s3files_id", "s3files_name", "s3files_extension", "s3files_backupTime", "storageLocations_id", "s3files_storage"]);
foreach ($PAGEDATA['missing']['list'] as $key => $file) $PAGEDATA['missing']['list'][$key]['location'] = FileStorage::forFile($file)->name();

echo $TWIG->render('server/fileStorage.twig', $PAGEDATA);
