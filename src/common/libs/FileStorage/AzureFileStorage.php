<?php

/**
 * A location that keeps files as block blobs in a container of Azure Blob Storage: see HttpFileStorage. Its settings are
 * "storage_account", "container", "account_key" and "endpoint", which is empty unless the account isn't at the usual address.
 *
 * Requests are signed with the account's key ("Shared Key").
 * @see https://learn.microsoft.com/rest/api/storageservices/authorize-with-shared-key
 */
class AzureFileStorage extends HttpFileStorage
{
  const REQUIRED = ["storage_account", "container", "account_key"];

  /** The version of the REST API the requests are written for */
  const API_VERSION = "2019-12-12";

  /** The largest file one request can store (5000 MiB in this version). Larger ones would have to be sent in blocks */
  const MAX_BYTES = 5242880000;

  /** The headers in a signature, in the order they're signed in, before the x-ms- ones */
  const SIGNED_HEADERS = ["content-encoding", "content-language", "content-length", "content-md5", "content-type", "date", "if-modified-since", "if-match", "if-none-match", "if-unmodified-since", "range"];

  private function endpoint(): string
  {
    return $this->setting("endpoint") !== "" ? $this->setting("endpoint") : "https://" . $this->setting("storage_account") . ".blob.core.windows.net";
  }

  public function where(): string
  {
    return $this->setting("storage_account") . "/" . $this->setting("container");
  }

  protected function isSamePlaceAs(FileStorage $other): bool
  {
    return $other instanceof AzureFileStorage and self::sameAddress($other->endpoint(), $this->endpoint()) and $other->where() === $this->where();
  }

  public static function settingsFrom(array $input, array $saved): array|string
  {
    $value = fn($name) => trim((string) ($input[$name] ?? ""));
    if (!preg_match('/^[a-z0-9]{3,24}$/', $value("storage_account"))) return "Enter the storage account's name, which has 3 to 24 lowercase letters and numbers";
    if (!preg_match('/^(?=.{3,63}$)[a-z0-9]+(-[a-z0-9]+)*$/', $value("container"))) return "Enter the container's name, which has 3 to 63 lowercase letters, numbers and single dashes";
    $endpoint = rtrim($value("endpoint"), "/");
    if ($endpoint !== "" and (!self::validUrl($endpoint) or self::hasDotSegments((string) parse_url($endpoint, PHP_URL_PATH)))) return "The endpoint must be an http:// or https:// address, with nothing after its path";
    $key = self::secretFrom($value("account_key"), $saved['account_key'] ?? null, "account key");
    if (is_array($key)) return $key[0];
    if (strlen((string) base64_decode($key, true)) < 16) return "The account key isn't valid. Copy key1 or key2 from the storage account's Access keys";
    return ["storage_account" => $value("storage_account"), "container" => $value("container"), "account_key" => $key, "endpoint" => $endpoint];
  }

  public function formValues(): array
  {
    return ["storage_account" => $this->setting("storage_account"), "container" => $this->setting("container"), "endpoint" => $this->setting("endpoint")];
  }

  protected function address(string $key): string|false
  {
    $path = self::encodedKey($key);
    return $path === false ? false : $this->endpoint() . "/" . $this->setting("container") . "/" . $path;
  }

  protected function authorized(string $method, string $address, array $options): array
  {
    $options['headers'] += ["x-ms-date" => gmdate('D, d M Y H:i:s') . " GMT", "x-ms-version" => self::API_VERSION];
    $options['headers']["Authorization"] = "SharedKey " . $this->setting("storage_account") . ":" . self::signature($method, $address, $options['headers'], $this->setting("storage_account"), $this->setting("account_key"));
    return $options;
  }

  /** The Shared Key signature of a request, from its headers and its address as they are sent */
  public static function signature(string $method, string $address, array $headers, string $account, string $key): string
  {
    $headers = array_change_key_case($headers, CASE_LOWER);
    $lines = [$method];
    foreach (self::SIGNED_HEADERS as $name) $lines[] = ($name === "content-length" and (string) ($headers[$name] ?? "") === "0") ? "" : (string) ($headers[$name] ?? ""); //An empty body has no length here
    $extra = array_filter($headers, fn($name) => str_starts_with((string) $name, "x-ms-"), ARRAY_FILTER_USE_KEY);
    ksort($extra, SORT_STRING);
    foreach ($extra as $name => $value) $lines[] = $name . ":" . trim(preg_replace('/\s+/', " ", (string) $value));
    //The path is signed just as it is sent, still encoded, and what is asked of it decoded
    $parts = parse_url($address);
    $lines[] = "/" . $account . ($parts['path'] ?? "/");
    $query = [];
    foreach (explode("&", $parts['query'] ?? "") as $pair) {
      if ($pair === "") continue;
      [$name, $value] = array_map('rawurldecode', explode("=", $pair, 2) + [1 => ""]);
      $query[strtolower($name)][] = $value;
    }
    ksort($query, SORT_STRING);
    foreach ($query as $name => $values) {
      sort($values, SORT_STRING);
      $lines[] = $name . ":" . implode(",", $values);
    }
    return base64_encode(hash_hmac('sha256', implode("\n", $lines), (string) base64_decode($key, true), true));
  }

  protected function complaint(Psr\Http\Message\ResponseInterface $response): string
  {
    $code = $response->getHeaderLine("x-ms-error-code");
    return preg_match('/^[A-Za-z0-9]{1,60}$/', $code) ? "Azure answered " . $code : "Azure answered with status " . $response->getStatusCode();
  }

  protected function look(): bool
  {
    $response = $this->request("GET", $this->endpoint() . "/" . $this->setting("container") . "?restype=container&comp=list&maxresults=1");
    if ($response?->getStatusCode() === 404) $this->lastError = $this->complaint($response);
    return $this->succeeded($response, [200]);
  }

  public function list(string $prefix, ?string $cursor = null): ?array
  {
    $response = $this->request("GET", $this->endpoint() . "/" . $this->setting("container") . "?restype=container&comp=list&maxresults=1000&prefix=" . rawurlencode($prefix . "/") . ($cursor === null ? "" : "&marker=" . rawurlencode($cursor)));
    if ($response?->getStatusCode() === 404) $this->lastError = $this->complaint($response);
    if (!$this->succeeded($response, [200])) return null;
    $answer = self::xml($response);
    if ($answer === null) {
      $this->lastError = "Azure's list of files couldn't be read";
      return null;
    }
    $objects = [];
    foreach ($answer->Blobs->Blob ?? [] as $blob) {
      $objects[] = ["key" => (string) $blob->Name, "size" => (int) $blob->Properties->{'Content-Length'}, "modified" => strtotime((string) $blob->Properties->{'Last-Modified'}) ?: null];
    }
    $next = (string) $answer->NextMarker;
    return ["objects" => $objects, "cursor" => $next === "" ? null : $next];
  }

  protected function store(string $key, string $sourceFile, ?string $contentType): bool
  {
    $address = $this->address($key);
    $file = ($address !== false and is_file($sourceFile)) ? @fopen($sourceFile, "rb") : false;
    if (!$file) return false;
    $size = fstat($file)['size'];
    if ($size > self::MAX_BYTES) {
      $this->lastError = "Files kept in Azure can be no larger than 5000 MiB";
      return false;
    }
    $response = $this->request("PUT", $address, [
      'body' => GuzzleHttp\Psr7\Utils::streamFor($file),
      'headers' => ["x-ms-blob-type" => "BlockBlob", "Content-Type" => $contentType ?: "application/octet-stream", "Content-Length" => (string) $size],
    ], true);
    if ($response?->getStatusCode() === 404) $this->lastError = $this->complaint($response); //The container isn't there
    return $this->succeeded($response, [201]);
  }
}
