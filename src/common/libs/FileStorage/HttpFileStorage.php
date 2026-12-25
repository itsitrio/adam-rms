<?php

/**
 * A location reached with plain HTTP requests, GET, HEAD, PUT and DELETE of an address for each file: what WebDAV and Azure
 * Blob Storage have in common. See RemoteFileStorage.
 */
abstract class HttpFileStorage extends RemoteFileStorage
{
  /** The address of the file with this key, or false if the key could point outside the location */
  abstract protected function address(string $key): string|false;

  /** Adds what proves who is asking to a request: options for Guzzle, with the headers in "headers" */
  abstract protected function authorized(string $method, string $address, array $options): array;

  /** What to say of an answer that isn't the one hoped for, without anything of the request */
  abstract protected function complaint(Psr\Http\Message\ResponseInterface $response): string;

  /** Whether two addresses are the same, in which only the scheme and the host can be in either case */
  protected static function sameAddress(string $one, string $other): bool
  {
    $plain = fn($address) => preg_replace_callback('#^[^/]*//[^/]*#', fn($match) => strtolower($match[0]), $address);
    return $plain($one) === $plain($other);
  }

  /**
   * Makes a request, and returns the answer whatever its status, or null if there was none
   *
   * @param bool $transfer Whether it carries a file, which can take as long as it needs as long as it keeps moving
   */
  protected function request(string $method, string $address, array $options = [], bool $transfer = false): ?Psr\Http\Message\ResponseInterface
  {
    $this->lastError = null;
    try {
      return (new GuzzleHttp\Client())->request($method, $address, $this->authorized($method, $address, $options + ['headers' => []]) + [
        'http_errors' => false,
        'allow_redirects' => false, //So that the credentials only ever go to the address that was given
        'decode_content' => false,
        'expect' => false,
        'connect_timeout' => $this->connectTimeout(),
        'timeout' => $this->testing ? 15 : ($transfer ? 0 : 30),
        'read_timeout' => $this->testing ? 15 : 60,
        'curl' => [CURLOPT_LOW_SPEED_LIMIT => 1, CURLOPT_LOW_SPEED_TIME => 60],
      ]);
    } catch (Exception $e) {
      $this->lastError = "The server couldn't be reached"; //The exception's own message can hold the request
      return null;
    }
  }

  /** Whether an answer has one of these statuses. If not, remembers what went wrong, unless it's only that the file isn't there */
  protected function succeeded(?Psr\Http\Message\ResponseInterface $response, array $statuses): bool
  {
    if ($response === null) return false;
    if (in_array($response->getStatusCode(), $statuses, true)) return true;
    if ($response->getStatusCode() !== 404) $this->lastError = $this->complaint($response);
    return false;
  }

  /** What an answer says in XML, or null if it can't be read */
  protected static function xml(Psr\Http\Message\ResponseInterface $response): ?SimpleXMLElement
  {
    try {
      $body = preg_replace('/^\xEF\xBB\xBF/', "", (string) $response->getBody());
    } catch (Exception $e) {
      return null;
    }
    $previous = libxml_use_internal_errors(true);
    $answer = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    return $answer === false ? null : $answer;
  }

  /** Remembers that an answer stopped partway */
  private function cutOff(): false
  {
    $this->lastError = "The server stopped answering";
    return false;
  }

  public function get(string $key, ?int $firstBytes = null): string|false
  {
    $address = $this->address($key);
    if ($address === false) return false;
    $partial = $firstBytes === null ? [] : ['headers' => ['Range' => "bytes=0-" . ($firstBytes - 1)], 'stream' => true];
    $response = $this->request("GET", $address, $partial, true);
    if ($firstBytes !== null and $response?->getStatusCode() === 416) return ""; //An empty file has no first byte
    if (!$this->succeeded($response, [200, 206])) return false;
    try {
      //A server that doesn't do ranges sends the whole file, of which only the start is read
      return $firstBytes === null ? (string) $response->getBody() : GuzzleHttp\Psr7\Utils::copyToString($response->getBody(), $firstBytes);
    } catch (Exception $e) {
      return $this->cutOff();
    }
  }

  public function open(string $key, int $from = 0, ?int $length = null): array|false
  {
    $address = $this->address($key);
    if ($address === false) return false;
    $range = ($from === 0 and $length === null) ? [] : ['Range' => "bytes=" . $from . "-" . ($length === null ? "" : $from + $length - 1)];
    $response = $this->request("GET", $address, ['headers' => $range, 'stream' => true], true);
    if (!$this->succeeded($response, [200, 206])) return false;
    $body = $response->getBody();
    if ($response->getStatusCode() === 206) {
      return ["size" => preg_match('#/(\d+)$#', $response->getHeaderLine("Content-Range"), $match) ? (int) $match[1] : null, "body" => $body];
    }
    //The whole file, whether or not a part was asked for, so what comes before that part is passed over
    try {
      for ($skip = $from; $skip > 0; $skip -= strlen($read)) {
        $read = $body->read(min($skip, 1048576));
        if ($read === "") return $this->cutOff();
      }
    } catch (Exception $e) {
      return $this->cutOff();
    }
    return ["size" => self::length($response), "body" => $body];
  }

  private static function length(Psr\Http\Message\ResponseInterface $response): ?int
  {
    $length = $response->getHeaderLine("Content-Length");
    return ctype_digit($length) ? (int) $length : null;
  }

  public function download(string $key, string $destinationFile): bool
  {
    $address = $this->address($key);
    if ($address === false) return false;
    return $this->succeeded($this->request("GET", $address, ['sink' => $destinationFile], true), [200]) and is_file($destinationFile);
  }

  public function exists(string $key): bool
  {
    $address = $this->address($key);
    return $address !== false and $this->succeeded($this->request("HEAD", $address), [200]);
  }

  public function size(string $key): int|false
  {
    $address = $this->address($key);
    if ($address === false) return false;
    $response = $this->request("HEAD", $address);
    return $this->succeeded($response, [200]) ? (self::length($response) ?? false) : false;
  }

  protected function remove(string $key): bool
  {
    $address = $this->address($key);
    return $address !== false and $this->succeeded($this->request("DELETE", $address), [200, 202, 204, 404, 410]);
  }
}
