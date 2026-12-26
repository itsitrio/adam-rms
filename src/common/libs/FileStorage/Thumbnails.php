<?php

/**
 * Smaller copies of pictures, made when a picture is stored, so that a page showing it small doesn't load all of it.
 *
 * They are kept in the same location as the picture (the original), in the same folder, under its name followed by
 * ".thumb-" and the size. They aren't files of their own: they have no row in s3files, aren't counted in what a business
 * stores, and are moved and removed with the original (FileStorage::move and `bin/file-storage.php purge`).
 * s3files_thumbnails says which there are. A picture without one is shown from the original, as every other file is.
 *
 * bCMS::s3URL chooses one, by the size it is asked for, after checking that the user may see the file, and everything
 * after that follows from $file['thumbnail'], which FileStorage::key() adds to the name.
 */
final class Thumbnails
{
  /** Each size's bit in s3files_thumbnails, and the longest side it can have, in pixels */
  const SIZES = ["small" => ["bit" => 1, "side" => 400], "medium" => ["bit" => 2, "side" => 1000]];

  /** The size that is large enough for each of the sizes s3URL can be asked for. "large" is the original */
  const FOR = ["tiny" => "small", "small" => "small", "medium" => "medium"];

  /** The kinds of picture that have thumbnails, by their extension, and the extension of the thumbnail. Others (SVG, HEIC and so on) can't be read here */
  const EXTENSIONS = ["jpg" => "jpg", "jpeg" => "jpg", "jfif" => "jpg", "png" => "png", "gif" => "png", "webp" => "webp"];

  /** The largest original that is read, in bytes and in pixels */
  const MAX_BYTES = 52428800;
  const MAX_PIXELS = 60000000;

  /** What a thumbnail's key ends with */
  const PATTERN = '/\.thumb-(small|medium)\.(jpg|png|webp)$/D';

  /** The thumbnail to show a file (an s3files row) as at a size s3URL was asked for, or null for the original */
  public static function named(array $file, $size): ?string
  {
    $name = is_string($size) ? (self::FOR[strtolower($size)] ?? null) : null;
    return ($name !== null and self::has($file, $name)) ? $name : null;
  }

  private static function has(array $file, string $name): bool
  {
    return ((int) ($file['s3files_thumbnails'] ?? 0) & self::SIZES[$name]['bit']) !== 0 and self::extension($file) !== null;
  }

  /** The extension of a file's thumbnails, or null if it can't have any */
  public static function extension(array $file): ?string
  {
    return self::EXTENSIONS[strtolower((string) $file['s3files_extension'])] ?? null;
  }

  /** Where a file's thumbnail is kept, relative to the bucket or the storage folder */
  public static function key(array $file, string $name): string
  {
    return $file['s3files_path'] . "/" . $file['s3files_filename'] . ".thumb-" . $name . "." . self::extension($file);
  }

  /** The keys of the thumbnails a file has, by their size */
  public static function keys(array $file): array
  {
    $keys = [];
    foreach (self::SIZES as $name => $size) {
      if (self::has($file, $name)) $keys[$name] = self::key($file, $name);
    }
    return $keys;
  }

  /** The key of the original a thumbnail's key belongs to, without its extension, or null if the key isn't a thumbnail's */
  public static function originalOf(string $key): ?string
  {
    return preg_match(self::PATTERN, $key) === 1 ? preg_replace(self::PATTERN, "", $key) : null;
  }

  /** Limits the next $DBLIB query on s3files to the pictures whose thumbnails haven't been made yet and can be here, or with $all to every one that can have them */
  public static function whereMissing(bool $all = false): void
  {
    global $DBLIB;
    $archives = array_filter(FileStorage::allLocations(), fn($location) => $location->isReadOnly()); //Before the query is begun
    $extensions = array_keys(array_filter(self::EXTENSIONS, fn($extension) => self::canWrite($extension)));
    $DBLIB->where("s3files_meta_physicallyStored", 1);
    $DBLIB->where("s3files_meta_deleteOn", null, "IS");
    $DBLIB->where("s3files_extension", $extensions ?: [""], "IN");
    if (!$all) $DBLIB->where("s3files_thumbnails", null, "IS");
    if (count($archives) > 0) $DBLIB->where(FileStorage::HELD_SQL . " NOT IN (" . implode(", ", array_map('intval', array_keys($archives))) . ")");
  }

  /**
   * Makes a file's thumbnails, puts them beside it and records them. It doesn't matter if this fails: the original is then shown.
   *
   * @param array $file The s3files row
   * @param string|null $original Where the original is on this server, if it is, so it needn't be fetched
   * @return int|null The bits recorded, or null if nothing was, so that it can be tried again
   */
  public static function make(array $file, ?string $original = null): ?int
  {
    global $DBLIB;
    $extension = self::extension($file);
    $location = FileStorage::forFile($file);
    if ($extension === null or $location->isReadOnly() or !self::canWrite($extension)) return null;
    $bits = 0;
    $temporary = [];
    if ((int) $file['s3files_meta_size'] <= self::MAX_BYTES) {
      if ($original === null) {
        $original = $temporary[] = tempnam(sys_get_temp_dir(), "adamrms-file-");
        if (!$location->download(FileStorage::key($file), $original)) {
          @unlink($original);
          return null;
        }
      }
      $image = self::read($original);
      foreach ($image === null ? [] : self::SIZES as $name => $size) {
        if (max(imagesx($image), imagesy($image)) <= $size['side']) continue; //It is small enough already
        $thumbnail = $temporary[] = tempnam(sys_get_temp_dir(), "adamrms-file-");
        if (!self::write($image, $size['side'], $extension, $thumbnail) or filesize($thumbnail) >= filesize($original)) continue;
        if ($location->put(self::key($file, $name), $thumbnail, LocalFileStorage::mimeType($extension))) $bits |= $size['bit'];
        else $bits = null;
        if ($bits === null) break; //The location isn't answering: try again another time
      }
    }
    foreach ($temporary as $path) @unlink($path);
    if ($bits === null) return null;
    $DBLIB->where("s3files_id", $file['s3files_id']);
    $DBLIB->update("s3files", ["s3files_thumbnails" => $bits]);
    return $bits;
  }

  /** Whether PHP's image extension, as it is installed here, can save this kind of picture */
  private static function canWrite(string $extension): bool
  {
    return function_exists(["jpg" => "imagejpeg", "png" => "imagepng", "webp" => "imagewebp"][$extension]);
  }

  /** The picture at $path, the right way up, or null if it isn't one, moves, or would take too much memory */
  private static function read(string $path): ?GdImage
  {
    $size = @getimagesize($path);
    $type = $size ? $size[2] : null;
    if (!in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true) or $size[0] < 1 or $size[1] < 1 or $size[0] * $size[1] > self::MAX_PIXELS) return null;
    //Four bytes a pixel, and turning it takes as much again
    $orientation = $type === IMAGETYPE_JPEG ? self::orientation($path) : 1;
    $limit = ini_parse_quantity((string) ini_get('memory_limit'));
    $needed = $size[0] * $size[1] * ($orientation > 1 ? 10 : 5) + 16777216;
    if ($limit > 0 and memory_get_usage() + $needed > $limit) return null;
    if (self::moves($path, $type)) return null;
    $read = [IMAGETYPE_JPEG => "imagecreatefromjpeg", IMAGETYPE_PNG => "imagecreatefrompng", IMAGETYPE_GIF => "imagecreatefromgif", IMAGETYPE_WEBP => "imagecreatefromwebp"][$type];
    $image = function_exists($read) ? @$read($path) : false;
    if (!$image) return null;
    //How a camera was held: mirrored for even numbers from 2 (and odd ones from 5), and turned
    if (in_array($orientation, [2, 4, 5, 7], true)) imageflip($image, IMG_FLIP_HORIZONTAL);
    $angle = [3 => 180, 4 => 180, 5 => 90, 6 => 270, 7 => 270, 8 => 90][$orientation] ?? 0;
    if ($angle !== 0) $image = imagerotate($image, $angle, 0) ?: null;
    return $image;
  }

  /** Whether a picture is an animation, which a thumbnail would stop */
  private static function moves(string $path, int $type): bool
  {
    if ($type === IMAGETYPE_JPEG) return false;
    $contents = (string) @file_get_contents($path);
    if ($type === IMAGETYPE_GIF) return preg_match_all('/\x00\x21\xF9\x04.{4}\x00[\x2C\x21]/s', $contents) > 1;
    if ($type === IMAGETYPE_WEBP) return str_contains(substr($contents, 0, 64), "ANIM");
    $animated = strpos($contents, "acTL");
    return $animated !== false and $animated < strpos($contents, "IDAT");
  }

  /** The Exif orientation of a JPEG, from 1 to 8. Written here as PHP's exif extension isn't always installed */
  private static function orientation(string $path): int
  {
    $contents = (string) @file_get_contents($path, false, null, 0, 262144);
    $at = 2;
    while ($at + 4 <= strlen($contents) and $contents[$at] === "\xFF") {
      $marker = ord($contents[$at + 1]);
      $length = unpack("n", $contents, $at + 2)[1];
      if ($marker === 0xDA) break; //The picture itself
      if ($marker === 0xE1 and substr($contents, $at + 4, 6) === "Exif\0\0") {
        $tiff = substr($contents, $at + 10, max(0, $length - 8));
        if (strlen($tiff) < 14) return 1;
        [$short, $long] = substr($tiff, 0, 2) === "II" ? ["v", "V"] : ["n", "N"];
        $directory = unpack($long, $tiff, 4)[1];
        if ($directory + 2 > strlen($tiff)) return 1;
        $entries = unpack($short, $tiff, $directory)[1];
        for ($entry = 0; $entry < $entries; $entry++) {
          $offset = $directory + 2 + $entry * 12;
          if ($offset + 12 > strlen($tiff)) return 1;
          if (unpack($short, $tiff, $offset)[1] !== 0x0112) continue;
          $value = unpack($short, $tiff, $offset + 8)[1];
          return ($value >= 1 and $value <= 8) ? $value : 1;
        }
        return 1;
      }
      $at += 2 + $length;
    }
    return 1;
  }

  /** Saves a copy of a picture whose longest side is $side */
  private static function write(GdImage $image, int $side, string $extension, string $path): bool
  {
    $scale = $side / max(imagesx($image), imagesy($image));
    $width = max(1, (int) round(imagesx($image) * $scale));
    $height = max(1, (int) round(imagesy($image) * $scale));
    $copy = @imagecreatetruecolor($width, $height);
    if (!$copy) return false;
    if ($extension !== "jpg") {
      imagealphablending($copy, false);
      imagesavealpha($copy, true);
      imagefill($copy, 0, 0, imagecolorallocatealpha($copy, 0, 0, 0, 127));
    }
    imagecopyresampled($copy, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));
    return match ($extension) {
      "jpg" => imagejpeg($copy, $path, 82),
      "png" => imagepng($copy, $path, 6),
      "webp" => imagewebp($copy, $path, 82),
    };
  }
}
