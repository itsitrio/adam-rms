<?php
/**
 * Stores a PDF that a page made in the browser and uploaded, as a file of the current business.
 *
 * @param array $upload The file, from $_FILES
 * @param string $path The folder to keep it in, such as "uploads/PROJECT_INVOICES"
 * @param string $kind What it is, for its file name: "invoice" gives invoice-(time)-(random).pdf
 * @param int $type Its s3files_meta_type
 * @param int $subType The record it belongs to - check that first
 * @param string $name What to call it in lists of files
 * @return int|string Its s3files_id, or what went wrong
 */
function storeGeneratedPdf($upload, $path, $kind, $type, $subType, $name)
{
    global $DBLIB, $AUTH;
    $filename = $kind . "-" . time() . "-" . (floor(rand())) . ".pdf";
    $storage = FileStorage::forUpload($type, $AUTH->data['instance']['instances_id'], $upload['size']);
    if (!$storage->put($path . "/" . $filename, $upload['tmp_name'], "application/pdf")) return "Could not store the file";
    $id = $DBLIB->insert("s3files", [
        "s3files_extension" => "pdf",
        "s3files_path" => $path,
        "s3files_meta_size" => $upload['size'],
        "s3files_meta_type" => $type,
        "s3files_meta_subType" => $subType,
        "users_userid" => $AUTH->data['users_userid'],
        "s3files_original_name" => $kind . ".pdf",
        "s3files_filename" => pathinfo($filename, PATHINFO_FILENAME),
        "s3files_name" => $name,
        "s3files_meta_public" => 0,
        "instances_id" => $AUTH->data['instance']['instances_id'],
    ] + $storage->fileColumns());
    if (!$id) return "Error";
    FileStorage::stored($id, $upload['tmp_name']);
    return $id;
}
