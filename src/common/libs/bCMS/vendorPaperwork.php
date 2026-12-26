<?php
require_once __DIR__ . '/vendors.php';

/**
 * The forms and certificates a business keeps for its vendors: W-9s, certificates of insurance, contracts and others
 * (VENDOR_PAPERWORK_TYPES in bCMS.php). Off unless the business turns it on in its document settings, which also say
 * which types it requires. Nothing here stops anyone doing anything: missing and expired paperwork is only warned about.
 *
 * Seeing the records and their files needs VENDORS:PAPERWORK:VIEW, as tax forms are private; bCMS::s3URL checks it for
 * the files. The warnings only say what is missing or when it expires, so anyone who can see vendors is shown them.
 */

const VENDOR_PAPERWORK_FILE_TYPE = 24; //s3files_meta_type
const VENDOR_PAPERWORK_EXTENSIONS = ["pdf", "jpg", "jpeg", "png", "webp", "heic", "doc", "docx"];
const VENDOR_PAPERWORK_WARNING_DAYS = 30; //How long before something expires to warn about it

/** Whether the current business keeps paperwork */
function vendorPaperworkOn(): bool
{
    return documentSettingsStored()['vendorPaperwork'];
}

/** Whether files can be stored for the current business */
function vendorPaperworkFilesOn(): bool
{
    global $AUTH, $CONFIG;
    return $CONFIG['FILES_ENABLED'] == "Enabled" and $AUTH->data['instance']['instances_storageEnabled'] == 1;
}

/** One of the business's paperwork records, or null. The ID can be as it was sent in a request, as for vendorById() */
function vendorPaperworkById($id): ?array
{
    global $DBLIB, $AUTH;
    if (!is_scalar($id) or !ctype_digit((string) $id)) return null;
    $DBLIB->join("vendors", "vendorPaperwork.vendors_id=vendors.vendors_id", "INNER");
    $DBLIB->where("vendors.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("vendors.vendors_deleted", 0);
    $DBLIB->where("vendorPaperwork.vendorPaperwork_deleted", 0);
    $DBLIB->where("vendorPaperwork.vendorPaperwork_id", $id);
    return $DBLIB->getOne("vendorPaperwork", ["vendorPaperwork.*"]) ?: null;
}

/** The paperwork of these vendors of the business, newest first, by vendor ID. Each has its "name" and "days", as vendorPaperworkDays() gives */
function vendorPaperworkOf(array $vendorIds): array
{
    global $DBLIB, $AUTH;
    $paperwork = array_fill_keys($vendorIds, []);
    if (count($vendorIds) == 0) return $paperwork;
    $DBLIB->join("vendors", "vendorPaperwork.vendors_id=vendors.vendors_id", "INNER");
    $DBLIB->join("s3files", "vendorPaperwork.s3files_id=s3files.s3files_id AND s3files.s3files_meta_physicallyStored=1 AND s3files.s3files_meta_deleteOn IS NULL", "LEFT");
    $DBLIB->where("vendors.instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("vendorPaperwork.vendors_id", $vendorIds, "IN");
    $DBLIB->where("vendorPaperwork.vendorPaperwork_deleted", 0);
    $DBLIB->orderBy("COALESCE(vendorPaperwork.vendorPaperwork_received, DATE(vendorPaperwork.vendorPaperwork_created))", "DESC");
    $DBLIB->orderBy("vendorPaperwork.vendorPaperwork_id", "DESC");
    foreach ($DBLIB->get("vendorPaperwork", null, ["vendorPaperwork.*", "s3files.s3files_id AS storedFile"]) as $record) {
        $record['name'] = $record['vendorPaperwork_type'] == "other" ? $record['vendorPaperwork_label'] : VENDOR_PAPERWORK_TYPES[$record['vendorPaperwork_type']][0];
        $record['days'] = vendorPaperworkDays($record['vendorPaperwork_expires']);
        $paperwork[$record['vendors_id']][] = $record;
    }
    return $paperwork;
}

/** How many days are left until something expires: 0 on the last day it is valid, negative once it has expired, null if it doesn't expire */
function vendorPaperworkDays(?string $expires): ?int
{
    return $expires === null ? null : intval((new DateTime("today"))->diff(new DateTime($expires))->format("%r%a"));
}

/**
 * What to warn about for each of these vendors, by vendor ID: a list of ["level" => "danger" or "warning", "text" =>
 * such as "Insurance expired", "required" => whether the business requires that type, "problem" => "missing", "expired"
 * or "expiring"]. Empty for every vendor if the business doesn't keep paperwork.
 *
 * Of several records of a type (or, for "other", with one label) the one that is valid longest counts, so adding this
 * year's certificate is enough to clear the warning about last year's.
 */
function vendorPaperworkWarnings(array $vendorIds): array
{
    $warnings = array_fill_keys($vendorIds, []);
    if (count($vendorIds) == 0 or !vendorPaperworkOn()) return $warnings;
    $required = documentSettingsStored()['vendorPaperworkRequired'];
    foreach (vendorPaperworkOf($vendorIds) as $vendorId => $records) {
        $best = [];
        foreach ($records as $record) {
            $type = $record['vendorPaperwork_type'];
            $key = $type == "other" ? "other " . mb_strtolower($record['name']) : $type;
            $days = $record['days'] ?? PHP_INT_MAX;
            if (!isset($best[$key]) or $days > $best[$key]['days']) $best[$key] = ["days" => $days, "name" => $type == "other" ? $record['name'] : VENDOR_PAPERWORK_TYPES[$type][1], "required" => in_array($type, $required, true)];
        }
        foreach ($required as $type) {
            if (!isset($best[$type])) $warnings[$vendorId][] = ["level" => "danger", "text" => VENDOR_PAPERWORK_TYPES[$type][1] . " missing", "required" => true, "problem" => "missing"];
        }
        uasort($best, fn($one, $two) => $one['days'] <=> $two['days']); //What has expired, or will first, comes first
        foreach ($best as ["days" => $days, "name" => $name, "required" => $isRequired]) {
            if ($days < 0) $warnings[$vendorId][] = ["level" => "danger", "text" => $name . " expired", "required" => $isRequired, "problem" => "expired"];
            elseif ($days <= VENDOR_PAPERWORK_WARNING_DAYS) $warnings[$vendorId][] = ["level" => "warning", "text" => $name . " expires " . ($days == 0 ? "today" : "in " . $days . " day" . ($days == 1 ? "" : "s")), "required" => $isRequired, "problem" => "expiring"];
        }
    }
    return $warnings;
}

/** A date from a form's date input, or null if it was left empty. False if it isn't one */
function vendorPaperworkDate($value)
{
    if ($value === null or $value === "") return null;
    $date = is_string($value) ? DateTime::createFromFormat("!Y-m-d", $value) : false;
    return ($date and $date->format("Y-m-d") === $value and $value >= "1900-01-01" and $value < "2200-01-01") ? $value : false;
}

/**
 * Stores an uploaded file (from $_FILES) for a paperwork record. Ends the request if it can't be.
 *
 * @return int its s3files_id
 */
function vendorPaperworkStoreFile(array $upload, int $paperworkId, string $name): int
{
    global $DBLIB, $AUTH, $bCMS;
    $extension = strtolower(pathinfo($upload['name'], PATHINFO_EXTENSION));
    $path = "uploads/VENDOR_PAPERWORK";
    $filename = time() . "-" . random_int(1000000000, 9999999999);
    $storage = FileStorage::forUpload(VENDOR_PAPERWORK_FILE_TYPE, $AUTH->data['instance']['instances_id'], $upload['size']);
    if (!$storage->put($path . "/" . $filename . "." . $extension, $upload['tmp_name'], $bCMS->s3ContentType($extension)['type'])) finish(false, ["code" => null, "message" => "Could not store the file"]);
    $id = $DBLIB->insert("s3files", [
        "s3files_extension" => $extension,
        "s3files_path" => $path,
        "s3files_meta_size" => $upload['size'],
        "s3files_meta_type" => VENDOR_PAPERWORK_FILE_TYPE,
        "s3files_meta_subType" => $paperworkId,
        "users_userid" => $AUTH->data['users_userid'],
        "s3files_original_name" => mb_substr($bCMS->sanitizeString($upload['name']), 0, 500),
        "s3files_filename" => $filename,
        "s3files_name" => $name,
        "s3files_meta_public" => 0,
        "instances_id" => $AUTH->data['instance']['instances_id'],
    ] + $storage->fileColumns());
    if (!$id) finish(false, ["code" => null, "message" => "Could not store the file"]);
    FileStorage::stored($id, $upload['tmp_name']);
    return $id;
}

/** Deletes a paperwork record's file, as api/file/delete.php deletes others */
function vendorPaperworkDeleteFile(?int $fileId): void
{
    global $DBLIB, $AUTH;
    if (!$fileId) return;
    $DBLIB->where("s3files_id", $fileId);
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->update("s3files", ["s3files_meta_deleteOn" => date("Y-m-d H:i:s", strtotime("-5 minutes"))]);
}

/**
 * What the purchase order page shows about who one is for: the vendor and the user that are the same person, and what is
 * missing or expired of the paperwork the business requires. Null if neither is one of the business's.
 *
 * @param mixed $vendorId, $userId one of them, as sent in a request
 * @return ?array ["vendor" => [vendors_id, vendors_name, vendors_terms] or null, "user" => [users_userid, name] or null, "paperwork" => [string, ...]]
 */
function vendorPayee($vendorId, $userId): ?array
{
    global $bCMS, $AUTH;
    if ($vendorId) {
        $vendor = vendorById($vendorId);
        if (!$vendor) return null;
        $user = vendorUser($vendor);
    } else {
        if (!is_scalar($userId) or !ctype_digit((string) $userId) or !$bCMS->userIsInInstance($userId, $AUTH->data['instance']['instances_id'])) return null;
        $vendor = vendorForUser($userId);
        $user = $vendor ? vendorUser($vendor) : null;
    }
    if (!$vendor) return ["vendor" => null, "user" => null, "paperwork" => []];
    $problems = array_filter(vendorPaperworkWarnings([$vendor['vendors_id']])[$vendor['vendors_id']], fn($warning) => $warning['required'] and $warning['problem'] != "expiring");
    return ["vendor" => array_intersect_key($vendor, array_flip(["vendors_id", "vendors_name", "vendors_terms"])), "user" => $user, "paperwork" => array_column(array_values($problems), "text")];
}
