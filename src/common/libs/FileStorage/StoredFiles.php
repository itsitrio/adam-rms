<?php

/**
 * What the file browser of the server admin (server/files.php) shows: the s3files rows of every business, with the record
 * each belongs to (FileStorage::RECORDS), and the objects in a location that have no row (scan).
 *
 * A stored file is "linked" if its record is there, "orphaned" if that has been deleted or there is none, or "deleted" if
 * the file itself was, and is waiting to be removed for good.
 */
final class StoredFiles
{
  const STATUSES = ["linked" => "In use", "orphaned" => "Not in use", "deleted" => "Deleted", "missing" => "Missing", "unsaved" => "No backup copy"];

  /** The folder every file is kept under, in every location */
  const PREFIX = "uploads";

  /** How long an object can have no row before it counts as unlinked, in seconds: one that was just uploaded is about to get its row */
  const SETTLE_SECONDS = 3600;

  /** SQL for whether an s3files row has been deleted, though it is still stored */
  private static function deletedSql(): string
  {
    return "(s3files.s3files_meta_deleteOn IS NOT NULL AND s3files.s3files_meta_deleteOn < '" . date("Y-m-d H:i:s") . "')";
  }

  /** SQL for whether the record an s3files row belongs to is there */
  private static function linkedSql(): string
  {
    $cases = "";
    foreach (FileStorage::RECORDS as $kind => $record) {
      $cases .= " WHEN " . $kind . " THEN EXISTS (SELECT 1 FROM " . $record['table'] . " AS record WHERE "
        . (isset($record['pointer']) ? "record." . $record['pointer'] . " = s3files.s3files_id" : "record." . $record['id'] . " = s3files.s3files_meta_subType")
        . (isset($record['deleted']) ? " AND record." . $record['deleted'] . " = 0" : "") . ")";
    }
    return "(CASE s3files.s3files_meta_type" . $cases . " ELSE 0 END)";
  }

  /**
   * Limits the next $DBLIB query on s3files to the stored files the page's filters leave
   *
   * @param array $filter Any of "location" (an id), "business" (an instances_id, or 0 for files of none), "kind" (an s3files_meta_type), "name" (part of the file's name, or of the name it is stored under) and "status" (one of STATUSES)
   */
  public static function where(array $filter): void
  {
    global $DBLIB;
    $backedUp = FileBackup::madeSql(); //Before the query is begun
    $DBLIB->where("s3files.s3files_meta_physicallyStored", 1);
    if (isset($filter['location'])) $DBLIB->where(FileStorage::HELD_SQL . " = " . (int) $filter['location']);
    if (isset($filter['business'])) $DBLIB->where("s3files.instances_id", $filter['business'] === 0 ? null : (int) $filter['business'], $filter['business'] === 0 ? "IS" : "=");
    if (isset($filter['kind'])) $DBLIB->where("s3files.s3files_meta_type", (int) $filter['kind']);
    if (isset($filter['name'])) {
      $like = "%" . addcslashes($filter['name'], '%_\\') . "%";
      $DBLIB->where("(s3files.s3files_name LIKE ? OR s3files.s3files_filename LIKE ?)", [$like, $like]);
    }
    switch ($filter['status'] ?? null) {
      case "linked":
      case "orphaned":
        $DBLIB->where("NOT " . self::deletedSql());
        $DBLIB->where(($filter['status'] === "linked" ? "" : "NOT ") . self::linkedSql());
        break;
      case "deleted":
        $DBLIB->where(self::deletedSql());
        break;
      case "missing":
        $DBLIB->where("NOT " . self::deletedSql());
        $DBLIB->where("s3files.s3files_missingSince", null, "IS NOT");
        break;
      case "unsaved":
        $DBLIB->where("NOT " . self::deletedSql());
        $DBLIB->where("NOT " . $backedUp);
        break;
    }
  }

  /** Adds to each of some s3files rows its "status" ("linked", "orphaned" or "deleted") and its "record": ["what", "name", "page"], or null */
  public static function describe(array $files): array
  {
    global $DBLIB;
    $wanted = [];
    foreach ($files as $file) {
      $record = FileStorage::RECORDS[$file['s3files_meta_type']] ?? null;
      $value = $record === null ? null : (isset($record['pointer']) ? $file['s3files_id'] : $file['s3files_meta_subType']);
      if ($value !== null) $wanted[(int) $file['s3files_meta_type']][] = (int) $value;
    }
    $found = [];
    foreach ($wanted as $kind => $values) {
      $record = FileStorage::RECORDS[$kind];
      preg_match('/\{(\w+)\}/', $record['page'], $column);
      $DBLIB->where($record['table'] . "." . ($record['pointer'] ?? $record['id']), $values, "IN");
      if (isset($record['deleted'])) $DBLIB->where($record['table'] . "." . $record['deleted'], 0);
      foreach ($DBLIB->get($record['table'], null, [($record['pointer'] ?? $record['id']) . " AS value", $record['name'] . " AS name", ($column[1] ?? $record['id']) . " AS page"]) ?: [] as $row) {
        $found[$kind][(int) $row['value']] = ["what" => $record['what'], "name" => trim((string) $row['name']), "page" => str_replace($column[0] ?? "{}", (string) (int) $row['page'], $record['page'])];
      }
    }
    foreach ($files as $key => $file) {
      $kind = (int) $file['s3files_meta_type'];
      $value = isset(FileStorage::RECORDS[$kind]['pointer']) ? $file['s3files_id'] : $file['s3files_meta_subType'];
      $files[$key]['record'] = $value === null ? null : ($found[$kind][(int) $value] ?? null);
      $deleted = ($file['s3files_meta_deleteOn'] !== null and $file['s3files_meta_deleteOn'] < date("Y-m-d H:i:s"));
      $files[$key]['status'] = $deleted ? "deleted" : ($files[$key]['record'] === null ? "orphaned" : "linked");
    }
    return $files;
  }

  /** Whether something from a request, or from a location's list, is the key of an object under a folder, with nothing in it that could lead elsewhere */
  public static function isKey($key, string $prefix = self::PREFIX): bool
  {
    if (!is_string($key) or strlen($key) > 1024 or !str_starts_with($key, $prefix . "/") or !mb_check_encoding($key, "UTF-8") or preg_match('/[\x00-\x1F\x7F\\\\]/', $key)) return false;
    return count(array_intersect(explode("/", $key), ["", ".", ".."])) === 0;
  }

  /** Whether an object is one AnthroRMS keeps for itself: a thumbnail, what a connection test stored, or part of a file still being stored */
  private static function isOwn(string $key): bool
  {
    return Thumbnails::originalOf($key) !== null or str_starts_with($key, self::PREFIX . "/CONNECTION-TEST/") or str_starts_with(basename($key), ".upload-");
  }

  /**
   * Which objects have no s3files row at all
   *
   * @param string[] $keys
   * @return array [key => whether it has a row without being where that says: a copy left by a move, or of a file since removed], of those whose file isn't here
   */
  private static function strangers(FileStorage $location, array $keys): array
  {
    global $DBLIB;
    $strangers = array_fill_keys($keys, false);
    foreach (array_chunk($keys, 500) as $some) {
      $DBLIB->where("s3files_filename", array_values(array_unique(array_map(fn($key) => preg_replace('/\.[^.]*$/D', "", basename("/" . $key)), $some))), "IN");
      foreach ($DBLIB->get("s3files", null, ["s3files_path", "s3files_filename", "s3files_extension", "s3files_storage", "storageLocations_id", "s3files_backupLocation", "s3files_meta_physicallyStored"]) ?: [] as $file) {
        $key = FileStorage::key($file);
        if (!array_key_exists($key, $strangers)) continue;
        if (($file['s3files_meta_physicallyStored'] == 1 and FileStorage::forFile($file)->id() === $location->id()) or $file['s3files_backupLocation'] == $location->id()) unset($strangers[$key]);
        else $strangers[$key] = true;
      }
    }
    return $strangers;
  }

  /** Whether an object is one the page may offer to download or delete: nothing in the database knows of it */
  public static function isUnlinked(FileStorage $location, $key): bool
  {
    return self::isKey($key) and !self::isOwn($key) and (self::strangers($location, [$key])[$key] ?? null) === false;
  }

  /**
   * Looks for objects in a location that have no row, for a few seconds
   *
   * @param string|null $cursor Null to start, and then what the last call returned
   * @return array|null ["objects" => [["key", "size", "modified", "usable" => FileStorage::takesKey], ...] without a row, "looked" => how many were looked at,
   *   "copies" => how many of those have a row that says the file is elsewhere or gone, "recent" => how many are too new to
   *   tell, "cursor" => null once all have been], or null if the location can't be listed: see its failure()
   */
  public static function scan(FileStorage $location, ?string $cursor, float $seconds = 5): ?array
  {
    $stopAt = microtime(true) + $seconds;
    $result = ["objects" => [], "looked" => 0, "copies" => 0, "recent" => 0, "cursor" => $cursor];
    do {
      $page = $location->list(self::PREFIX, $result['cursor']);
      if ($page === null) return null;
      $objects = [];
      foreach ($page['objects'] as $object) {
        if (self::isKey($object['key']) and !self::isOwn($object['key'])) $objects[$object['key']] = $object;
      }
      $result['looked'] += count($objects);
      foreach (self::strangers($location, array_map('strval', array_keys($objects))) as $key => $isCopy) {
        if ($isCopy) $result['copies']++;
        elseif ($objects[$key]['modified'] !== null and $objects[$key]['modified'] > time() - self::SETTLE_SECONDS) $result['recent']++;
        else $result['objects'][] = $objects[$key] + ["usable" => $location->takesKey($key)];
      }
      $result['cursor'] = $page['cursor'];
    } while ($result['cursor'] !== null and microtime(true) < $stopAt);
    return $result;
  }
}
