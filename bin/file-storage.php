<?php
/**
 * Manages the files AnthroRMS has stored (see src/common/libs/FileStorage/FileStorage.php). Run it on the server, with the
 * same environment variables (DB_HOSTNAME etc.) as the web server - in Docker, with `docker exec`:
 *
 *   docker exec -it adamrms php bin/file-storage.php status
 *
 * Commands:
 *   status                     How many files each storage location holds, and whether the local folder can be written to
 *   health                     Tests the connection to every storage location, except a built-in one that nothing uses
 *   verify [--driver=S3|Local] Checks every file that should be stored is there, and lists any that aren't
 *   migrate --to=S3|Local      Copies every file held anywhere else to this location, and records the move.
 *        [--dry-run]           List the files that would be moved, without moving them
 *        [--delete-source]     Delete each file from where it was once it has been copied
 *        [--limit=N]           Move at most N files (run again to move the rest)
 *   purge [--days=30]          Permanently removes files deleted more than this many days ago, except those in buckets
 *        [--dry-run]           List the files that would be removed, without removing them
 *   backup [--limit=N]         Copies every file that has no backup copy to the location chosen for those on the File
 *                              storage page. At most N files
 *   restore                    Puts back files that are missing from their location, from their backup copies
 *        [--to=S3|Local]       Put them in this location instead, along with those in locations that can't be reached
 *        [--dry-run]           List the files that would be put back, without doing it
 *   thumbnails [--all]         Makes the smaller copies of pictures that pages show, for those stored before there were any,
 *        [--limit=N]           or for every picture again. At most N pictures
 *   clean-uploads              Removes what has arrived of uploads in parts that nothing was added to for a day. Starting
 *        [--hours=24]          another upload does this too. Run it as the user the web server runs as
 *
 * A public location only takes the kinds of file that are shown without a login. The others stay where they are.
 * Nothing is ever put in a read-only location or deleted from it: its files can be copied elsewhere, and the originals stay.
 *
 * S3 and Local are the built-in storage locations. Any other is given by its id, which status shows.
 *
 * Exits with 0 on success, 1 if anything failed (a file was missing or couldn't be moved, or a location isn't working), and 2 for a usage error.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/common/libs/Config/Config.php';
require_once __DIR__ . '/../src/common/libs/FileStorage/FileStorage.php';

function usage($message = null)
{
    if ($message) fwrite(STDERR, $message . "\n\n");
    $docs = file_get_contents(__FILE__);
    preg_match('/Commands:\n(.*?)\n \*\n/s', $docs, $matches);
    fwrite(STDERR, "Usage: php bin/file-storage.php <command> [options]\n\n" . preg_replace('/^ \* ?/m', '', $matches[1] ?? '') . "\n");
    exit(2);
}

$command = $argv[1] ?? null;
$options = [];
foreach (array_slice($argv, 2) as $argument) {
    if (!preg_match('/^--([a-z-]+)(?:=(.*))?$/', $argument, $match)) usage("Unknown argument " . $argument);
    $options[$match[1]] = $match[2] ?? true;
}
$known = ["status" => [], "health" => [], "verify" => ["driver"], "migrate" => ["to", "dry-run", "delete-source", "limit"], "purge" => ["days", "dry-run"], "backup" => ["limit"], "restore" => ["to", "dry-run"], "thumbnails" => ["all", "limit"], "clean-uploads" => ["hours"]];
if (!isset($known[$command])) usage($command ? "Unknown command " . $command : null);
foreach (array_keys($options) as $option) {
    if (!in_array($option, $known[$command])) usage("Unknown option --" . $option . " for " . $command);
}

$DBLIB = new MysqliDb([
    'host' => getenv('DB_HOSTNAME'),
    'username' => getenv('DB_USERNAME'),
    'password' => getenv('DB_PASSWORD'),
    'db' => getenv('DB_DATABASE'),
    'port' => getenv('DB_PORT') ?: 3306,
    'charset' => 'utf8mb4'
]);
$CONFIGCLASS = new Config;
$CONFIG = $CONFIGCLASS->getConfigArray();

/** Files that are stored and haven't been deleted: those one location holds, or all of them */
function storedFiles($location = null)
{
    global $DBLIB;
    if ($location) $location->whereHeld(false);
    else {
        $DBLIB->where("s3files_meta_physicallyStored", 1);
        $DBLIB->where("(s3files_meta_deleteOn >= '" . date("Y-m-d H:i:s") . "' OR s3files_meta_deleteOn IS NULL)");
    }
    $DBLIB->orderBy("s3files_id", "ASC");
    return $DBLIB->get("s3files", null, ["s3files_id", "s3files_path", "s3files_filename", "s3files_extension", "s3files_storage", "storageLocations_id", "s3files_meta_size", "s3files_missingSince"]);
}

/** The names to give storage locations here: S3, Local, and the ids of any others */
function locationNames()
{
    return array_map(fn($location) => $location->reference(), FileStorage::locations());
}

function locationOption($value, $name)
{
    $location = FileStorage::find($value);
    if (!$location) usage("--" . $name . " must be " . implode(" or ", locationNames()));
    return $location;
}

function humanSize($bytes)
{
    $units = ["B", "KB", "MB", "GB", "TB"];
    $unit = 0;
    while ($bytes >= 1024 and $unit < count($units) - 1) {
        $bytes /= 1024;
        $unit++;
    }
    return round($bytes, 1) . " " . $units[$unit];
}

switch ($command) {
    case "status":
        echo "File storage:          " . $CONFIGCLASS->get('FILES_ENABLED') . "\n";
        echo "New uploads go to:     " . FileStorage::configured()->shortName() . "\n";
        $folder = FileStorage::byId(FileStorage::LOCAL_LOCATION)->where();
        if ($folder === "") echo "Local storage folder:  " . $CONFIGCLASS->get('FILES_LOCAL_PATH') . " (NOT AN ABSOLUTE PATH)\n\n";
        else echo "Local storage folder:  " . $folder . (is_dir($folder) ? (is_writable($folder) ? " (writable)" : " (NOT WRITABLE)") : " (does not exist yet)") . "\n\n";
        foreach (FileStorage::locations() as $location) {
            $files = storedFiles($location);
            echo str_pad($location->shortName() . ($location->isBuiltIn() ? "" : " (" . $location->id() . ")") . ":", 7) . count($files) . " files, " . humanSize(array_sum(array_column($files, "s3files_meta_size"))) . ($location->isReadOnly() ? ", read-only" : "") . ($location->isBackup() ? ", holds the backup copies" : "") . "\n";
        }
        if (FileBackup::location() !== null) {
            FileBackup::whereNeeded();
            echo "Without a backup copy:  " . $DBLIB->getValue("s3files", "COUNT(*)") . " files\n";
        }
        exit(0);

    case "health":
        $failed = 0;
        foreach (FileStorage::locations() as $location) {
            if (!$location->isNeeded()) {
                echo "Not used:  " . $location->shortName() . "\n";
                continue;
            }
            $failure = $location->checkHealth();
            if ($failure !== null) $failed++;
            echo ($failure === null ? "Working:   " . $location->shortName() : "FAILED:    " . $location->shortName() . ": " . $failure) . "\n";
        }
        exit($failed > 0 ? 1 : 0);

    case "verify":
        $location = isset($options['driver']) ? locationOption($options['driver'], "driver") : null;
        $missing = 0;
        $unknown = 0;
        $files = storedFiles($location);
        foreach ($files as $file) {
            $state = FileBackup::check($file); //Which records it, for the File storage page
            if ($state === "unknown") {
                $unknown++;
                echo "Couldn't check: file " . $file['s3files_id'] . " (" . FileStorage::forFile($file)->shortName() . " can't be reached: " . FileStorage::key($file) . ")\n";
            } elseif ($state === "missing") {
                $missing++;
                echo "Missing: file " . $file['s3files_id'] . " (" . FileStorage::forFile($file)->shortName() . ": " . FileStorage::key($file) . ")\n";
            }
        }
        echo count($files) . " files checked, " . $missing . " missing" . ($unknown > 0 ? ", " . $unknown . " couldn't be looked for" : "") . "\n";
        exit($missing + $unknown > 0 ? 1 : 0);

    case "migrate":
        if (!isset($options['to'])) usage("migrate needs --to=" . implode("|", locationNames()));
        $to = locationOption($options['to'], "to");
        if ($to->isReadOnly()) usage($to->name() . " is read-only, so no files can be moved to it");
        if ($to->isBackup()) usage($to->whyNoNewFiles());
        $dryRun = isset($options['dry-run']);
        $limit = isset($options['limit']) ? (int) $options['limit'] : null;
        //Deleted files that haven't been removed yet are moved too, as they could still be restored
        FileStorage::whereToMove($to);
        $DBLIB->orderBy("s3files.s3files_id", "ASC");
        $files = $DBLIB->get("s3files", null, ["s3files.s3files_id", "s3files.s3files_path", "s3files.s3files_filename", "s3files.s3files_extension", "s3files.s3files_storage", "s3files.storageLocations_id", "s3files.s3files_meta_type"]);
        if ($limit !== null) $files = array_slice($files, 0, max(0, $limit));
        $moved = 0;
        $failed = 0;
        foreach ($files as $file) {
            $key = FileStorage::key($file);
            if ($dryRun) {
                echo "Would move file " . $file['s3files_id'] . ": " . $key . "\n";
                continue;
            }
            $from = FileStorage::forFile($file);
            $result = FileStorage::move($file, $to, isset($options['delete-source']));
            if ($result['error'] === "read") {
                $failed++;
                echo "FAILED to read file " . $file['s3files_id'] . " from " . $from->shortName() . ": " . $key . "\n";
            } elseif ($result['error'] === "kind") {
                $failed++;
                echo "REFUSED to put file " . $file['s3files_id'] . " in " . $to->shortName() . ", which is public, as it needs a login: " . $key . "\n";
            } elseif ($result['error'] === "store") {
                $failed++;
                echo "FAILED to store file " . $file['s3files_id'] . " in " . $to->shortName() . ": " . $key . "\n";
            } else {
                if (isset($options['delete-source']) and !$result['sourceDeleted']) echo "Moved file " . $file['s3files_id'] . " but " . ($from->isReadOnly() ? "left the original in " . $from->shortName() . ", which is read-only" : "couldn't delete it from " . $from->shortName()) . ": " . $key . "\n";
                $moved++;
                echo "Moved file " . $file['s3files_id'] . ": " . $key . "\n";
            }
        }
        echo ($dryRun ? count($files) . " files would be moved" : $moved . " files moved to " . $to->shortName() . ", " . $failed . " failed") . "\n";
        if ($to->isPublic()) echo $to->shortName() . " is public, so files of kinds that need a login were left where they are.\n";
        elseif (!$dryRun and $to->id() !== FileStorage::configured()->id()) echo "New uploads still go to " . FileStorage::configured()->shortName() . ": change the File storage driver setting to " . $to->reference() . " to store them there too.\n";
        exit($failed > 0 ? 1 : 0);

    case "purge":
        $days = isset($options['days']) ? $options['days'] : 30;
        if (!is_numeric($days) or $days < 0) usage("--days must be a number of days");
        $before = date("Y-m-d H:i:s", strtotime("-" . (int) $days . " days"));
        $dryRun = isset($options['dry-run']);
        $removed = 0;
        $failed = 0;
        $DBLIB->where("s3files_storage", array_values(array_diff(array_keys(FileStorage::TYPES), ["S3"])), "IN"); //Buckets have lifecycle rules for this
        $DBLIB->where("s3files_meta_physicallyStored", 1);
        $DBLIB->where("s3files_meta_deleteOn", null, "IS NOT");
        $DBLIB->where("s3files_meta_deleteOn", $before, "<");
        $files = $DBLIB->get("s3files", null, ["s3files_id", "s3files_path", "s3files_filename", "s3files_extension", "s3files_storage", "storageLocations_id", "s3files_thumbnails"]);
        $archived = count($files);
        $files = array_filter($files, fn($file) => !FileStorage::forFile($file)->isReadOnly());
        $archived -= count($files);
        foreach ($files as $file) {
            $key = FileStorage::key($file);
            if ($dryRun) {
                echo "Would remove file " . $file['s3files_id'] . ": " . $key . "\n";
                continue;
            }
            if (!FileStorage::forFile($file)->delete($key)) {
                $failed++;
                echo "FAILED to remove file " . $file['s3files_id'] . ": " . $key . "\n";
                continue;
            }
            foreach (Thumbnails::keys($file) as $thumbnail) FileStorage::forFile($file)->delete($thumbnail);
            $DBLIB->where("s3files_id", $file['s3files_id']);
            $DBLIB->update("s3files", ["s3files_meta_physicallyStored" => 0]);
            $removed++;
            echo "Removed file " . $file['s3files_id'] . ": " . $key . "\n";
        }
        echo ($dryRun ? count($files) . " files would be removed" : $removed . " files removed, " . $failed . " failed") . "\n";
        //Backup copies, wherever the file itself was, and those of files a bucket has removed itself
        $DBLIB->where("s3files_backupLocation", null, "IS NOT");
        $DBLIB->where("s3files_meta_deleteOn", $before, "<");
        $copies = 0;
        $kept = 0;
        foreach ($DBLIB->get("s3files", null, ["s3files_id", "s3files_path", "s3files_filename", "s3files_extension", "s3files_backupLocation"]) as $file) {
            if ($dryRun) echo "Would remove the backup copy of file " . $file['s3files_id'] . "\n";
            elseif (FileBackup::remove($file)) $copies++;
            else {
                $kept++;
                echo "FAILED to remove the backup copy of file " . $file['s3files_id'] . "\n";
            }
        }
        $failed += $kept;
        if ($copies + $kept > 0) echo $copies . " backup copies removed, " . $kept . " failed\n";
        if ($archived > 0) echo $archived . " deleted files are in read-only locations, so were left there\n";
        exit($failed > 0 ? 1 : 0);

    case "backup":
        $location = FileBackup::location();
        if ($location === null) {
            fwrite(STDERR, "No location has been chosen for backup copies: choose one on the File storage page\n");
            exit(1);
        }
        $after = 0;
        $limit = isset($options['limit']) ? max(0, (int) $options['limit']) : PHP_INT_MAX;
        $made = 0;
        $failed = 0;
        while ($made + $failed < $limit) {
            FileBackup::whereNeeded();
            $DBLIB->where("s3files_id", $after, ">");
            $DBLIB->orderBy("s3files_id", "ASC");
            $file = $DBLIB->getOne("s3files");
            if (!$file) break;
            $after = (int) $file['s3files_id'];
            $problem = FileBackup::make($file);
            if ($problem === null) $made++;
            else {
                $failed++;
                echo "FAILED to back up file " . $after . ": " . $problem . "\n";
            }
        }
        echo $made . " files copied to " . $location->shortName() . ", " . $failed . " failed\n";
        exit($failed > 0 ? 1 : 0);

    case "restore":
        $to = isset($options['to']) ? locationOption($options['to'], "to") : null;
        if ($to?->whyNoNewFiles() !== null) usage($to->whyNoNewFiles());
        $dryRun = isset($options['dry-run']);
        $restored = 0;
        $failed = 0;
        $unknown = 0;
        FileBackup::whereWanted();
        $DBLIB->where("s3files_backupTime", null, "IS NOT");
        $DBLIB->orderBy("s3files_id", "ASC");
        foreach ($DBLIB->get("s3files") as $file) {
            $state = FileBackup::check($file);
            if ($state === "there") continue;
            if ($state === "unknown" and $to === null) {
                $unknown++;
                continue;
            }
            $name = "file " . $file['s3files_id'] . " to " . ($to ?? FileStorage::forFile($file))->shortName() . ": " . FileStorage::key($file);
            if ($dryRun) {
                echo "Would restore " . $name . "\n";
                $restored++;
                continue;
            }
            $problem = FileBackup::restore($file, $to);
            if ($problem === null) $restored++;
            else $failed++;
            echo ($problem === null ? "Restored " : "FAILED to restore ") . $name . ($problem === null ? "" : " (" . $problem . ")") . "\n";
        }
        echo $restored . ($dryRun ? " files would be restored" : " files restored, " . $failed . " failed") . "\n";
        if ($unknown > 0) echo $unknown . " files with backup copies are in locations that can't be reached, so were left alone. To put them somewhere else, give a location with --to\n";
        exit($failed + $unknown > 0 ? 1 : 0);

    case "thumbnails":
        $after = 0;
        $limit = isset($options['limit']) ? max(0, (int) $options['limit']) : PHP_INT_MAX;
        $made = 0;
        $none = 0;
        $failed = 0;
        while ($made + $none + $failed < $limit) {
            Thumbnails::whereMissing(isset($options['all']));
            $DBLIB->where("s3files_id", $after, ">");
            $DBLIB->orderBy("s3files_id", "ASC");
            $file = $DBLIB->getOne("s3files");
            if (!$file) break;
            $after = (int) $file['s3files_id'];
            $bits = Thumbnails::make($file);
            if ($bits === null) {
                $failed++;
                echo "FAILED to make thumbnails of file " . $after . " (" . FileStorage::forFile($file)->shortName() . ": " . FileStorage::key($file) . ")\n";
            } elseif ($bits === 0) $none++;
            else $made++;
        }
        echo $made . " pictures given thumbnails, " . $none . " that need none, " . $failed . " failed\n";
        exit($failed > 0 ? 1 : 0);

    case "clean-uploads":
        $hours = $options['hours'] ?? 24;
        if (!is_numeric($hours) or $hours < 0) usage("--hours must be a number of hours");
        echo PartUpload::clean((int) round($hours * 3600)) . " unfinished uploads removed\n";
        exit(0);
}
