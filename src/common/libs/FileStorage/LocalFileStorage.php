<?php

/**
 * A location that keeps files in a folder on the server (FILES_LOCAL_PATH for the built-in one): see FileStorage. It should not be inside the web root: files are only
 * served through api/file/local.php (as those of every location but a bucket are, see RemoteFileStorage), which checks the signature on the link that bCMS::s3URL made.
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

  public function delivery(): string
  {
    return "server";
  }

  public function uploadMethod(): string
  {
    return "server";
  }

  public function where(): string
  {
    return $this->basePath();
  }

  protected function isSamePlaceAs(FileStorage $other): bool
  {
    $folder = fn($location) => realpath($location->basePath()) ?: $location->basePath();
    return $other instanceof LocalFileStorage and $folder($other) === $folder($this);
  }

  public function problem(): ?string
  {
    $base = $this->basePath();
    if ($base === "") return "The local storage folder isn't an absolute path";
    if ($this->isReadOnly()) return (is_dir($base) and is_readable($base)) ? null : "The folder doesn't exist, or the web server can't read it"; //It may well be mounted read-only
    if (!is_dir($base) and !@mkdir($base, 0775, true) and !is_dir($base)) return "The local storage folder doesn't exist and couldn't be created";
    if (!is_writable($base)) return "The web server can't write to the local storage folder";
    return $this->archiveProblem();
  }

  public static function settingsFrom(array $input, array $saved): array|string
  {
    $path = rtrim(trim((string) ($input['path'] ?? "")), "/\\");
    if (!preg_match('#^(/|[A-Za-z]:[\\\\/])#', $path) or strlen($path) > 1024 or preg_match('/[\x00-\x1F\x7F]/', $path)) return "The folder must be an absolute path";
    if (preg_match('#(^|[\\\\/])\.{1,2}([\\\\/]|$)#', $path)) return "The folder must be an absolute path, without . or .. in it";
    //Where it really is, following any links in the part of it that exists
    $exists = $path;
    while (!file_exists($exists) and dirname($exists) !== $exists) $exists = dirname($exists);
    $real = rtrim((string) realpath($exists), "/\\") . substr($path, strlen(rtrim($exists, "/\\")));
    $webRoot = realpath(dirname(__DIR__, 3));
    if (str_starts_with($real . "/", $webRoot . "/")) return "The folder can't be inside the web root, where anyone could open its files";
    if (($input['readOnly'] ?? "") === "1") return (is_dir($path) and is_readable($path)) ? ["path" => $path] : "The folder doesn't exist, or the web server can't read it";
    if (!is_dir($path) and !@mkdir($path, 0775, true) and !is_dir($path)) return "The folder doesn't exist and couldn't be created";
    if (!is_writable($path)) return "The web server can't write to the folder";
    return ["path" => $path];
  }

  public function formValues(): array
  {
    return $this->isBuiltIn() ? [] : ["path" => $this->basePath()];
  }

  /** The storage folder, or "" if it isn't an absolute path (one from an environment variable isn't validated, and a relative one would depend on the working directory) */
  public function basePath(): string
  {
    global $CONFIGCLASS;
    $base = rtrim(trim((string) ($this->isBuiltIn() ? $CONFIGCLASS->get('FILES_LOCAL_PATH') : ($this->settings['path'] ?? ""))), "/\\");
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
    $base = $this->basePath();
    if ($base === "") return false;
    return $base . "/" . $key;
  }

  protected function look(): bool
  {
    return is_array(@scandir($this->basePath()));
  }

  protected function store(string $key, string $sourceFile, ?string $contentType): bool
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

  public function get(string $key, ?int $firstBytes = null): string|false
  {
    $path = $this->path($key);
    if (!$path or !is_file($path)) return false;
    return @file_get_contents($path, false, null, 0, $firstBytes);
  }

  public function open(string $key, int $from = 0, ?int $length = null): array|false
  {
    $path = $this->path($key);
    $file = ($path and is_file($path)) ? @fopen($path, "rb") : false;
    if (!$file) return false;
    if ($from > 0) fseek($file, $from);
    return ["size" => filesize($path) ?: 0, "body" => GuzzleHttp\Psr7\Utils::streamFor($file)];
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

  protected function remove(string $key): bool
  {
    $path = $this->path($key);
    if (!$path) return false;
    if (!is_file($path)) return true;
    return @unlink($path);
  }

  public function takesKey(string $key): bool
  {
    return $this->path($key) !== false;
  }

  public function list(string $prefix, ?string $cursor = null): ?array
  {
    return $this->listFolders($prefix, $cursor, function ($folder) {
      $path = $this->basePath() . "/" . $folder;
      $found = ["files" => [], "folders" => []];
      if ($this->basePath() === "" or !is_dir($path)) return $this->look() ? $found : $this->cantList();
      $names = @scandir($path);
      if ($names === false) return $this->cantList();
      foreach ($names as $name) {
        if ($name === "." or $name === "..") continue;
        $at = $path . "/" . $name;
        if (is_dir($at)) {
          if (!is_link($at)) $found['folders'][] = $name; //A link could lead anywhere, itself included
        } elseif (is_file($at)) $found['files'][$name] = ["size" => @filesize($at) ?: 0, "modified" => @filemtime($at) ?: null];
      }
      return $found;
    });
  }

  private function cantList(): null
  {
    $this->lastError = "The folder can't be read";
    return null;
  }

  public function url(array $file, bool $forceDownload, string $expiry, bool $withDisposition = true): string|false
  {
    return self::link($file, $forceDownload, $expiry);
  }

  /** A signed link to api/file/local.php, which works until $expiry. It serves files from any location but a bucket */
  public static function link(array $file, bool $forceDownload, string $expiry): string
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
      "signature" => self::signature($file['s3files_id'], $expires, $download, $file['thumbnail'] ?? null),
    ] + (isset($file['thumbnail']) ? ["t" => $file['thumbnail']] : []));
  }

  /** Signs a link with a key derived from the installation's JWT key, so links can't be made or altered without it */
  public static function signature($fileId, $expires, $download, ?string $thumbnail = null): string
  {
    global $CONFIGCLASS;
    $key = hash('sha256', "AdamRMS local file storage|" . $CONFIGCLASS->get('AUTH_JWTKey'));
    return hash_hmac('sha256', implode("|", [(int) $fileId, (int) $expires, (int) $download, ...($thumbnail === null ? [] : [$thumbnail])]), $key);
  }

  public static function signatureIsValid($fileId, $expires, $download, $signature, $thumbnail = null): bool
  {
    if (!is_numeric($fileId) or !is_numeric($expires) or !in_array($download, ["0", "1", 0, 1], true) or !is_string($signature)) return false;
    if ($thumbnail !== null and (!is_string($thumbnail) or !isset(Thumbnails::SIZES[$thumbnail]))) return false;
    return hash_equals(self::signature($fileId, $expires, $download, $thumbnail), $signature);
  }

  public static function mimeType(string $extension): string
  {
    return self::MIME_TYPES[strtolower($extension)] ?? "application/octet-stream";
  }
}
