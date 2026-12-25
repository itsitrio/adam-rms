<?php

require_once __DIR__ . '/S3FileStorage.php';
require_once __DIR__ . '/LocalFileStorage.php';

/**
 * Where uploaded files are kept: a storage location, which is a row of the storageLocations table.
 *
 * A location has a type, which decides the class that reads and writes its files: an S3-compatible bucket ("S3",
 * S3FileStorage) or a folder on the server ("Local", LocalFileStorage). There can be any number of each. Two are built
 * in, and take their settings from the config rather than from their row: the configured bucket (id 1, the AWS_S3_*
 * values) and the configured folder (id 2, FILES_LOCAL_PATH). The others keep theirs in storageLocations_settings.
 *
 * Each file records the location that holds it in s3files.storageLocations_id (and that location's type in
 * s3files_storage), so changing the settings only affects new uploads: older files are still read from where they were
 * put. The File storage page of the server admin (server/fileStorage.php) and bin/file-storage.php move existing files
 * from one location to another.
 *
 * Rules (set on the File storage page) choose the location of a new file: those of a business, those of a kind (an
 * s3files_meta_type), and those of at least a given size. The first of those that applies to a file decides, in that
 * order, and FILES_STORAGE_DRIVER holds the rest: see FileStorage::forUpload. A setting names a location by its id, or
 * as "S3" or "Local" for the built-in two (see FileStorage::find). One that names no location is passed over.
 *
 * A file's key is "{s3files_path}/{s3files_filename}.{s3files_extension}" in every location, so a bucket and a local
 * folder are laid out the same way, and a bucket's contents can be copied into the folder as they are.
 *
 * Looking up locations and rules makes queries with $DBLIB, so do it before adding where() conditions to one of your own.
 *
 * @see https://open-source.adam-rms.com/docs/v1/hosting/s3-storage
 */
abstract class FileStorage
{
  /** The ids of the built-in locations */
  const S3_LOCATION = 1;
  const LOCAL_LOCATION = 2;

  /** The types of location (storageLocations_type), and the class for each */
  const TYPES = ["S3" => S3FileStorage::class, "Local" => LocalFileStorage::class];

  /** SQL for the id of the location that holds an s3files row. One without a location recorded is in the built-in location of its type */
  const HELD_SQL = "COALESCE(s3files.storageLocations_id, IF(s3files.s3files_storage = 'Local', " . self::LOCAL_LOCATION . ", " . self::S3_LOCATION . "))";

  /** The kinds of file a rule can send to a location: s3files_meta_type => what the File storage page calls it */
  const KINDS = [
    2 => "Asset type pictures", 3 => "Asset type files", 4 => "Asset files", 7 => "Project files", 8 => "Maintenance job files",
    9 => "User pictures", 5 => "Business logos", 10 => "Business email header images", 11 => "Location files",
    12 => "Training module pictures", 13 => "Training module step images", 14 => "Payment files",
    15 => "Public site files", 16 => "Public site homepage images", 17 => "Public site header images",
    18 => "Crew vacancy application files", 19 => "CMS page images",
    20 => "Invoices", 21 => "Quotes", 22 => "Delivery notes", 28 => "Change orders", 29 => "Call sheets",
    23 => "Purchase orders", 24 => "Vendor paperwork", 25 => "Purchase order receipts", 26 => "Vendor bills",
  ];

  /** @var FileStorage[]|null Every location by its id, once they have been looked up in this request */
  private static ?array $all = null;

  /** The location's row of storageLocations */
  private array $row;
  /** Its storageLocations_settings, which are empty for a built-in location: see S3FileStorage::setting and LocalFileStorage::basePath */
  protected array $settings;

  final public function __construct(array $row)
  {
    $this->row = $row;
    $settings = json_decode((string) ($row['storageLocations_settings'] ?? ""), true);
    $this->settings = is_array($settings) ? $settings : [];
  }

  /** Every location by its id, including deleted ones, which can still hold files */
  private static function all(): array
  {
    global $DBLIB;
    if (self::$all !== null) return self::$all;
    //The built-in locations are there whatever the table says
    $rows = [
      self::S3_LOCATION => ["storageLocations_id" => self::S3_LOCATION, "storageLocations_name" => "S3 bucket", "storageLocations_type" => "S3", "storageLocations_builtIn" => 1],
      self::LOCAL_LOCATION => ["storageLocations_id" => self::LOCAL_LOCATION, "storageLocations_name" => "Local folder", "storageLocations_type" => "Local", "storageLocations_builtIn" => 1],
    ];
    $DBLIB->orderBy("storageLocations_id", "ASC");
    foreach ($DBLIB->get("storageLocations") ?: [] as $row) $rows[(int) $row['storageLocations_id']] = $row;
    self::$all = [];
    foreach ($rows as $id => $row) {
      $class = self::TYPES[$row['storageLocations_type']] ?? null;
      if ($class !== null) self::$all[$id] = new $class($row);
    }
    return self::$all;
  }

  /** The locations files can be put in, by their id: those that haven't been deleted */
  public static function locations(): array
  {
    return array_filter(self::all(), fn($location) => !$location->isDeleted());
  }

  /** The location with this id, deleted or not, or null */
  public static function byId(int $id): ?FileStorage
  {
    return self::all()[$id] ?? null;
  }

  /**
   * The location a setting or a request names: its id, or "S3" or "Local" for the built-in ones. Null if there is no
   * such location, or it has been deleted.
   */
  public static function find($reference): ?FileStorage
  {
    if (!is_string($reference) and !is_int($reference)) return null;
    //Config from environment variables isn't validated, so "local" or " Local" mean Local too
    $reference = trim((string) $reference);
    if (strcasecmp($reference, "S3") === 0) return self::byId(self::S3_LOCATION);
    if (strcasecmp($reference, "Local") === 0) return self::byId(self::LOCAL_LOCATION);
    if (!ctype_digit($reference)) return null;
    return self::locations()[(int) $reference] ?? null;
  }

  /**
   * The rules that send new files somewhere other than the configured location:
   * ["kinds" => [s3files_meta_type => location id], "largeBytes" => the size from which largeLocation holds a file (0 for no such rule), "largeLocation" => location id, or null if the setting names none]
   */
  public static function rules(): array
  {
    global $CONFIGCLASS;
    $kinds = [];
    $saved = json_decode((string) $CONFIGCLASS->get('FILES_STORAGE_KINDS'), true);
    foreach (is_array($saved) ? $saved : [] as $kind => $reference) {
      $location = self::find($reference);
      if (isset(self::KINDS[$kind]) and $location !== null) $kinds[(int) $kind] = $location->id();
    }
    $megabytes = $CONFIGCLASS->get('FILES_STORAGE_LARGE_MB');
    $large = trim((string) $CONFIGCLASS->get('FILES_STORAGE_LARGE_DRIVER'));
    $large = self::find($large === "" ? self::S3_LOCATION : $large);
    return [
      "kinds" => $kinds,
      "largeBytes" => (is_numeric($megabytes) and $megabytes > 0 and $large !== null) ? (int) round($megabytes * 1048576) : 0,
      "largeLocation" => $large?->id(),
    ];
  }

  /** The id of the location a business's new files go to (instances_storageLocation), or null if the server's rules decide */
  public static function businessLocation($instanceId): ?int
  {
    global $DBLIB;
    static $locations = [];
    if (!is_numeric($instanceId)) return null;
    $instanceId = (int) $instanceId;
    if (!array_key_exists($instanceId, $locations)) {
      $DBLIB->where("instances_id", $instanceId);
      $locations[$instanceId] = self::find($DBLIB->getValue("instances", "instances_storageLocation"))?->id();
    }
    return $locations[$instanceId];
  }

  /**
   * The location to store a new file in: its business's if it has one, or else its kind's, or else the one for large
   * files if it is large enough, or else the configured one.
   *
   * @param mixed $kind The file's s3files_meta_type
   * @param mixed $instanceId The business it belongs to
   * @param mixed $size Its size in bytes, or null if that isn't known yet (the rule for large files is then passed over)
   */
  public static function forUpload($kind, $instanceId, $size = null): FileStorage
  {
    $business = self::businessLocation($instanceId);
    if ($business !== null) return self::byId($business);
    $rules = self::rules();
    if (is_numeric($kind) and isset($rules['kinds'][(int) $kind])) return self::byId($rules['kinds'][(int) $kind]);
    if ($rules['largeBytes'] > 0 and is_numeric($size) and $size >= $rules['largeBytes']) return self::byId($rules['largeLocation']);
    return self::configured();
  }

  /**
   * SQL for the id of the location that should hold each s3files row (as forUpload works out for a new file), for a
   * query on s3files joined to instances. Everything in it is a number from validated settings, never from a request.
   */
  public static function belongsSql(): string
  {
    $rules = self::rules();
    $choices = ["IF(instances.instances_storageLocation IN (" . implode(", ", array_map('intval', array_keys(self::locations()))) . "), instances.instances_storageLocation, NULL)"];
    if (count($rules['kinds']) > 0) {
      $cases = "";
      foreach ($rules['kinds'] as $kind => $location) $cases .= " WHEN " . (int) $kind . " THEN " . (int) $location;
      $choices[] = "CASE s3files.s3files_meta_type" . $cases . " ELSE NULL END";
    }
    if ($rules['largeBytes'] > 0) $choices[] = "IF(s3files.s3files_meta_size >= " . (int) $rules['largeBytes'] . ", " . (int) $rules['largeLocation'] . ", NULL)";
    $choices[] = (string) self::configured()->id();
    return "COALESCE(" . implode(", ", $choices) . ")";
  }

  /**
   * Limits the next $DBLIB query on s3files to the stored files a move would take, and joins instances to it:
   *  $to "rules" - every file held by a location other than the one the rules give it
   *  $to a location - every file held anywhere else, or with $filter only those of a business
   *                   (["business" => instances_id]), of a kind (["kind" => s3files_meta_type]), or of at least or
   *                   under a size (["minBytes" => n], ["maxBytes" => n])
   */
  public static function whereToMove(string|FileStorage $to, array $filter = []): void
  {
    global $DBLIB;
    $belongs = $to instanceof FileStorage ? (string) $to->id() : self::belongsSql(); //Before the query is begun, as this can make its own
    $DBLIB->join("instances", "instances.instances_id=s3files.instances_id", "LEFT");
    $DBLIB->where("s3files.s3files_meta_physicallyStored", 1);
    $DBLIB->where(self::HELD_SQL . " <> " . $belongs);
    if (!$to instanceof FileStorage) return;
    if (isset($filter['business'])) $DBLIB->where("s3files.instances_id", (int) $filter['business']);
    if (isset($filter['kind'])) $DBLIB->where("s3files.s3files_meta_type", (int) $filter['kind']);
    if (isset($filter['minBytes'])) $DBLIB->where("s3files.s3files_meta_size", (int) $filter['minBytes'], ">=");
    if (isset($filter['maxBytes'])) $DBLIB->where("s3files.s3files_meta_size", (int) $filter['maxBytes'], "<");
  }

  /** The locations a new file of this kind and business could go to, depending on its size */
  public static function possibleFor($kind, $instanceId): array
  {
    $rules = self::rules();
    $possible = [];
    foreach ($rules['largeBytes'] > 0 ? [0, $rules['largeBytes']] : [0] as $size) {
      $location = self::forUpload($kind, $instanceId, $size);
      $possible[$location->id()] = $location;
    }
    return array_values($possible);
  }

  /**
   * How a browser uploads a file of this kind to this business:
   *  "direct" - it asks api/s3files/generateSignatureUppy.php where to send each file, as some or all go straight to a bucket
   *  "server" - to api/s3files/upload.php, as all go to one bucket through this server
   *  "app"    - to api/s3files/appUploader.php, which stores each in the location it should have
   */
  public static function uploadRoute($kind, $instanceId): string
  {
    $possible = self::possibleFor($kind, $instanceId);
    foreach ($possible as $location) {
      if ($location->uploadMethod() === "direct") return "direct";
    }
    return (count($possible) === 1 and $possible[0]->type() === "S3") ? "server" : "app";
  }

  /** Whether browsers upload to any bucket this way: see uploadMethod() */
  public static function anyBucketUploads(string $method): bool
  {
    foreach (self::locations() as $location) {
      if ($location->type() === "S3" and $location->uploadMethod() === $method) return true;
    }
    return false;
  }

  /** Whether files are sent to browsers this way from any bucket, including a deleted one that can still hold files: see delivery() */
  public static function anyBucketDelivers(string $delivery): bool
  {
    foreach (self::all() as $location) {
      if ($location->type() === "S3" and $location->delivery() === $delivery) return true;
    }
    return false;
  }

  /** The location new uploads go to when no rule sends them elsewhere. The configured bucket is the default */
  public static function configured(): FileStorage
  {
    global $CONFIGCLASS;
    return self::find($CONFIGCLASS->get('FILES_STORAGE_DRIVER')) ?? self::byId(self::S3_LOCATION);
  }

  /**
   * The location that holds a file (an s3files row, with its storageLocations_id and s3files_storage). One without a
   * location recorded is in the built-in location of its type, which is the bucket for files uploaded before there was a choice.
   */
  public static function forFile(array $file): FileStorage
  {
    $location = isset($file['storageLocations_id']) ? self::byId((int) $file['storageLocations_id']) : null;
    return $location ?? self::byId(strcasecmp((string) ($file['s3files_storage'] ?? ""), "Local") === 0 ? self::LOCAL_LOCATION : self::S3_LOCATION);
  }

  /** Where a file (an s3files row) is kept, relative to the bucket or the storage folder */
  public static function key(array $file): string
  {
    return $file['s3files_path'] . "/" . $file['s3files_filename'] . '.' . $file['s3files_extension'];
  }

  /**
   * Limits the next $DBLIB query on s3files to the files this location holds: those that are stored, deleted ones that
   * haven't been removed yet included (they could still be restored) unless $includeDeleted is false
   */
  public function whereHeld(bool $includeDeleted = true): void
  {
    global $DBLIB;
    $DBLIB->where("s3files_meta_physicallyStored", 1);
    if (!$includeDeleted) $DBLIB->where("(s3files_meta_deleteOn >= '" . date("Y-m-d H:i:s") . "' OR s3files_meta_deleteOn IS NULL)");
    $DBLIB->where(self::HELD_SQL . " = " . $this->id());
  }

  /**
   * Copies a file (an s3files row) from the location that holds it to $to, and records that $to now holds it. The
   * original is left where it was unless $deleteSource.
   *
   * @return array ["moved" => bool, "error" => null, or "read" or "store" for the step that failed, "sourceDeleted" => bool]
   */
  public static function move(array $file, FileStorage $to, bool $deleteSource = false): array
  {
    global $DBLIB;
    $from = self::forFile($file);
    $key = self::key($file);
    $result = ["moved" => false, "error" => null, "sourceDeleted" => false];
    $temporary = tempnam(sys_get_temp_dir(), "adamrms-file-");
    if (!$from->download($key, $temporary)) $result['error'] = "read";
    elseif (!$to->put($key, $temporary, LocalFileStorage::mimeType($file['s3files_extension'])) or !$to->exists($key)) $result['error'] = "store";
    else {
      $DBLIB->where("s3files_id", $file['s3files_id']);
      $DBLIB->update("s3files", $to->fileColumns());
      $result['moved'] = true;
      if ($deleteSource and $from->isSamePlaceAs($to)) $result['sourceDeleted'] = true; //Two locations for one bucket or folder: there is only the one copy, so it stays
      elseif ($deleteSource) {
        $result['sourceDeleted'] = $from->delete($key);
        //Two locations can also be one bucket by different addresses, which only shows once the "original" is gone
        if ($from->type() === $to->type() and !$to->exists($key)) $to->put($key, $temporary, LocalFileStorage::mimeType($file['s3files_extension']));
      }
    }
    @unlink($temporary);
    return $result;
  }

  public function id(): int
  {
    return (int) $this->row['storageLocations_id'];
  }

  /** What the location is called: "S3 bucket" and "Local folder" for the built-in ones */
  public function name(): string
  {
    return (string) $this->row['storageLocations_name'];
  }

  /** One of TYPES */
  public function type(): string
  {
    return (string) $this->row['storageLocations_type'];
  }

  /** Whether its settings come from the config rather than its row */
  public function isBuiltIn(): bool
  {
    return (int) ($this->row['storageLocations_builtIn'] ?? 0) === 1;
  }

  public function isDeleted(): bool
  {
    return (int) ($this->row['storageLocations_deleted'] ?? 0) === 1;
  }

  /** How settings, the API and the command line name the location (see find): "S3" or "Local" for the built-in ones, or else its id */
  public function reference(): string
  {
    return $this->isBuiltIn() ? $this->type() : (string) $this->id();
  }

  /** What messages call the location: "S3" or "Local" for the built-in ones, or else its name */
  public function shortName(): string
  {
    return $this->isBuiltIn() ? $this->type() : $this->name();
  }

  /** The s3files columns that record that this location holds a file, for an insert or an update */
  public function fileColumns(): array
  {
    return ["storageLocations_id" => $this->id(), "s3files_storage" => $this->type()];
  }

  /** The location's own choice of delivery (storageLocations_delivery) or upload method (storageLocations_upload), or null to follow the server's configuration */
  protected function choice(string $column, array $allowed): ?string
  {
    $choice = $this->row[$column] ?? null;
    return in_array($choice, $allowed, true) ? $choice : null;
  }

  /** How browsers get files from here: "server", through this server, or "signed", from the bucket itself with a signed link */
  abstract public function delivery(): string;

  /** How browsers send files here: "server", through this server, or "direct", straight to the bucket */
  abstract public function uploadMethod(): string;

  /** The bucket's name, or the folder */
  abstract public function where(): string;

  /** Whether another location keeps its files in the same bucket or folder as this one, as far as their settings show */
  abstract protected function isSamePlaceAs(FileStorage $other): bool;

  /** Why files can't be stored here as it is configured, or null if they can */
  abstract public function problem(): ?string;

  /** Stores the file at $sourceFile (a path on the server) under $key, replacing anything already there */
  abstract public function put(string $key, string $sourceFile, ?string $contentType = null): bool;

  /** The file's contents, or only its first $firstBytes, or false if it can't be read */
  abstract public function get(string $key, ?int $firstBytes = null): string|false;

  /**
   * The file's contents as a stream, so a large one isn't held in memory, or false if it can't be read
   *
   * @return array|false ["size" => its size in bytes, or null if that isn't known, "body" => Psr\Http\Message\StreamInterface]
   */
  abstract public function open(string $key): array|false;

  /** Saves the file to $destinationFile (a path on the server) */
  abstract public function download(string $key, string $destinationFile): bool;

  abstract public function exists(string $key): bool;

  /** The file's size in bytes, or false if it isn't there */
  abstract public function size(string $key): int|false;

  abstract public function delete(string $key): bool;

  /**
   * A link the user's browser can fetch the file from, which works for anyone who has it until $expiry (a strtotime()
   * string such as "+10 minutes"). Callers must check the user may see the file first: see bCMS::s3URL.
   *
   * @param bool $withDisposition Whether to ask for a Content-Disposition header, which some image proxies can't handle
   */
  abstract public function url(array $file, bool $forceDownload, string $expiry, bool $withDisposition = true): string|false;

  /** The origins browsers reach the location's files at, for the Content-Security-Policy. None when they go through this server */
  public function browserOrigins(): array
  {
    return [];
  }
}
