<?php
require_once __DIR__ . '/../common/headSecure.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "File storage", "BREADCRUMB" => false];

if (!$AUTH->serverPermissionCheck("CONFIG:SET")) die($TWIG->render('404.twig', $PAGEDATA));

$problems = [];
foreach (FileStorage::DRIVERS as $name) $problems[$name] = FileStorage::driver($name)->problem();

// The rules that send some new files to the other driver: the config's "File Storage Rules" group, and each business's own driver
$PAGEDATA['errors'] = [];
if (isset($_POST['savingStorageRules']) and $_POST['savingStorageRules'] == "true") {
	$kinds = [];
	foreach (is_array($_POST['kind'] ?? null) ? $_POST['kind'] : [] as $kind => $driver) {
		if (isset(FileStorage::KINDS[$kind]) and in_array($driver, FileStorage::DRIVERS, true)) $kinds[$kind] = $driver;
	}
	$businesses = [];
	foreach (is_array($_POST['business'] ?? null) ? $_POST['business'] : [] as $instanceId => $driver) {
		if (is_int($instanceId) and ($driver === "" or in_array($driver, FileStorage::DRIVERS, true))) $businesses[$instanceId] = $driver === "" ? null : $driver;
	}
	$size = is_string($_POST['FILES_STORAGE_LARGE_MB'] ?? null) ? trim($_POST['FILES_STORAGE_LARGE_MB']) : "0";
	$input = [
		"FILES_STORAGE_KINDS" => json_encode((object) $kinds),
		"FILES_STORAGE_LARGE_MB" => $size === "" ? "0" : $size,
		"FILES_STORAGE_LARGE_DRIVER" => is_string($_POST['FILES_STORAGE_LARGE_DRIVER'] ?? null) ? $_POST['FILES_STORAGE_LARGE_DRIVER'] : "",
	];
	// A rule can't send files to a driver that isn't set up
	$used = array_merge(array_values($kinds), array_values(array_filter($businesses)), (is_numeric($input['FILES_STORAGE_LARGE_MB']) and $input['FILES_STORAGE_LARGE_MB'] > 0) ? [$input['FILES_STORAGE_LARGE_DRIVER']] : []);
	foreach (FileStorage::DRIVERS as $name) {
		if ($problems[$name] !== null and in_array($name, $used, true)) $PAGEDATA['errors']['rules'] = $problems[$name] . ", so no files can be sent there";
	}
	if (count($PAGEDATA['errors']) === 0) {
		$update = $CONFIGCLASS->formArrayProcess($input, "File Storage Rules");
		if (is_array($update)) $PAGEDATA['errors'] = $update;
		else {
			foreach ($businesses as $instanceId => $driver) {
				$DBLIB->where("instances_id", $instanceId);
				$DBLIB->where("instances_deleted", 0);
				$DBLIB->update("instances", ["instances_storageDriver" => $driver]);
			}
			$bCMS->auditLog("EDIT-FILE-STORAGE-RULES", "config", json_encode($input + ["businesses" => array_filter($businesses)]), $AUTH->data['users_userid']);
			header("Location: " . $CONFIG['ROOTURL'] . "/server/fileStorage.php?saved");
			die();
		}
	}
}
$PAGEDATA['saved'] = isset($_GET['saved']);

$PAGEDATA['enabled'] = $CONFIGCLASS->get('FILES_ENABLED') === "Enabled";
$PAGEDATA['configured'] = FileStorage::configured()->name();
$PAGEDATA['drivers'] = [];
foreach (FileStorage::DRIVERS as $name) {
	FileStorage::whereHeldBy($name);
	$held = $DBLIB->getOne("s3files", ["COUNT(*) AS files", "COALESCE(SUM(s3files_meta_size), 0) AS size"]);
	$PAGEDATA['drivers'][$name] = [
		"name" => $name,
		"label" => $name === "S3" ? "S3 bucket" : "Local folder",
		"where" => $name === "S3" ? $CONFIGCLASS->get('AWS_S3_BUCKET') : LocalFileStorage::basePath(),
		"files" => (int) $held['files'],
		"size" => (int) $held['size'],
		"problem" => $problems[$name],
	];
}

$PAGEDATA['rules'] = FileStorage::rules();
$PAGEDATA['largeMegabytes'] = (float) $CONFIGCLASS->get('FILES_STORAGE_LARGE_MB');
$PAGEDATA['kinds'] = FileStorage::KINDS;
$DBLIB->where("instances_deleted", 0);
$DBLIB->orderBy("instances_name", "ASC");
$PAGEDATA['businesses'] = $DBLIB->get("instances", null, ["instances_id", "instances_name", "instances_storageDriver"]);
// After a refused save, the form keeps what was chosen, so it can be corrected (nothing was saved)
if (count($PAGEDATA['errors']) > 0) {
	$PAGEDATA['rules']['kinds'] = $kinds;
	$PAGEDATA['rules']['largeDriver'] = FileStorage::driver($input['FILES_STORAGE_LARGE_DRIVER'])->name();
	$PAGEDATA['largeMegabytes'] = $input['FILES_STORAGE_LARGE_MB'];
	foreach ($PAGEDATA['businesses'] as $key => $business) {
		if (array_key_exists($business['instances_id'], $businesses)) $PAGEDATA['businesses'][$key]['instances_storageDriver'] = $businesses[$business['instances_id']];
	}
}

// The files that aren't where the rules would now put them
$PAGEDATA['misplaced'] = 0;
if ($problems['S3'] === null and $problems['Local'] === null) {
	FileStorage::whereToMove("rules");
	$PAGEDATA['misplaced'] = (int) $DBLIB->getValue("s3files", "COUNT(*)");
}

echo $TWIG->render('server/fileStorage.twig', $PAGEDATA);
