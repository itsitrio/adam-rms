<?php

/**
 * Where uploaded files are kept.
 *
 * Files are stored either in an S3-compatible bucket ("S3") or in a folder on the server ("Local"), chosen with the
 * FILES_STORAGE_DRIVER config value. Each file records the driver that holds it in s3files_storage, so changing the
 * setting only affects new uploads: older files are still read from where they were put. The File storage page of the
 * server admin (server/fileStorage.php) and bin/file-storage.php move existing files from one driver to the other.
 *
 * Both drivers can be in use at once. Rules (set on the File storage page) send some new files to the other driver:
 * those of a business, those of a kind (an s3files_meta_type), and those of at least a given size. The first of those
 * that applies to a file decides, in that order, and FILES_STORAGE_DRIVER holds the rest: see FileStorage::forUpload.
 *
 * A file's key is "{s3files_path}/{s3files_filename}.{s3files_extension}" with either driver, so a bucket and a
 * local folder are laid out the same way, and a bucket's contents can be copied into the folder as they are.
 *
 * @see https://open-source.adam-rms.com/docs/v1/hosting/s3-storage
 */
abstract class FileStorage
{
  const DRIVERS = ["S3", "Local"];

  /** The kinds of file a rule can send to a driver: s3files_meta_type => what the File storage page calls it */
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
   * The rules that send new files somewhere other than the configured driver:
   * ["kinds" => [s3files_meta_type => driver], "largeBytes" => the size from which largeDriver holds a file (0 for no such rule), "largeDriver" => driver]
   */
  public static function rules(): array
  {
    global $CONFIGCLASS;
    $kinds = [];
    $saved = json_decode((string) $CONFIGCLASS->get('FILES_STORAGE_KINDS'), true);
    foreach (is_array($saved) ? $saved : [] as $kind => $driver) {
      if (isset(self::KINDS[$kind]) and in_array($driver, self::DRIVERS, true)) $kinds[(int) $kind] = $driver;
    }
    $megabytes = $CONFIGCLASS->get('FILES_STORAGE_LARGE_MB');
    return [
      "kinds" => $kinds,
      "largeBytes" => (is_numeric($megabytes) and $megabytes > 0) ? (int) round($megabytes * 1048576) : 0,
      "largeDriver" => self::driver($CONFIGCLASS->get('FILES_STORAGE_LARGE_DRIVER'))->name(),
    ];
  }

  /** The driver a business's new files go to (instances_storageDriver), or null if the server's rules decide */
  public static function businessDriver($instanceId): ?string
  {
    global $DBLIB;
    static $drivers = [];
    if (!is_numeric($instanceId)) return null;
    $instanceId = (int) $instanceId;
    if (!array_key_exists($instanceId, $drivers)) {
      $DBLIB->where("instances_id", $instanceId);
      $driver = $DBLIB->getValue("instances", "instances_storageDriver");
      $drivers[$instanceId] = in_array($driver, self::DRIVERS, true) ? $driver : null;
    }
    return $drivers[$instanceId];
  }

  /**
   * The name of the driver that should hold a file: its business's driver if it has one, or else its kind's, or
   * else the driver for large files if it is large enough, or else the configured driver.
   *
   * @param mixed $kind The file's s3files_meta_type
   * @param mixed $instanceId The business it belongs to
   * @param mixed $size Its size in bytes, or null if that isn't known yet (the rule for large files is then passed over)
   */
  public static function nameFor($kind, $instanceId, $size = null): string
  {
    $business = self::businessDriver($instanceId);
    if ($business !== null) return $business;
    $rules = self::rules();
    if (is_numeric($kind) and isset($rules['kinds'][(int) $kind])) return $rules['kinds'][(int) $kind];
    if ($rules['largeBytes'] > 0 and is_numeric($size) and $size >= $rules['largeBytes']) return $rules['largeDriver'];
    return self::configured()->name();
  }

  /**
   * SQL for the name of the driver that should hold each s3files row (as nameFor works out for a new file), for a
   * query on s3files joined to instances. Everything in it comes from validated settings, never from a request.
   */
  public static function belongsSql(): string
  {
    $rules = self::rules();
    $choices = ["IF(instances.instances_storageDriver IN ('S3', 'Local'), instances.instances_storageDriver, NULL)"];
    if (count($rules['kinds']) > 0) {
      $cases = "";
      foreach ($rules['kinds'] as $kind => $driver) $cases .= " WHEN " . (int) $kind . " THEN '" . ($driver === "Local" ? "Local" : "S3") . "'";
      $choices[] = "CASE s3files.s3files_meta_type" . $cases . " ELSE NULL END";
    }
    if ($rules['largeBytes'] > 0) $choices[] = "IF(s3files.s3files_meta_size >= " . (int) $rules['largeBytes'] . ", '" . ($rules['largeDriver'] === "Local" ? "Local" : "S3") . "', NULL)";
    $choices[] = "'" . (self::configured()->name() === "Local" ? "Local" : "S3") . "'";
    return "COALESCE(" . implode(", ", $choices) . ")";
  }

  /**
   * Limits the next $DBLIB query on s3files to the stored files a move would take, and joins instances to it:
   *  $to "rules" - every file held by a driver other than the one the rules give it
   *  $to a driver - every file the other driver holds, or with $filter only those of a business
   *                 (["business" => instances_id]), of a kind (["kind" => s3files_meta_type]), or of at least or
   *                 under a size (["minBytes" => n], ["maxBytes" => n])
   */
  public static function whereToMove(string $to, array $filter = []): void
  {
    global $DBLIB;
    $DBLIB->join("instances", "instances.instances_id=s3files.instances_id", "LEFT");
    $DBLIB->where("s3files.s3files_meta_physicallyStored", 1);
    if ($to === "rules") {
      $DBLIB->where("COALESCE(s3files.s3files_storage, 'S3') <> " . self::belongsSql());
      return;
    }
    if ($to === "Local") $DBLIB->where("(s3files.s3files_storage = 'S3' OR s3files.s3files_storage IS NULL)");
    else $DBLIB->where("s3files.s3files_storage", "Local");
    if (isset($filter['business'])) $DBLIB->where("s3files.instances_id", (int) $filter['business']);
    if (isset($filter['kind'])) $DBLIB->where("s3files.s3files_meta_type", (int) $filter['kind']);
    if (isset($filter['minBytes'])) $DBLIB->where("s3files.s3files_meta_size", (int) $filter['minBytes'], ">=");
    if (isset($filter['maxBytes'])) $DBLIB->where("s3files.s3files_meta_size", (int) $filter['maxBytes'], "<");
  }

  /** The driver to store a new file with: see nameFor */
  public static function forUpload($kind, $instanceId, $size = null): FileStorage
  {
    return self::driver(self::nameFor($kind, $instanceId, $size));
  }

  /** The names of the drivers a new file of this kind and business could go to, depending on its size */
  public static function possibleFor($kind, $instanceId): array
  {
    $rules = self::rules();
    $names = [self::nameFor($kind, $instanceId, 0)];
    if ($rules['largeBytes'] > 0) $names[] = self::nameFor($kind, $instanceId, $rules['largeBytes']);
    return array_values(array_unique($names));
  }

  /**
   * How a browser uploads a file of this kind to this business:
   *  "direct" - it asks api/s3files/generateSignatureUppy.php where to send each file, as some or all go straight to the bucket
   *  "server" - to api/s3files/upload.php, as all go to the bucket through this server (FILES_TRANSFER_MODE = Server)
   *  "app"    - to api/s3files/appUploader.php, which stores each with the driver it should have
   */
  public static function uploadRoute($kind, $instanceId): string
  {
    global $CONFIGCLASS;
    $possible = self::possibleFor($kind, $instanceId);
    if (!in_array("S3", $possible)) return "app";
    if ($CONFIGCLASS->get('FILES_TRANSFER_MODE') !== "Server") return "direct";
    return count($possible) === 1 ? "server" : "app";
  }

  /** The driver new uploads go to */
  public static function configured(): FileStorage
  {
    global $CONFIGCLASS;
    return self::driver($CONFIGCLASS->get('FILES_STORAGE_DRIVER'));
  }

  public static function driver($name): FileStorage
  {
    //Config from environment variables isn't validated, so "local" or " Local" mean Local too
    if (is_string($name) and strcasecmp(trim($name), "Local") === 0) return new LocalFileStorage();
    return new S3FileStorage(); //S3 is the default, and holds every file uploaded before there was a choice
  }

  /** The driver that holds a file (an s3files row) */
  public static function forFile(array $file): FileStorage
  {
    return self::driver($file['s3files_storage'] ?? "S3");
  }

  /** Where a file (an s3files row) is kept, relative to the bucket or the storage folder */
  public static function key(array $file): string
  {
    return $file['s3files_path'] . "/" . $file['s3files_filename'] . '.' . $file['s3files_extension'];
  }

  /**
   * Limits the next $DBLIB query on s3files to the files this driver holds: those that are stored, deleted ones that
   * haven't been removed yet included (they could still be restored) unless $includeDeleted is false
   */
  public static function whereHeldBy(string $driver, bool $includeDeleted = true): void
  {
    global $DBLIB;
    $DBLIB->where("s3files_meta_physicallyStored", 1);
    if (!$includeDeleted) $DBLIB->where("(s3files_meta_deleteOn >= '" . date("Y-m-d H:i:s") . "' OR s3files_meta_deleteOn IS NULL)");
    //Files uploaded before there was a choice have no driver recorded, and are in the bucket
    if ($driver === "S3") $DBLIB->where("(s3files_storage = 'S3' OR s3files_storage IS NULL)");
    else $DBLIB->where("s3files_storage", $driver);
  }

  /**
   * Copies a file (an s3files row) from the driver that holds it to $to, and records that $to now holds it. The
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
      $DBLIB->update("s3files", ["s3files_storage" => $to->name()]);
      $result['moved'] = true;
      if ($deleteSource) $result['sourceDeleted'] = $from->delete($key);
    }
    @unlink($temporary);
    return $result;
  }

  /** The value stored in s3files_storage for files this driver holds */
  abstract public function name(): string;

  /** Why files can't be stored with this driver as it is configured, or null if they can */
  abstract public function problem(): ?string;

  /** Stores the file at $sourceFile (a path on the server) under $key, replacing anything already there */
  abstract public function put(string $key, string $sourceFile, ?string $contentType = null): bool;

  /** The file's contents, or false if it can't be read */
  abstract public function get(string $key): string|false;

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
}

class S3FileStorage extends FileStorage
{
  public function name(): string
  {
    return "S3";
  }

  public function problem(): ?string
  {
    global $CONFIGCLASS;
    foreach (['AWS_S3_BUCKET', 'AWS_S3_KEY', 'AWS_S3_SECRET', 'AWS_S3_SERVER_ENDPOINT'] as $setting) {
      if (trim((string) $CONFIGCLASS->get($setting)) === "") return "The S3 bucket's details haven't been filled in";
    }
    return null;
  }

  /**
   * Browsers and the server may need to reach the bucket at different addresses (in Docker the server often reaches
   * MinIO by its container name), so links handed to browsers are signed for the browser endpoint, and everything the
   * server does itself goes to the server endpoint.
   */
  protected function client(bool $forBrowser): Aws\S3\S3Client
  {
    global $CONFIGCLASS;
    return new Aws\S3\S3Client([
      'version' => 'latest',
      'region' => $CONFIGCLASS->get('AWS_S3_REGION'),
      'endpoint' => $CONFIGCLASS->get($forBrowser ? 'AWS_S3_BROWSER_ENDPOINT' : 'AWS_S3_SERVER_ENDPOINT'),
      'use_path_style_endpoint' => $CONFIGCLASS->get('AWS_S3_ENDPOINT_PATHSTYLE') === 'Enabled',
      'credentials' => array(
        'key' => $CONFIGCLASS->get('AWS_S3_KEY'),
        'secret' => $CONFIGCLASS->get('AWS_S3_SECRET'),
      )
    ]);
  }

  protected function bucket(): string
  {
    global $CONFIGCLASS;
    return (string) $CONFIGCLASS->get('AWS_S3_BUCKET');
  }

  public function put(string $key, string $sourceFile, ?string $contentType = null): bool
  {
    $parameters = [
      'Bucket' => $this->bucket(),
      'Key' => $key,
      'SourceFile' => $sourceFile,
    ];
    if ($contentType) $parameters['ContentType'] = $contentType;
    try {
      $result = $this->client(false)->putObject($parameters);
    } catch (Aws\Exception\AwsException $e) {
      return false;
    }
    return $result['@metadata']['statusCode'] === 200;
  }

  public function get(string $key): string|false
  {
    try {
      $result = $this->client(false)->getObject(['Bucket' => $this->bucket(), 'Key' => $key]);
    } catch (Aws\Exception\AwsException $e) {
      return false;
    }
    return (string) $result['Body'];
  }

  public function download(string $key, string $destinationFile): bool
  {
    try {
      $this->client(false)->getObject(['Bucket' => $this->bucket(), 'Key' => $key, 'SaveAs' => $destinationFile]);
    } catch (Aws\Exception\AwsException $e) {
      return false;
    }
    return is_file($destinationFile);
  }

  public function exists(string $key): bool
  {
    try {
      return $this->client(false)->doesObjectExist($this->bucket(), $key);
    } catch (Aws\Exception\AwsException $e) {
      return false;
    }
  }

  public function size(string $key): int|false
  {
    try {
      return (int) $this->client(false)->headObject(['Bucket' => $this->bucket(), 'Key' => $key])['ContentLength'];
    } catch (Aws\Exception\AwsException $e) {
      return false;
    }
  }

  public function delete(string $key): bool
  {
    try {
      $this->client(false)->deleteObject(['Bucket' => $this->bucket(), 'Key' => $key]);
    } catch (Aws\Exception\AwsException $e) {
      return false;
    }
    return true;
  }

  public function url(array $file, bool $forceDownload, string $expiry, bool $withDisposition = true): string|false
  {
    global $CONFIGCLASS;
    if ($CONFIGCLASS->get('AWS_CLOUDFRONT_ENABLED') === 'Enabled') {
      // Create a CloudFront Client to sign the string
      $CloudFrontClient = new Aws\CloudFront\CloudFrontClient([
        'profile' => 'default',
        'version' => '2014-11-06',
        'region' => 'us-east-2'
      ]);

      $cloudFrontUrl = $CONFIGCLASS->get("AWS_CLOUDFRONT_ENDPOINT") . "/" . self::key($file);
      if ($withDisposition) {
        $cloudFrontUrl .= "?response-content-disposition=" . rawurlencode(
          ($forceDownload ? 'attachment' : 'inline') . '; filename=' . utf8_encode(preg_replace('/[^A-Za-z0-9 _\-]/', '_', $file['s3files_name']) . '.' . $file['s3files_extension'])
        );
      }

      return $CloudFrontClient->getSignedUrl([
        'url' => $cloudFrontUrl,
        'expires' => strtotime($expiry),
        'private_key' => str_replace(["BEGIN\nRSA\nPRIVATE\nKEY", "END\nRSA\nPRIVATE\nKEY"], ["BEGIN RSA PRIVATE KEY", "END RSA PRIVATE KEY"], str_replace(" ", "\n", $CONFIGCLASS->get('AWS_CLOUDFRONT_PRIVATEKEY'))),
        'key_pair_id' => $CONFIGCLASS->get('AWS_CLOUDFRONT_KEYPAIRID')
      ]);
    } else {
      //Download direct from S3
      $s3Client = $this->client(true);
      $parameters = [
        'Bucket' => $this->bucket(),
        'Key' => self::key($file),
      ];
      if ($withDisposition) {
        $parameters['ResponseContentDisposition'] = ($forceDownload ? 'attachment' : 'inline') . '; filename="' . preg_replace('/[^A-Za-z0-9 _\-]/', '_', $file['s3files_name']) . '.' . $file['s3files_extension'] . '"';
      }

      $cmd = $s3Client->getCommand('GetObject', $parameters);
      $request = $s3Client->createPresignedRequest($cmd, $expiry);
      return (string)$request->getUri();
    }
  }
}

/**
 * Keeps files in a folder on the server (FILES_LOCAL_PATH), which should not be inside the web root: files are only
 * served through api/file/local.php, which checks the signature on the link that bCMS::s3URL made.
 */
class LocalFileStorage extends FileStorage
{
  /** Links last at most this long, as S3's presigned URLs do */
  const MAX_LINK_SECONDS = 604800;

  /** Shown in the browser rather than downloaded, unless a download is asked for. Anything else is always downloaded. */
  const INLINE_TYPES = [
    "image/jpeg", "image/png", "image/gif", "image/webp", "image/avif", "image/bmp", "image/svg+xml", "image/x-icon", "image/heic", "image/heif", "image/tiff",
    "application/pdf", "text/plain", "audio/mpeg", "audio/wav", "audio/ogg", "audio/mp4", "video/mp4", "video/webm", "video/ogg", "video/quicktime",
  ];

  const MIME_TYPES = [
    "jpg" => "image/jpeg", "jpeg" => "image/jpeg", "jfif" => "image/jpeg", "png" => "image/png", "gif" => "image/gif", "webp" => "image/webp",
    "avif" => "image/avif", "bmp" => "image/bmp", "svg" => "image/svg+xml", "ico" => "image/x-icon", "heic" => "image/heic", "heif" => "image/heif",
    "tif" => "image/tiff", "tiff" => "image/tiff",
    "pdf" => "application/pdf", "txt" => "text/plain", "csv" => "text/csv", "json" => "application/json", "xml" => "application/xml",
    "htm" => "text/html", "html" => "text/html", "zip" => "application/zip",
    "doc" => "application/msword", "docx" => "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
    "xls" => "application/vnd.ms-excel", "xlsx" => "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
    "ppt" => "application/vnd.ms-powerpoint", "pptx" => "application/vnd.openxmlformats-officedocument.presentationml.presentation",
    "odt" => "application/vnd.oasis.opendocument.text", "ods" => "application/vnd.oasis.opendocument.spreadsheet",
    "mp3" => "audio/mpeg", "wav" => "audio/wav", "ogg" => "audio/ogg", "m4a" => "audio/mp4",
    "mp4" => "video/mp4", "webm" => "video/webm", "ogv" => "video/ogg", "mov" => "video/quicktime",
  ];

  public function name(): string
  {
    return "Local";
  }

  public function problem(): ?string
  {
    $base = self::basePath();
    if ($base === "") return "The local storage folder isn't an absolute path";
    if (!is_dir($base) and !@mkdir($base, 0775, true) and !is_dir($base)) return "The local storage folder doesn't exist and couldn't be created";
    if (!is_writable($base)) return "The web server can't write to the local storage folder";
    return null;
  }

  /** The storage folder, or "" if it isn't an absolute path (one from an environment variable isn't validated, and a relative one would depend on the working directory) */
  public static function basePath(): string
  {
    global $CONFIGCLASS;
    $base = rtrim(trim((string) $CONFIGCLASS->get('FILES_LOCAL_PATH')), "/\\");
    if (!preg_match('#^(/|[A-Za-z]:[\\\\/])#', $base)) return "";
    return $base;
  }

  /**
   * Where the file with this key is (or would be) on disk, or false if the key could point outside the storage folder.
   * Keys are made by AnthroRMS, but older ones came from the browser, so they're checked rather than trusted.
   */
  public function path(string $key): string|false
  {
    if (!preg_match('/^[A-Za-z0-9_\-\. \/]+$/', $key)) return false;
    foreach (explode("/", $key) as $segment) {
      if ($segment === "" or $segment === "." or $segment === "..") return false;
    }
    $base = self::basePath();
    if ($base === "") return false;
    return $base . "/" . $key;
  }

  public function put(string $key, string $sourceFile, ?string $contentType = null): bool
  {
    $path = $this->path($key);
    if (!$path or !is_file($sourceFile)) return false;
    $directory = dirname($path);
    if (!is_dir($directory) and !@mkdir($directory, 0775, true) and !is_dir($directory)) return false;
    //Write to a temporary file first, so a half-written file is never served
    $temporary = $directory . "/.upload-" . bin2hex(random_bytes(8));
    if (!@copy($sourceFile, $temporary)) {
      @unlink($temporary);
      return false;
    }
    if (!@rename($temporary, $path)) {
      @unlink($temporary);
      return false;
    }
    return true;
  }

  public function get(string $key): string|false
  {
    $path = $this->path($key);
    if (!$path or !is_file($path)) return false;
    return @file_get_contents($path);
  }

  public function download(string $key, string $destinationFile): bool
  {
    $path = $this->path($key);
    if (!$path or !is_file($path)) return false;
    return @copy($path, $destinationFile);
  }

  public function exists(string $key): bool
  {
    $path = $this->path($key);
    return $path and is_file($path);
  }

  public function size(string $key): int|false
  {
    $path = $this->path($key);
    if (!$path or !is_file($path)) return false;
    return @filesize($path);
  }

  public function delete(string $key): bool
  {
    $path = $this->path($key);
    if (!$path) return false;
    if (!is_file($path)) return true;
    return @unlink($path);
  }

  public function url(array $file, bool $forceDownload, string $expiry, bool $withDisposition = true): string|false
  {
    global $CONFIG;
    $expires = strtotime($expiry);
    if (!$expires) $expires = strtotime('+10 minutes');
    $expires = min($expires, time() + self::MAX_LINK_SECONDS);
    $download = $forceDownload ? 1 : 0;
    return $CONFIG['ROOTURL'] . "/api/file/local.php?" . http_build_query([
      "f" => $file['s3files_id'],
      "expires" => $expires,
      "d" => $download,
      "signature" => self::signature($file['s3files_id'], $expires, $download),
    ]);
  }

  /** Signs a link with a key derived from the installation's JWT key, so links can't be made or altered without it */
  public static function signature($fileId, $expires, $download): string
  {
    global $CONFIGCLASS;
    $key = hash('sha256', "AdamRMS local file storage|" . $CONFIGCLASS->get('AUTH_JWTKey'));
    return hash_hmac('sha256', implode("|", [(int) $fileId, (int) $expires, (int) $download]), $key);
  }

  public static function signatureIsValid($fileId, $expires, $download, $signature): bool
  {
    if (!is_numeric($fileId) or !is_numeric($expires) or !in_array($download, ["0", "1", 0, 1], true) or !is_string($signature)) return false;
    return hash_equals(self::signature($fileId, $expires, $download), $signature);
  }

  public static function mimeType(string $extension): string
  {
    return self::MIME_TYPES[strtolower($extension)] ?? "application/octet-stream";
  }
}
