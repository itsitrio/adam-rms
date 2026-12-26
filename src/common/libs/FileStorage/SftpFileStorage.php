<?php

use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;

/**
 * A location that keeps files in a folder of an SFTP server: see RemoteFileStorage. Its settings are "host", "port",
 * "username", "auth" (what to log in with: "password", or "key" for "private_key"), "base_path" (the folder, empty for the
 * one logging in leads to) and "fingerprint" (the server's host key's, empty not to check it). The names of the secret ones are among those bCMS::sanitizeLoggedPayload leaves out of logs.
 */
class SftpFileStorage extends RemoteFileStorage
{
  const REQUIRED = ["host", "port", "username", "auth"];

  /** How much of a file is read at a time when it is streamed */
  const CHUNK_BYTES = 1048576;

  private ?SFTP $connection = null;

  public function where(): string
  {
    return $this->setting("username") . "@" . $this->setting("host") . ($this->setting("port") === "22" ? "" : ":" . $this->setting("port")) . ($this->setting("base_path") === "" ? "" : ", " . $this->setting("base_path"));
  }

  protected function isSamePlaceAs(FileStorage $other): bool
  {
    //As different users, the same path can lead to different folders
    $place = fn($location) => [strtolower($location->setting("host")), $location->setting("port"), $location->setting("username"), $location->setting("base_path")];
    return $other instanceof SftpFileStorage and $place($other) === $place($this);
  }

  public function warning(): ?string
  {
    return $this->setting("fingerprint") === "" ? "The server's identity isn't being checked, as no host key fingerprint has been given" : null;
  }

  public static function settingsFrom(array $input, array $saved): array|string
  {
    $value = fn($name) => trim((string) ($input[$name] ?? ""));
    $host = trim($value("host"), "[]");
    if (!filter_var($host, FILTER_VALIDATE_IP) and !preg_match('/^(?=.{1,253}$)[A-Za-z0-9_]([A-Za-z0-9_-]*[A-Za-z0-9_])?(\.[A-Za-z0-9_]([A-Za-z0-9_-]*[A-Za-z0-9_])?)*$/', $host)) return "Enter the server's host name or IP address, with nothing before or after it";
    $port = $value("port") === "" ? "22" : $value("port");
    if (!ctype_digit($port) or strlen($port) > 5 or (int) $port < 1 or (int) $port > 65535) return "The port must be a number from 1 to 65535";
    if ($value("username") === "") return "Enter the username";
    if (strlen($value("username")) > 255 or !mb_check_encoding($value("username"), "UTF-8") or preg_match('/[\x00-\x1F\x7F]/', $value("username"))) return "The username isn't valid";
    $path = strlen(rtrim($value("base_path"), "/")) === 0 ? substr($value("base_path"), 0, 1) : rtrim($value("base_path"), "/");
    if (strlen($path) > 1024 or !mb_check_encoding($path, "UTF-8") or preg_match('/[\x00-\x1F\x7F\\\\]/', $path)) return "The folder isn't valid";
    if (preg_match('#(^|/)\.{1,2}(/|$)#', $path)) return "The folder can't have . or .. in it";
    $fingerprint = $value("fingerprint");
    if ($fingerprint !== "") {
      if (!preg_match('#^(?:SHA256:)?([A-Za-z0-9+/]{43})=?$#', $fingerprint, $match)) return "The host key fingerprint must be a SHA-256 one, such as SHA256: and 43 letters, numbers and symbols";
      $fingerprint = "SHA256:" . $match[1];
    }
    $settings = ["host" => $host, "port" => (string) (int) $port, "username" => $value("username"), "base_path" => $path, "fingerprint" => $fingerprint, "auth" => $value("auth")];

    //Only what is used to log in is kept
    if ($value("auth") === "password") {
      //A saved password is only sent to the server it was given for, so that changing the address can't find it out. A private key is never sent
      $same = (strtolower($host) === strtolower((string) ($saved['host'] ?? "")) and $settings['port'] === ($saved['port'] ?? null));
      $password = self::secretFrom((string) ($input['password'] ?? ""), $same ? ($saved['password'] ?? null) : null, "password" . (isset($saved['password']) ? " again, as the server has changed" : ""));
      return is_array($password) ? $password[0] : $settings + ["password" => $password];
    }
    if ($value("auth") !== "key") return "Choose whether to log in with a password or a private key";
    $key = $value("private_key") === "" ? (string) ($saved['private_key'] ?? "") : str_replace("\r\n", "\n", $value("private_key"));
    if ($key === "") return "Enter the private key";
    $loaded = strlen($key) > 20000 ? null : self::loadKey($key, $value("private_key") === "" ? "" : (string) ($input['key_passphrase'] ?? ""));
    if ($loaded === null) return "The private key couldn't be read. Check that it is all there, and that its passphrase is right";
    //Kept unlocked: unlocking one takes over a second, for every file, and its passphrase would only have been kept beside it
    return $settings + ["private_key" => $loaded->withPassword(false)->toString("PKCS8")];
  }

  private static function loadKey(string $key, string $passphrase = ""): ?phpseclib3\Crypt\Common\PrivateKey
  {
    try {
      return PublicKeyLoader::loadPrivateKey($key, $passphrase === "" ? false : $passphrase);
    } catch (Throwable $e) {
      return null;
    }
  }

  public function formValues(): array
  {
    $values = [];
    foreach (["host", "port", "username", "auth", "base_path", "fingerprint"] as $name) $values[$name] = $this->setting($name);
    return $values;
  }

  /** Where the file with this key is on the server, or false if the key could point outside the folder */
  private function path(string $key): string|false
  {
    if (self::segments($key) === false) return false;
    $base = $this->setting("base_path");
    return $base === "" ? $key : rtrim($base, "/") . "/" . $key;
  }

  /** A logged in connection, kept for the next file, or null with what went wrong remembered. Nothing secret is sent to a server that isn't the one expected */
  private function connection(): ?SFTP
  {
    $this->lastError = null;
    if ($this->connection !== null and $this->connection->isConnected()) return $this->connection;
    $this->connection = null;
    $host = $this->setting("host");
    try {
      $server = new SFTP(str_contains($host, ":") ? "[" . $host . "]" : $host, (int) $this->setting("port"), $this->connectTimeout());
      $expected = $this->setting("fingerprint");
      $hostKey = $server->getServerPublicHostKey(); //This connects, and checks that the server has the private half of the key
      if ($expected !== "") {
        $blob = base64_decode(explode(" ", (string) $hostKey)[1] ?? "", true);
        $seen = "SHA256:" . rtrim(base64_encode(hash('sha256', (string) $blob, true)), "=");
        if (!$blob or !hash_equals($expected, $seen)) {
          $server->disconnect();
          $this->lastError = "The server isn't the one expected: its host key's fingerprint is " . ($blob ? $seen : "unknown") . ", not the one given here";
          return null;
        }
      }
      $server->setTimeout($this->testing ? 15 : 60);
      $withKey = $this->setting("auth") === "key";
      $credential = $withKey ? self::loadKey($this->setting("private_key")) : $this->setting("password");
      if ($credential === null or !$server->login($this->setting("username"), $credential)) {
        $this->lastError = "The server refused the username and " . ($withKey ? "private key" : "password");
        return null;
      }
      $server->disableStatCache();
    } catch (Throwable $e) {
      $this->lastError = $e instanceof phpseclib3\Exception\UnableToConnectException ? "The server couldn't be reached" : "The connection to the server failed";
      return null;
    }
    return $this->connection = $server;
  }

  /** Does something over the connection, which returns false if it fails, and remembers why it did */
  private function attempt(callable $action): mixed
  {
    $server = $this->connection();
    if ($server === null) return false;
    $errors = count($server->getSFTPErrors());
    try {
      $result = $action($server);
    } catch (Throwable $e) {
      $this->connection = null; //What it answers next could be to this
      $this->lastError = "The server stopped answering";
      return false;
    }
    if ($result === false and count($server->getSFTPErrors()) > $errors) {
      //Only the name of the error, and not when it's only that the file isn't there
      $error = preg_match('/^NET_SFTP_STATUS_([A-Z_]+)/', (string) $server->getLastSFTPError(), $match) ? $match[1] : "FAILURE";
      if (!in_array($error, ["NO_SUCH_FILE", "NO_SUCH_PATH", "OK", "EOF"], true)) $this->lastError = "The server answered " . strtolower(str_replace("_", " ", $error));
    }
    return $result;
  }

  protected function look(): bool
  {
    $path = $this->setting("base_path");
    return $this->attempt(fn($server) => $server->is_dir($path === "" ? "." : $path)) === true;
  }

  protected function store(string $key, string $sourceFile, ?string $contentType): bool
  {
    $path = $this->path($key);
    if ($path === false or !is_file($sourceFile)) return false;
    return $this->attempt(function ($server) use ($path, $sourceFile) {
      $folder = dirname($path);
      if (!$server->is_dir($folder)) $server->mkdir($folder, -1, true);
      //Sent under another name first, so a half-sent file is never served
      $temporary = $folder . "/.upload-" . bin2hex(random_bytes(8));
      $done = ($server->put($temporary, $sourceFile, SFTP::SOURCE_LOCAL_FILE) and $server->filesize($temporary) === filesize($sourceFile));
      if ($done and isset($server->getSupportedExtensions()['posix-rename@openssh.com'])) $done = $server->posix_rename($temporary, $path);
      elseif ($done) {
        //The plain rename doesn't replace a file
        if ($server->file_exists($path)) $server->delete($path, false);
        $done = $server->rename($temporary, $path);
      }
      if (!$done and $server->file_exists($temporary)) $server->delete($temporary, false);
      return $done;
    }) === true;
  }

  public function get(string $key, ?int $firstBytes = null): string|false
  {
    $path = $this->path($key);
    if ($path === false) return false;
    return $this->attempt(function ($server) use ($path, $firstBytes) {
      if ($firstBytes !== null) return $server->get($path, false, 0, max(1, $firstBytes));
      $contents = $server->get($path);
      return ($contents !== false and strlen($contents) === $server->filesize($path)) ? $contents : false; //phpseclib returns what it got before an error
    });
  }

  public function open(string $key, int $from = 0, ?int $length = null): array|false
  {
    $path = $this->path($key);
    $size = $this->size($key);
    if ($path === false or $size === false) return false;
    $end = $length === null ? $size : min($size, $from + $length);
    //The first part is read now, so that a file that can't be read is known of before any of it is sent on
    $read = function () use ($path, &$from, $end) {
      if ($from >= $end) return null;
      $part = $this->attempt(fn($server) => $server->get($path, false, $from, min(self::CHUNK_BYTES, $end - $from)));
      if ($part === false or $part === "") return false;
      $from += strlen($part);
      return $part;
    };
    $next = $read();
    if ($next === false) return false;
    $body = new GuzzleHttp\Psr7\PumpStream(function () use (&$next, $read) {
      $part = $next ?? $read();
      $next = null;
      return $part;
    });
    return ["size" => $size, "body" => $body];
  }

  public function download(string $key, string $destinationFile): bool
  {
    $path = $this->path($key);
    if ($path === false) return false;
    return $this->attempt(function ($server) use ($path, $destinationFile) {
      if (!$server->get($path, $destinationFile)) return false;
      clearstatcache(true, $destinationFile);
      return filesize($destinationFile) === $server->filesize($path);
    }) === true;
  }

  public function exists(string $key): bool
  {
    $path = $this->path($key);
    return $path !== false and $this->attempt(fn($server) => $server->is_file($path)) === true;
  }

  public function size(string $key): int|false
  {
    $path = $this->path($key);
    if ($path === false) return false;
    return $this->attempt(fn($server) => $server->is_file($path) ? $server->filesize($path) : false);
  }

  public function takesKey(string $key): bool
  {
    return $this->path($key) !== false;
  }

  public function list(string $prefix, ?string $cursor = null): ?array
  {
    return $this->listFolders($prefix, $cursor, function ($folder) {
      $found = ["files" => [], "folders" => []];
      $path = $this->path($folder);
      $entries = $path === false ? false : $this->attempt(fn($server) => $server->is_dir($path) ? $server->rawlist($path) : []);
      if (!is_array($entries)) {
        $this->lastError ??= "The folder can't be read";
        return null;
      }
      if ($entries === [] and $this->lastError !== null) return null;
      foreach ($entries as $name => $entry) {
        $name = (string) $name;
        if ($name === "." or $name === "..") continue;
        if (($entry['type'] ?? null) === NET_SFTP_TYPE_DIRECTORY) $found['folders'][] = $name;
        elseif (($entry['type'] ?? null) === NET_SFTP_TYPE_REGULAR) $found['files'][$name] = ["size" => $entry['size'] ?? null, "modified" => $entry['mtime'] ?? null];
      }
      return $found;
    });
  }

  protected function remove(string $key): bool
  {
    $path = $this->path($key);
    return $path !== false and $this->attempt(fn($server) => !$server->file_exists($path) or $server->delete($path, false)) === true;
  }
}
