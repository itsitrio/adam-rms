<?php

require_once __DIR__ . '/S3FileStorage.php';
require_once __DIR__ . '/LocalFileStorage.php';
require_once __DIR__ . '/RemoteFileStorage.php';
require_once __DIR__ . '/HttpFileStorage.php';
require_once __DIR__ . '/WebDavFileStorage.php';
require_once __DIR__ . '/AzureFileStorage.php';
require_once __DIR__ . '/SftpFileStorage.php';
require_once __DIR__ . '/PartUpload.php';
require_once __DIR__ . '/Thumbnails.php';
require_once __DIR__ . '/FileBackup.php';
require_once __DIR__ . '/StoredFiles.php';

/**
 * Where uploaded files are kept: a storage location, which is a row of the storageLocations table.
 *
 * A location has a type, which decides the class that reads and writes its files: an S3-compatible bucket ("S3",
 * S3FileStorage), a folder on the server ("Local", LocalFileStorage), or a folder or container on another server, whose
 * files always travel through this one (RemoteFileStorage): "WebDAV" (WebDavFileStorage), "SFTP" (SftpFileStorage) and
 * "Azure" (AzureFileStorage). There can be any number of each. Two are built in, and take their settings from the config rather than from their row: the configured bucket (id 1, the AWS_S3_*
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
 * A location can be public (S3FileStorage::delivery() is "public"): browsers get permanent links to its files that anyone
 * can open. It may only ever hold the kinds of file that are shown without a login (PUBLIC_KINDS), so it is never the
 * configured location, a business's or the one for large files, a rule for another kind that names it is passed over
 * (forUpload), and move() won't put another kind of file in it.
 *
 * A location of any type can be read-only (isReadOnly), for an archive of old files: files are read from it, but put() and
 * delete() refuse, whoever calls them, so nothing is ever added to it or removed from it. Like a public one, it is passed
 * over wherever a new file's location is chosen, and nothing can be moved to it. Its files can be moved elsewhere, which
 * leaves the originals there.
 *
 * One location can be chosen to hold a backup copy of every file (isBackup): see FileBackup. It holds nothing else, so it is
 * passed over in the same way, and can be neither public nor read-only.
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
  const TYPES = ["S3" => S3FileStorage::class, "Local" => LocalFileStorage::class, "WebDAV" => WebDavFileStorage::class, "SFTP" => SftpFileStorage::class, "Azure" => AzureFileStorage::class];

  /** What the File storage page calls each type. A type's name in TYPES can be up to 10 characters, the length of the columns that hold it */
  const TYPE_NAMES = ["S3" => "S3-compatible bucket", "Local" => "Folder on the server", "WebDAV" => "WebDAV folder", "SFTP" => "SFTP server", "Azure" => "Azure Blob Storage"];

  /**
   * The kinds of file (s3files_meta_type) shown to anyone, without a login: pictures of asset types, business logos and
   * email headers, and the public site's files and pictures. bCMS::s3URL lets anyone see these, and only these, and they
   * are the only kinds a public location may hold.
   */
  const PUBLIC_KINDS = [2, 5, 10, 15, 16, 17];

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

  /**
   * The record a file of each kind belongs to, as the pages that show the files find them: what it is called, its table,
   * the column of its id (which s3files_meta_subType holds, unless "pointer" is the column of the record that holds the
   * file's id instead), the column that says it was deleted, SQL for its name, and the page that shows it, with a column
   * in {}. Used by the file browser of the server admin: see StoredFiles. Everything here goes into SQL as it is.
   */
  const RECORDS = [
    2 => ["what" => "Asset type", "table" => "assetTypes", "id" => "assetTypes_id", "name" => "assetTypes_name", "page" => "asset.php?id={assetTypes_id}"],
    3 => ["what" => "Asset type", "table" => "assetTypes", "id" => "assetTypes_id", "name" => "assetTypes_name", "page" => "asset.php?id={assetTypes_id}"],
    4 => ["what" => "Asset", "table" => "assets", "id" => "assets_id", "deleted" => "assets_deleted", "name" => "assets_tag", "page" => "asset.php?id={assetTypes_id}"],
    5 => ["what" => "Business", "table" => "instances", "id" => "instances_id", "pointer" => "instances_logo", "deleted" => "instances_deleted", "name" => "instances_name", "page" => "instances/settings.php"],
    7 => ["what" => "Project"] + self::PROJECT, 20 => ["what" => "Invoice of"] + self::PROJECT, 21 => ["what" => "Quote of"] + self::PROJECT, 22 => ["what" => "Delivery note of"] + self::PROJECT,
    28 => ["what" => "Change order of"] + self::PROJECT, 29 => ["what" => "Call sheet of"] + self::PROJECT,
    8 => ["what" => "Maintenance job", "table" => "maintenanceJobs", "id" => "maintenanceJobs_id", "deleted" => "maintenanceJobs_deleted", "name" => "COALESCE(maintenanceJobs_title, CONCAT('Job ', maintenanceJobs_id))", "page" => "maintenance/job.php?id={maintenanceJobs_id}"],
    9 => ["what" => "User", "table" => "users", "id" => "users_userid", "pointer" => "users_thumbnail", "deleted" => "users_deleted", "name" => "CONCAT_WS(' ', users_name1, users_name2)", "page" => "user.php?id={users_userid}"],
    10 => ["what" => "Business", "table" => "instances", "id" => "instances_id", "pointer" => "instances_emailHeader", "deleted" => "instances_deleted", "name" => "instances_name", "page" => "instances/settings.php"],
    11 => ["what" => "Location", "table" => "locations", "id" => "locations_id", "deleted" => "locations_deleted", "name" => "locations_name", "page" => "location/index.php?files&id={locations_id}"],
    12 => ["what" => "Training module", "table" => "modules", "id" => "modules_id", "pointer" => "modules_thumbnail", "deleted" => "modules_deleted", "name" => "modules_name", "page" => "training/module.php?id={modules_id}"],
    13 => ["what" => "Training module step", "table" => "modulesSteps", "id" => "modulesSteps_id", "deleted" => "modulesSteps_deleted", "name" => "modulesSteps_name", "page" => "training/module.php?id={modules_id}"],
    14 => ["what" => "Payment for", "table" => "payments", "id" => "payments_id", "deleted" => "payments_deleted", "name" => "(SELECT projects_name FROM projects WHERE projects.projects_id = payments.projects_id)", "page" => "project/index.php?id={projects_id}"],
    15 => ["what" => "Public site of"] + self::PUBLIC_SITE, 16 => ["what" => "Public site of"] + self::PUBLIC_SITE, 17 => ["what" => "Public site of"] + self::PUBLIC_SITE,
    18 => ["what" => "Crew vacancy", "table" => "projectsVacantRoles", "id" => "projectsVacantRoles_id", "deleted" => "projectsVacantRoles_deleted", "name" => "projectsVacantRoles_name", "page" => "project/crew/applications.php?id={projectsVacantRoles_id}"],
    19 => ["what" => "CMS page", "table" => "cmsPages", "id" => "cmsPages_id", "deleted" => "cmsPages_deleted", "name" => "cmsPages_name", "page" => "cms/index.php?p={cmsPages_id}"],
    23 => ["what" => "Purchase order", "table" => "purchaseOrders", "id" => "purchaseOrders_id", "deleted" => "purchaseOrders_deleted", "name" => "CONCAT_WS(' ', CONCAT('(record ', purchaseOrders_id, ')'), purchaseOrders_payeeName)", "page" => "purchaseOrder.php?id={purchaseOrders_id}"],
    24 => ["what" => "Vendor", "table" => "vendorPaperwork", "id" => "vendorPaperwork_id", "deleted" => "vendorPaperwork_deleted", "name" => "(SELECT vendors_name FROM vendors WHERE vendors.vendors_id = vendorPaperwork.vendors_id)", "page" => "vendor.php?id={vendors_id}"],
    25 => ["what" => "Receipt of purchase order", "table" => "purchaseOrderReceipts", "id" => "purchaseOrderReceipts_id", "deleted" => "purchaseOrderReceipts_deleted", "name" => "CONCAT('(record ', purchaseOrders_id, ')')", "page" => "purchaseOrder.php?id={purchaseOrders_id}"],
    26 => ["what" => "Vendor bill", "table" => "vendorBills", "id" => "vendorBills_id", "deleted" => "vendorBills_deleted", "name" => "CONCAT_WS(' ', vendorBills_number, vendorBills_payeeName)", "page" => "vendorBill.php?id={vendorBills_id}"],
  ];
  private const PROJECT = ["table" => "projects", "id" => "projects_id", "deleted" => "projects_deleted", "name" => "projects_name", "page" => "project/index.php?id={projects_id}"];
  private const PUBLIC_SITE = ["table" => "instances", "id" => "instances_id", "deleted" => "instances_deleted", "name" => "instances_name", "page" => "instances/public.php"];

  /** @var FileStorage[]|null Every location by its id, once they have been looked up in this request */
  private static ?array $all = null;

  /** The location's row of storageLocations */
  private array $row;
  /** Its storageLocations_settings, which are empty for a built-in location: see S3FileStorage::setting and LocalFileStorage::basePath */
  protected array $settings;

  /** What went wrong the last time a file was stored, read or deleted here, for test(). Null if nothing did, or it isn't known */
  protected ?string $lastError = null;

  private ?bool $reachable = null;

  /** Why the location of the backup copies can't be made something else */
  const IS_BACKUP = "It holds the backup copies. Choose another place for those first, under Backup copies";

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
      $location = self::make($row);
      if ($location !== null) self::$all[$id] = $location;
    }
    return self::$all;
  }

  /** The location a row of storageLocations describes, whether or not it has been saved. Null if its type is unknown */
  public static function make(array $row): ?FileStorage
  {
    $class = self::TYPES[$row['storageLocations_type'] ?? ""] ?? null;
    return $class === null ? null : new $class($row);
  }

  /** The locations files can be put in, by their id: those that haven't been deleted */
  public static function locations(): array
  {
    return array_filter(self::all(), fn($location) => !$location->isDeleted());
  }

  /** Every location by its id, including deleted ones, which can still hold files */
  public static function allLocations(): array
  {
    return self::all();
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
      if (isset(self::KINDS[$kind]) and $location !== null and $location->accepts($kind)) $kinds[(int) $kind] = $location->id();
    }
    $megabytes = $CONFIGCLASS->get('FILES_STORAGE_LARGE_MB');
    $large = trim((string) $CONFIGCLASS->get('FILES_STORAGE_LARGE_DRIVER'));
    $large = self::find($large === "" ? self::S3_LOCATION : $large);
    if ($large !== null and !$large->takesAnyFile()) $large = null;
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
      $location = self::find($DBLIB->getValue("instances", "instances_storageLocation"));
      $locations[$instanceId] = ($location === null or !$location->takesAnyFile()) ? null : $location->id();
    }
    return $locations[$instanceId];
  }

  /**
   * The location to store a new file in: its business's if it has one, or else its kind's, or else the one for large
   * files if it is large enough, or else the configured one. Never a read-only location, nor a public one, unless the
   * kind's own rule names it and the kind is one of PUBLIC_KINDS.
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
    if (is_numeric($kind) and isset($rules['kinds'][(int) $kind])) {
      $location = self::byId($rules['kinds'][(int) $kind]);
      if ($location->accepts($kind)) return $location; //Asked of the kind as it was given: "2.9" is recorded as kind 3
    }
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
    $choosable = array_keys(array_filter(self::locations(), fn($location) => $location->takesAnyFile()));
    $choices = ["IF(instances.instances_storageLocation IN (" . implode(", ", array_map('intval', $choosable ?: [0])) . "), instances.instances_storageLocation, NULL)"];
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
   *  $to "rules" - every file held by a location other than the one the rules give it, except those in a read-only
   *                one, which is where an archive's files belong
   *  $to a location - every file held anywhere else, or with $filter only those of a business
   *                   (["business" => instances_id]), of a kind (["kind" => s3files_meta_type]), or of at least or
   *                   under a size (["minBytes" => n], ["maxBytes" => n]). For a public location, only files of
   *                   the kinds it may hold
   */
  public static function whereToMove(string|FileStorage $to, array $filter = []): void
  {
    global $DBLIB;
    $belongs = $to instanceof FileStorage ? (string) $to->id() : self::belongsSql(); //Before the query is begun, as this can make its own
    $DBLIB->join("instances", "instances.instances_id=s3files.instances_id", "LEFT");
    $DBLIB->where("s3files.s3files_meta_physicallyStored", 1);
    $DBLIB->where(self::HELD_SQL . " <> " . $belongs);
    if (!$to instanceof FileStorage) {
      $archives = array_keys(array_filter(self::all(), fn($location) => $location->isReadOnly()));
      if (count($archives) > 0) $DBLIB->where(self::HELD_SQL . " NOT IN (" . implode(", ", array_map('intval', $archives)) . ")");
      return;
    }
    if ($to->isPublic()) $DBLIB->where("s3files.s3files_meta_type", self::PUBLIC_KINDS, "IN");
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

  /** The location new uploads go to when no rule sends them elsewhere. The configured bucket is the default. Never a public one, nor a read-only one while there is any other */
  public static function configured(): FileStorage
  {
    global $CONFIGCLASS;
    foreach ([self::find($CONFIGCLASS->get('FILES_STORAGE_DRIVER')), self::byId(self::S3_LOCATION), self::byId(self::LOCAL_LOCATION), ...self::locations()] as $location) {
      if ($location !== null and $location->takesAnyFile()) return $location;
    }
    return self::byId(self::LOCAL_LOCATION); //Which can't be public. If it is read-only, as every other then is, it refuses the file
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

  /** Where a file (an s3files row) is kept, relative to the bucket or the storage folder, or if it has a "thumbnail", where the thumbnail of that size is */
  public static function key(array $file): string
  {
    if (isset($file['thumbnail'])) return Thumbnails::key($file, $file['thumbnail']);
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
   * To be called once a new file has been stored and its s3files row inserted, wherever that is done: makes what is kept
   * alongside it, and its backup copy. Nothing here can fail the upload, which has already worked.
   *
   * @param string|null $localFile Where the file is on this server, if it still is, so it needn't be fetched
   */
  public static function stored($fileId, ?string $localFile = null): void
  {
    global $DBLIB;
    try {
      $DBLIB->where("s3files_id", (int) $fileId);
      $file = $DBLIB->getOne("s3files");
      if (!$file) return;
      FileBackup::uploaded($file, $localFile);
      if ($file['s3files_thumbnails'] === null) Thumbnails::make($file, $localFile);
    } catch (Throwable $e) {
      error_log("File " . (int) $fileId . " was stored, but not everything that goes with it: " . $e->getMessage());
    }
  }

  /**
   * Copies what is under $key in one location to another, by way of $temporary, and with $deleteSource deletes the original
   *
   * @return array ["error" => null, "read" or "store", "sourceDeleted" => bool]
   */
  private static function transfer(string $key, FileStorage $from, FileStorage $to, string $temporary, bool $deleteSource): array
  {
    $type = LocalFileStorage::mimeType(pathinfo($key, PATHINFO_EXTENSION));
    if (!$from->download($key, $temporary)) return ["error" => "read", "sourceDeleted" => false];
    if (!$to->put($key, $temporary, $type) or !$to->exists($key)) return ["error" => "store", "sourceDeleted" => false];
    if (!$deleteSource) return ["error" => null, "sourceDeleted" => false];
    if ($from->isSamePlaceAs($to)) return ["error" => null, "sourceDeleted" => true]; //Two locations for one bucket or folder: there is only the one copy, so it stays
    $deleted = $from->delete($key);
    //Two locations can also be one bucket by different addresses, which only shows once the "original" is gone
    if ($from->type() === $to->type() and !$to->exists($key)) $to->put($key, $temporary, $type);
    return ["error" => null, "sourceDeleted" => $deleted];
  }

  /**
   * Copies a file (an s3files row) from the location that holds it to $to, and records that $to now holds it. Its thumbnails go with it. The
   * original is left where it was unless $deleteSource, and always if it is in a read-only location. A file that $to may not hold (see accepts) isn't moved: include
   * s3files_meta_type in the row, as without it no public location accepts the file.
   *
   * @return array ["moved" => bool, "error" => null, "readonly" if $to is read-only, "backup" if it holds the backup copies, "kind" if it may not hold the file, or "read" or "store" for the step that failed, "sourceDeleted" => bool]
   */
  public static function move(array $file, FileStorage $to, bool $deleteSource = false): array
  {
    global $DBLIB;
    $from = self::forFile($file);
    $key = self::key($file);
    $result = ["moved" => false, "error" => null, "sourceDeleted" => false];
    if ($to->isReadOnly()) return ["error" => "readonly"] + $result;
    if ($to->isBackup()) return ["error" => "backup"] + $result;
    if (!$to->accepts($file['s3files_meta_type'] ?? null)) return ["error" => "kind"] + $result;
    if ($from->isReadOnly()) $deleteSource = false;
    $DBLIB->where("s3files_id", $file['s3files_id']);
    $thumbnails = Thumbnails::keys(["s3files_thumbnails" => $DBLIB->getValue("s3files", "s3files_thumbnails")] + $file);
    $temporary = tempnam(sys_get_temp_dir(), "adamrms-file-");
    $copied = self::transfer($key, $from, $to, $temporary, $deleteSource);
    if ($copied['error'] !== null) $result['error'] = $copied['error'];
    else {
      //One that can't be copied is made again with the others: until then the original is shown
      $lost = 0;
      foreach ($thumbnails as $thumbnail) {
        if (self::transfer($thumbnail, $from, $to, $temporary, $deleteSource)['error'] !== null) $lost++;
      }
      $DBLIB->where("s3files_id", $file['s3files_id']);
      $DBLIB->update("s3files", $to->fileColumns() + ["s3files_missingSince" => null] + ($lost > 0 ? ["s3files_thumbnails" => null] : []));
      $result = ["moved" => true, "sourceDeleted" => $copied['sourceDeleted']] + $result;
    }
    @unlink($temporary);
    return $result;
  }

  /** Whether browsers get permanent links to its files, which anyone can open */
  public function isPublic(): bool
  {
    return false;
  }

  /** Whether files are only ever read from here, never put here or deleted */
  public function isReadOnly(): bool
  {
    return (int) ($this->row['storageLocations_readOnly'] ?? 0) === 1;
  }

  /** Whether it was chosen to hold the backup copies of files, and nothing else: see FileBackup */
  public function isBackup(): bool
  {
    return (int) ($this->row['storageLocations_backup'] ?? 0) === 1 and !$this->isDeleted();
  }

  /** Why nothing new can be sent here, whatever it is, or null if it can */
  public function whyNoNewFiles(): ?string
  {
    if ($this->isReadOnly()) return $this->name() . " is read-only, so no files can be sent there";
    return $this->isBackup() ? $this->name() . " holds the backup copies, so no other files can be sent there" : null;
  }

  /** Whether a new file of any kind can be put here, as the default, a business's location and the one for large files must allow */
  public function takesAnyFile(): bool
  {
    return !$this->isPublic() and !$this->isReadOnly() and !$this->isBackup();
  }

  /** Whether a file of this kind (an s3files_meta_type) may be put here */
  public function accepts($kind): bool
  {
    return !$this->isReadOnly() and !$this->isBackup() and $this->mayHold($kind);
  }

  /** Whether files of this kind (an s3files_meta_type) may be kept here: a public location only holds PUBLIC_KINDS */
  protected function mayHold($kind): bool
  {
    if (!$this->isPublic()) return true;
    return (is_int($kind) or (is_string($kind) and ctype_digit($kind))) and in_array((int) $kind, self::PUBLIC_KINDS, true);
  }

  /** How many stored files it holds, deleted ones that haven't been removed yet included, or only those a public location may not hold */
  public function filesHeld(bool $onlyPrivateKinds = false): int
  {
    global $DBLIB;
    $this->whereHeld();
    if ($onlyPrivateKinds) $DBLIB->where("(s3files_meta_type IS NULL OR s3files_meta_type NOT IN (" . implode(", ", self::PUBLIC_KINDS) . "))");
    return (int) $DBLIB->getValue("s3files", "COUNT(*)");
  }

  /** What sends new files here, as the ends of a sentence starting "it is used for", or only the uses a public location can't have */
  public function uses(bool $onlyPrivate = false): array
  {
    global $DBLIB;
    $rules = self::rules();
    $uses = [];
    if (self::configured()->id() === $this->id()) $uses[] = "files no rule covers";
    if ($rules['largeBytes'] > 0 and $rules['largeLocation'] === $this->id()) $uses[] = "large files";
    foreach ($rules['kinds'] as $kind => $id) {
      if ($id === $this->id() and !($onlyPrivate and in_array($kind, self::PUBLIC_KINDS, true))) $uses[] = self::KINDS[$kind];
    }
    $DBLIB->where("instances_storageLocation", $this->id());
    $DBLIB->where("instances_deleted", 0);
    $businesses = (int) $DBLIB->getValue("instances", "COUNT(*)");
    if ($businesses > 0) $uses[] = $businesses === 1 ? "one business's files" : $businesses . " businesses' files";
    return $uses;
  }

  /** Why this location can't become public (or stay so), or null if it can */
  public function whyNotPublic(): ?string
  {
    global $DBLIB;
    if ($this->isBackup()) return self::IS_BACKUP;
    //Copies from when it was the backup location
    $DBLIB->where("s3files_backupLocation", $this->id());
    $DBLIB->where("(s3files_meta_type IS NULL OR s3files_meta_type NOT IN (" . implode(", ", self::PUBLIC_KINDS) . "))");
    if ($DBLIB->getValue("s3files", "COUNT(*)") > 0) return "It has backup copies of files that need a login, which public links would open to anyone";
    $files = $this->filesHeld(true);
    if ($files > 0) return "It holds " . number_format($files) . ($files === 1 ? " file" : " files") . " of kinds that need a login, which public links would open to anyone. Move " . ($files === 1 ? "it" : "them") . " elsewhere first";
    $uses = $this->uses(true);
    if (count($uses) > 0) return "It is used for " . implode(", ", $uses) . ", which can include files that need a login. Send those somewhere else first, under Where new files go";
    return null;
  }

  /**
   * Another location for the same bucket or folder as this one, of which only one is public, or null. The public address
   * would open the other's files to anyone who has their names, so the two can't share a bucket.
   */
  public function publicClash(): ?FileStorage
  {
    foreach (self::locations() as $other) {
      if ($other->id() !== $this->id() and $other->isPublic() !== $this->isPublic() and $this->isSamePlaceAs($other)) return $other;
    }
    return null;
  }

  /** Why this location can't become read-only, or null if it can */
  public function whyNotReadOnly(): ?string
  {
    if ($this->isBackup()) return self::IS_BACKUP;
    $uses = $this->uses();
    return count($uses) === 0 ? null : "It is used for " . implode(", ", $uses) . ". Send those somewhere else first, under Where new files go";
  }

  /**
   * Another location for the same bucket or folder as this one, of which only one is read-only, or null. What is deleted
   * from the other could be one of the archive's files, so the two can't share a place.
   */
  public function readOnlyClash(): ?FileStorage
  {
    foreach (self::locations() as $other) {
      if ($other->id() !== $this->id() and $other->isReadOnly() !== $this->isReadOnly() and $this->isSamePlaceAs($other)) return $other;
    }
    return null;
  }

  /** Another location for the same place as this one, of which either holds the backup copies, or null. They would be the files themselves */
  public function backupClash(bool $asBackup = false): ?FileStorage
  {
    foreach (self::locations() as $other) {
      if ($other->id() !== $this->id() and ($asBackup or $this->isBackup() or $other->isBackup()) and $this->isSamePlaceAs($other)) return $other;
    }
    return null;
  }

  /** Why this location can't be chosen to hold the backup copies, or null if it can */
  public function whyNotBackup(): ?string
  {
    if ($this->isPublic()) return "It has public links, which would open every file to anyone";
    if ($this->isReadOnly()) return "It is read-only";
    $problem = $this->problem();
    if ($problem !== null) return $problem;
    $clash = $this->backupClash(true);
    if ($clash !== null) return "It is the same place as " . $clash->name() . ", so a copy there would be no backup";
    $files = $this->filesHeld();
    if ($files > 0) return "It holds " . number_format($files) . ($files === 1 ? " file" : " files") . " of its own. Move " . ($files === 1 ? "it" : "them") . " elsewhere first, or use another location";
    $uses = $this->uses();
    return count($uses) === 0 ? null : "It is used for " . implode(", ", $uses) . ". Send those somewhere else first, under Where new files go";
  }

  /** For problem(): storageLocationSave.php refuses this, but the configuration page can point a built-in location anywhere */
  protected function archiveProblem(): ?string
  {
    $archive = $this->isReadOnly() ? null : $this->readOnlyClash();
    if ($archive !== null) return "It is the same place as " . $archive->name() . ", which is read-only. Use another";
    $backup = $this->backupClash();
    if ($backup === null) return null;
    return "It is the same place as " . $backup->name() . ($this->isBackup() ? ", so its copies are no backup" : ", which holds the backup copies") . ". Use another";
  }

  /**
   * Stores a small file, reads it back and deletes it, stopping at the first step that fails. A public location's file
   * is also fetched by its public link. A read-only location is only read from: the start of a file it holds, or if it
   * holds none, what the place itself answers.
   *
   * @return array The steps tried, each ["step" => "write", "read", "list", "public" or "delete", "ok" => bool, "message" => what went wrong, or null]
   */
  public function test(): array
  {
    if ($this->isReadOnly()) return $this->testReading();
    $key = "uploads/CONNECTION-TEST/" . time() . "-" . random_int(1000000000, 9999999999) . ".txt";
    $contents = "AnthroRMS connection test " . bin2hex(random_bytes(8));
    $temporary = tempnam(sys_get_temp_dir(), "adamrms-test-");
    file_put_contents($temporary, $contents);
    $steps = [];
    $record = function (string $step, bool $ok, ?string $message) use (&$steps): bool {
      $steps[] = ["step" => $step, "ok" => $ok, "message" => $ok ? null : $message];
      return $ok;
    };
    $try = function (callable $action, string $fallback): array {
      $this->lastError = null;
      $ok = $action();
      return [$ok, $this->lastError ?? $fallback];
    };
    $written = $record("write", ...$try(fn() => $this->put($key, $temporary, "text/plain"), "The file couldn't be stored"));
    @unlink($temporary);
    if (!$written) return $steps;
    $record("read", ...$try(fn() => $this->get($key) === $contents, "What was read back isn't what was stored"));
    if ($this->isPublic()) {
      $problem = $this->publicProblem($key, $contents);
      $record("public", $problem === null, $problem);
    }
    $record("delete", ...$try(fn() => $this->delete($key), "The file couldn't be deleted"));
    return $steps;
  }

  private function testReading(): array
  {
    global $DBLIB;
    $this->whereHeld(false);
    $DBLIB->where("s3files_meta_size", 0, ">");
    $DBLIB->orderBy("s3files_id", "DESC");
    $file = $DBLIB->getOne("s3files", ["s3files_id", "s3files_path", "s3files_filename", "s3files_extension"]);
    $this->lastError = null;
    $ok = $file ? $this->get(self::key($file), 1) !== false : $this->look();
    $fallback = $file ? "File " . $file['s3files_id'] . ", which is kept here, isn't there" : "It couldn't be opened";
    return [["step" => $file ? "read" : "list", "ok" => $ok, "message" => $ok ? null : ($this->lastError ?? $fallback)]];
  }

  /**
   * test(), unless the location isn't set up, recording how it went
   *
   * @return string|null What is wrong with the location, or null if it works
   */
  public function checkHealth(): ?string
  {
    $failure = $this->problem();
    foreach ($failure === null ? $this->test() : [] as $step) {
      if (!$step['ok']) $failure ??= self::failureOf($step);
    }
    $this->recordHealth($failure);
    return $failure;
  }

  /** What to say of a step of test() that failed */
  public static function failureOf(array $step): string
  {
    $doing = ["write" => "storing a file", "read" => "reading a file", "list" => "opening it", "public" => "opening a file by its public link", "delete" => "deleting a file"];
    return "Failed at " . $doing[$step['step']] . ": " . $step['message'];
  }

  /** Records that the location works, or what is wrong with it, for the File storage page */
  public function recordHealth(?string $failure): void
  {
    global $DBLIB;
    $now = date("Y-m-d H:i:s");
    $columns = $failure === null
      ? ["storageLocations_working" => 1, "storageLocations_workedTime" => $now]
      : ["storageLocations_working" => 0, "storageLocations_failedTime" => $now, "storageLocations_failure" => mb_substr($failure, 0, 255)];
    $this->row = $columns + $this->row;
    $DBLIB->where("storageLocations_id", $this->id());
    $DBLIB->update("storageLocations", $columns, 1);
  }

  /** How the last test went: ["working" => null if there has been none, "worked" => when one last did, "failed" => when one last didn't, "failure" => what was wrong then] */
  public function health(): array
  {
    $working = $this->row['storageLocations_working'] ?? null;
    return [
      "working" => $working === null ? null : (int) $working === 1,
      "worked" => $this->row['storageLocations_workedTime'] ?? null, "failed" => $this->row['storageLocations_failedTime'] ?? null, "failure" => $this->row['storageLocations_failure'] ?? null,
    ];
  }

  /** Whether anything depends on this location working: a built-in one that was never set up, for example, needn't */
  public function isNeeded(): bool
  {
    global $CONFIGCLASS;
    if (!$this->isBuiltIn() or $this->isBackup() or $this->filesHeld() > 0) return true;
    return $CONFIGCLASS->get('FILES_ENABLED') === "Enabled" and count($this->uses()) > 0;
  }

  /**
   * How much each location holds, deleted files that haven't been removed yet included, of each kind and for each
   * business, the largest first: [location id => ["files", "size", "publicFiles" => those of PUBLIC_KINDS,
   * "kinds" and "businesses" => [["name", "files", "size"], ...]]]
   */
  public static function usage(): array
  {
    global $DBLIB;
    $usage = [];
    $sums = ["COUNT(*) AS files", "COALESCE(SUM(s3files.s3files_meta_size), 0) AS size", self::HELD_SQL . " AS held"];
    foreach (["kinds" => "s3files.s3files_meta_type", "businesses" => "s3files.instances_id"] as $by => $column) {
      if ($by === "businesses") $DBLIB->join("instances", "instances.instances_id=s3files.instances_id", "LEFT");
      $DBLIB->where("s3files.s3files_meta_physicallyStored", 1);
      $DBLIB->groupBy("held, " . $column);
      $DBLIB->orderBy("size", "DESC");
      foreach ($DBLIB->get("s3files", null, [...$sums, $column . " AS value", ...($by === "businesses" ? ["MAX(instances.instances_name) AS name"] : [])]) as $row) {
        $location = &$usage[(int) $row['held']];
        $location ??= ["files" => 0, "size" => 0, "publicFiles" => 0, "kinds" => [], "businesses" => []];
        $location[$by][] = ["name" => $by === "kinds" ? (self::KINDS[$row['value'] ?? ""] ?? "Other files") : ($row['name'] ?? "No business"), "files" => (int) $row['files'], "size" => (int) $row['size']];
        if ($by === "kinds") {
          $location['files'] += $row['files'];
          $location['size'] += $row['size'];
          if (in_array((int) $row['value'], self::PUBLIC_KINDS, true)) $location['publicFiles'] += $row['files'];
        }
        unset($location);
      }
    }
    return $usage;
  }

  /** What went wrong the last time a file was read here, or null if nothing did (the file isn't there) or it isn't known */
  public function failure(): ?string
  {
    return $this->lastError;
  }

  /** Whether the file is here: "there", "missing", or "unknown" if the location can't be reached to find out */
  public function state(string $key): string
  {
    $this->lastError = null;
    if ($this->exists($key)) return "there";
    return ($this->lastError === null and $this->reachable()) ? "missing" : "unknown";
  }

  /** Whether the place itself answers, found out once in this request */
  private function reachable(): bool
  {
    return $this->reachable ??= ($this->problem() === null and $this->look());
  }

  /** What the administrator should know about how this location is set up, though it works, or null */
  public function warning(): ?string
  {
    return null;
  }

  /** Why a file stored under $key can't be fetched by its public link, or null if it can. Only for a public location */
  protected function publicProblem(string $key, string $contents): ?string
  {
    return null;
  }

  /** The Content-Type to store a file with, given the one asked for */
  public function contentType(string $extension, ?string $wanted): ?string
  {
    return $wanted;
  }

  /** Whether an address for a bucket, or a public address, is an http(s) one with nothing in it but a host, a port and a path */
  protected static function validUrl(string $url): bool
  {
    if (strlen($url) > 500 or preg_match('#[^A-Za-z0-9.:/_~%\[\]-]#', $url)) return false;
    $parts = parse_url($url);
    return is_array($parts) and in_array(strtolower($parts['scheme'] ?? ""), ["http", "https"], true)
      and preg_match('/^([A-Za-z0-9._-]+|\[[0-9A-Fa-f:.]+\])$/', $parts['host'] ?? "") === 1;
  }

  /** The address of a public location, without a slash on the end, or null if $url isn't one */
  public static function publicUrlFrom(string $url): ?string
  {
    $url = rtrim(trim($url), "/");
    return self::validUrl($url) ? $url : null;
  }

  /**
   * Checks what the File storage page's form says about a location of this type, and makes its storageLocations_settings.
   *
   * @param array $input Strings, by the names of the form's fields
   * @param array $saved The location's settings so far, for what the form leaves out because it is never sent to browsers
   * @return array|string The settings, or what's wrong
   */
  abstract public static function settingsFrom(array $input, array $saved): array|string;

  /** Its settings as settingsFrom() was given them, for the form to show again. This goes to the browser, so never a secret */
  abstract public function formValues(): array;

  /** Its settings, secrets included: not for a browser */
  public function settings(): array
  {
    return $this->settings;
  }

  /** The location's row, as make() takes it */
  public function row(): array
  {
    return $this->row;
  }

  /** The location's own choice of "delivery" or "upload" (null to follow the server's configuration), or its "publicUrl" */
  public function chosen(string $what): ?string
  {
    return $this->row['storageLocations_' . $what] ?? null;
  }

  public function id(): int
  {
    return (int) ($this->row['storageLocations_id'] ?? 0); //0 for one that isn't saved yet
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

  /** How browsers get files from here: "server", through this server, "signed", from the bucket itself with a signed link, or "public", with a permanent link anyone can open */
  abstract public function delivery(): string;

  /** How browsers send files here: "server", through this server, or "direct", straight to the bucket */
  abstract public function uploadMethod(): string;

  /** The bucket's name, or the folder */
  abstract public function where(): string;

  /** Whether another location keeps its files in the same bucket or folder as this one, as far as their settings show */
  abstract protected function isSamePlaceAs(FileStorage $other): bool;

  /** Why files can't be stored here as it is configured, or null if they can */
  abstract public function problem(): ?string;

  /** Whether the bucket or folder is there and can be looked into, without changing anything in it */
  abstract protected function look(): bool;

  /** Stores the file at $sourceFile (a path on the server) under $key, replacing anything already there. Never in a read-only location */
  final public function put(string $key, string $sourceFile, ?string $contentType = null): bool
  {
    if (!$this->isReadOnly()) return $this->store($key, $sourceFile, $contentType);
    $this->lastError = "It is read-only";
    return false;
  }

  /** put(), for a type to do its own way */
  abstract protected function store(string $key, string $sourceFile, ?string $contentType): bool;

  /** The file's contents, or only its first $firstBytes, or false if it can't be read */
  abstract public function get(string $key, ?int $firstBytes = null): string|false;

  /**
   * The file's contents as a stream, so a large one isn't held in memory, or false if it can't be read
   *
   * @param int $from Where in the file to start, which must be before its end unless it's 0
   * @param int|null $length How much is wanted. The stream can go on past it, if the location can't stop there
   * @return array|false ["size" => the whole file's size in bytes, or null if that isn't known, "body" => Psr\Http\Message\StreamInterface]
   */
  abstract public function open(string $key, int $from = 0, ?int $length = null): array|false;

  /** Saves the file to $destinationFile (a path on the server) */
  abstract public function download(string $key, string $destinationFile): bool;

  abstract public function exists(string $key): bool;

  /**
   * Some of what is stored under a prefix (a folder's path), for StoredFiles::scan. Never called while a page loads, as it can be slow.
   * A type that can't do this leaves it as it is.
   *
   * @param string|null $cursor Null to start, and then what the last call returned
   * @return array|null ["objects" => [["key", "size" => bytes or null, "modified" => Unix time or null], ...], "cursor" => null once there is no more], or null if it can't be listed: see failure()
   */
  public function list(string $prefix, ?string $cursor = null): ?array
  {
    $this->lastError = "What is in this type of location can't be listed";
    return null;
  }

  /** Whether something list() found can be opened and deleted. A type that is careful about what it takes as a file's name says no to others */
  public function takesKey(string $key): bool
  {
    return true;
  }

  /**
   * list() for a type with folders: one folder at a time, with those still to be looked in as the cursor
   *
   * @param callable $read Given a folder's key, returns ["files" => [name => ["size", "modified"]], "folders" => [name, ...]] (both empty if it isn't there), or null if it failed
   */
  protected function listFolders(string $prefix, ?string $cursor, callable $read): ?array
  {
    $folders = $cursor === null ? [$prefix] : json_decode($cursor, true);
    foreach (is_array($folders) ? $folders : [null] as $folder) {
      if ($folder !== $prefix and !StoredFiles::isKey($folder, $prefix)) {
        $this->lastError = "The list can't be carried on with";
        return null;
      }
    }
    $folder = array_pop($folders);
    if ($folder === null) return ["objects" => [], "cursor" => null];
    $found = $read($folder);
    if ($found === null) return null;
    $objects = [];
    foreach ($found['files'] as $name => $file) $objects[] = ["key" => $folder . "/" . $name] + $file;
    foreach ($found['folders'] as $name) {
      if (!str_starts_with((string) $name, ".") and StoredFiles::isKey($folder . "/" . $name, $prefix)) $folders[] = $folder . "/" . $name;
    }
    return ["objects" => $objects, "cursor" => count($folders) === 0 ? null : json_encode(array_values($folders))];
  }

  /** The file's size in bytes, or false if it isn't there or its size isn't known */
  abstract public function size(string $key): int|false;

  /** Deletes what is stored under $key, if it's there. Never from a read-only location */
  final public function delete(string $key): bool
  {
    if (!$this->isReadOnly()) return $this->remove($key);
    $this->lastError = "It is read-only";
    return false;
  }

  /** delete(), for a type to do its own way */
  abstract protected function remove(string $key): bool;

  /**
   * A link the user's browser can fetch the file from, which works for anyone who has it until $expiry (a strtotime()
   * string such as "+10 minutes"), or for good in a public location. Callers must check the user may see the file first: see bCMS::s3URL.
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
