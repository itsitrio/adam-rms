<?php
// Test-only: a stand-in for an S3 bucket, run with PHP's built-in server (`php -S host:port fakeS3.php`), so the
// e2e suite can check files going through AdamRMS. It speaks just enough path-style S3 for the AWS SDK: PUT, GET
// (with a byte range or If-None-Match), HEAD and DELETE of /<bucket>/<key>, uploads in parts, and a list of a bucket, ten objects at a time. Signatures aren't checked. Objects are
// kept in FAKE_S3_DIR. GET /_log returns the requests made so far, and DELETE /_log clears them.
// GET /_age makes everything stored so far two hours old.
$dir = getenv('FAKE_S3_DIR') ?: sys_get_temp_dir() . '/adamrms-e2e-fake-s3';
if (!is_dir($dir)) mkdir($dir, 0777, true);
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$method = $_SERVER['REQUEST_METHOD'];
$logFile = $dir . '/_log.json';

if ($path === '/_log') {
    if ($method === 'DELETE') file_put_contents($logFile, '[]');
    header('Content-Type: application/json');
    echo is_file($logFile) ? file_get_contents($logFile) : '[]';
    return true;
}
if ($path === '/_age') { //Makes everything stored so far two hours old
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $stored) @touch($stored->getPathname(), time() - 7200);
    return true;
}
$log = is_file($logFile) ? json_decode(file_get_contents($logFile), true) : [];
$log[] = ["method" => $method, "path" => $path, "range" => $_SERVER['HTTP_RANGE'] ?? null];
file_put_contents($logFile, json_encode($log));

function s3Error($status, $code)
{
    http_response_code($status);
    header('Content-Type: application/xml');
    echo "<?xml version=\"1.0\" encoding=\"UTF-8\"?><Error><Code>$code</Code><Message>$code</Message></Error>";
    return true;
}

if ($method === 'GET' and isset($_GET['list-type']) and preg_match('#^/([^/]+)/?$#', $path, $match)) {
    $keys = [];
    foreach (glob($dir . '/' . $match[1] . '/*.json') as $meta) {
        $key = json_decode(file_get_contents($meta), true)['key'];
        if (str_starts_with($key, $_GET['prefix'] ?? '')) $keys[$key] = substr($meta, 0, -5);
    }
    ksort($keys, SORT_STRING);
    $from = isset($_GET['continuation-token']) ? (int) base64_decode($_GET['continuation-token']) : 0;
    $most = min(10, (int) ($_GET['max-keys'] ?? 10));
    $more = count($keys) > $from + $most;
    header('Content-Type: application/xml');
    echo "<?xml version=\"1.0\" encoding=\"UTF-8\"?><ListBucketResult><Name>$match[1]</Name><IsTruncated>" . ($more ? 'true' : 'false') . '</IsTruncated>' . ($more ? '<NextContinuationToken>' . base64_encode((string) ($from + $most)) . '</NextContinuationToken>' : '');
    foreach (array_slice($keys, $from, $most, true) as $key => $file) echo '<Contents><Key>' . htmlspecialchars($key, ENT_XML1) . '</Key><LastModified>' . gmdate('Y-m-d\TH:i:s.000\Z', filemtime($file)) . '</LastModified><Size>' . filesize($file) . '</Size></Contents>';
    echo '</ListBucketResult>';
    return true;
}
if (!preg_match('#^/([^/]+)/(.+)$#', $path, $match)) return s3Error(400, 'InvalidRequest');
$file = $dir . '/' . $match[1] . '/' . hash('sha256', $match[2]);

//An upload in parts: started, sent a part, finished, and given up
if ($method === 'POST' and isset($_GET['uploads'])) {
    $upload = bin2hex(random_bytes(8));
    file_put_contents($dir . '/_upload-' . $upload, $_SERVER['CONTENT_TYPE'] ?? '');
    header('Content-Type: application/xml');
    echo "<?xml version=\"1.0\" encoding=\"UTF-8\"?><InitiateMultipartUploadResult><Bucket>$match[1]</Bucket><Key>" . htmlspecialchars($match[2]) . "</Key><UploadId>$upload</UploadId></InitiateMultipartUploadResult>";
    return true;
}
if (isset($_GET['uploadId'])) {
    $upload = $dir . '/_upload-' . preg_replace('/[^0-9a-f]/', '', $_GET['uploadId']);
    if (!is_file($upload)) return s3Error(404, 'NoSuchUpload');
    if ($method === 'PUT') {
        $body = file_get_contents('php://input');
        file_put_contents($upload . '-' . intval($_GET['partNumber']), $body);
        header('ETag: "' . md5($body) . '"');
        return true;
    }
    $parts = glob($upload . '-*');
    natsort($parts);
    if ($method === 'POST') {
        if (!is_dir(dirname($file))) mkdir(dirname($file), 0777, true);
        file_put_contents($file, implode('', array_map('file_get_contents', $parts)));
        file_put_contents($file . '.json', json_encode(["key" => $match[2], "type" => file_get_contents($upload)]));
        header('Content-Type: application/xml');
        echo "<?xml version=\"1.0\" encoding=\"UTF-8\"?><CompleteMultipartUploadResult><Key>" . htmlspecialchars($match[2]) . "</Key><ETag>\"" . md5_file($file) . "-" . count($parts) . "\"</ETag></CompleteMultipartUploadResult>";
    } else http_response_code(204);
    array_map('unlink', [...$parts, $upload]);
    return true;
}

if ($method === 'PUT') {
    if (!is_dir(dirname($file))) mkdir(dirname($file), 0777, true);
    $body = file_get_contents('php://input');
    file_put_contents($file, $body);
    file_put_contents($file . '.json', json_encode(["key" => $match[2], "type" => $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? null]));
    header('ETag: "' . md5($body) . '"');
    return true;
}
if ($method === 'DELETE') {
    @unlink($file);
    @unlink($file . '.json');
    http_response_code(204);
    return true;
}
if ($method !== 'GET' and $method !== 'HEAD') return s3Error(405, 'MethodNotAllowed');
if (!is_file($file)) return s3Error(404, 'NoSuchKey');

$body = file_get_contents($file);
$meta = json_decode(file_get_contents($file . '.json'), true);
$etag = '"' . md5($body) . '"';
if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? null) === $etag) {
    http_response_code(304);
    header('ETag: ' . $etag);
    return true;
}
header('ETag: ' . $etag);
header('Content-Type: ' . ($meta['type'] ?: 'binary/octet-stream'));
header('Last-Modified: ' . gmdate('D, d M Y H:i:s', filemtime($file)) . ' GMT');
$size = strlen($body);
if (isset($_SERVER['HTTP_RANGE']) and preg_match('/^bytes=(\d*)-(\d*)$/', $_SERVER['HTTP_RANGE'], $range)) {
    $start = $range[1] === '' ? max(0, $size - intval($range[2])) : intval($range[1]);
    $end = ($range[1] === '' or $range[2] === '') ? $size - 1 : min(intval($range[2]), $size - 1);
    if ($start > $end or $start >= $size) return s3Error(416, 'InvalidRange');
    http_response_code(206);
    header("Content-Range: bytes $start-$end/$size");
    $body = substr($body, $start, $end - $start + 1);
}
header('Content-Length: ' . strlen($body));
if ($method === 'GET') echo $body;
return true;
