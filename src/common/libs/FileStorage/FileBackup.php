<?php

/**
 * Backup copies of the stored files: one location can be chosen on the File storage page (storageLocations_backup) to hold
 * a copy of every file, under the same key as the original, and nothing else.
 *
 * A new file is copied as soon as it has been stored (FileStorage::stored). A copy that can't be made never fails the
 * upload: why is recorded in s3files_backupError, and "Back up now" on the page and `bin/file-storage.php backup` make the
 * copies that are still needed, which is also how files stored earlier get theirs. s3files_backupLocation and
 * s3files_backupTime record a copy once it is there, and stay when another location is chosen, until a new copy is made.
 *
 * Copies aren't given to browsers, and thumbnails have none, as they can be made again. `purge` removes a deleted file's.
 */
final class FileBackup
{
  /** The largest file that is fetched from a bucket to be copied while the person who uploaded it waits. Larger ones are left for the next run */
  const FETCH_BYTES = 104857600; //100MB

  /** How long uploads don't wait for a backup location that wasn't working, in seconds */
  const PAUSE_SECONDS = 600;

  /** The location chosen to hold the copies, or null if there is none */
  public static function location(): ?FileStorage
  {
    foreach (FileStorage::locations() as $location) {
      if ($location->isBackup()) return $location;
    }
    return null;
  }

  /** SQL for whether an s3files row has a copy in the location chosen now */
  public static function madeSql(): string
  {
    return "(s3files.s3files_backupTime IS NOT NULL AND s3files.s3files_backupLocation = " . (int) self::location()?->id() . ")";
  }

  /** Limits the next $DBLIB query on s3files to the stored files that should have a copy: not those that have been deleted */
  public static function whereWanted(): void
  {
    global $DBLIB;
    $DBLIB->where("s3files.s3files_meta_physicallyStored", 1);
    $DBLIB->where("(s3files.s3files_meta_deleteOn IS NULL OR s3files.s3files_meta_deleteOn >= '" . date("Y-m-d H:i:s") . "')");
  }

  /** Limits the next $DBLIB query on s3files to those that should have a copy in the location chosen now and don't */
  public static function whereNeeded(): void
  {
    global $DBLIB;
    $made = self::madeSql(); //Before the query is begun
    self::whereWanted();
    $DBLIB->where("NOT " . $made);
  }

  /**
   * Copies a file to the backup location and records that it's there, or else why it isn't
   *
   * @param array $file The s3files row
   * @param string|null $original Where the original is on this server, if it is, so it needn't be fetched
   * @return string|null What went wrong, or null if nothing did
   */
  public static function make(array $file, ?string $original = null): ?string
  {
    global $DBLIB;
    $problem = self::copy($file, $original);
    $DBLIB->where("s3files_id", $file['s3files_id']);
    $DBLIB->update("s3files", $problem === null
      ? ["s3files_backupLocation" => self::location()->id(), "s3files_backupTime" => date("Y-m-d H:i:s"), "s3files_backupError" => null]
      : ["s3files_backupError" => mb_substr($problem, 0, 255)]);
    return $problem;
  }

  private static function copy(array $file, ?string $original): ?string
  {
    $to = self::location();
    if ($to === null) return "No location has been chosen for backup copies";
    $clash = $to->backupClash();
    if ($clash !== null) return $to->name() . " is the same place as " . $clash->name(); //The configuration page can point a built-in location anywhere
    $from = FileStorage::forFile($file);
    $key = FileStorage::key($file);
    $temporary = null;
    if ($original === null) {
      $original = $temporary = tempnam(sys_get_temp_dir(), "adamrms-file-");
      if (!$from->download($key, $temporary)) {
        @unlink($temporary);
        return "Couldn't be read from " . $from->shortName();
      }
    }
    $stored = $to->put($key, $original, LocalFileStorage::mimeType((string) $file['s3files_extension']));
    $why = $stored ? null : $to->failure();
    if ($stored) {
      $size = $to->size($key);
      $stored = $size === false ? $to->exists($key) : $size === filesize($original); //Not every server says how large a file is
    }
    if ($temporary !== null) @unlink($temporary);
    //Whether the place itself is working, for the File storage page and for the next upload
    if ($why !== null) $to->recordHealth($why);
    elseif ($stored and $to->health()['working'] === false) $to->recordHealth(null);
    return $stored ? null : "Couldn't be stored in " . $to->shortName() . ($why === null ? "" : ": " . $why);
  }

  /** For FileStorage::stored: copies a file that has just been uploaded, or leaves it for the next run if that would take too long */
  public static function uploaded(array $file, ?string $localFile): void
  {
    global $DBLIB;
    $location = self::location();
    if ($location === null) return;
    //One that doesn't answer would hold up everyone's uploads
    $health = $location->health();
    if ($health['working'] === false and strtotime($health['failed']) > time() - self::PAUSE_SECONDS) $wait = "as " . $location->shortName() . " wasn't working a few minutes before";
    elseif ($localFile !== null or (int) $file['s3files_meta_size'] <= self::FETCH_BYTES) {
      self::make($file, $localFile);
      return;
    } else $wait = "as it is large and went straight to the bucket";
    $DBLIB->where("s3files_id", $file['s3files_id']);
    $DBLIB->update("s3files", ["s3files_backupError" => mb_substr("Waiting for the next backup, " . $wait, 0, 255)]);
  }

  /**
   * Looks for a file where it should be, and records whether it's missing. If its location can't be reached, nothing is known.
   *
   * @return string "there", "missing" or "unknown"
   */
  public static function check(array $file): string
  {
    global $DBLIB;
    $state = FileStorage::forFile($file)->state(FileStorage::key($file));
    if ($state === "there" and $file['s3files_missingSince'] !== null) $missing = null;
    elseif ($state === "missing" and $file['s3files_missingSince'] === null) $missing = date("Y-m-d H:i:s");
    else return $state;
    $DBLIB->where("s3files_id", $file['s3files_id']);
    $DBLIB->update("s3files", ["s3files_missingSince" => $missing]);
    return $state;
  }

  /**
   * Puts a file back from its backup copy, where it was, or in $to
   *
   * @return string|null What went wrong, or null if nothing did
   */
  public static function restore(array $file, ?FileStorage $to = null): ?string
  {
    global $DBLIB;
    $from = isset($file['s3files_backupTime'], $file['s3files_backupLocation']) ? FileStorage::byId((int) $file['s3files_backupLocation']) : null;
    if ($from === null) return "It has no backup copy";
    $to ??= FileStorage::forFile($file);
    if ($to->isReadOnly()) return $to->shortName() . " is read-only";
    if (!$to->accepts($file['s3files_meta_type'])) return $to->shortName() . " can't hold it";
    $key = FileStorage::key($file);
    $temporary = tempnam(sys_get_temp_dir(), "adamrms-file-");
    if (!$from->download($key, $temporary)) $problem = "Its backup copy couldn't be read from " . $from->shortName();
    elseif (!$to->put($key, $temporary, LocalFileStorage::mimeType((string) $file['s3files_extension'])) or !$to->exists($key)) $problem = "Couldn't be stored in " . $to->shortName();
    else {
      $problem = null;
      $columns = $to->fileColumns() + ["s3files_missingSince" => null, "s3files_thumbnails" => null];
      $DBLIB->where("s3files_id", $file['s3files_id']);
      $DBLIB->update("s3files", $columns);
      Thumbnails::make($columns + $file, $temporary); //They went with the original
    }
    @unlink($temporary);
    return $problem;
  }

  /** Removes a file's backup copy, and the record of it. One in a location that has since become read-only stays */
  public static function remove(array $file): bool
  {
    global $DBLIB;
    $location = FileStorage::byId((int) $file['s3files_backupLocation']);
    if ($location !== null and !$location->isReadOnly() and !$location->delete(FileStorage::key($file))) return false;
    $DBLIB->where("s3files_id", $file['s3files_id']);
    $DBLIB->update("s3files", ["s3files_backupLocation" => null, "s3files_backupTime" => null]);
    return true;
  }
}
