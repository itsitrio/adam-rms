<?php
require_once __DIR__ . '/../common/headSecure.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "File storage", "BREADCRUMB" => false];

if (!$AUTH->serverPermissionCheck("CONFIG:SET")) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['enabled'] = $CONFIGCLASS->get('FILES_ENABLED') === "Enabled";
$PAGEDATA['configured'] = FileStorage::configured()->name();
$PAGEDATA['drivers'] = [];
foreach (FileStorage::DRIVERS as $name) {
	$driver = FileStorage::driver($name);
	FileStorage::whereHeldBy($name);
	$held = $DBLIB->getOne("s3files", ["COUNT(*) AS files", "COALESCE(SUM(s3files_meta_size), 0) AS size"]);
	$PAGEDATA['drivers'][$name] = [
		"name" => $name,
		"label" => $name === "S3" ? "S3 bucket" : "Local folder",
		"where" => $name === "S3" ? $CONFIGCLASS->get('AWS_S3_BUCKET') : LocalFileStorage::basePath(),
		"files" => (int) $held['files'],
		"size" => (int) $held['size'],
		"problem" => $driver->problem(),
	];
}

echo $TWIG->render('server/fileStorage.twig', $PAGEDATA);
