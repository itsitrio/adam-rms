<?php
/**
 * Every stored file of every business, and what each belongs to: see StoredFiles. It is linked from the File storage page
 * and the server admin menu. Files AnthroRMS has no record of are looked for from the page, by api/server/storageLocationScan.php.
 */
require_once __DIR__ . '/../common/headSecure.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Stored files", "BREADCRUMB" => false];

if (!$AUTH->serverPermissionCheck("CONFIG:SET")) die($TWIG->render('404.twig', $PAGEDATA));

$given = fn($name) => is_string($_GET[$name] ?? null) ? trim($_GET[$name]) : "";
$filter = [];
foreach (["location", "business", "kind"] as $name) {
	if ($given($name) !== "" and ctype_digit($given($name)) and strlen($given($name)) < 10) $filter[$name] = (int) $given($name);
}
if ($given("q") !== "" and mb_check_encoding($given("q"), "UTF-8")) $filter['name'] = mb_substr($given("q"), 0, 200);
if (isset(StoredFiles::STATUSES[$given("status")])) $filter['status'] = $given("status");
$page = (ctype_digit($given("page")) and strlen($given("page")) < 10) ? max(1, (int) $given("page")) : 1;

$backup = FileBackup::location();
StoredFiles::where($filter);
$DBLIB->join("instances", "instances.instances_id=s3files.instances_id", "LEFT");
$DBLIB->join("users", "users.users_userid=s3files.users_userid", "LEFT");
$DBLIB->orderBy("s3files.s3files_id", "DESC");
$DBLIB->pageLimit = 50;
$files = $DBLIB->arraybuilder()->paginate("s3files", $page, ["s3files.*", "instances.instances_name", "instances.instances_deleted", "users.users_name1", "users.users_name2"]);
$PAGEDATA['pagination'] = ["page" => $page, "total" => $DBLIB->totalPages, "count" => (int) $DBLIB->totalCount];
$PAGEDATA['files'] = [];
foreach (StoredFiles::describe($files ?: []) as $file) {
	$location = FileStorage::forFile($file);
	$PAGEDATA['files'][] = [
		"id" => $file['s3files_id'], "name" => $file['s3files_name'] . "." . $file['s3files_extension'], "size" => (int) $file['s3files_meta_size'], "uploaded" => $file['s3files_meta_uploaded'],
		"kind" => FileStorage::KINDS[$file['s3files_meta_type']] ?? "Unknown kind", "business" => $file['instances_name'], "instanceId" => $file['instances_id'], "businessDeleted" => $file['instances_deleted'] == 1,
		"uploader" => trim($file['users_name1'] . " " . $file['users_name2']), "location" => $location->name(), "status" => $file['status'], "record" => $file['record'], "missing" => $file['s3files_missingSince'],
		"backup" => $backup === null ? null : (($file['s3files_backupTime'] !== null and (int) $file['s3files_backupLocation'] === $backup->id()) ? "made" : ($file['s3files_backupError'] ?? "none")),
	];
}
$PAGEDATA['filter'] = $filter;
$PAGEDATA['backupLocation'] = $backup?->name();
$PAGEDATA['statuses'] = StoredFiles::STATUSES;
if ($backup === null) unset($PAGEDATA['statuses']['unsaved']);
$PAGEDATA['kinds'] = FileStorage::KINDS;
$PAGEDATA['locations'] = array_map(fn($location) => ["id" => $location->id(), "name" => $location->name(), "readOnly" => $location->isReadOnly(), "usable" => $location->problem() === null], FileStorage::locations());
$DBLIB->orderBy("instances_name", "ASC");
$PAGEDATA['businesses'] = $DBLIB->get("instances", null, ["instances_id", "instances_name", "instances_deleted"]);

echo $TWIG->render('server/files.twig', $PAGEDATA);
