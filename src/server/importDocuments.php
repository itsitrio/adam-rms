<?php
require_once __DIR__ . '/../common/headSecure.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Old documents", "BREADCRUMB" => false];

if (!$AUTH->serverPermissionCheck("INSTANCES:DOCUMENTS:BACKFILL")) die($TWIG->render('404.twig', $PAGEDATA));
$PAGEDATA['business'] = documentImportBusiness($_GET['id'] ?? null);
if (!$PAGEDATA['business']) die($TWIG->render('404.twig', $PAGEDATA));
$instanceId = (int) $PAGEDATA['business']['instances_id'];

$PAGEDATA['preview'] = documentImportPreview($instanceId);

//The imported documents that its users have locked, which only a server administrator can unlock
$PAGEDATA['search'] = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : "";
$page = (isset($_GET['page']) and is_string($_GET['page'])) ? max(1, min(1000000, intval($_GET['page']))) : 1;
$DBLIB->where("documents.instances_id", $instanceId);
$DBLIB->where("documents_imported", null, "IS NOT");
$DBLIB->where("documents_locked", null, "IS NOT");
$DBLIB->where("documents_deleted", 0);
if ($PAGEDATA['search'] !== "") {
	$like = "%" . addcslashes($PAGEDATA['search'], "%_\\") . "%";
	$DBLIB->where("(projects_name LIKE ? OR CONCAT(documents_prefix, documents_number) LIKE ?)", [$like, $like]);
}
$DBLIB->join("projects", "projects.projects_id=documents.projects_id", "LEFT");
$DBLIB->join("users", "users.users_userid=documents.documents_lockedUser", "LEFT");
$DBLIB->orderBy("documents_locked", "DESC");
$DBLIB->orderBy("documents_id", "DESC");
$DBLIB->pageLimit = 25;
$PAGEDATA['locked'] = $DBLIB->arraybuilder()->paginate("documents", $page, ["documents_id", "documents_type", "documents_prefix", "documents_number", "documents_revision", "documents_created", "documents_locked", "projects_name", "users_name1", "users_name2"]) ?: [];
$PAGEDATA['pagination'] = ["page" => $page, "total" => $DBLIB->totalPages];
foreach ($PAGEDATA['locked'] as $key => $document) $PAGEDATA['locked'][$key]['printed'] = DocumentNumbers::printed($document);

echo $TWIG->render('server/importDocuments.twig', $PAGEDATA);
