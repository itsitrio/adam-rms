<?php

/**
 * A location that keeps files in an S3-compatible bucket: see FileStorage. Browsers reach it straight, with signed
 * requests, or only through this server, as delivery() and uploadMethod() say.
 */
class S3FileStorage extends FileStorage
{
  /** Links to api/file/stream.php expire on the hour, so they stay the same, and cached, for up to this long */
  const STREAM_LINK_WINDOW = 3600;

  /** The config values the built-in location's settings come from. Any other location has its own in storageLocations_settings, by the same names */
  const CONFIG_KEYS = [
    "bucket" => 'AWS_S3_BUCKET', "region" => 'AWS_S3_REGION', "key" => 'AWS_S3_KEY', "secret" => 'AWS_S3_SECRET',
    "serverEndpoint" => 'AWS_S3_SERVER_ENDPOINT', "browserEndpoint" => 'AWS_S3_BROWSER_ENDPOINT', "pathStyle" => 'AWS_S3_ENDPOINT_PATHSTYLE',
  ];

  /** @var Aws\S3\S3Client[] */
  private array $clients = [];

  /** One of the settings in CONFIG_KEYS. pathStyle is "Enabled" or "Disabled" */
  protected function setting(string $name): string
  {
    global $CONFIGCLASS;
    if ($this->isBuiltIn()) return (string) $CONFIGCLASS->get(self::CONFIG_KEYS[$name]);
    //Browsers and the server usually reach the bucket at the same address, so either will do for both
    $names = ["browserEndpoint" => ["browserEndpoint", "serverEndpoint"], "serverEndpoint" => ["serverEndpoint", "browserEndpoint"]][$name] ?? [$name];
    foreach ($names as $try) {
      $value = $this->settings[$try] ?? null;
      if (is_scalar($value) and trim((string) $value) !== "") return trim((string) $value);
    }
    return $name === "region" ? "us-east-1" : "";
  }

  /** Whether FILES_TRANSFER_MODE has files go through this server rather than straight between browsers and the bucket */
  private static function serverTransfer(): bool
  {
    global $CONFIGCLASS;
    return $CONFIGCLASS->get('FILES_TRANSFER_MODE') === "Server";
  }

  public function delivery(): string
  {
    return $this->choice("storageLocations_delivery", ["server", "signed"]) ?? (self::serverTransfer() ? "server" : "signed");
  }

  public function uploadMethod(): string
  {
    return $this->choice("storageLocations_upload", ["server", "direct"]) ?? (self::serverTransfer() ? "server" : "direct");
  }

  /** Whether downloads go through CloudFront, which can only be set up for the built-in location */
  private function usesCloudFront(): bool
  {
    global $CONFIGCLASS;
    return $this->isBuiltIn() and $CONFIGCLASS->get('AWS_CLOUDFRONT_ENABLED') === 'Enabled';
  }

  public function where(): string
  {
    return $this->setting("bucket");
  }

  protected function isSamePlaceAs(FileStorage $other): bool
  {
    $host = fn($location) => strtolower(parse_url($location->setting("serverEndpoint"), PHP_URL_HOST) . ":" . parse_url($location->setting("serverEndpoint"), PHP_URL_PORT));
    return $other instanceof S3FileStorage and $other->where() === $this->where() and $host($other) === $host($this);
  }

  public function problem(): ?string
  {
    foreach (["bucket", "key", "secret", "serverEndpoint"] as $setting) {
      if (trim($this->setting($setting)) === "") return $this->isBuiltIn() ? "The S3 bucket's details haven't been filled in" : "The details of " . $this->name() . " haven't been filled in";
    }
    return null;
  }

  /**
   * Browsers and the server may need to reach the bucket at different addresses (in Docker the server often reaches
   * MinIO by its container name), so links handed to browsers are signed for the browser endpoint, and everything the
   * server does itself goes to the server endpoint.
   */
  protected function client(bool $forBrowser): Aws\S3\S3Client
  {
    return $this->clients[(int) $forBrowser] ??= new Aws\S3\S3Client([
      'version' => 'latest',
      'region' => $this->setting("region"),
      'endpoint' => $this->setting($forBrowser ? "browserEndpoint" : "serverEndpoint"),
      'use_path_style_endpoint' => $this->setting("pathStyle") === 'Enabled',
      'credentials' => array(
        'key' => $this->setting("key"),
        'secret' => $this->setting("secret"),
      )
    ]);
  }

  public function put(string $key, string $sourceFile, ?string $contentType = null): bool
  {
    $parameters = [
      'Bucket' => $this->where(),
      'Key' => $key,
      'SourceFile' => $sourceFile,
    ];
    if ($contentType) $parameters['ContentType'] = $contentType;
    try {
      $result = $this->client(false)->putObject($parameters);
    } catch (Exception $e) {
      return false;
    }
    return $result['@metadata']['statusCode'] === 200;
  }

  public function get(string $key, ?int $firstBytes = null): string|false
  {
    try {
      $result = $this->client(false)->getObject(['Bucket' => $this->where(), 'Key' => $key] + ($firstBytes === null ? [] : ['Range' => 'bytes=0-' . ($firstBytes - 1)]));
    } catch (Exception $e) {
      return false;
    }
    return (string) $result['Body'];
  }

  /**
   * Asks the bucket for a file, as a stream, or with $head only for what it says about it
   *
   * @param string|null $range The Range header of a request for part of it
   * @throws Exception If the bucket refuses (Aws\S3\Exception\S3Exception) or can't be reached
   */
  public function object(string $key, ?string $range = null, bool $head = false): Aws\Result
  {
    $request = ['Bucket' => $this->where(), 'Key' => $key];
    if ($range !== null) $request['Range'] = $range;
    if ($head) return $this->client(false)->headObject($request);
    return $this->client(false)->getObject($request + ['@http' => ['stream' => true]]);
  }

  public function open(string $key): array|false
  {
    try {
      $object = $this->object($key);
    } catch (Exception $e) {
      return false;
    }
    return ["size" => $object['ContentLength'] ?? null, "body" => $object['Body']];
  }

  public function download(string $key, string $destinationFile): bool
  {
    try {
      $this->client(false)->getObject(['Bucket' => $this->where(), 'Key' => $key, 'SaveAs' => $destinationFile]);
    } catch (Exception $e) {
      return false;
    }
    return is_file($destinationFile);
  }

  public function exists(string $key): bool
  {
    try {
      return $this->client(false)->doesObjectExist($this->where(), $key);
    } catch (Exception $e) {
      return false;
    }
  }

  public function size(string $key): int|false
  {
    try {
      return (int) $this->client(false)->headObject(['Bucket' => $this->where(), 'Key' => $key])['ContentLength'];
    } catch (Exception $e) {
      return false;
    }
  }

  public function delete(string $key): bool
  {
    try {
      $this->client(false)->deleteObject(['Bucket' => $this->where(), 'Key' => $key]);
    } catch (Exception $e) {
      return false;
    }
    return true;
  }

  /** A signed request for a browser to upload a file under $key itself, which works for five minutes */
  public function uploadRequest(string $key, $contentType): Psr\Http\Message\RequestInterface
  {
    $client = $this->client(true);
    return $client->createPresignedRequest($client->getCommand('putObject', [
      'Bucket' => $this->where(),
      'Key' => $key,
      'ContentType' => $contentType,
      'Body' => '',
    ]), '+5 minutes');
  }

  /** The signature on an api/file/stream.php link, made with a key derived from the JWT key so it can't be used for anything else */
  public static function streamSignature($fileId, $forceDownload, $expires): string
  {
    global $CONFIGCLASS;
    $key = hash_hmac('sha256', 'adamrms-file-stream-v1', (string) $CONFIGCLASS->get('AUTH_JWTKey'), true);
    return hash_hmac('sha256', intval($fileId) . "|" . ($forceDownload ? 1 : 0) . "|" . intval($expires), $key);
  }

  /**
   * A link to api/file/stream.php, which fetches the file from the bucket itself, so the browser never sees the bucket.
   * The link carries an expiry and a signature, as a pre-signed S3 link would, and works without a session (emails, the
   * app, Cloudflare image transformation).
   */
  private function streamUrl(array $file, bool $forceDownload, string $expiry): string
  {
    global $CONFIG;
    $expires = strtotime($expiry);
    if (!$expires or $expires <= time()) $expires = strtotime('+1 minute');
    // Round the expiry up to the end of the hour, so the same file gets the same link all hour and the browser can
    // use its cached copy instead of fetching the file again on every page. A link so lasts up to an hour longer
    // than asked for, which is no longer than it may be kept in the browser's cache anyway.
    $expires = (int) (ceil($expires / self::STREAM_LINK_WINDOW) * self::STREAM_LINK_WINDOW);
    $expires = min($expires, time() + 604800); // S3 pre-signed links can't last longer than a week either
    return $CONFIG['ROOTURL'] . "/api/file/stream.php?" . http_build_query([
      "f" => $file['s3files_id'],
      "d" => $forceDownload ? 1 : 0,
      "exp" => $expires,
      "sig" => self::streamSignature($file['s3files_id'], $forceDownload, $expires),
    ]);
  }

  public function browserOrigins(): array
  {
    global $CONFIGCLASS;
    $bucket = $this->where();
    if ($bucket === "" or (!$this->isBuiltIn() and $this->delivery() === "server" and $this->uploadMethod() === "server")) return [];
    $origins = [];
    $addresses = [$this->setting("browserEndpoint")];
    if ($this->usesCloudFront()) $addresses[] = (string) $CONFIGCLASS->get('AWS_CLOUDFRONT_ENDPOINT');
    foreach ($addresses as $index => $address) {
      $address = parse_url($address);
      if (!is_array($address) or !isset($address['scheme'], $address['host'])) continue;
      $port = isset($address['port']) ? ":" . $address['port'] : "";
      $origins[] = $address['scheme'] . "://" . $address['host'] . $port;
      // Unless path-style requests are on, the bucket is reached at a subdomain of the endpoint
      if ($index === 0) $origins[] = $address['scheme'] . "://" . $bucket . "." . $address['host'] . $port;
    }
    return $origins;
  }

  public function url(array $file, bool $forceDownload, string $expiry, bool $withDisposition = true): string|false
  {
    global $CONFIGCLASS;
    if ($this->delivery() === "server") return $this->streamUrl($file, $forceDownload, $expiry);
    if ($this->usesCloudFront()) {
      // Create a CloudFront Client to sign the string
      $CloudFrontClient = new Aws\CloudFront\CloudFrontClient([
        'profile' => 'default',
        'version' => '2014-11-06',
        'region' => 'us-east-2'
      ]);

      $cloudFrontUrl = $CONFIGCLASS->get("AWS_CLOUDFRONT_ENDPOINT") . "/" . self::key($file);
      if ($withDisposition) {
        $cloudFrontUrl .= "?response-content-disposition=" . rawurlencode(
          ($forceDownload ? 'attachment' : 'inline') . '; filename=' . utf8_encode(preg_replace('/[^A-Za-z0-9 _\-]/', '_', $file['s3files_name']) . '.' . $file['s3files_extension'])
        );
      }

      return $CloudFrontClient->getSignedUrl([
        'url' => $cloudFrontUrl,
        'expires' => strtotime($expiry),
        'private_key' => str_replace(["BEGIN\nRSA\nPRIVATE\nKEY", "END\nRSA\nPRIVATE\nKEY"], ["BEGIN RSA PRIVATE KEY", "END RSA PRIVATE KEY"], str_replace(" ", "\n", $CONFIGCLASS->get('AWS_CLOUDFRONT_PRIVATEKEY'))),
        'key_pair_id' => $CONFIGCLASS->get('AWS_CLOUDFRONT_KEYPAIRID')
      ]);
    } else {
      //Download direct from S3
      $s3Client = $this->client(true);
      $parameters = [
        'Bucket' => $this->where(),
        'Key' => self::key($file),
      ];
      if ($withDisposition) {
        $parameters['ResponseContentDisposition'] = ($forceDownload ? 'attachment' : 'inline') . '; filename="' . preg_replace('/[^A-Za-z0-9 _\-]/', '_', $file['s3files_name']) . '.' . $file['s3files_extension'] . '"';
      }

      $cmd = $s3Client->getCommand('GetObject', $parameters);
      $request = $s3Client->createPresignedRequest($cmd, $expiry);
      return (string)$request->getUri();
    }
  }
}
