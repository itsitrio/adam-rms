<?php

/**
 * A location that keeps files in a folder of a WebDAV server, such as Nextcloud, ownCloud or a NAS: see HttpFileStorage. Its
 * settings are "url" (the folder's address), "username" and "password", which are sent with basic authentication.
 */
class WebDavFileStorage extends HttpFileStorage
{
  const REQUIRED = ["url", "username", "password"];

  public function where(): string
  {
    return $this->setting("url");
  }

  protected function isSamePlaceAs(FileStorage $other): bool
  {
    return $other instanceof WebDavFileStorage and self::sameAddress($other->where(), $this->where());
  }

  public function warning(): ?string
  {
    return stripos($this->where(), "https://") === 0 ? null : "Its address is http://, so the password is sent without encryption";
  }

  public static function settingsFrom(array $input, array $saved): array|string
  {
    $url = rtrim(trim((string) ($input['url'] ?? "")), "/");
    if (!self::validUrl($url)) return "The WebDAV address must be an http:// or https:// address, with nothing after its path";
    if (self::hasDotSegments((string) parse_url($url, PHP_URL_PATH))) return "The WebDAV address can't have . or .. in it";
    $username = trim((string) ($input['username'] ?? ""));
    if ($username === "") return "Enter the username";
    if (strlen($username) > 255 or !mb_check_encoding($username, "UTF-8") or preg_match('/[\x00-\x1F\x7F:]/', $username)) return "The username isn't valid";
    //A saved password is only sent to the server it was given for, so that changing the address can't find it out
    $origin = fn($address) => implode("/", array_slice(explode("/", $address), 0, 3));
    $same = self::sameAddress($origin($url), $origin((string) ($saved['url'] ?? "")));
    $password = self::secretFrom((string) ($input['password'] ?? ""), $same ? ($saved['password'] ?? null) : null, "password" . (isset($saved['password']) ? " again, as the server has changed" : ""));
    if (is_array($password)) return $password[0];
    return ["url" => $url, "username" => $username, "password" => $password];
  }

  public function formValues(): array
  {
    return ["url" => $this->setting("url"), "username" => $this->setting("username")];
  }

  protected function address(string $key): string|false
  {
    $path = self::encodedKey($key);
    return ($path === false or $this->where() === "") ? false : $this->where() . "/" . $path;
  }

  protected function authorized(string $method, string $address, array $options): array
  {
    return $options + ['auth' => [$this->setting("username"), $this->setting("password")]];
  }

  protected function complaint(Psr\Http\Message\ResponseInterface $response): string
  {
    if ($response->getStatusCode() === 401) return "The server refused the username and password";
    return "The server answered with status " . $response->getStatusCode();
  }

  protected function look(): bool
  {
    $response = $this->request("PROPFIND", $this->where() . "/", ['headers' => ['Depth' => "0"]]);
    if ($response?->getStatusCode() === 404) $this->lastError = "The folder isn't there";
    return $this->succeeded($response, [207]);
  }

  public function list(string $prefix, ?string $cursor = null): ?array
  {
    return $this->listFolders($prefix, $cursor, function ($folder) {
      $found = ["files" => [], "folders" => []];
      $response = $this->request("PROPFIND", $this->address($folder) . "/", [
        'headers' => ['Depth' => "1", 'Content-Type' => "application/xml"],
        'body' => '<?xml version="1.0" encoding="utf-8"?><propfind xmlns="DAV:"><prop><resourcetype/><getcontentlength/><getlastmodified/></prop></propfind>',
      ]);
      if ($response?->getStatusCode() === 404) return $this->look() ? $found : null; //Nothing has been stored yet
      if (!$this->succeeded($response, [207])) return null;
      $answer = self::xml($response);
      if ($answer === null) {
        $this->lastError = "The server's list of files couldn't be read";
        return null;
      }
      //Each entry has the address of what it's about, or only the path of it
      $path = fn($address) => rtrim(rawurldecode((string) parse_url($address, PHP_URL_PATH)), "/");
      $here = $path($this->address($folder));
      foreach ($answer->children("DAV:")->response as $entry) {
        $at = $path((string) $entry->href);
        if (!str_starts_with($at, $here . "/")) continue; //The folder itself
        $name = substr($at, strlen($here) + 1);
        if (str_contains($name, "/")) continue;
        $file = ["size" => null, "modified" => null];
        $isFolder = false;
        foreach ($entry->propstat as $properties) {
          if (!str_contains((string) $properties->status, " 200")) continue;
          $isFolder = $isFolder || isset($properties->prop->resourcetype->collection);
          if ((string) $properties->prop->getcontentlength !== "") $file['size'] = (int) $properties->prop->getcontentlength;
          $file['modified'] ??= strtotime((string) $properties->prop->getlastmodified) ?: null;
        }
        if ($isFolder) $found['folders'][] = $name;
        else $found['files'][$name] = $file;
      }
      return $found;
    });
  }

  protected function store(string $key, string $sourceFile, ?string $contentType): bool
  {
    $address = $this->address($key);
    if ($address === false or !is_file($sourceFile)) return false;
    $response = $this->sendFile($address, $sourceFile, $contentType);
    //What servers answer when the folder the file goes in isn't there. One that refuses for another reason does so again
    if (in_array($response?->getStatusCode(), [403, 404, 405, 409], true)) {
      $folder = $this->where();
      foreach (array_slice(explode("/", self::encodedKey($key)), 0, -1) as $segment) {
        $folder .= "/" . $segment;
        $this->request("MKCOL", $folder . "/"); //Refused, harmlessly, for one that is there already
      }
      $response = $this->sendFile($address, $sourceFile, $contentType);
    }
    if ($response?->getStatusCode() === 404) $this->lastError = "The folder isn't there, and couldn't be created";
    return $this->succeeded($response, [200, 201, 204]);
  }

  private function sendFile(string $address, string $sourceFile, ?string $contentType): ?Psr\Http\Message\ResponseInterface
  {
    $file = @fopen($sourceFile, "rb");
    if (!$file) return null;
    return $this->request("PUT", $address, ['body' => GuzzleHttp\Psr7\Utils::streamFor($file), 'headers' => ['Content-Type' => $contentType ?: "application/octet-stream"]], true);
  }
}
