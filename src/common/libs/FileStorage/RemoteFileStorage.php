<?php

/**
 * A location on another server that browsers never reach: see FileStorage. Its files go through this server both ways,
 * as those in a folder on it do, and browsers get the same signed links to api/file/local.php.
 */
abstract class RemoteFileStorage extends FileStorage
{
  /** The settings the location can't work without */
  const REQUIRED = [];

  /** While test() runs, which mustn't wait long for a server that isn't there */
  protected bool $testing = false;

  public function delivery(): string
  {
    return "server";
  }

  public function uploadMethod(): string
  {
    return "server";
  }

  public function url(array $file, bool $forceDownload, string $expiry, bool $withDisposition = true): string|false
  {
    return LocalFileStorage::link($file, $forceDownload, $expiry);
  }

  /** One of its settings, or "" */
  protected function setting(string $name): string
  {
    $value = $this->settings[$name] ?? "";
    return is_scalar($value) ? (string) $value : "";
  }

  public function problem(): ?string
  {
    foreach (static::REQUIRED as $setting) {
      if ($this->setting($setting) === "") return "The details of " . $this->name() . " haven't been filled in";
    }
    return $this->archiveProblem();
  }

  public function test(): array
  {
    $this->testing = true;
    $steps = parent::test();
    $this->testing = false;
    return $steps;
  }

  /** How many seconds to wait for a connection */
  protected function connectTimeout(): int
  {
    return $this->testing ? 5 : 10;
  }

  /**
   * The parts of a key between its slashes, or false if it could point outside the location. Keys are made by AnthroRMS,
   * but older ones came from the browser, so they're checked rather than trusted.
   */
  protected static function segments(string $key): array|false
  {
    if (preg_match('/[\x00-\x1F\x7F\\\\]/', $key)) return false;
    $segments = explode("/", $key);
    foreach ($segments as $segment) {
      if ($segment === "" or $segment === "." or $segment === "..") return false;
    }
    return $segments;
  }

  /** The key as part of a URL, or false if it could point outside the location */
  protected static function encodedKey(string $key): string|false
  {
    $segments = self::segments($key);
    return $segments === false ? false : implode("/", array_map('rawurlencode', $segments));
  }

  /** The secret the form gave, or the saved one if it was left blank, or a sentence saying what's wrong with it, in an array */
  protected static function secretFrom(string $given, $saved, string $name): string|array
  {
    $secret = $given === "" ? (is_string($saved) ? $saved : "") : $given;
    if ($secret === "") return ["Enter the " . $name];
    if (strlen($secret) > 1000 or !mb_check_encoding($secret, "UTF-8") or preg_match('/[\x00-\x1F\x7F]/', $secret)) return ["That " . explode(" again", $name)[0] . " isn't valid"];
    return $secret;
  }

  /** Whether an address has "." or ".." in its path, however it is written, which would lead somewhere other than it says */
  protected static function hasDotSegments(string $address): bool
  {
    return preg_match('#(^|[/\\\\])\.{1,2}([/\\\\]|$)#', rawurldecode($address)) === 1;
  }
}
