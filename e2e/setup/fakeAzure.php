<?php
// Test-only: a stand-in for Azure Blob Storage, run with PHP's built-in server (`php -S host:port fakeAzure.php`): Put, Get (with a
// byte range), Delete and List Blobs and Get Blob Properties at /<account>/<container>/<blob>, where Azurite has them. Every request
// must have a right Shared Key signature, worked out here from what arrived and the published rules, not with the app's code:
// https://learn.microsoft.com/rest/api/storageservices/authorize-with-shared-key
// The account is FAKE_AZURE_ACCOUNT, with FAKE_AZURE_KEY. Its containers are those whose names start with "e2e-". Blobs are kept in
// FAKE_AZURE_DIR. GET /_log returns the requests made so far, and DELETE /_log clears them.
$dir = getenv('FAKE_AZURE_DIR') ?: sys_get_temp_dir() . '/adamrms-e2e-fake-azure';
if (!is_dir($dir)) mkdir($dir, 0777, true);
$url = parse_url($_SERVER['REQUEST_URI']);
$path = $url['path'];
$method = $_SERVER['REQUEST_METHOD'];
$logFile = $dir . '/_log.json';

if ($path === '/_log') {
    if ($method === 'DELETE') file_put_contents($logFile, '[]');
    header('Content-Type: application/json');
    echo is_file($logFile) ? file_get_contents($logFile) : '[]';
    return true;
}
$log = is_file($logFile) ? json_decode(file_get_contents($logFile), true) : [];
$log[] = ["method" => $method, "path" => $_SERVER['REQUEST_URI'], "range" => $_SERVER['HTTP_RANGE'] ?? null];
file_put_contents($logFile, json_encode($log));

$refuse = function ($status, $code) {
    http_response_code($status);
    header('x-ms-error-code: ' . $code);
    header('Content-Type: application/xml');
    if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') echo "<?xml version=\"1.0\" encoding=\"utf-8\"?><Error><Code>$code</Code><Message>$code</Message></Error>";
    return true;
};

$header = fn($name) => trim((string) ($_SERVER['HTTP_' . strtoupper(strtr($name, '-', '_'))] ?? $_SERVER[strtoupper(strtr($name, '-', '_'))] ?? ''));
$account = getenv('FAKE_AZURE_ACCOUNT');
$date = strtotime($header('x-ms-date'));
if (!$date or abs(time() - $date) > 900 or !preg_match('/^\d{4}-\d\d-\d\d$/', $header('x-ms-version'))) return $refuse(403, 'AuthenticationFailed');
$length = $header('Content-Length');
$string = "$method\n" . $header('Content-Encoding') . "\n" . $header('Content-Language') . "\n" . ($length === '0' ? '' : $length) . "\n" . $header('Content-MD5') . "\n" . $header('Content-Type') . "\n"
    . "\n" // Date, as x-ms-date is given
    . $header('If-Modified-Since') . "\n" . $header('If-Match') . "\n" . $header('If-None-Match') . "\n" . $header('If-Unmodified-Since') . "\n" . $header('Range') . "\n";
$canonical = [];
foreach ($_SERVER as $name => $value) {
    if (str_starts_with($name, 'HTTP_X_MS_')) $canonical[strtolower(strtr(substr($name, 5), '_', '-'))] = $value;
}
ksort($canonical);
foreach ($canonical as $name => $value) $string .= "$name:$value\n";
$string .= "/$account$path";
parse_str($url['query'] ?? '', $query); //None of the names has a dot or is given twice
ksort($query);
foreach ($query as $name => $value) $string .= "\n" . strtolower($name) . ":$value";
$expected = "SharedKey $account:" . base64_encode(hash_hmac('sha256', $string, base64_decode(getenv('FAKE_AZURE_KEY')), true));
if (!hash_equals($expected, $header('Authorization'))) return $refuse(403, 'AuthenticationFailed');

if (!preg_match('#^/' . $account . '/([^/]+)(?:/(.+))?$#', $path, $match)) return $refuse(400, 'InvalidUri');
if (!str_starts_with($match[1], 'e2e-')) return $refuse(404, 'ContainerNotFound');
if (!isset($match[2])) {
    if ($method !== 'GET' or $query !== ['comp' => 'list', 'maxresults' => '1', 'restype' => 'container']) return $refuse(400, 'InvalidQueryParameterValue');
    header('Content-Type: application/xml');
    echo '<?xml version="1.0" encoding="utf-8"?><EnumerationResults><Blobs /></EnumerationResults>';
    return true;
}
$file = $dir . '/' . $match[1] . '-' . hash('sha256', rawurldecode($match[2]));

if ($method === 'PUT') {
    if ($header('x-ms-blob-type') !== 'BlockBlob' or $length === '') return $refuse(400, 'MissingRequiredHeader');
    file_put_contents($file, file_get_contents('php://input'));
    http_response_code(201);
    return true;
}
if (!is_file($file)) return $refuse(404, 'BlobNotFound');
if ($method === 'DELETE') {
    unlink($file);
    http_response_code(202);
    return true;
}
if ($method !== 'GET' and $method !== 'HEAD') return $refuse(405, 'UnsupportedHttpVerb');
$body = file_get_contents($file);
$size = strlen($body);
if (preg_match('/^bytes=(\d+)-(\d*)$/', $header('Range'), $range)) {
    $end = $range[2] === '' ? $size - 1 : min((int) $range[2], $size - 1);
    if ((int) $range[1] > $end) return $refuse(416, 'InvalidRange');
    http_response_code(206);
    header("Content-Range: bytes $range[1]-$end/$size");
    $body = substr($body, (int) $range[1], $end - $range[1] + 1);
}
header('Content-Type: application/octet-stream');
header('Content-Length: ' . strlen($body));
if ($method === 'GET') echo $body;
return true;
