<?php
require_once __DIR__ . '/../../../api/notifications/notificationTypes.php';

/* USEFUL FUNCTIONS */
class bCMS
{
  function sanitizeString($var)
  {
    global $DBLIB;
    //Setup Sanitize String Function
    //$var = strip_tags($var);
    $var = htmlspecialchars($var, ENT_NOQUOTES);
    //$var = stripslashes($var);
    return $var;
  }
  function sanitizeStringMYSQL($var)
  {
    global $DBLIB;
    return $DBLIB->escape($this->sanitizeString($var));
  }
  function randomString($length = 10, $stringonly = false)
  { //Generate a random string
    $characters = 'abcdefghkmnopqrstuvwxyzABCDEFGHKMNOPQRSTUVWXYZ';
    if (!$stringonly) $characters .= '0123456789';
    $charactersLength = strlen($characters);
    $randomString = '';
    for ($i = 0; $i < $length; $i++) {
      $randomString .= $characters[rand(0, $charactersLength - 1)];
    }
    return $randomString;
  }
  function cleanString($var)
  {
    //HTML Purification
    //$var = str_replace(array("\r", "\n"), '<br>', $var); //Replace newlines

    $config = HTMLPurifier_Config::createDefault();
    $config->set('Cache.DefinitionImpl', null);
    //$config->set('AutoFormat.Linkify', true);
    $purifier = new HTMLPurifier($config);
    return $purifier->purify($var); //NOTE THAT THIS REQUIRES THE USE OF PREPARED STATEMENTS AS IT'S NOT ESCAPED
  }
  function formatSize($bytes)
  {
    if ($bytes >= 1073741824) {
      $bytes = number_format($bytes / 1073741824, 1) . ' GB';
    } elseif ($bytes >= 100000) {
      $bytes = number_format($bytes / 1048576, 1) . ' MB';
    } elseif ($bytes >= 1024) {
      $bytes = number_format($bytes / 1024, 0) . ' KB';
    } elseif ($bytes > 1) {
      $bytes = $bytes . ' bytes';
    } elseif ($bytes == 1) {
      $bytes = $bytes . ' byte';
    } else {
      $bytes = '0 bytes';
    }
    return $bytes;
  }
  function modifyGet($array)
  {
    //Used to setup links that don't affect search terms etc.
    foreach ($array as $key => $value) {
      $_GET[$key] = $value;
    }
    return $_GET;
  }
  /** Sensitive keys that are stripped from logged payloads before storage. */
  private const SENSITIVE_KEYS = ['password', 'pass', 'newpass', 'oldpass', 'token', 'secret', 'key'];

  private function isSensitiveAuditLogKey(string $key): bool
  {
    $keyLower = strtolower($key);
    foreach (self::SENSITIVE_KEYS as $sensitiveKey) {
      $needle = strtolower($sensitiveKey);
      if (
        $keyLower === $needle ||
        str_starts_with($keyLower, $needle . '_') ||
        str_ends_with($keyLower, '_' . $needle) ||
        str_contains($keyLower, '_' . $needle . '_')
      ) {
        return true;
      }
    }

    return false;
  }

  /** Recursively remove sensitive keys (case-insensitive) from an array. */
  private function redactSensitiveData(array $data): array
  {
    foreach ($data as $key => $value) {
      if ($this->isSensitiveAuditLogKey((string)$key)) {
        unset($data[$key]);
        continue;
      }

      if (is_array($value)) {
        $data[$key] = $this->redactSensitiveData($value);
      } elseif (is_object($value)) {
        $data[$key] = $this->redactSensitiveData((array)$value);
      }
    }
    return $data;
  }

  private function encodeAuditLogArray(array $data): ?string
  {
    $data = $this->redactSensitiveData($data);
    $encoded = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    return ($encoded !== false) ? $encoded : null;
  }

  private function sanitizeJsonAuditLogString(string $data): ?string
  {
    $decoded = json_decode($data, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
      return null;
    }

    return $this->encodeAuditLogArray($decoded);
  }

  /** Prefer descriptive strings; arrays and JSON strings are redacted before storage.
   *  Never pass raw request payloads unless you explicitly want the remaining non-sensitive fields logged.
   */
  public function sanitizeLoggedPayload($payload)
  {
    if (is_array($payload)) {
      return $this->encodeAuditLogArray($payload);
    }
    if (!is_string($payload)) {
      return $payload;
    }

    $sanitizedPayload = $this->sanitizeJsonAuditLogString($payload);
    if ($sanitizedPayload !== null) {
      return $sanitizedPayload;
    }

    foreach (['{', '['] as $jsonOpeningCharacter) {
      $jsonStart = strpos($payload, $jsonOpeningCharacter);
      if ($jsonStart === false) {
        continue;
      }

      $sanitizedJsonPayload = $this->sanitizeJsonAuditLogString(substr($payload, $jsonStart));
      if ($sanitizedJsonPayload !== null) {
        return substr($payload, 0, $jsonStart) . $sanitizedJsonPayload;
      }
    }
    return $payload;
  }

  function auditLog($actionType = null, $table = null, $revelantData = null, $userid = null, $useridTo = null, $projectid = null, $targetid = null)
  { //Keep an audit trail of actions - $userid is this user, and $useridTo is who this action was done to if it was at all
    global $DBLIB;
    $revelantData = $this->sanitizeLoggedPayload($revelantData);
    $data = [
      "auditLog_actionType" => $actionType,
      "auditLog_actionTable" => $table,
      "auditLog_actionData" =>  $revelantData,
      "auditLog_timestamp" =>  date("Y-m-d H:i:s"),
      "projects_id" => $projectid,
      "auditLog_targetID" => ($targetid ? $this->sanitizeString($targetid) : null)
    ];
    if ($userid > 0) $data["users_userid"] = $this->sanitizeString($userid);
    if ($useridTo > 0) $data["auditLog_actionUserid"] = $this->sanitizeString($useridTo);

    if ($DBLIB->insert("auditLog", $data)) return true;
    else throw new Exception("Could not audit log - " . $DBLIB->getLastError());
  }
  function s3StorageUsed($instancesid)
  {
    global $DBLIB;
    $DBLIB->where("s3files.instances_id", $instancesid);
    $DBLIB->where("(s3files_meta_deleteOn IS NULL)");
    $DBLIB->where("s3files_meta_physicallyStored", 1);
    return $DBLIB->getValue("s3files", "SUM(s3files_meta_size)");
  }
  function s3SubTypeIsInInstance($typeid, $subtype)
  { //Files are listed by type and subtype (the record they're attached to) whatever business uploaded them, so an uploaded file may only be attached to the current business's records
    global $DBLIB, $AUTH;
    if (!is_numeric($typeid) or !in_array((int) $typeid, [2, 3, 4, 5, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, CHANGE_ORDER_FILE_TYPE, CALL_SHEET_FILE_TYPE])) return false; //Only the file types AnthroRMS uses (see the files docs)
    if ($subtype === null or $subtype === "") return true; //Not attached to anything
    if (!is_numeric($subtype)) return false;
    $instanceId = $AUTH->data['instance']['instances_id'];
    if (in_array($typeid, [5, 10, 15, 16, 17])) return $subtype == $instanceId; //The business's own branding and public site
    if ($typeid == 9) return $subtype == $AUTH->data['users_userid'] or $AUTH->serverPermissionCheck("USERS:EDIT:THUMBNAIL"); //User thumbnails
    $records = [ // type => [table, id column, SQL limiting the table to the business]
      2 => ["assetTypes", "assetTypes_id", "(assetTypes.instances_id IS NULL OR assetTypes.instances_id = ?)"], //Shared types too
      3 => ["assetTypes", "assetTypes_id", "(assetTypes.instances_id IS NULL OR assetTypes.instances_id = ?)"],
      4 => ["assets", "assets_id", "assets.instances_id = ?"],
      7 => ["projects", "projects_id", "projects.instances_id = ?"],
      8 => ["maintenanceJobs", "maintenanceJobs_id", "maintenanceJobs.instances_id = ?"],
      11 => ["locations", "locations_id", "locations.instances_id = ?"],
      12 => ["modules", "modules_id", "modules.instances_id = ?"],
      13 => ["modulesSteps", "modulesSteps_id", "modulesSteps.modules_id IN (SELECT modules_id FROM modules WHERE instances_id = ?)"],
      14 => ["payments", "payments_id", "payments.projects_id IN (SELECT projects_id FROM projects WHERE instances_id = ?)"],
      18 => ["projectsVacantRoles", "projectsVacantRoles_id", "projectsVacantRoles.projects_id IN (SELECT projects_id FROM projects WHERE instances_id = ?)"],
      19 => ["cmsPages", "cmsPages_id", "cmsPages.instances_id = ?"],
      20 => ["projects", "projects_id", "projects.instances_id = ?"],
      21 => ["projects", "projects_id", "projects.instances_id = ?"],
      22 => ["projects", "projects_id", "projects.instances_id = ?"],
      CHANGE_ORDER_FILE_TYPE => ["projects", "projects_id", "projects.instances_id = ?"],
      CALL_SHEET_FILE_TYPE => ["projects", "projects_id", "projects.instances_id = ?"],
    ];
    if (!isset($records[$typeid])) return false; //Unknown types can't be attached to anything
    [$table, $idColumn, $inBusiness] = $records[$typeid];
    $DBLIB->where($idColumn, $subtype);
    //Server admins can edit any business's (and shared) asset types
    if (!in_array($typeid, [2, 3]) or !$AUTH->serverPermissionCheck("ASSETS:EDIT:ANY_ASSET_TYPE")) $DBLIB->where($inBusiness, [$instanceId]);
    return (bool) $DBLIB->getOne($table, [$idColumn]);
  }
  /** Pictures that can be reprocessed (resized, or a plain background removed, in the browser) and put back in the original's place: the file types, with the permission needed to add files of that type, and the extensions the browser can edit */
  const S3_REPROCESS_TYPES = [2 => "ASSETS:ASSET_TYPE_FILE_ATTACHMENTS:CREATE", 3 => "ASSETS:ASSET_TYPE_FILE_ATTACHMENTS:CREATE", 4 => "ASSETS:ASSET_FILE_ATTACHMENTS:CREATE"];
  const S3_REPROCESS_EXTENSIONS = ["jpg", "jpeg", "png", "webp"];
  /** The file types whose pictures this user may reprocess: replacing a file deletes the original, and adds a new file to the record */
  function s3ReprocessTypes()
  {
    global $AUTH;
    if (!$AUTH->login or !$AUTH->instancePermissionCheck("ASSETS:FILE_ATTACHMENTS:DELETE")) return [];
    return array_keys(array_filter(self::S3_REPROCESS_TYPES, function ($permission) use ($AUTH) {
      return $AUTH->instancePermissionCheck($permission);
    }));
  }
  /** The s3files row of a picture this user may reprocess, stored by their business and not deleted, or false */
  function s3ReprocessableFile($fileid)
  {
    global $DBLIB, $AUTH;
    $types = $this->s3ReprocessTypes();
    if (!$types or !is_scalar($fileid) or !ctype_digit((string) $fileid)) return false;
    $DBLIB->where("s3files_id", intval($fileid));
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("s3files_meta_type", $types, "IN");
    $DBLIB->where("s3files_extension", self::S3_REPROCESS_EXTENSIONS, "IN");
    $DBLIB->where("s3files_meta_deleteOn IS NULL");
    $DBLIB->where("s3files_meta_physicallyStored", 1);
    $file = $DBLIB->getOne("s3files");
    if (!$file or !$this->s3SubTypeIsInInstance($file['s3files_meta_type'], $file['s3files_meta_subType'])) return false;
    return $file;
  }
  function s3List($typeid, $subTypeid = false, $sort = 's3files_meta_uploaded', $sortOrder = 'ASC', $limit = null)
  {
    global $DBLIB, $CONFIG;
    $DBLIB->where("s3files_meta_type", $typeid);
    if ($subTypeid) $DBLIB->where("s3files_meta_subType", $subTypeid);
    $DBLIB->where("(s3files_meta_deleteOn >= '" . date("Y-m-d H:i:s") . "' OR s3files_meta_deleteOn IS NULL)"); //If the file is to be deleted soon or has been deleted don't let them download it
    $DBLIB->where("s3files_meta_physicallyStored", 1); //If we've lost the file or deleted it we can't actually let them download it
    $DBLIB->orderBy($sort, $sortOrder);
    $files = $DBLIB->get("s3files", $limit, ["s3files_id", "s3files_extension", "s3files_name", "s3files_meta_size", "s3files_meta_uploaded", "s3files_shareKey", "s3files_meta_public"]);
    //The key a share link carries is a hash of the stored one (see share.php and s3URL)
    foreach ($files as &$file) $file['s3files_shareKeyHash'] = empty($file['s3files_shareKey']) ? null : hash('sha256', $file['s3files_shareKey'] . "|" . $file['s3files_id']);
    return $files;
  }
  function s3DataUri($fileid)
  {
    /**
     * Returns a data URI for the file, upto a limit of 10MB. 
     * The PDF library used to generate PDFs from HTML requires a data URI for images, so this is used to generate them. It can accept file URLs but misses the cors preflight when sending the request so fails CORS in the browser.
     */
    $file = $this->s3Passthrough($fileid);
    if (!$file) return false;

    if ($file["type"] == "png") $type = "image/png";
    elseif ($file["type"] == "jpg") $type = "image/jpeg";
    elseif ($file["type"] == "jpeg") $type = "image/jpeg";
    elseif ($file["type"] == "jfif") $type = "image/jpeg";
    elseif ($file["type"] == "gif") $type = "image/gif";
    elseif ($file["type"] == "heic") $type = "image/heic";
    elseif ($file["type"] == "heif") $type = "image/heif";
    else return false; // Only supports images

    return 'data: ' . $type . ';base64,' . base64_encode($file['data']);
  }
  function s3Passthrough($fileid)
  {
    global $DBLIB;
    $DBLIB->where("s3files_id", intval($fileid));
    $DBLIB->where("(s3files_meta_deleteOn >= '" . date("Y-m-d H:i:s") . "' OR s3files_meta_deleteOn IS NULL)"); //If the file is to be deleted soon or has been deleted don't let them download it
    $DBLIB->where("s3files_meta_physicallyStored", 1); //If we've lost the file or deleted it we can't actually let them download it
    $DBLIB->where("s3files_meta_size", 10485760, "<="); //Limit files to 10mb for this function
    $file = $DBLIB->getone("s3files", ["s3files_extension", "s3files_id", "s3files_path", "s3files_filename", "s3files_storage"]);
    if (!$file) return false;

    $url = $this->s3URL($file["s3files_id"], false); //Checks the user may see the file
    if (!$url) return false;

    //Read the file from the server's side of the storage, rather than fetching the link made for browsers, which the server may not be able to reach (e.g. MinIO in Docker)
    $data = FileStorage::forFile($file)->get(FileStorage::key($file));
    if (!$data) return false;

    return [
      "data" => $data,
      "type" => $file["s3files_extension"],
      "url" => $url
    ];
  }
  /** The largest file api/s3files/upload.php accepts when files go through this server */
  const S3_SERVER_UPLOAD_MAX_BYTES = 26214400; // 25MB
  /** Links to api/file/stream.php expire on the hour, so they stay the same, and cached, for up to this long */
  const S3_SERVER_LINK_WINDOW = 3600;

  /**
   * The ETag api/file/stream.php sends for a file. A stored file is never changed (each upload gets a new key), so
   * this needn't come from the bucket, and a browser checking its copy can be answered without asking the bucket.
   * The name is included because it is sent in the Content-Disposition header, and a file can be renamed.
   */
  function s3StreamETag($file)
  {
    return '"' . hash('sha256', $file['s3files_id'] . "|" . $this->s3ObjectKey($file) . "|" . $file['s3files_name']) . '"';
  }

  /** Whether uploads and downloads go through this server (FILES_TRANSFER_MODE = Server) rather than straight between the browser and the bucket */
  function s3ServerTransfer()
  {
    global $CONFIG;
    return ($CONFIG['FILES_TRANSFER_MODE'] ?? 'Direct') === 'Server';
  }
  /** An S3 client for the server's own requests to the bucket, using the server endpoint */
  function s3ServerClient()
  {
    global $CONFIGCLASS;
    return new Aws\S3\S3Client([
      'version' => 'latest',
      'region' => $CONFIGCLASS->get('AWS_S3_REGION'),
      'endpoint' => $CONFIGCLASS->get('AWS_S3_SERVER_ENDPOINT'),
      'use_path_style_endpoint' => $CONFIGCLASS->get('AWS_S3_ENDPOINT_PATHSTYLE') === 'Enabled',
      'credentials' => [
        'key' => $CONFIGCLASS->get('AWS_S3_KEY'),
        'secret' => $CONFIGCLASS->get('AWS_S3_SECRET'),
      ]
    ]);
  }
  /** Where an s3files row's file is kept in the bucket */
  function s3ObjectKey($file)
  {
    return $file['s3files_path'] . "/" . $file['s3files_filename'] . '.' . $file['s3files_extension'];
  }
  /** The signature on an api/file/stream.php link, made with a key derived from the JWT key so it can't be used for anything else */
  function s3StreamSignature($fileid, $forceDownload, $expires)
  {
    global $CONFIGCLASS;
    $key = hash_hmac('sha256', 'adamrms-file-stream-v1', (string) $CONFIGCLASS->get('AUTH_JWTKey'), true);
    return hash_hmac('sha256', intval($fileid) . "|" . ($forceDownload ? 1 : 0) . "|" . intval($expires), $key);
  }
  /**
   * The Content-Type to serve a file with, worked out from its extension rather than what the uploader said, and
   * whether it is safe to show in the browser. Files served through this server come from AnthroRMS's own origin, so
   * anything that could run script there (HTML, SVG, XML...) is only ever downloaded.
   */
  function s3ContentType($extension)
  {
    $inline = [
      'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'jfif' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif',
      'webp' => 'image/webp', 'avif' => 'image/avif', 'bmp' => 'image/bmp', 'ico' => 'image/x-icon', 'heic' => 'image/heic',
      'heif' => 'image/heif', 'tif' => 'image/tiff', 'tiff' => 'image/tiff', 'pdf' => 'application/pdf',
      'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime', 'mp3' => 'audio/mpeg', 'wav' => 'audio/wav',
      'ogg' => 'audio/ogg', 'm4a' => 'audio/mp4', 'txt' => 'text/plain; charset=utf-8', 'csv' => 'text/csv; charset=utf-8',
    ];
    $extension = strtolower((string) $extension);
    if (isset($inline[$extension])) return ["type" => $inline[$extension], "inline" => true];
    return ["type" => "application/octet-stream", "inline" => false];
  }
  function s3URL($fileid, $forceDownload = false, $expire = '+10 minutes', $shareKey = false, $size = null)
  {
    global $DBLIB, $CONFIG, $AUTH, $CONFIGCLASS;
    /*
         * File interface for the file storage (S3 or local, see FileStorage).
         *  Parameters
         *      f (required) - the file id as specified in the database
         *      d (optional, default false) - should a download be forced or should it be displayed in the browser? (if set it will download)
         *      e (optional, default 1 minute) - when should the link expire? Must be a string describing how long in words basically. If this file type has security features then it will default to 1 minute.
         */
    $fileid = $this->sanitizeString($fileid);
    if (strlen($fileid) < 1) return false;
    $DBLIB->where("s3files_id", $fileid);
    $DBLIB->where("(s3files_meta_deleteOn >= '" . date("Y-m-d H:i:s") . "' OR s3files_meta_deleteOn IS NULL)"); //If the file is to be deleted soon or has been deleted don't let them download it
    $DBLIB->where("s3files_meta_physicallyStored", 1); //If we've lost the file or deleted it we can't actually let them download it
    $file = $DBLIB->getone("s3files");
    if (!$file) return false;
    if ($expire == null or $expire === false or !is_string($expire)) $expire = '+1 minute';
    $file['expiry'] = $expire;


    // File visibility is based on their type (stored as s3files_meta_type).
    // @see https://open-source.adam-rms.com/docs/v1/contributor/files for full file types 
    // This list is also used to populate the files deletion suggestor
    // A file that requiresInstance is one that requires the user to have the same instance as the file to view that file
    // A file that is secure requires an authenticated user to view it.
    // By default, a file is both secure and requiresInstance. Types listed below are **exceptions**.
    // A file that requires an Instance implicitly means that file is secure.
    // Eg file type 9 (User Thumbnails) are secure, but do not requireInstance

    $requireInstance = !in_array($file['s3files_meta_type'], [2, 5, 9, 10, 15, 16, 17]);
    $secure = !in_array($file['s3files_meta_type'], [2, 5, 10, 15, 16, 17]);

    //Vendors' paperwork (type 24) includes tax forms, so it needs its own permission, and a share link never opens it
    if ($file['s3files_meta_type'] == 24 and (!$AUTH->login or $file["instances_id"] != $AUTH->data['instance']['instances_id'] or !$AUTH->instancePermissionCheck("VENDORS:PAPERWORK:VIEW"))) return false;

    //Packing slips and timesheets (type 25) and vendors' bills (type 26) show what the business pays, and a share link never opens them either
    if (in_array($file['s3files_meta_type'], [25, 26]) and (!$AUTH->login or $file["instances_id"] != $AUTH->data['instance']['instances_id'] or !$AUTH->instancePermissionCheck($file['s3files_meta_type'] == 25 ? "PURCHASE_ORDERS:VIEW" : "VENDOR_BILLS:VIEW"))) return false;

    //File has been shared publicly, and the key matches? An unshared file has no share key, so never accept one for it
    if ($shareKey and !empty($file['s3files_shareKey']) and is_string($shareKey) and hash_equals(hash('sha256', $file['s3files_shareKey'] . "|" . $file['s3files_id']), $shareKey)) $secure = false;

    if ($secure and !$GLOBALS['AUTH']->login) return false;
    elseif ($secure and $requireInstance and $file["instances_id"] != $AUTH->data['instance']['instances_id']) return false;
    //Quotes (type 21) and change orders have their own permission, and call sheets are the project's crew
    elseif ($secure and in_array($file['s3files_meta_type'], [21, CHANGE_ORDER_FILE_TYPE]) and !$AUTH->instancePermissionCheck("PROJECTS:QUOTES:VIEW")) return false;
    elseif ($secure and $file['s3files_meta_type'] == CALL_SHEET_FILE_TYPE and !$AUTH->instancePermissionCheck("PROJECTS:PROJECT_CREW:VIEW")) return false;
    //Purchase orders show what the business pays, so their PDFs (type 23) need the permission to see them
    elseif ($secure and $file['s3files_meta_type'] == 23 and !$AUTH->instancePermissionCheck("PURCHASE_ORDERS:VIEW")) return false;

    //Generate the url
    // Determine if this image will be routed through Cloudflare Image Transformation.
    // If so, omit the response-content-disposition parameter as it causes 403 errors
    // when Cloudflare fetches the origin URL.
    // Bypass Cloudflare when a download is forced so the response-content-disposition
    // attachment header is preserved and the documented `d` parameter keeps working.
    $useCloudflareTransform = (!$forceDownload && $this->isCloudflareImageTransformable($file['s3files_extension']));

    if ($this->s3ServerTransfer() and FileStorage::forFile($file)->name() === "S3") {
      // The browser never sees the bucket: hand out a link to api/file/stream.php, which fetches the file from the
      // bucket itself. The checks above have been made, so the link carries an expiry and a signature, as a
      // pre-signed S3 link would, and works without a session (emails, the app, Cloudflare image transformation).
      $expires = strtotime($file['expiry']);
      if (!$expires or $expires <= time()) $expires = strtotime('+1 minute');
      // Round the expiry up to the end of the hour, so the same file gets the same link all hour and the browser can
      // use its cached copy instead of fetching the file again on every page. A link so lasts up to an hour longer
      // than asked for, which is no longer than it may be kept in the browser's cache anyway.
      $expires = (int) (ceil($expires / self::S3_SERVER_LINK_WINDOW) * self::S3_SERVER_LINK_WINDOW);
      $expires = min($expires, time() + 604800); // S3 pre-signed links can't last longer than a week either
      $url = $CONFIG['ROOTURL'] . "/api/file/stream.php?" . http_build_query([
        "f" => $file['s3files_id'],
        "d" => $forceDownload ? 1 : 0,
        "exp" => $expires,
        "sig" => $this->s3StreamSignature($file['s3files_id'], $forceDownload, $expires),
      ]);
      return $useCloudflareTransform ? $this->applyCloudflareImageTransform($url, $file['s3files_extension'], $size) : $url;
    }
    $url = FileStorage::forFile($file)->url($file, (bool) $forceDownload, $file['expiry'], !$useCloudflareTransform);
    if (!$url) return false;
    return $this->applyCloudflareImageTransform($url, $file['s3files_extension'], $size);
  }

  /**
   * Check if a file extension is an image type that can be processed by Cloudflare
   * Image Transformation, and if the transformation is configured.
   *
   * @param string $extension The file extension
   * @return bool Whether Cloudflare Image Transformation should be applied
   */
  private function isCloudflareImageTransformable($extension)
  {
    global $CONFIGCLASS;
    $imageExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'bmp', 'tiff', 'tif', 'ico'];
    return $CONFIGCLASS->get('CLOUDFLARE_IMAGE_TRANSFORM_DOMAIN') && in_array(strtolower($extension), $imageExtensions);
  }

  /**
   * Apply Cloudflare Image Transformation to image URLs if configured.
   * The resulting URL format is: {DOMAIN}/cdn-cgi/image/onerror=redirect{SIZE_OPTIONS}/{ORIGINAL_URL}
   * The source URL is NOT encoded — Cloudflare expects a plain absolute URL.
   *
   * @param string $url The original file URL (S3 or CloudFront signed URL)
   * @param string $extension The file extension
   * @param string|null $size Optional named size (tiny, small, medium, large) for Cloudflare resizing
   * @return string The original URL, or a Cloudflare-wrapped URL for image files
   */
  private function applyCloudflareImageTransform($url, $extension, $size = null)
  {
    global $CONFIGCLASS;
    if ($this->isCloudflareImageTransformable($extension)) {
      $cfDomain = rtrim($CONFIGCLASS->get('CLOUDFLARE_IMAGE_TRANSFORM_DOMAIN'), '/');
      $sizeOptions = '';
      $sizeMap = [
        'tiny' => ',width=50,fit=scale-down',
        'small' => ',width=100,fit=scale-down',
        'medium' => ',width=500,fit=scale-down',
        'large' => ',width=1000,fit=scale-down',
      ];
      if ($size !== null && isset($sizeMap[strtolower($size)])) {
        $sizeOptions = $sizeMap[strtolower($size)];
      }
      return $cfDomain . '/cdn-cgi/image/onerror=redirect' . $sizeOptions . '/' . $url;
    }
    return $url;
  }
  function aTag($id)
  {
    //This is an old function we no longer use - kept to save refactoring
    return $id;
  }
  function notificationSettings($userid)
  {
    global $DBLIB, $NOTIFICATIONTYPES;
    $DBLIB->where("users_userid", $userid);
    $user = $DBLIB->getone("users", ["users_email", "users_userid", "users_name1", "users_name2", "users_notificationSettings"]);
    if (!$user) return false;
    $user["users_notificationSettings"] = json_decode($user["users_notificationSettings"], true);
    if (!$user["users_notificationSettings"]) $user["users_notificationSettings"] = [];
    $configReturn = [];
    foreach ($NOTIFICATIONTYPES['TYPES'] as $type) {
      $type['methodsUser'] = [];
      foreach ($type['methods'] as $method) {
        if ($type['canDisable']) {
          foreach ($user["users_notificationSettings"] as $individualSetting) {
            if ($individualSetting['method'] == $method and $individualSetting['type'] == $type['id']) {
              $type['methodsUser'][$method] = ($individualSetting['setting'] == "true" ? true : false);
              break;
            }
          }
          if (!isset($type['methodsUser'][$method])) $type['methodsUser'][$method] = $type['default'];
        } else {
          $type['methodsUser'][$method] = true;
        }
      }
      $configReturn[$type['id']] = $type;
    }
    return ["userData" => $user, "settings" => $configReturn];
  }
  function positionIsInInstance($positionid, $instanceid)
  { //Whether the role (instance position) exists and belongs to the business
    global $DBLIB;
    if (!is_numeric($positionid)) return false;
    $DBLIB->where("instancePositions_id", $positionid);
    $DBLIB->where("instances_id", $instanceid);
    $DBLIB->where("instancePositions_deleted", 0);
    return $DBLIB->getValue("instancePositions", "COUNT(*)") > 0;
  }
  function usersWatchingGroup($groupid)
  {
    global $DBLIB;
    if (!is_numeric($groupid)) return false;
    $DBLIB->where("FIND_IN_SET(" . $groupid . ", users_assetGroupsWatching)");
    $users = $DBLIB->get("users", null, ["users_userid"]);
    $return = [];
    foreach ($users as $user) {
      array_push($return, $user['users_userid']);
    }
    return $return;
  }
  /**
   * This copy's source code repository, for the links in the footer: the repository its Docker image was built from
   * (src/version/REPOSITORY.txt, which the image build writes), or else this one
   */
  function getSourceUrl()
  {
    $file = __DIR__ . '/../../../version/REPOSITORY.txt';
    if (file_exists($file)) {
      $url = trim(file_get_contents($file));
      if (preg_match('#^https://[A-Za-z0-9.-]+(:[0-9]+)?/[A-Za-z0-9._-]+/[A-Za-z0-9._-]+$#', $url)) return $url;
    }
    return "https://github.com/itsitrio/adam-rms";
  }
  /**
   * Where the version number in the footer links to: the source of the version that is running, so that people using it can find its code (AGPLv3 section 13).
   * That is the source repository's release for a tagged version, or its commit when only the commit is known, and otherwise its list of releases.
   * The VERSION_RELEASES_URL environment variable replaces the link, for a server that runs code from somewhere else.
   */
  function getReleasesUrl()
  {
    $url = getenv('VERSION_RELEASES_URL');
    if ($url !== false and preg_match('#^https?://#i', $url)) return $url;
    $repository = $this->getSourceUrl();
    // The same sources getVersionNumber() reads, in the same order, but whole: VERSION_NUMBER is cut to 7 characters for display
    if (getenv('VERSION_NUMBER')) $version = getenv('VERSION_NUMBER');
    else if (file_exists(__DIR__ . '/../../../version/TAG.txt')) $version = file_get_contents(__DIR__ . '/../../../version/TAG.txt');
    else if (file_exists(__DIR__ . '/../../../version/COMMIT.txt')) $version = file_get_contents(__DIR__ . '/../../../version/COMMIT.txt');
    else return $repository . "/releases";
    $version = trim($version);
    if (preg_match('/^[0-9a-f]{7,40}$/i', $version)) return $repository . "/commit/" . $version;
    if (preg_match('#^[A-Za-z0-9._/-]+$#', $version)) return $repository . "/releases/tag/" . $version;
    return $repository . "/releases";
  }

  function getVersionNumber()
  {
    if (getenv('VERSION_NUMBER')) {
      if (strlen(getenv('VERSION_NUMBER')) > 7) return substr(getenv('VERSION_NUMBER'), 0, 7);
      else return getenv('VERSION_NUMBER');
    } else if (file_exists(__DIR__ . '/../../../version/TAG.txt')) {
      return file_get_contents(__DIR__ . '/../../../version/TAG.txt');
    } else if (file_exists(__DIR__ . '/../../../version/COMMIT.txt')) {
      return file_get_contents(__DIR__ . '/../../../version/COMMIT.txt');
    } else {
      return "Version Unknown";
    }
  }
  function instanceLimitReachedMessage($instanceid, $type)
  { //What to tell someone who has hit a limit a server administrator set for the business. $type is user, asset or project
    global $DBLIB;
    $DBLIB->where("instances_id", $instanceid);
    $limit = $DBLIB->getValue("instances", "instances_" . $type . "Limit");
    return "This business has reached its limit of " . $limit . " " . $type . ($limit == 1 ? "" : "s") . " set by your server administrator.";
  }
  /**
   * Delete page view and API call events (analyticsEvents) older than the ANALYTICS_RETENTION_DAYS config value.
   * At most $limit rows go in one call, oldest first, so it is cheap enough to run from an ordinary request.
   * @return int The number of events deleted
   */
  function pruneAnalyticsEvents($limit = 5000)
  {
    global $DBLIB, $CONFIG;
    $days = is_numeric($CONFIG['ANALYTICS_RETENTION_DAYS'] ?? null) ? intval($CONFIG['ANALYTICS_RETENTION_DAYS']) : 90; // Left blank means the default
    if ($days < 1) return 0; // 0 keeps events forever
    $cutoff = date("Y-m-d H:i:s", time() - ($days * 86400));
    try {
      // Events are added in time order, so if the first one is recent enough there is nothing to delete, and this avoids searching the whole table
      $DBLIB->orderBy("analyticsEvents_id", "ASC");
      $oldest = $DBLIB->getOne("analyticsEvents", ["analyticsEvents_timestamp"]);
      if (!$oldest or $oldest['analyticsEvents_timestamp'] >= $cutoff) return 0;
      // Only the oldest $limit events are looked at: the timestamp has no index, so searching by it alone reads (and locks) the whole table whenever fewer than $limit events have expired
      $firstKept = $DBLIB->rawQuery("SELECT MIN(analyticsEvents_id) AS id FROM (SELECT analyticsEvents_id, analyticsEvents_timestamp FROM analyticsEvents ORDER BY analyticsEvents_id ASC LIMIT " . intval($limit) . ") AS oldest WHERE analyticsEvents_timestamp >= ?", [$cutoff])[0]['id'] ?? null;
      if ($firstKept !== null) $DBLIB->where("analyticsEvents_id", $firstKept, "<");
      else $DBLIB->where("analyticsEvents_timestamp", $cutoff, "<"); // Every one of them has expired
      $DBLIB->orderBy("analyticsEvents_id", "ASC");
      $DBLIB->delete("analyticsEvents", intval($limit));
      return max(0, (int) $DBLIB->count);
    } catch (Exception $e) {
      $this->resetDatabaseQuery();
      return 0; // Housekeeping must never break the request it happens to run in
    }
  }
  /**
   * The database class only clears the conditions of the query it was building once that query has succeeded, so
   * after catching a failed query call this, or the next query is built with the failed one's conditions and fails too.
   */
  function resetDatabaseQuery()
  {
    global $DBLIB;
    (function () {
      $this->reset();
    })->call($DBLIB);
  }
  function instanceHasUserCapacity($instanceid)
  {
    global $DBLIB;
    $DBLIB->where("instances_id", $instanceid);
    $userCapacity = $DBLIB->getvalue("instances", "instances_userLimit");
    $DBLIB->join("userInstances", "users.users_userid=userInstances.users_userid", "LEFT");
    $DBLIB->join("instancePositions", "userInstances.instancePositions_id=instancePositions.instancePositions_id", "LEFT");
    $DBLIB->where("instances_id", $instanceid);
    $DBLIB->where("userInstances.userInstances_deleted",  0);
    $DBLIB->where("(userInstances.userInstances_archived IS NULL OR userInstances.userInstances_archived >= '" . date('Y-m-d H:i:s') . "')");
    $userUsed = $DBLIB->getValue("users", "COUNT(users.users_userid)");
    if ($userCapacity > 0 and $userUsed >= $userCapacity)
      return false;
    return true;
  }
  function projectManagerPersonaJoin($usersTable = "users")
  { //Joins the persona a project's manager goes by on it. Call alongside a join of the manager's row as $usersTable, and add the columns this returns to the query's.
    global $DBLIB;
    //A persona only counts if it belongs to the project's manager in the project's business; otherwise the manager's own name and email are shown
    $DBLIB->join("usersPersonas", "usersPersonas.usersPersonas_id=projects.projects_manager_persona AND usersPersonas.users_userid=projects.projects_manager AND usersPersonas.instances_id=projects.instances_id", "LEFT");
    return [
      "COALESCE(usersPersonas.usersPersonas_name, CONCAT_WS(' ', " . $usersTable . ".users_name1, " . $usersTable . ".users_name2)) AS projects_manager_name",
      "COALESCE(NULLIF(usersPersonas.usersPersonas_email, ''), " . $usersTable . ".users_email) AS projects_manager_email",
      "usersPersonas.usersPersonas_id",
      "usersPersonas.usersPersonas_name",
    ];
  }
  function userIsInInstance($userid, $instanceid)
  { //Whether the user is a current (not deleted, removed or archived) member of the business
    global $DBLIB;
    $DBLIB->join("instancePositions", "userInstances.instancePositions_id=instancePositions.instancePositions_id", "LEFT");
    $DBLIB->join("users", "userInstances.users_userid=users.users_userid", "LEFT");
    $DBLIB->where("users.users_deleted", 0); //Deleting an account leaves its memberships in place
    $DBLIB->where("userInstances.users_userid", $userid);
    $DBLIB->where("instancePositions.instances_id", $instanceid);
    $DBLIB->where("userInstances.userInstances_deleted", 0);
    $DBLIB->where("instancePositions.instancePositions_deleted", 0);
    $DBLIB->where("(userInstances.userInstances_archived IS NULL OR userInstances.userInstances_archived >= '" . date('Y-m-d H:i:s') . "')");
    return $DBLIB->getValue("userInstances", "COUNT(*)") > 0;
  }
  function instanceHasProjectCapacity($instanceid)
  {
    global $DBLIB;
    $DBLIB->where("instances_id", $instanceid);
    $projectCapacity = $DBLIB->getvalue("instances", "instances_projectLimit");

    $DBLIB->where("projects.instances_id", $instanceid);
    $DBLIB->where("projects.projects_deleted", 0);
    $projectsUsed = $DBLIB->getValue("projects", "COUNT(projects.projects_id)");

    if ($projectCapacity > 0 and $projectsUsed >= $projectCapacity)
      return false;
    return true;
  }
  function instanceHasAssetCapacity($instanceid)
  {
    global $DBLIB;
    $DBLIB->where("instances_id", $instanceid);
    $projectCapacity = $DBLIB->getvalue("instances", "instances_assetLimit");

    $DBLIB->where("instances_id", $instanceid);
    $DBLIB->where("assets_deleted", 0);
    $assetUsed = $DBLIB->getValue("assets", "COUNT(assets_id)");

    if ($projectCapacity > 0 and $assetUsed >= $projectCapacity)
      return false;
    return true;
  }
}

/* BUSINESS SETTINGS MENU */
/**
 * The business settings menu: the sections the current user may open, in the groups the menu lists them in,
 * with the one being viewed marked "active". Every settings page shows it down its left (assets/settingsTemplate.twig),
 * the sidebar links to Settings when there is anything in it, and instances/navigation.php opens its first section.
 */
function settingsMenu()
{
  global $AUTH, $CONFIG, $bCMS;
  if (!isset($AUTH) or !$AUTH->login or !$AUTH->data['instance']) return [];
  $can = function ($permission) use ($AUTH) {
    return $AUTH->instancePermissionCheck($permission);
  };
  $settings = $can("BUSINESS:BUSINESS_SETTINGS:VIEW");
  $files = $CONFIG['FILES_ENABLED'] == "Enabled";
  //Each section: name, Font Awesome icon, page, whether this user may open it and, if it is more than one page, the pages it is marked on
  $groups = [
    "Business" => [
      ["Business profile", "fas fa-building", "instances/settings.php", $settings],
      ["Branding", "far fa-images", "instances/configuration/logo.php", $settings and $files and $AUTH->data['instance']['instances_storageEnabled'] == 1],
      ["Public site", "fas fa-globe", "instances/public.php", $settings],
    ],
    "People & access" => [
      ["Users", "fas fa-users", "instances/users.php", $can("BUSINESS:USERS:VIEW:LIST")],
      ["Roles & permissions", "fas fa-unlock-alt", "instances/permissions.php", $can("BUSINESS:ROLES_AND_PERMISSIONS:VIEW")],
      ["Security", "fas fa-shield-alt", "instances/security.php", $settings],
      //Sign-up codes, with trusted domains below them; those who may only set trusted domains get those on their own page
      ["Joining", "fas fa-user-plus", $can("BUSINESS:USER_SIGNUP_CODES:VIEW") ? "instances/signupCodes.php" : "instances/trustedDomains.php", $can("BUSINESS:USER_SIGNUP_CODES:VIEW") or $can("BUSINESS:SETTINGS:EDIT:TRUSTED_DOMAINS"), ["instances/signupCodes.php", "instances/trustedDomains.php"]],
    ],
    "Projects" => [
      ["Project types", "fas fa-tags", "instances/projectTypes.php", $can("PROJECTS:PROJECT_TYPES:VIEW"), ["instances/projectTypes.php", "instances/projectTypeEdit.php"]],
      ["Project statuses", "fas fa-stream", "instances/projectStatuses.php", $can("PROJECTS:PROJECT_STATUSES:VIEW"), ["instances/projectStatuses.php", "instances/projectStatusEdit.php"]],
      ["Asset statuses", "fas fa-dolly", "instances/configuration/asset-status.php", $settings],
      ["Calendar", "far fa-calendar-alt", "instances/calendarSettings.php", $settings],
    ],
    "Money & documents" => [
      ["Finance", "fas fa-coins", "instances/configuration/finance.php", $settings],
      ["Rate card", "fas fa-user-clock", "instances/configuration/rate-card.php", $settings],
      ["Documents", "fas fa-file-invoice", "instances/configuration/invoices.php", $settings],
    ],
    "Assets" => [
      ["Categories", "fas fa-sitemap", "instances/customCategories.php", $can("ASSETS:ASSET_CATEGORIES:VIEW")],
      //Anyone may look at the list of manufacturers; it is a setting for those who keep it
      ["Manufacturers", "fas fa-industry", "manufacturers.php", $can("ASSETS:MANUFACTURERS:CREATE") or $can("ASSETS:MANUFACTURERS:EDIT")],
      ["Cable colours", "fas fa-palette", "instances/configuration/barcodes.php", $settings],
      ["Reprocess images", "fas fa-magic", "instances/reprocessImages.php", $files and count($bCMS->s3ReprocessTypes()) > 0],
    ],
    "Pages" => [
      ["CMS pages", "far fa-newspaper", "cms/list.php", $can("CMS:CMS_PAGES:CREATE")],
      ["Dashboards by role", "fas fa-tachometer-alt", "cms/customDashboards.php", $can("CMS:CMS_PAGES:EDIT:CUSTOM_DASHBOARDS")],
    ],
  ];
  return menuSections($groups);
}

/* SERVER ADMIN MENU */
/**
 * The server admin menu: the server-wide sections the current user's server permissions let them open, by group,
 * with the one being viewed marked "active". Every server admin page shows it down its left (assets/serverTemplate.twig),
 * the sidebar links to Server admin when there is anything in it, and server/index.php opens its first section.
 */
function serverMenu()
{
  global $AUTH;
  if (!isset($AUTH) or !$AUTH->login) return [];
  $can = function ($permission) use ($AUTH) {
    return $AUTH->serverPermissionCheck($permission);
  };
  $groups = [
    "Server" => [
      ["Configuration", "fas fa-cog", "server/config.php", $can("CONFIG:SET")],
      ["Branding", "fas fa-paint-brush", "server/branding.php", $can("CONFIG:SET")],
      ["File storage", "fas fa-hdd", "server/fileStorage.php", $can("CONFIG:SET")],
      ["Businesses", "fas fa-city", "server/instances.php", $can("INSTANCES:VIEW"), ["server/instances.php", "server/importDocuments.php"]],
    ],
    "People" => [
      ["Users", "fas fa-users", "server/users.php", $can("USERS:VIEW")],
      ["Permissions", "fas fa-unlock-alt", "server/permissions.php", $can("PERMISSIONS:VIEW")],
    ],
    "Activity" => [
      ["Audit log", "fas fa-gavel", "server/auditLog.php", $can("VIEW-AUDIT-LOG")],
      ["Page views", "far fa-chart-bar", "server/analytics/pageViews.php", $can("VIEW-ANALYTICS")],
      ["Database tables", "fas fa-database", "server/analytics/tables.php", $can("VIEW-ANALYTICS")],
    ],
  ];
  return menuSections($groups);
}

/**
 * The menu settingsMenu() and serverMenu() return, from their groups of sections:
 * [name, icon, page, whether this user may open it, (optional) the pages it is marked on]
 */
function menuSections($groups)
{
  global $CONFIG;
  $viewing = $_SERVER['SCRIPT_NAME'] ?? "";
  $menu = [];
  foreach ($groups as $name => $sections) {
    $items = [];
    foreach ($sections as $section) {
      if (!$section[3]) continue;
      $active = false;
      foreach ($section[4] ?? [$section[2]] as $page) {
        if (str_ends_with($viewing, "/" . $page)) $active = true;
      }
      $items[] = ["name" => $section[0], "icon" => $section[1], "url" => $CONFIG['ROOTURL'] . "/" . $section[2], "active" => $active];
    }
    if (count($items) > 0) $menu[] = ["name" => $name, "sections" => $items];
  }
  return $menu;
}

/* UNITS & GENERATED DOCUMENTS - settings each business chooses, see instances/configuration/invoices.php */
const KG_TO_LB = 2.20462262185;
/**
 * The unit the current business shows and enters masses in. They are always stored in kg.
 */
function massUnit()
{
  global $AUTH;
  if (isset($AUTH) and $AUTH->login and $AUTH->data['instance'] and ($AUTH->data['instance']['instances_config_massUnit'] ?? 'kg') === 'lb') return 'lb';
  return 'kg';
}
/**
 * A mass in kg as a number in the business's unit
 */
function massValue($kg)
{
  if ($kg === null or $kg === '') return $kg;
  if (massUnit() === 'lb') return round((float) $kg * KG_TO_LB, 3);
  return $kg;
}
/**
 * A mass in kg as text in the business's unit, with the separators of the business's region (as documents show it),
 * such as 12.50kg or 1,113.33lb
 */
function formatMass($kg)
{
  $unit = massUnit();
  $region = REGIONS[regionForBusiness()];
  return number_format((float) $kg * ($unit === 'lb' ? KG_TO_LB : 1), 2, $region['decimal'], $region['thousands']) . $unit;
}
/**
 * Forms that show masses in the business's unit send massUnit with them - turn what was typed back into kg.
 * Requests without it (the app, the API) are in kg as they always were.
 */
function massFieldsToKg($array, $fields)
{
  if (($array['massUnit'] ?? null) !== 'lb') return $array;
  foreach ($fields as $field) {
    if (isset($array[$field]) and is_numeric($array[$field])) $array[$field] = round((float) $array[$field] / KG_TO_LB, 5);
  }
  return $array;
}
/**
 * The locale money is written in. Everything used to be en_GB, which writes dollars as US$10.00 -
 * the dollar currencies get the locale where theirs is the plain $.
 */
function moneyLocale($currency = null)
{
  global $AUTH;
  if ($currency === null and isset($AUTH) and $AUTH->login and $AUTH->data['instance']) $currency = $AUTH->data['instance']['instances_config_currency'];
  return ["USD" => "en_US", "CAD" => "en_CA", "AUD" => "en_AU", "NZD" => "en_NZ"][$currency] ?? "en_GB";
}
const DOCUMENT_TYPES = ["invoice", "quote", "deliveryNote", "changeOrder", "callSheet"];
//What each type is called unless the business chooses otherwise
const DOCUMENT_NAMES = ["invoice" => "Invoice", "quote" => "Quotation", "deliveryNote" => "Delivery Note", "changeOrder" => "Change Order", "callSheet" => "Call Sheet"];
//What is put before the number of each type of numbered document unless the business chooses otherwise (see DocumentNumbers). A type added here gets a prefix setting, prefix_<type>
const DOCUMENT_PREFIXES = ["invoice" => "INV-", "quote" => "Q-", "deliveryNote" => "DN-", "changeOrder" => "CO-", "poLabor" => "LPO-", "poSubrental" => "SPO-", "poService" => "SVPO-", "poGoods" => "PO-"];
const DOCUMENT_PREFIX_LENGTH = 20;
//How documents are laid out: as they always were ("current"), or with boxed tables in one of three styles (project/twigIncludes/pdfBlocks.twig)
const DOCUMENT_LAYOUTS = ["current" => "Current", "ruled" => "Ruled", "accent" => "Accent", "soft" => "Soft"];
//The contact details printed at the top - the client's (each party printed) and the business's own. They were one option, "addresses", until they were split
const DOCUMENT_ADDRESS_OPTIONS = ["clientAddress", "clientEmail", "clientPhone", "clientWebsite", "ourAddress", "ourEmail", "ourPhone", "ourWebsite"];
//The tick boxes on the generate PDF form that defaults can be saved for
const DOCUMENT_OPTIONS = ["instancelogo", ...DOCUMENT_ADDRESS_OPTIONS, "pmdetails", "totalmass", "totalvalue", "venue", "invoiceNotes", "assets", "showAll", "flagsBlocks", "checkboxes", "comments", "masses", "publishedNames", "mergePublishedNames", "finance", "prices", "discounts", "rateBreakdown", "subHires", "subHiresAsEquipment", "sales", "staff", "groupCrew", "paymentTerms", "dueDate", "paymentStamp", "paymentsReceived", "coverPage", "revisionNote", "projectAccount", "previouslyInvoiced", "previouslyInvoicedLines", "notYetInvoiced"];
//The parties a document can print at the top left, and which a business prints on each type of document unless it chooses otherwise
const DOCUMENT_PARTIES = ["billTo" => "Bill to", "shipTo" => "Ship to", "carrier" => "Carrier"];
const DOCUMENT_PARTY_DEFAULTS = ["invoice" => ["billTo"], "quote" => ["billTo"], "deliveryNote" => ["shipTo", "carrier"], "changeOrder" => ["billTo"], "callSheet" => []];
//"" in either list follows the business's region (src/common/libs/Regions/regions.php)
const DOCUMENT_DATE_FORMATS = ["", "j M Y", "M j, Y", "d/m/Y", "m/d/Y", "d.m.Y", "d-m-Y", "Y-m-d"];
const DOCUMENT_TIME_FORMATS = ["", "h:ia", "g:i A", "H:i"];
const DOCUMENT_LOGO_WIDTHS = ["small" => 120, "medium" => 200, "large" => 300];
//Wording on the documents that a business can change, and what it is otherwise
const DOCUMENT_LABELS = [
  "reference" => "Our Reference", "deliver" => "Deliver", "start" => "Start", "finish" => "Finish", "collect" => "Collect", "invoiceDate" => "Invoice Date", "paymentDue" => "Payment Due",
  "massEstimate" => "Mass Estimate", "valueEstimate" => "Value Estimate", "venue" => "Venue", "notes" => "Notes",
  "equipment" => "Equipment", "item" => "Item", "mass" => "Mass", "price" => "Price", "discount" => "After Disc", "otherItems" => "Other Items",
  "shipTo" => "Ship to", "carrier" => "Carrier", "totalItems" => "Total Items", "additionalHires" => "Subrental Items", "sales" => "Sales", "staff" => "Staff", "summary" => "Summary",
  "grandTotal" => "Grand Total", "grandTotalOutstanding" => "Grand Total Outstanding", "signature" => "Signature", "date" => "Date", "preparedFor" => "Prepared for", "preparedBy" => "Prepared by",
  "stampPaid" => "Paid", "stampCredit" => "In Credit", "stampNoBalance" => "No Balance Due", "stampPartPaid" => "Part Paid", "stampOverdue" => "Overdue", "stampPaidOn" => "Paid on", "stampCreditOf" => "Credit of",
  "mailPaymentsTo" => "Mail payments to",
  "estimate" => "Estimate", "estimateNote" => "Lines marked Estimate are our best estimate; you will be billed for actual hours worked.",
  //Only on invoices, about what they bill and the project's other invoices
  "partialInvoice" => "Partial Invoice", "depositInvoice" => "Deposit Invoice", "finalInvoice" => "Final Invoice", "deposit" => "Deposit", "lineTotal" => "Line Total", "thisInvoice" => "This Invoice", "invoiceAdjustment" => "Adjustment to an earlier invoice",
  "invoiceTotal" => "Invoice Total", "creditApplied" => "Deposits and Credit Applied", "invoicePayments" => "Payments Received", "balanceDue" => "Balance Due",
  "previouslyInvoiced" => "Previously Invoiced", "notYetInvoiced" => "Not Yet Invoiced", "notYetInvoicedNote" => "For information only - not part of this invoice.",
  "projectAccount" => "Project Account", "projectTotal" => "Project Total", "contractTotal" => "Contract Total", "changesSince" => "Changes Since", "invoicedToDate" => "Invoiced to Date",
  "depositsReceived" => "Deposits Received", "creditUsed" => "Applied on This Invoice", "creditRemaining" => "Credit Remaining", "paymentsToDate" => "Payments Received to Date",
  "supersedes" => "Revision {revision} - supersedes Revision {previous} dated {date}",
  //Only on change orders
  "changeTo" => "Changes to", "addedLines" => "Added", "removedLines" => "Removed", "changedLines" => "Changed", "changedDates" => "Dates changed", "datesEffect" => "Price effect of the new dates: {amount} (included in the lines below)", "datesNoEffect" => "The new dates don't change the price", "otherAdjustments" => "Other adjustments", "wasPrice" => "Was", "nowPrice" => "Now", "change" => "Change",
  "netChange" => "Net Change", "previousTotal" => "Previous Contract Total", "revisedTotal" => "Revised Contract Total", "approvedBy" => "Approved by",
  //Only on call sheets
  "callTime" => "Call Time", "role" => "Role", "person" => "Name", "phone" => "Phone", "openRole" => "Open", "timeToConfirm" => "Time to be confirmed", "contacts" => "Contacts",
  //Only on the boxed layouts
  "client" => "Client", "billTo" => "Bill To", "deliverTo" => "Deliver To", "number" => "Number", "accountManager" => "Account Manager", "status" => "Status", "terms" => "Terms",
  "quantity" => "Qty", "description" => "Description", "assetTags" => "Asset Tags", "weight" => "Weight", "priceExtended" => "Price Extended", "totalWeight" => "Total Weight",
  "checkedOut" => "Out", "checkedIn" => "In", "receivedBy" => "Received by", "returnedTo" => "Returned to", "dateTime" => "Date and time",
  //Only on purchase orders
  "vendor" => "Vendor", "enteredBy" => "Entered By", "orderDate" => "Order Date", "requiredBy" => "Required By", "project" => "Project", "timeQuantity" => "Time Qty", "rate" => "Rate", "cost" => "Cost", "costExtended" => "Cost Extended",
  "partNumber" => "Part No.", "unit" => "Unit", "unitCost" => "Unit Cost", "extended" => "Extended", "subtotal" => "Subtotal", "salesTax" => "Sales Tax", "shipping" => "Shipping", "total" => "Total",
];
//How long each label can be, where it isn't DOCUMENT_LABEL_LENGTH
const DOCUMENT_LABEL_LENGTH = 50;
const DOCUMENT_LABEL_LENGTHS = ["estimateNote" => 300, "supersedes" => 200, "datesEffect" => 200, "datesNoEffect" => 200, "notYetInvoicedNote" => 200];
//Tick box settings, and what they are unless the business chooses otherwise. The names are those printed on quotes and invoices (crewDocuments.php), and startMuted is for new crew and finance lines (purchaseOrderSources.php)
const DOCUMENT_SWITCHES = ["firstPage" => false, "showCrewNames" => false, "showSupplierNames" => false, "startMuted" => false, "poConfirmLink" => false, "vendorPaperwork" => false,
  //For vendor bills (vendorBills.php)
  "poAutoClose" => false, "billsAutoApprove" => false, "billsNotOwnApproval" => false, "billsBlockPaperwork" => false];
//Free text settings and how long each can be. Those ending _ are one for each type of document
const DOCUMENT_TEXTS = ["headerText" => 100, "footerText" => 100, "deliveryNoteFooter" => 5000, "changeOrderTerms" => 5000, "callSheetFooter" => 5000, "poTerms" => 5000, "poSignature" => 50, "poVendorSignature" => 50, "poEmailSubject" => 200, "poEmailMessage" => 5000, "poQuoteEmailSubject" => 200, "poQuoteEmailMessage" => 5000];
//What an account code can be given for, in the accounting export (reports/accounting.php)
const ACCOUNT_CODES = ["equipmentRevenue" => "Equipment revenue", "salesRevenue" => "Sales revenue", "subrentalRevenue" => "Subrental revenue", "laborRevenue" => "Labor revenue", "deposits" => "Client deposits", "paymentsReceived" => "Payments received",
  "laborCost" => "Labor cost", "subrentalCost" => "Subrental cost", "serviceCost" => "Service cost", "goodsCost" => "Goods cost", "expenses" => "Expenses not on a purchase order", "salesTax" => "Sales tax on purchases", "shipping" => "Shipping on purchases",
  "vendorPayments" => "Payments to vendors", "vendorCredits" => "Vendor credits", "vendorDiscounts" => "Discounts for paying early"];
const ACCOUNT_CODE_LENGTH = 50;
//What the emails that send a purchase order say if the business hasn't written its own (see purchaseOrderEmailDraft())
const DOCUMENT_EMAIL_DEFAULTS = [
  "poEmailSubject" => "{document} {number} from {business}",
  "poEmailMessage" => "Hello {contact},\n\nPlease find attached {document} {number}.\n\nProject: {project}\nRequired by: {requiredBy}\nTotal: {total}\n\nIf anything isn't right, please reply to this email.\n\nThank you,\n{sender}\n{business}",
  "poQuoteEmailSubject" => "Request for quote {number} from {business}",
  "poQuoteEmailMessage" => "Hello {contact},\n\nCould you please quote for what is listed in the attached document? This is not an order.\n\nProject: {project}\nRequired by: {requiredBy}\n\nPlease reply to this email with your prices and availability.\n\nThank you,\n{sender}\n{business}",
];
const DOCUMENT_TEXTS_BY_TYPE = ["names" => 50, "intro" => 2000, "signature" => 50, "reference" => 50, "cover" => 30000];
//The paperwork a business can keep for its vendors (vendorPaperwork.php): each type's name, and what warnings about it call it. All but "other" can be required
const VENDOR_PAPERWORK_TYPES = ["w9" => ["W-9", "W-9"], "insurance" => ["Certificate of insurance", "Insurance"], "contract" => ["Contract or MSA", "Contract"], "other" => ["Other", "Other"]];
/**
 * Tick box defaults as stored, keeping only real options with true/false values
 */
function documentDefaultsNormalise($stored)
{
  $defaults = [];
  foreach (DOCUMENT_TYPES as $type) {
    $defaults[$type] = [];
    //Defaults saved before "addresses" was split: what was chosen for it stands for each of the options it became
    if (is_array($stored) and isset($stored[$type]) and is_array($stored[$type]) and isset($stored[$type]['addresses'])) $stored[$type] += array_fill_keys(DOCUMENT_ADDRESS_OPTIONS, $stored[$type]['addresses']);
    foreach (DOCUMENT_OPTIONS as $option) {
      if (is_array($stored) and isset($stored[$type]) and is_array($stored[$type]) and isset($stored[$type][$option]) and is_bool($stored[$type][$option])) $defaults[$type][$option] = $stored[$type][$option];
    }
  }
  return $defaults;
}
/**
 * Tick box defaults with those in a request (defaultsType, defaults and defaultsReset) applied, or false if it isn't valid
 */
function documentDefaultsFromInput($defaults, $input)
{
  if (!isset($input['defaultsType']) or !in_array($input['defaultsType'], DOCUMENT_TYPES, true)) return false;
  if (isset($input['defaultsReset'])) $defaults[$input['defaultsType']] = [];
  if (isset($input['defaults']) and is_array($input['defaults'])) {
    foreach (DOCUMENT_OPTIONS as $option) {
      if (isset($input['defaults'][$option]) and is_string($input['defaults'][$option])) $defaults[$input['defaultsType']][$option] = ($input['defaults'][$option] === "true" or $input['defaults'][$option] === "1");
    }
  }
  return $defaults;
}
/**
 * Document settings as stored (decoded JSON), with anything not set or not valid at its default
 */
function documentSettingsNormalise($stored)
{
  if (!is_array($stored)) $stored = [];
  $settings = ["pageSize" => "A4", "layout" => "current", "logoAlign" => "center", "logoSize" => "medium", "coverLayout" => "standard", "coverAlign" => "center", "accentColour" => "", "dateFormat" => DOCUMENT_DATE_FORMATS[0], "timeFormat" => DOCUMENT_TIME_FORMATS[0]];
  foreach (["pageSize" => ["A4", "LETTER"], "layout" => array_keys(DOCUMENT_LAYOUTS), "logoAlign" => ["left", "center", "right"], "logoSize" => array_keys(DOCUMENT_LOGO_WIDTHS), "coverLayout" => ["standard", "custom"], "coverAlign" => ["left", "center", "right", "justify"], "dateFormat" => DOCUMENT_DATE_FORMATS, "timeFormat" => DOCUMENT_TIME_FORMATS] as $key => $allowed) {
    if (isset($stored[$key]) and in_array($stored[$key], $allowed, true)) $settings[$key] = $stored[$key];
  }
  foreach (DOCUMENT_SWITCHES as $key => $default) $settings[$key] = is_bool($stored[$key] ?? null) ? $stored[$key] : $default;
  if (isset($stored['accentColour']) and is_string($stored['accentColour']) and preg_match('/^#[0-9a-fA-F]{6}$/', $stored['accentColour'])) $settings['accentColour'] = $stored['accentColour'];
  foreach (DOCUMENT_TEXTS as $key => $limit) {
    $settings[$key] = (isset($stored[$key]) and is_string($stored[$key])) ? $stored[$key] : "";
  }
  foreach (DOCUMENT_TEXTS_BY_TYPE as $key => $limit) {
    foreach (DOCUMENT_TYPES as $type) {
      $settings[$key][$type] = (is_array($stored[$key] ?? null) and isset($stored[$key][$type]) and is_string($stored[$key][$type])) ? $stored[$key][$type] : "";
    }
  }
  foreach (DOCUMENT_PREFIXES as $type => $default) {
    $settings['prefix'][$type] = (is_array($stored['prefix'] ?? null) and is_string($stored['prefix'][$type] ?? null)) ? $stored['prefix'][$type] : $default;
  }
  foreach (DOCUMENT_LABELS as $key => $default) {
    $settings['labels'][$key] = (is_array($stored['labels'] ?? null) and isset($stored['labels'][$key]) and is_string($stored['labels'][$key])) ? $stored['labels'][$key] : "";
  }
  foreach (DOCUMENT_TYPES as $type) {
    $parties = DOCUMENT_PARTY_DEFAULTS[$type];
    if (is_array($stored['parties'][$type] ?? null)) $parties = array_values(array_filter(array_keys(DOCUMENT_PARTIES), fn($party) => in_array($party, $stored['parties'][$type], true)));
    $settings['parties'][$type] = $parties;
  }
  //Where invoices say to mail payments: nowhere (""), the main address ("main") or one of the business's other addresses, by its id
  $settings['mailPaymentsTo'] = "";
  if (($stored['mailPaymentsTo'] ?? null) === "main" or (is_int($stored['mailPaymentsTo'] ?? null) and $stored['mailPaymentsTo'] > 0)) $settings['mailPaymentsTo'] = $stored['mailPaymentsTo'];
  //Which types of vendor paperwork purchase orders warn about if they are missing
  $settings['vendorPaperworkRequired'] = array_values(array_intersect(array_diff(array_keys(VENDOR_PAPERWORK_TYPES), ["other"]), is_array($stored['vendorPaperworkRequired'] ?? null) ? $stored['vendorPaperworkRequired'] : []));
  //How far a vendor's bill can be from what was received before that is pointed out: an amount in minor units and a percentage, whichever is more
  $settings['billToleranceAmount'] = is_int($stored['billToleranceAmount'] ?? null) ? max(0, $stored['billToleranceAmount']) : 0;
  $settings['billTolerancePercent'] = is_numeric($stored['billTolerancePercent'] ?? null) ? max(0, min(100, floatval($stored['billTolerancePercent']))) : 0.0;
  //How far over its plan a project's cost can go before that is flagged (projectBudget.php), as a percentage, and how many days old a draft purchase order is before the dashboard counts it
  $settings['budgetAlertPercent'] = is_numeric($stored['budgetAlertPercent'] ?? null) ? max(0, min(1000, floatval($stored['budgetAlertPercent']))) : 10.0;
  $settings['poDraftDays'] = is_int($stored['poDraftDays'] ?? null) ? max(1, min(365, $stored['poDraftDays'])) : 7;
  //The account codes that have been given, of ACCOUNT_CODES
  foreach (ACCOUNT_CODES as $key => $name) $settings['accountCodes'][$key] = is_string($stored['accountCodes'][$key] ?? null) ? $stored['accountCodes'][$key] : "";
  $settings['defaults'] = documentDefaultsNormalise($stored['defaults'] ?? null);
  return $settings;
}
/**
 * Document settings with the fields a request sent applied - only what is sent changes. Returns an error message instead if one isn't valid.
 * Used to save them, and to preview them before they are saved.
 */
function documentSettingsFromInput($settings, $input)
{
  $text = function ($key, $limit) use ($input) {
    if (!isset($input[$key]) or !is_string($input[$key])) return null;
    return mb_substr(trim($input[$key]), 0, $limit);
  };
  foreach (["pageSize" => "Page size", "layout" => "Document layout", "logoAlign" => "Logo position", "logoSize" => "Logo size", "coverLayout" => "Cover page layout", "coverAlign" => "Cover page alignment", "dateFormat" => "Date format", "timeFormat" => "Time format", "accentColour" => "Colour"] as $key => $name) {
    if (!isset($input[$key])) continue;
    $attempt = documentSettingsNormalise([$key => $input[$key]]);
    if ($attempt[$key] !== $input[$key]) return $name . " not recognised";
    $settings[$key] = $input[$key];
  }
  foreach (DOCUMENT_SWITCHES as $key => $default) if (isset($input[$key])) $settings[$key] = ($input[$key] === "true" or $input[$key] === "1");
  if (isset($input['vendorPaperworkRequired']) and is_string($input['vendorPaperworkRequired'])) {
    //Sent as the types, separated by commas, which can be none
    $required = array_filter(explode(",", $input['vendorPaperworkRequired']), fn($type) => $type !== "");
    if (count(array_diff($required, array_diff(array_keys(VENDOR_PAPERWORK_TYPES), ["other"]))) > 0) return "Required vendor paperwork not recognized";
    $settings['vendorPaperworkRequired'] = documentSettingsNormalise(["vendorPaperworkRequired" => $required])['vendorPaperworkRequired'];
  }
  if (isset($input['billToleranceAmount'])) {
    require_once __DIR__ . '/../reports/moneyInput.php';
    global $AUTH;
    $amount = moneyInputParse($input['billToleranceAmount'], $AUTH->data['instance']['instances_config_currency']);
    if ($amount === false or $amount > 100000000000) return "The amount a bill can differ by isn't an amount";
    $settings['billToleranceAmount'] = intval($amount);
  }
  if (isset($input['billTolerancePercent'])) {
    $percent = is_string($input['billTolerancePercent']) ? trim($input['billTolerancePercent']) : false;
    if ($percent !== "" and (!is_numeric($percent) or $percent < 0 or $percent > 100)) return "The percentage a bill can differ by has to be between 0 and 100";
    $settings['billTolerancePercent'] = round(floatval($percent), 3);
  }
  if (isset($input['budgetAlertPercent'])) {
    $percent = is_string($input['budgetAlertPercent']) ? trim($input['budgetAlertPercent']) : "";
    if (!is_numeric($percent) or $percent < 0 or $percent > 1000) return "The percentage a project can go over budget by has to be between 0 and 1000";
    $settings['budgetAlertPercent'] = round(floatval($percent), 3);
  }
  if (isset($input['poDraftDays'])) {
    if (!is_string($input['poDraftDays']) or !ctype_digit(trim($input['poDraftDays'])) or intval($input['poDraftDays']) < 1 or intval($input['poDraftDays']) > 365) return "The days a purchase order can be a draft for have to be between 1 and 365";
    $settings['poDraftDays'] = intval($input['poDraftDays']);
  }
  foreach (ACCOUNT_CODES as $key => $name) if ($text("account_" . $key, ACCOUNT_CODE_LENGTH) !== null) $settings['accountCodes'][$key] = $text("account_" . $key, ACCOUNT_CODE_LENGTH);
  foreach (DOCUMENT_TEXTS as $key => $limit) {
    if ($text($key, $limit) !== null) $settings[$key] = $text($key, $limit);
  }
  foreach (DOCUMENT_TEXTS_BY_TYPE as $key => $limit) {
    foreach (DOCUMENT_TYPES as $type) {
      //Names are sent as name_quote, as they were before there were others
      $field = ($key == "names" ? "name" : $key) . "_" . $type;
      if ($text($field, $limit) !== null) $settings[$key][$type] = $text($field, $limit);
    }
  }
  foreach (DOCUMENT_TYPES as $type) {
    //Sent as parties_quote etc: the parties to print, separated by commas, which can be none
    if (!isset($input["parties_" . $type]) or !is_string($input["parties_" . $type])) continue;
    $chosen = array_filter(explode(",", $input["parties_" . $type]), fn($party) => $party !== "");
    if (count(array_diff($chosen, array_keys(DOCUMENT_PARTIES))) > 0) return "Party to print not recognised";
    $settings['parties'][$type] = array_values(array_filter(array_keys(DOCUMENT_PARTIES), fn($party) => in_array($party, $chosen, true)));
  }
  foreach (DOCUMENT_PREFIXES as $type => $default) {
    if ($text("prefix_" . $type, DOCUMENT_PREFIX_LENGTH) !== null) $settings['prefix'][$type] = $text("prefix_" . $type, DOCUMENT_PREFIX_LENGTH);
  }
  foreach (DOCUMENT_LABELS as $key => $default) {
    $length = DOCUMENT_LABEL_LENGTHS[$key] ?? DOCUMENT_LABEL_LENGTH;
    if ($text("label_" . $key, $length) !== null) $settings['labels'][$key] = $text("label_" . $key, $length);
  }
  if (isset($input['mailPaymentsTo'])) {
    if ($input['mailPaymentsTo'] === "" or $input['mailPaymentsTo'] === "main") $settings['mailPaymentsTo'] = $input['mailPaymentsTo'];
    else {
      $address = businessAddress($input['mailPaymentsTo']);
      if (!$address) return "Address to mail payments to not found";
      $settings['mailPaymentsTo'] = (int) $address['instancesAddresses_id'];
    }
  }
  return $settings;
}
/**
 * A project's carrier: a client or a vendor of the current business, its details named as a client's whichever it is.
 * Null if it has none, or it has been deleted.
 */
function projectCarrier($project)
{
  global $DBLIB, $AUTH;
  foreach (["clients" => $project['carrierClients_id'] ?? null, "vendors" => $project['carrierVendors_id'] ?? null] as $table => $id) {
    if (!$id) continue;
    $DBLIB->where($table . "_id", $id);
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where($table . "_deleted", 0);
    return $DBLIB->getone($table, array_map(fn($field) => $table . "_" . $field . " AS clients_" . $field, ["name", "address", "website", "email", "phone"])) ?: null;
  }
  return null;
}
/**
 * The parties to print at the top of a document of this type for this project, in order, as the business has chosen:
 * each with a label (empty when it is the only one printed), name and contact details. The bill-to is the project's
 * client. If a document is meant to print the ship-to but the project has none, the client is printed in its place, as
 * documents did before there were ship-to clients. A project that delivers to its venue (and has one) prints the venue
 * as its ship-to, with `onBehalfOf` the name of who it's delivered for ("" if nobody); `onBehalfOf` is null otherwise.
 */
function documentParties($project, $type, $settings)
{
  global $DBLIB, $AUTH;
  $chosen = $settings['parties'][$type] ?? DOCUMENT_PARTY_DEFAULTS[$type] ?? ["billTo"];
  $client = function ($id) use ($DBLIB, $AUTH) {
    if (!$id) return null;
    $DBLIB->where("clients_id", $id);
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $DBLIB->where("clients_deleted", 0);
    $found = $DBLIB->getone("clients", ["clients_name", "clients_address", "clients_website", "clients_email", "clients_phone"]);
    return $found ?: null;
  };
  $billTo = ($project['projectsTypes_config_client'] == 1 and ($project['clients_name'] ?? "") !== "") ? array_intersect_key($project, array_flip(["clients_name", "clients_address", "clients_website", "clients_email", "clients_phone"])) : null;
  //Delivering to the venue: its name and address (its own, as the project page's venue box shows it), on behalf of the
  //ship-to client or else the client, whose contact details are printed as the venue has none
  $venue = null;
  if (($project['projects_shipToVenue'] ?? 0) == 1 and ($project['projectsTypes_config_venue'] ?? 0) == 1 and !empty($project['locations_id'])) {
    $DBLIB->where("locations_id", $project['locations_id']);
    $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
    $venue = $DBLIB->getone("locations", ["locations_name", "locations_address"]) ?: null;
  }
  $parties = [];
  foreach (array_keys(DOCUMENT_PARTIES) as $party) {
    if (!in_array($party, $chosen, true)) continue;
    $isClient = false; //The client, printed in place of a ship-to
    if ($party == "billTo") $found = $billTo;
    elseif ($party == "shipTo" and $venue) {
      $behalf = $client($project['shipToClients_id'] ?? null) ?: $billTo;
      $parties[] = ["key" => $party, "isVenue" => true, "name" => $venue['locations_name'], "onBehalfOf" => $behalf ? $behalf['clients_name'] : "", "address" => $venue['locations_address'], "website" => $behalf['clients_website'] ?? null, "email" => $behalf['clients_email'] ?? null, "phone" => $behalf['clients_phone'] ?? null];
      continue;
    }
    elseif ($party == "shipTo") {
      $found = $client($project['shipToClients_id'] ?? null);
      if (!$found and !in_array("billTo", $chosen, true)) {
        $found = $billTo;
        $isClient = true;
      }
    }
    else $found = projectCarrier($project);
    if ($found) $parties[] = ["key" => $party, "isClient" => $isClient, "name" => $found['clients_name'], "onBehalfOf" => null, "address" => $found['clients_address'], "website" => $found['clients_website'], "email" => $found['clients_email'], "phone" => $found['clients_phone']];
  }
  foreach ($parties as &$printed) $printed['label'] = (count($parties) > 1 and $printed['key'] != "billTo") ? ($settings['labels'][$printed['key']] ?? DOCUMENT_PARTIES[$printed['key']]) : "";
  return $parties;
}
/**
 * The current business's addresses besides its main one, by name. A removed one is left out.
 */
function businessAddresses()
{
  global $DBLIB, $AUTH;
  if (!isset($AUTH) or !$AUTH->login or !$AUTH->data['instance']) return [];
  $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
  $DBLIB->where("instancesAddresses_deleted", 0);
  $DBLIB->orderBy("instancesAddresses_name", "ASC");
  return $DBLIB->get("instancesAddresses", null, ["instancesAddresses_id", "instancesAddresses_name", "instancesAddresses_address", "instancesAddresses_phone", "instancesAddresses_email"]);
}
/**
 * One of the current business's addresses besides its main one, or null if it has none with this id - another
 * business's address, or one that has been removed, is treated as not found
 */
function businessAddress($id)
{
  global $DBLIB, $AUTH;
  if (!isset($AUTH) or !$AUTH->login or !$AUTH->data['instance'] or !(is_int($id) or (is_string($id) and ctype_digit($id)))) return null;
  $DBLIB->where("instances_id", $AUTH->data['instance']['instances_id']);
  $DBLIB->where("instancesAddresses_deleted", 0);
  $DBLIB->where("instancesAddresses_id", $id);
  return $DBLIB->getOne("instancesAddresses", ["instancesAddresses_id", "instancesAddresses_name", "instancesAddresses_address", "instancesAddresses_phone", "instancesAddresses_email"]) ?: null;
}
/**
 * The business's own details as a document prints them: its main address, or the other address given (from
 * businessAddress()), whose phone and email are used instead of the main ones when it has them. The website is always
 * the business's.
 */
function documentOurDetails($address = null)
{
  global $AUTH;
  $instance = $AUTH->data['instance'];
  $details = ["address" => $instance['instances_address'], "phone" => $instance['instances_phone'], "email" => $instance['instances_email'], "website" => $instance['instances_website']];
  if ($address) {
    $details['address'] = $address['instancesAddresses_address'];
    if ((string) $address['instancesAddresses_phone'] !== "") $details['phone'] = $address['instancesAddresses_phone'];
    if ((string) $address['instancesAddresses_email'] !== "") $details['email'] = $address['instancesAddresses_email'];
  }
  return $details;
}
/**
 * Settings worked out from the ones a business chooses, for the templates
 */
function documentSettingsForDisplay($settings)
{
  foreach (DOCUMENT_LABELS as $key => $default) {
    if ($settings['labels'][$key] === "") $settings['labels'][$key] = $default;
  }
  //Dates and times that follow the business's region ("") are written as the region writes them on documents, on the clock the business chose
  $region = regionSettingsForBusiness();
  $settings['dateFormatChosen'] = $settings['dateFormat'];
  $settings['timeFormatChosen'] = $settings['timeFormat'];
  if ($settings['dateFormat'] === "") $settings['dateFormat'] = $region['documentDate'];
  if ($settings['timeFormat'] === "") $settings['timeFormat'] = $region['documentTime'];
  $settings['dateTimeFormat'] = $settings['dateFormat'] . " " . $settings['timeFormat'];
  $settings['logoWidth'] = DOCUMENT_LOGO_WIDTHS[$settings['logoSize']];
  $settings['contentWidth'] = ($settings['pageSize'] == "LETTER" ? 612 : 595.28) - 80;
  //Text on the accent colour is black or white, whichever is easier to read
  $settings['accentText'] = "#000000";
  if ($settings['accentColour'] !== "") {
    [$r, $g, $b] = sscanf($settings['accentColour'], "#%02x%02x%02x");
    if ((0.299 * $r + 0.587 * $g + 0.114 * $b) < 150) $settings['accentText'] = "#FFFFFF";
  }
  return $settings;
}
/**
 * A business's settings for generated documents, as it stores them
 */
function documentSettingsStored($instance = null)
{
  global $AUTH;
  if ($instance === null and isset($AUTH) and $AUTH->login and $AUTH->data['instance']) $instance = $AUTH->data['instance'];
  return documentSettingsNormalise(json_decode(($instance ? ($instance['instances_config_documents'] ?? '') : '') ?: '[]', true));
}
/**
 * A business's settings for generated documents, ready for a template
 */
function documentSettings($instance = null)
{
  return documentSettingsForDisplay(documentSettingsStored($instance));
}
/**
 * The tick box defaults the current user has saved for themselves in the current business, which go on top of the business's
 */
function documentUserDefaults()
{
  global $AUTH;
  $stored = (isset($AUTH) and $AUTH->login and $AUTH->data['instance']) ? ($AUTH->data['instance']['userInstances_documentDefaults'] ?? '') : '';
  return documentDefaultsNormalise(json_decode($stored ?: '[]', true));
}
/**
 * What a business calls a type of document, or $fallback if it hasn't chosen a name
 */
function documentName($type, $fallback)
{
  $settings = documentSettingsStored();
  return (isset($settings['names'][$type]) and $settings['names'][$type] !== "") ? $settings['names'][$type] : $fallback;
}
/**
 * What a business calls equipment it hires in for a project (payments_type 3): its own wording for them on documents, which
 * the app's pages and reports use too, or $default if it hasn't any - "Subrental", "Subrentals" or "subrental", as the sentence needs
 *
 * @param array|null $settings From documentSettings() or documentSettingsStored(), when not the current business's saved ones
 */
function subrentalLabel($default = "Subrental", $settings = null)
{
  $label = ($settings ?? documentSettingsStored())['labels']['additionalHires'];
  return ($label !== "" and $label !== DOCUMENT_LABELS['additionalHires']) ? $label : $default;
}
/**
 * A document's reference as it is printed: the business's template for this type of document with the project's number,
 * the document's version (how many have been stored for the project) and its number swapped in, or "v2" if it has no
 * template. The boxed layouts, which print the document's number, use that instead of the version.
 *
 * @param array|null $document The number (DocumentNumbers), or null if the document has none
 */
function documentReference($settings, $type, $projectId, $version, $document = null)
{
  $template = $settings['reference'][$type] ?? "";
  if ($template === "" and $document and $settings['layout'] !== "current") return DocumentNumbers::printed($document);
  return strtr($template !== "" ? $template : "v{version}", [
    "{project}" => $projectId, "{version}" => $version,
    "{prefix}" => $document ? $document['documents_prefix'] : "", "{number}" => $document ? $document['documents_number'] : "",
  ]);
}
/**
 * The boxes at the top of a document in one of the boxed layouts, in order: each with a title, and "party" (from
 * documentParties()), "venue" (true, for the project's venue) or "ours" (where to mail payments). A delivery note's
 * venue is where it is delivered to, unless the project says it ships to someone else.
 */
function documentPartyBoxes($project, $type, $settings, $showVenue, $mailPaymentsTo = null)
{
  $labels = $settings['labels'];
  $isDelivery = $type == "deliveryNote";
  $boxes = [];
  $deliverTo = $venueShown = false;
  foreach (documentParties($project, $type, $settings) as $party) {
    //The client is printed as the ship-to when the project has none
    $isShipTo = ($party['key'] == "shipTo" and (!empty($party['isVenue']) or empty($party['isClient'])));
    if ($party['key'] == "carrier") $title = $labels['carrier'];
    elseif ($isShipTo) $title = $isDelivery ? $labels['deliverTo'] : $labels['shipTo'];
    else $title = $type == "invoice" ? $labels['billTo'] : $labels['client'];
    if ($isShipTo) $deliverTo = true;
    if (!empty($party['isVenue'])) $venueShown = true;
    $boxes[] = ["key" => $party['key'], "title" => $title, "party" => $party];
  }
  if ($showVenue and !$venueShown and ($project['projectsTypes_config_venue'] ?? 0) == 1 and !empty($project['locations_name'])) {
    $venue = ["key" => "venue", "title" => ($isDelivery and !$deliverTo) ? $labels['deliverTo'] : $labels['venue'], "venue" => true];
    //Who it is for, where it goes, then who carries it
    $carrier = array_search("carrier", array_column($boxes, "key"), true);
    array_splice($boxes, $carrier === false ? count($boxes) : $carrier, 0, [$venue]);
  }
  if ($mailPaymentsTo) $boxes[] = ["key" => "mailPaymentsTo", "title" => $labels['mailPaymentsTo'], "ours" => $mailPaymentsTo];
  return $boxes;
}
/**
 * One line of formatted text as pdfmake text runs: **bold**, *italic* (or _italic_) and ***both***
 */
function documentFormattedRuns($line)
{
  $runs = [];
  foreach (preg_split('/(\*\*\*.+?\*\*\*|\*\*.+?\*\*|\*[^*\s](?:.*?[^*\s])?\*|(?<![\w])_[^_\s](?:.*?[^_\s])?_(?![\w]))/u', $line, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $part) {
    if (preg_match('/^\*\*\*(.+)\*\*\*$/us', $part, $match)) $runs[] = ["text" => $match[1], "bold" => true, "italics" => true];
    elseif (preg_match('/^\*\*(.+)\*\*$/us', $part, $match)) $runs[] = ["text" => $match[1], "bold" => true];
    elseif (preg_match('/^[*_](.+)[*_]$/us', $part, $match) and strlen($part) > 2) $runs[] = ["text" => $match[1], "italics" => true];
    else $runs[] = ["text" => $part];
  }
  return $runs;
}
/**
 * Text a business wrote with simple formatting, as pdfmake content. It understands a little Markdown - # headings
 * (to ###), **bold**, *italic*, lists (- or 1.), a rule (---), a new page (===) and blank lines between paragraphs - and swaps
 * {placeholders} for $values. Everything ends up as text in a JSON structure, so nothing typed can do more than that.
 */
function documentFormattedText($text, $values = [], $width = 515, $colour = "#000000")
{
  $text = strtr(str_replace("\r", "", (string) $text), $values);
  $nodes = [];
  $paragraph = [];
  $list = null;
  $flush = function () use (&$nodes, &$paragraph, &$list) {
    if (count($paragraph) > 0) $nodes[] = ["text" => $paragraph, "margin" => [0, 0, 0, 8]];
    if ($list !== null) $nodes[] = [$list['type'] => $list['items'], "margin" => [0, 0, 0, 8]];
    $paragraph = [];
    $list = null;
  };
  foreach (explode("\n", $text) as $line) {
    $line = rtrim($line);
    if (preg_match('/^(#{1,3})\s+(.+)$/u', $line, $match)) {
      $flush();
      $nodes[] = ["text" => documentFormattedRuns($match[2]), "fontSize" => [1 => 28, 2 => 20, 3 => 15][strlen($match[1])], "bold" => true, "margin" => [0, 6, 0, 8]];
    } elseif (preg_match('/^={3,}$/', $line)) {
      //A new page
      $flush();
      $nodes[] = ["text" => "", "pageBreak" => "after"];
    } elseif (preg_match('/^(-{3,}|\*{3,})$/', $line)) {
      $flush();
      $nodes[] = ["canvas" => [["type" => "line", "x1" => 0, "y1" => 4, "x2" => $width, "y2" => 4, "lineWidth" => 1.5, "lineColor" => $colour]], "margin" => [0, 4, 0, 12]];
    } elseif (preg_match('/^\s*(?:([-*])|(\d+)[.)])\s+(.+)$/u', $line, $match)) {
      $type = $match[1] !== "" ? "ul" : "ol";
      if (count($paragraph) > 0 or ($list !== null and $list['type'] != $type)) $flush();
      if ($list === null) $list = ["type" => $type, "items" => []];
      $list['items'][] = ["text" => documentFormattedRuns($match[3])];
    } elseif (trim($line) === "") {
      $flush();
    } else {
      if ($list !== null) $flush();
      if (count($paragraph) > 0) $paragraph[] = ["text" => "\n"];
      $paragraph = array_merge($paragraph, documentFormattedRuns($line));
    }
  }
  $flush();
  return $nodes;
}
