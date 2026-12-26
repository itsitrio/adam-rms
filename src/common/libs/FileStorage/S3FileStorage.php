<?php

/**
 * A location that keeps files in an S3-compatible bucket: see FileStorage. Browsers reach it straight, with signed
 * requests, or only through this server, as delivery() and uploadMethod() say.
 */
class S3FileStorage extends FileStorage
{
  /** Links to api/file/stream.php expire on the hour, so they stay the same, and cached, for up to this long */
  const STREAM_LINK_WINDOW = 3600;

  /**
   * Files larger than this are sent to the bucket in parts of this size, or larger ones if there would be too many: a
   * bucket takes no more than 5GB in one request, and a part that fails is sent again without the rest. Only tests change it
   */
  public static int $partBytes = 67108864; //64MB

  /** The config values the built-in location's settings come from. Any other location has its own in storageLocations_settings, by the same names */
  const CONFIG_KEYS = [
    "bucket" => 'AWS_S3_BUCKET', "region" => 'AWS_S3_REGION', "key" => 'AWS_S3_KEY', "secret" => 'AWS_S3_SECRET',
    "serverEndpoint" => 'AWS_S3_SERVER_ENDPOINT', "browserEndpoint" => 'AWS_S3_BROWSER_ENDPOINT', "pathStyle" => 'AWS_S3_ENDPOINT_PATHSTYLE',
  ];

  /**
   * The providers the File storage page's form knows, so that it only has to ask for what each needs. "endpoint" is where
   * the bucket is reached, with {account} or {region} for what is asked for (null: ask for the endpoint), "region" the one
   * to use when none is given (null: ask for it), and "pathStyle" whether the bucket goes in the path. A location keeps
   * the values worked out from these, so correcting one here changes new locations, and others when they're next saved.
   */
  const PRESETS = [
    "r2" => ["name" => "Cloudflare R2", "endpoint" => "https://{account}.r2.cloudflarestorage.com", "region" => "auto", "pathStyle" => "Enabled", "example" => null],
    "aws" => ["name" => "AWS S3", "endpoint" => "https://s3.{region}.amazonaws.com", "region" => null, "pathStyle" => "Disabled", "example" => "us-east-1"],
    "b2" => ["name" => "Backblaze B2", "endpoint" => "https://s3.{region}.backblazeb2.com", "region" => null, "pathStyle" => "Disabled", "example" => "us-west-004"],
    "spaces" => ["name" => "DigitalOcean Spaces", "endpoint" => "https://{region}.digitaloceanspaces.com", "region" => null, "pathStyle" => "Disabled", "example" => "nyc3"],
    "wasabi" => ["name" => "Wasabi", "endpoint" => "https://s3.{region}.wasabisys.com", "region" => null, "pathStyle" => "Disabled", "example" => "us-east-1"],
    "gcs" => ["name" => "Google Cloud Storage", "endpoint" => "https://storage.googleapis.com", "region" => "auto", "pathStyle" => "Enabled", "example" => null],
    "other" => ["name" => "MinIO or another service", "endpoint" => null, "region" => "us-east-1", "pathStyle" => "Enabled", "example" => null],
  ];

  /** Extra options for the connections made while testing, which mustn't wait long for a bucket that isn't there */
  private array $clientOptions = [];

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
    return $this->choice("storageLocations_delivery", ["server", "signed", "public"]) ?? (self::serverTransfer() ? "server" : "signed");
  }

  public function isPublic(): bool
  {
    return $this->choice("storageLocations_delivery", ["public"]) !== null;
  }

  /** The address a public location's files are at, or null if it isn't a valid one */
  private function publicUrl(): ?string
  {
    return self::publicUrlFrom((string) $this->chosen("publicUrl"));
  }

  /** The permanent link to what is kept under $key, at the address $base */
  private static function publicLink(string $base, string $key): string
  {
    return $base . "/" . implode("/", array_map('rawurlencode', explode("/", $key)));
  }

  /**
   * Files in a public location are opened at its own address, where nothing adds the headers that api/file/stream.php
   * does. So that a page or a drawing with script in it can't be made to run there, the type comes from the extension
   * rather than the uploader, and anything that isn't a picture, a PDF, sound, video or plain text is a download.
   */
  public function contentType(string $extension, ?string $wanted): ?string
  {
    if (!$this->isPublic()) return $wanted;
    $type = LocalFileStorage::mimeType($extension);
    return ($type !== "image/svg+xml" and in_array($type, LocalFileStorage::INLINE_TYPES, true)) ? $type : "application/octet-stream";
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
    $host = function ($location) {
      $address = parse_url($location->setting("serverEndpoint")) ?: [];
      return strtolower(($address['host'] ?? "") . ":" . ($address['port'] ?? (strtolower($address['scheme'] ?? "") === "http" ? 80 : 443)));
    };
    return $other instanceof S3FileStorage and $other->where() === $this->where() and $host($other) === $host($this);
  }

  public function problem(): ?string
  {
    foreach (["bucket", "key", "secret", "serverEndpoint"] as $setting) {
      if (trim($this->setting($setting)) === "") return $this->isBuiltIn() ? "The S3 bucket's details haven't been filled in" : "The details of " . $this->name() . " haven't been filled in";
    }
    if ($this->isPublic() and $this->publicUrl() === null) return $this->name() . " has no public URL";
    //storageLocationSave.php refuses this, but the configuration page can point the built-in location at any bucket
    $public = $this->isPublic() ? null : $this->publicClash();
    if ($public !== null) return "It is the same bucket as " . $public->name() . ", whose public URL opens every file in it to anyone. Use another bucket";
    return $this->archiveProblem();
  }

  public static function settingsFrom(array $input, array $saved): array|string
  {
    $value = fn($name) => trim((string) ($input[$name] ?? ""));
    $preset = self::PRESETS[$value("preset")] ?? null;
    if ($preset === null) return "Choose the provider";
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,254}$/', $value("bucket"))) return "Enter the bucket's name, which has only letters, numbers, dots, dashes and underscores";
    $region = $value("region") === "" ? (string) $preset['region'] : $value("region");
    if (!preg_match('/^[A-Za-z0-9-]{1,50}$/', $region)) return "Enter the bucket's region, such as " . ($preset['example'] ?? "us-east-1");
    $endpoint = $value("serverEndpoint");
    $account = $value("account");
    if ($account !== "" and !preg_match('/^[A-Za-z0-9]{1,64}$/', $account)) return "The account ID has only letters and numbers";
    if ($endpoint === "") {
      if ($preset['endpoint'] === null) return "Enter the endpoint, the address of the service's S3 API";
      if ($account === "" and str_contains($preset['endpoint'], "{account}")) return "Enter the account ID";
      $endpoint = self::presetEndpoint($preset, $account, $region);
    }
    foreach ([$endpoint, $value("browserEndpoint")] as $address) {
      if ($address !== "" and !self::validUrl($address)) return "Endpoints must be http:// or https:// addresses";
    }
    if (!in_array($value("pathStyle"), ["", "Enabled", "Disabled"], true)) return "Path-style requests are either enabled or disabled";
    $secret = $value("secret") === "" ? (string) ($saved['secret'] ?? "") : $value("secret");
    foreach (["access key ID" => $value("key"), "secret access key" => $secret] as $name => $credential) {
      if ($credential === "") return "Enter the " . $name;
      if (strlen($credential) > 1000 or preg_match('/[^\x21-\x7E]/', $credential)) return "The " . $name . " isn't valid";
    }
    return [
      "preset" => $value("preset"), "account" => $account, "bucket" => $value("bucket"), "region" => $region, "key" => $value("key"), "secret" => $secret,
      "serverEndpoint" => rtrim($endpoint, "/"), "browserEndpoint" => rtrim($value("browserEndpoint"), "/"),
      "pathStyle" => $value("pathStyle") === "" ? $preset['pathStyle'] : $value("pathStyle"),
    ];
  }

  private static function presetEndpoint(array $preset, string $account, string $region): string
  {
    return str_replace(["{account}", "{region}"], [$account, $region], (string) $preset['endpoint']);
  }

  public function formValues(): array
  {
    if ($this->isBuiltIn()) return []; //Its settings are on the configuration page
    $name = isset(self::PRESETS[$this->settings['preset'] ?? ""]) ? $this->settings['preset'] : "other";
    $preset = self::PRESETS[$name];
    $values = ["preset" => $name, "account" => (string) ($this->settings['account'] ?? ""), "bucket" => $this->setting("bucket"), "region" => $this->setting("region"), "key" => $this->setting("key")];
    //What the preset gives is left empty, so that it is worked out again if the account or the region is changed
    if ($values['region'] === $preset['region']) $values['region'] = "";
    $endpoint = $this->setting("serverEndpoint");
    $values['serverEndpoint'] = ($preset['endpoint'] !== null and $endpoint === self::presetEndpoint($preset, $values['account'], $this->setting("region"))) ? "" : $endpoint;
    $values['browserEndpoint'] = $this->setting("browserEndpoint") === $endpoint ? "" : $this->setting("browserEndpoint");
    $pathStyle = $this->setting("pathStyle") === "Enabled" ? "Enabled" : "Disabled";
    $values['pathStyle'] = $pathStyle === $preset['pathStyle'] ? "" : $pathStyle;
    return $values;
  }

  public function test(): array
  {
    $this->clientOptions = ['http' => ['connect_timeout' => 5, 'timeout' => 15], 'retries' => 0];
    $this->clients = [];
    $steps = parent::test();
    $this->clientOptions = [];
    $this->clients = [];
    return $steps;
  }

  protected function publicProblem(string $key, string $contents): ?string
  {
    $base = $this->publicUrl();
    if ($base === null) return "There is no public URL";
    try {
      $response = (new GuzzleHttp\Client())->get(self::publicLink($base, $key), ['connect_timeout' => 5, 'timeout' => 15, 'allow_redirects' => false, 'http_errors' => false]);
    } catch (Exception $e) {
      return "The public URL couldn't be reached";
    }
    if ($response->getStatusCode() !== 200) return "The public URL answered with status " . $response->getStatusCode();
    return (string) $response->getBody() === $contents ? null : "The public URL answered with something other than the file";
  }

  protected function look(): bool
  {
    try {
      $this->client(false)->listObjectsV2(['Bucket' => $this->where(), 'MaxKeys' => 1]);
    } catch (Exception $e) {
      return $this->failed($e);
    }
    return true;
  }

  /** Remembers what went wrong, for test(): only the bucket's code for it, as the whole message can hold the request */
  private function failed(Exception $e): false
  {
    $code = $e instanceof Aws\Exception\AwsException ? (string) $e->getAwsErrorCode() : "";
    if (preg_match('/^[A-Za-z0-9.]{1,60}$/', $code)) $this->lastError = "The bucket answered " . $code;
    elseif ($e instanceof Aws\Exception\AwsException and $e->getStatusCode()) $this->lastError = "The bucket answered with status " . $e->getStatusCode();
    else $this->lastError = "The bucket couldn't be reached";
    return false;
  }

  /**
   * Browsers and the server may need to reach the bucket at different addresses (in Docker the server often reaches
   * MinIO by its container name), so links handed to browsers are signed for the browser endpoint, and everything the
   * server does itself goes to the server endpoint.
   */
  protected function client(bool $forBrowser): Aws\S3\S3Client
  {
    //Newer SDKs add checksum headers that some S3-compatible services refuse. The built-in location keeps the SDK's defaults
    $options = $this->clientOptions + ['http' => ['connect_timeout' => 10]] + ($this->isBuiltIn() ? [] : ['request_checksum_calculation' => 'when_required', 'response_checksum_validation' => 'when_required']);
    return $this->clients[(int) $forBrowser] ??= new Aws\S3\S3Client($options + [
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

  protected function store(string $key, string $sourceFile, ?string $contentType): bool
  {
    $parameters = [
      'Bucket' => $this->where(),
      'Key' => $key,
      'SourceFile' => $sourceFile,
    ];
    $contentType = $this->contentType(pathinfo($key, PATHINFO_EXTENSION), $contentType);
    if ($contentType) $parameters['ContentType'] = $contentType;
    try {
      if (@filesize($sourceFile) > self::$partBytes) {
        (new Aws\S3\MultipartUploader($this->client(false), $sourceFile, [
          'bucket' => $this->where(), 'key' => $key, 'params' => array_intersect_key($parameters, ['ContentType' => true]),
          'part_size' => max(self::$partBytes, (int) ceil(filesize($sourceFile) / 9000)), 'concurrency' => 2,
        ]))->upload();
        return true;
      }
      $result = $this->client(false)->putObject($parameters);
    } catch (Exception $e) {
      return $this->failed($e);
    }
    return $result['@metadata']['statusCode'] === 200;
  }

  public function get(string $key, ?int $firstBytes = null): string|false
  {
    try {
      $result = $this->client(false)->getObject(['Bucket' => $this->where(), 'Key' => $key] + ($firstBytes === null ? [] : ['Range' => 'bytes=0-' . ($firstBytes - 1)]));
    } catch (Exception $e) {
      return $this->failed($e);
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

  public function open(string $key, int $from = 0, ?int $length = null): array|false
  {
    $range = ($from === 0 and $length === null) ? null : "bytes=" . $from . "-" . ($length === null ? "" : $from + $length - 1);
    try {
      $object = $this->object($key, $range);
    } catch (Exception $e) {
      return false;
    }
    $size = $range === null ? ($object['ContentLength'] ?? null) : (preg_match('#/(\d+)$#', (string) $object['ContentRange'], $match) ? (int) $match[1] : null);
    return ["size" => $size, "body" => $object['Body']];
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
      $this->client(false)->headObject(['Bucket' => $this->where(), 'Key' => $key]);
    } catch (Exception $e) {
      //A bucket that can't be reached is told apart from one without the file: see state()
      if (!$e instanceof Aws\Exception\AwsException or $e->getStatusCode() !== 404) $this->failed($e);
      return false;
    }
    return true;
  }

  public function size(string $key): int|false
  {
    try {
      return (int) $this->client(false)->headObject(['Bucket' => $this->where(), 'Key' => $key])['ContentLength'];
    } catch (Exception $e) {
      return false;
    }
  }

  public function list(string $prefix, ?string $cursor = null): ?array
  {
    try {
      $result = $this->client(false)->listObjectsV2(['Bucket' => $this->where(), 'Prefix' => $prefix . "/"] + ($cursor === null ? [] : ['ContinuationToken' => $cursor]));
    } catch (Exception $e) {
      $this->failed($e);
      return null;
    }
    $objects = array_map(fn($object) => ["key" => (string) $object['Key'], "size" => (int) ($object['Size'] ?? 0), "modified" => isset($object['LastModified']) ? $object['LastModified']->getTimestamp() : null], $result['Contents'] ?? []);
    return ["objects" => $objects, "cursor" => $result['IsTruncated'] ? $result['NextContinuationToken'] : null];
  }

  protected function remove(string $key): bool
  {
    try {
      $this->client(false)->deleteObject(['Bucket' => $this->where(), 'Key' => $key]);
    } catch (Exception $e) {
      return $this->failed($e);
    }
    return true;
  }

  /** A signed request for a browser to upload a file under $key itself, which works for five minutes */
  public function uploadRequest(string $key, $contentType): Psr\Http\Message\RequestInterface
  {
    if ($this->isReadOnly()) throw new LogicException("Nothing can be uploaded to a read-only location"); //Which forUpload never gives
    $client = $this->client(true);
    return $client->createPresignedRequest($client->getCommand('putObject', [
      'Bucket' => $this->where(),
      'Key' => $key,
      'ContentType' => $contentType,
      'Body' => '',
    ]), '+5 minutes');
  }

  /** The signature on an api/file/stream.php link, made with a key derived from the JWT key so it can't be used for anything else */
  public static function streamSignature($fileId, $forceDownload, $expires, ?string $thumbnail = null): string
  {
    global $CONFIGCLASS;
    $key = hash_hmac('sha256', 'adamrms-file-stream-v1', (string) $CONFIGCLASS->get('AUTH_JWTKey'), true);
    return hash_hmac('sha256', intval($fileId) . "|" . ($forceDownload ? 1 : 0) . "|" . intval($expires) . ($thumbnail === null ? "" : "|" . $thumbnail), $key);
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
      "sig" => self::streamSignature($file['s3files_id'], $forceDownload, $expires, $file['thumbnail'] ?? null),
    ] + (isset($file['thumbnail']) ? ["t" => $file['thumbnail']] : []));
  }

  public function browserOrigins(): array
  {
    global $CONFIGCLASS;
    $bucket = $this->where();
    if ($bucket === "") return [];
    $origins = [];
    if ($this->isPublic() and $this->publicUrl() !== null) {
      $address = parse_url($this->publicUrl());
      $origins[] = $address['scheme'] . "://" . $address['host'] . (isset($address['port']) ? ":" . $address['port'] : "");
    }
    //The bucket itself, unless browsers never reach it. The built-in location's is left out only when both were chosen for it, not by FILES_TRANSFER_MODE
    $chosen = (!$this->isBuiltIn() or ($this->chosen("delivery") !== null and $this->chosen("upload") !== null));
    if ($chosen and $this->delivery() !== "signed" and $this->uploadMethod() === "server") return $origins;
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
    if ($this->delivery() === "public") {
      //A plain link can't ask for a download. And should a file be here that mustn't be, it isn't given one
      $publicUrl = ($forceDownload or !$this->mayHold($file['s3files_meta_type'] ?? null)) ? null : $this->publicUrl();
      return $publicUrl === null ? $this->streamUrl($file, $forceDownload, $expiry) : self::publicLink($publicUrl, self::key($file));
    }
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
