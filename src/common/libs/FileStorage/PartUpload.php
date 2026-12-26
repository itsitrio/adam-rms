<?php

/**
 * A file being uploaded through this server in parts, so its size isn't limited by what one request can carry
 * (api/s3files/partUploadStart.php, partUpload.php and partUploadFinish.php). The parts are added in order to one file in
 * a temporary folder, which is stored where FileStorage::forUpload says once it is all here: the rule for large files
 * needs its real size, and every type of location stores a file the same way.
 *
 * Nothing in a request ever becomes part of a path. An upload has an id made here, and only the session that started it
 * can use it. Beside its file is a .json file saying whose it is and what it is of. One nothing has been added to for a
 * day is deleted, whenever another is started or by `bin/file-storage.php clean-uploads`.
 */
final class PartUpload
{
  /** Files up to this size, or less if PHP's own limits are lower, are sent whole, in one request */
  const SINGLE_BYTES = 26214400; //25MB
  /** How long an upload is kept after its last part, in seconds */
  const KEEP_FOR = 86400;
  /** How many unfinished uploads a user can have. Starting another removes the one left alone the longest */
  const PER_USER = 20;
  /** Room to leave on the disk, and for the other fields of a request with a part in it */
  const SPARE_DISK = 104857600;
  const SPARE_REQUEST = 65536;

  /** @param resource $handle The upload's file, locked */
  private function __construct(private string $id, private array $about, private $handle)
  {
  }

  /** The most a request can carry as a file: null if PHP doesn't limit it */
  private static function requestLimit(): ?int
  {
    $limits = [ini_parse_quantity((string) ini_get('upload_max_filesize')), ini_parse_quantity((string) ini_get('post_max_size')) - self::SPARE_REQUEST];
    $limits = array_filter($limits, fn($limit) => $limit > 0); //0 is no limit
    return count($limits) > 0 ? min($limits) : null;
  }

  /** The largest file a browser sends whole */
  public static function singleBytes(): int
  {
    return min(self::SINGLE_BYTES, self::requestLimit() ?? self::SINGLE_BYTES);
  }

  /** The largest file that can be uploaded through this server (FILES_UPLOAD_MAX_MB), which is never less than singleBytes() */
  public static function maxBytes(): int
  {
    global $CONFIGCLASS;
    $megabytes = $CONFIGCLASS->get('FILES_UPLOAD_MAX_MB');
    return max(self::singleBytes(), is_numeric($megabytes) ? (int) round($megabytes * 1048576) : 0);
  }

  /** The size of each part (FILES_UPLOAD_PART_MB), or less if PHP's own limits are lower */
  public static function partBytes(): int
  {
    global $CONFIGCLASS;
    $megabytes = $CONFIGCLASS->get('FILES_UPLOAD_PART_MB');
    $bytes = (is_numeric($megabytes) and $megabytes > 0) ? (int) round($megabytes * 1048576) : 10485760;
    return max(1024, min($bytes, self::requestLimit() ?? $bytes));
  }

  /** What messages call a size in bytes */
  public static function sizeName(int $bytes): string
  {
    return $bytes >= 1073741824 ? round($bytes / 1073741824, 1) . "GB" : round($bytes / 1048576, 1) . "MB";
  }

  /** The folder uploads are put together in, which only this installation uses and only the web server can look into. Null if it isn't there, or can't be used */
  private static function folder(bool $create = false): ?string
  {
    $folder = rtrim(sys_get_temp_dir(), "/\\") . DIRECTORY_SEPARATOR . "adamrms-uploads-" . substr(hash('sha256', __DIR__ . "|" . getenv('DB_HOSTNAME') . "|" . getenv('DB_DATABASE')), 0, 16);
    if ($create and !is_dir($folder)) @mkdir($folder, 0700);
    clearstatcache(true, $folder);
    //Somebody else with an account on the server could have made a folder of this name to read what is put there
    if (!is_dir($folder) or is_link($folder) or !is_writable($folder)) return null;
    if (DIRECTORY_SEPARATOR === "/" and (fileperms($folder) & 0077) !== 0) return null;
    return $folder;
  }

  private static function path(string $id, string $extension): ?string
  {
    $folder = self::folder();
    return ($folder === null or !preg_match('/^[0-9a-f]{32}$/D', $id)) ? null : $folder . DIRECTORY_SEPARATOR . $id . "." . $extension;
  }

  /** Reads what an upload's .json file says about it */
  private static function read(string $id): ?array
  {
    $path = self::path($id, "json");
    $about = ($path !== null and is_file($path)) ? json_decode((string) @file_get_contents($path), true) : null;
    return is_array($about) ? $about : null;
  }

  private function save(): bool
  {
    $path = self::path($this->id, "json");
    return $path !== null and @file_put_contents($path . ".new", json_encode($this->about, JSON_INVALID_UTF8_SUBSTITUTE)) !== false and @rename($path . ".new", $path);
  }

  /**
   * Starts an upload, or finds the one this session has already started for the same file, so that it carries on from
   * where it stopped.
   *
   * @param array $about What the upload is of, as strings and numbers, with "user", "business" and "size" among them
   * @return self|string The upload, which is locked until the request ends, or what's wrong
   */
  public static function start(array $about): self|string
  {
    self::clean();
    $ids = is_array($_SESSION['partUploads'] ?? null) ? $_SESSION['partUploads'] : [];
    foreach ($ids as $id) {
      if (self::read((string) $id) !== ["done" => null] + $about) continue;
      $upload = self::find($id, $about['user'], $about['business']);
      if ($upload === false) return "This file is still being stored. Try again in a moment";
      if ($upload !== null) return $upload;
    }
    $folder = self::folder(true);
    if ($folder === null) return "The server has nowhere to put the file while it arrives";
    self::makeRoomFor($about['user']);
    $free = @disk_free_space($folder);
    if (is_float($free) and $free < $about['size'] + self::SPARE_DISK) return "The server doesn't have enough free disk space for this file";
    $id = bin2hex(random_bytes(16));
    $handle = @fopen(self::path($id, "part"), "x+b");
    if ($handle === false or !flock($handle, LOCK_EX | LOCK_NB)) return "The server has nowhere to put the file while it arrives";
    $upload = new self($id, ["done" => null] + $about, $handle);
    if (!$upload->save()) {
      $upload->discard();
      return "The server has nowhere to put the file while it arrives";
    }
    $_SESSION['partUploads'] = array_values(array_filter([...$ids, $id], fn($known) => self::read((string) $known) !== null));
    return $upload;
  }

  /**
   * The upload with this id, if this session started it for this user and business, locked until the request ends. Null
   * if there is no such upload, and false if another request is busy with it.
   */
  public static function find($id, $userId, $businessId): self|false|null
  {
    if (!is_string($id) or !in_array($id, is_array($_SESSION['partUploads'] ?? null) ? $_SESSION['partUploads'] : [], true)) return null;
    $about = self::read($id);
    if ($about === null or $about['user'] != $userId or $about['business'] != $businessId) return null;
    $handle = @fopen((string) self::path($id, "part"), "r+b");
    if ($handle === false) return null;
    if (!flock($handle, LOCK_EX | LOCK_NB)) return false;
    $about = self::read($id); //It can have been finished since
    return $about === null ? null : new self($id, $about, $handle);
  }

  /** Removes this user's oldest uploads until there is room for another */
  private static function makeRoomFor($userId): void
  {
    $theirs = [];
    foreach (glob(self::folder() . DIRECTORY_SEPARATOR . "*.json") ?: [] as $file) {
      $id = basename($file, ".json");
      $about = self::read($id);
      if ($about !== null and $about['user'] == $userId and $about['done'] === null) $theirs[$id] = (int) @filemtime((string) self::path($id, "part"));
    }
    arsort($theirs);
    foreach (array_slice(array_keys($theirs), self::PER_USER - 1) as $id) self::remove((string) $id);
  }

  /** Deletes an upload's files, unless a request is busy with it */
  private static function remove(string $id): bool
  {
    $handle = @fopen((string) self::path($id, "part"), "r+b");
    if ($handle !== false and !flock($handle, LOCK_EX | LOCK_NB)) return false;
    foreach (["part", "json", "json.new"] as $extension) @unlink((string) self::path($id, $extension));
    if ($handle !== false) fclose($handle);
    return true;
  }

  /** Deletes the uploads nothing has been added to for $seconds. Returns how many */
  public static function clean(int $seconds = self::KEEP_FOR): int
  {
    $folder = self::folder();
    $removed = 0;
    $ids = [];
    foreach ($folder === null ? [] : (scandir($folder) ?: []) as $file) {
      if (preg_match('/^([0-9a-f]{32})\.(part|json|json\.new)$/D', $file, $match)) $ids[$match[1]] = max($ids[$match[1]] ?? 0, (int) @filemtime($folder . DIRECTORY_SEPARATOR . $file));
    }
    foreach ($ids as $id => $touched) {
      if ($touched <= time() - $seconds and self::remove((string) $id)) $removed++;
    }
    return $removed;
  }

  public function id(): string
  {
    return $this->id;
  }

  /** What start() was told, and "done" */
  public function about(string $name)
  {
    return $this->about[$name] ?? null;
  }

  /** How much of the file is here */
  public function received(): int
  {
    return (int) (fstat($this->handle)['size'] ?? 0);
  }

  /** Adds the next part, which must be no longer than what is missing. Leaves the file as it was if it can't all be written */
  public function add(string $partFile): bool
  {
    $before = $this->received();
    $length = filesize($partFile);
    $part = @fopen($partFile, "rb");
    if ($part === false or $length === false or $before + $length > $this->about['size']) return false;
    fseek($this->handle, $before);
    $written = stream_copy_to_stream($part, $this->handle);
    fclose($part);
    if ($written === $length and fflush($this->handle)) return true;
    ftruncate($this->handle, $before);
    return false;
  }

  /** Where the file is, once it is all here */
  public function file(): string
  {
    clearstatcache(true, (string) self::path($this->id, "part"));
    return (string) self::path($this->id, "part");
  }

  /** Remembers the answer the browser is due, which it asks for again if it didn't get it, and lets go of the file */
  public function finished(array $response): void
  {
    $this->about['done'] = $response;
    $this->save();
    ftruncate($this->handle, 0);
  }

  public function discard(): void
  {
    fclose($this->handle);
    self::remove($this->id);
  }
}
