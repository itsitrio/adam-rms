<?php
require_once __DIR__ . '/../common/headSecure.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Reprocess Images", "BREADCRUMB" => false];

// Replacing a picture deletes the original and adds a new file to its record
$types = $bCMS->s3ReprocessTypes();
if (!$types) die($TWIG->render('404.twig', $PAGEDATA));

$PAGEDATA['files'] = [];
$PAGEDATA['filesEnabled'] = ($CONFIG['FILES_ENABLED'] === "Enabled" and $AUTH->data['instance']['instances_storageEnabled'] == 1);
if ($PAGEDATA['filesEnabled']) {
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("s3files_meta_type", $types, "IN");
    $DBLIB->where("s3files_extension", bCMS::S3_REPROCESS_EXTENSIONS, "IN");
    $DBLIB->where("s3files_meta_deleteOn IS NULL");
    $DBLIB->where("s3files_meta_physicallyStored", 1);
    $DBLIB->orderBy("s3files_meta_size", "DESC");
    $files = $DBLIB->get("s3files", null, ["s3files_id", "s3files_name", "s3files_extension", "s3files_meta_size", "s3files_meta_type", "s3files_meta_subType", "s3files_meta_uploaded", "s3files_shareKey", "s3files_meta_public"]);

    // The records the files are attached to, as bCMS::s3SubTypeIsInInstance allows them: the business's own asset types
    // and shared ones (any, for those who can edit any asset type), and the business's assets that haven't been deleted
    $assetTypeIds = array_unique(array_column(array_filter($files, function ($file) {
        return in_array($file['s3files_meta_type'], [2, 3]);
    }), 's3files_meta_subType'));
    $assetIds = array_unique(array_column(array_filter($files, function ($file) {
        return $file['s3files_meta_type'] == 4;
    }), 's3files_meta_subType'));
    $assetTypes = [];
    if ($assetTypeIds) {
        $DBLIB->where("assetTypes_id", $assetTypeIds, "IN");
        if (!$AUTH->serverPermissionCheck("ASSETS:EDIT:ANY_ASSET_TYPE")) $DBLIB->where("(assetTypes.instances_id IS NULL OR assetTypes.instances_id = ?)", [$AUTH->data['instance']['instances_id']]);
        foreach ($DBLIB->get("assetTypes", null, ["assetTypes_id", "assetTypes_name"]) as $type) $assetTypes[$type['assetTypes_id']] = $type;
    }
    $assets = [];
    if ($assetIds) {
        $DBLIB->where("assets.assets_id", $assetIds, "IN");
        $DBLIB->where("assets.instances_id", $AUTH->data['instance']['instances_id']);
        $DBLIB->where("assets.assets_deleted", 0);
        $DBLIB->join("assetTypes", "assets.assetTypes_id=assetTypes.assetTypes_id", "LEFT");
        foreach ($DBLIB->get("assets", null, ["assets.assets_id", "assets.assets_tag", "assets.assetTypes_id", "assetTypes.assetTypes_name"]) as $asset) $assets[$asset['assets_id']] = $asset;
    }
    $kinds = [2 => "Asset type thumbnail", 3 => "Asset type file", 4 => "Asset file"];
    foreach ($files as $file) {
        if ($file['s3files_meta_type'] == 4) {
            if (!isset($assets[$file['s3files_meta_subType']])) continue;
            $asset = $assets[$file['s3files_meta_subType']];
            $file['recordName'] = $asset['assetTypes_name'] . " (" . $asset['assets_tag'] . ")";
            $file['recordUrl'] = "/asset.php?id=" . $asset['assetTypes_id'] . "&asset=" . $asset['assets_id'];
        } else {
            if (!isset($assetTypes[$file['s3files_meta_subType']])) continue;
            $file['recordName'] = $assetTypes[$file['s3files_meta_subType']]['assetTypes_name'];
            $file['recordUrl'] = "/asset.php?id=" . $file['s3files_meta_subType'];
        }
        $file['kind'] = $kinds[$file['s3files_meta_type']];
        // A replacement is a new file, so links to a shared or public one stop working
        $file['shared'] = (!empty($file['s3files_shareKey']) or $file['s3files_meta_public'] == 1);
        unset($file['s3files_shareKey']);
        $PAGEDATA['files'][] = $file;
    }
}

echo $TWIG->render('instances/instances_reprocessImages.twig', $PAGEDATA);
