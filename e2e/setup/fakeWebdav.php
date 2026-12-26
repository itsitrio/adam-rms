<?php
// Test-only: a stand-in for a WebDAV server, run with PHP's built-in server (`php -S host:port fakeWebdav.php`): PUT, GET (with a
// byte range), HEAD, DELETE, MKCOL and PROPFIND, for the user FAKE_WEBDAV_USER with FAKE_WEBDAV_PASSWORD. As a real one does, it
// refuses a file whose folder isn't there. Folders under /no-ranges ignore the Range header, as some servers do. Files are kept in
// FAKE_WEBDAV_DIR. GET /_log returns the requests made so far, and DELETE /_log clears them.
// GET /_age makes everything stored so far two hours old.
$dir = getenv('FAKE_WEBDAV_DIR') ?: sys_get_temp_dir() . '/adamrms-e2e-fake-webdav';
if (!is_dir($dir)) mkdir($dir, 0777, true);
$raw = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$path = rtrim(rawurldecode($raw), '/');
$method = $_SERVER['REQUEST_METHOD'];
$logFile = $dir . '/_log.json';
$answer = function ($status) {
    http_response_code($status);
    return true;
};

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
$log[] = ["method" => $method, "path" => $raw, "range" => $_SERVER['HTTP_RANGE'] ?? null];
file_put_contents($logFile, json_encode($log));

if (($_SERVER['PHP_AUTH_USER'] ?? null) !== getenv('FAKE_WEBDAV_USER') or ($_SERVER['PHP_AUTH_PW'] ?? null) !== getenv('FAKE_WEBDAV_PASSWORD')) {
    header('WWW-Authenticate: Basic realm="e2e"');
    return $answer(401);
}
if ($path === '' or str_contains($path, '..')) return $answer(403);
$file = $dir . '/files' . $path;
if (!is_dir($dir . '/files')) mkdir($dir . '/files');

if ($method === 'MKCOL') {
    if (file_exists($file)) return $answer(405);
    return $answer(is_dir(dirname($file)) && mkdir($file) ? 201 : 409);
}
if ($method === 'PROPFIND') {
    if (!file_exists($file)) return $answer(404);
    header('Content-Type: application/xml; charset=utf-8');
    http_response_code(207);
    echo '<?xml version="1.0"?><d:multistatus xmlns:d="DAV:">';
    $about = function ($file, $address) {
        $folder = is_dir($file);
        echo '<d:response><d:href>' . $address . ($folder ? '/' : '') . '</d:href><d:propstat><d:prop><d:resourcetype>' . ($folder ? '<d:collection/>' : '') . '</d:resourcetype><d:getlastmodified>' . gmdate('D, d M Y H:i:s', filemtime($file)) . ' GMT</d:getlastmodified>'
            . ($folder ? '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat><d:propstat><d:prop><d:getcontentlength/></d:prop><d:status>HTTP/1.1 404 Not Found</d:status></d:propstat>' : '<d:getcontentlength>' . filesize($file) . '</d:getcontentlength></d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>') . '</d:response>';
    };
    $about($file, rtrim($raw, '/'));
    if (($_SERVER['HTTP_DEPTH'] ?? '') === '1' and is_dir($file)) foreach (array_diff(scandir($file), ['.', '..']) as $name) $about($file . '/' . $name, rtrim($raw, '/') . '/' . rawurlencode($name));
    echo '</d:multistatus>';
    return true;
}
if ($method === 'PUT') {
    if (!is_dir(dirname($file))) return $answer(409);
    $existed = is_file($file);
    file_put_contents($file, file_get_contents('php://input'));
    return $answer($existed ? 204 : 201);
}
if (!is_file($file)) return $answer(404);
if ($method === 'DELETE') return $answer(unlink($file) ? 204 : 500);
if ($method !== 'GET' and $method !== 'HEAD') return $answer(405);

$body = file_get_contents($file);
$size = strlen($body);
if (!str_starts_with($path, '/no-ranges/') and preg_match('/^bytes=(\d+)-(\d*)$/', $_SERVER['HTTP_RANGE'] ?? '', $range)) {
    $end = $range[2] === '' ? $size - 1 : min((int) $range[2], $size - 1);
    if ((int) $range[1] > $end) return $answer(416);
    http_response_code(206);
    header("Content-Range: bytes $range[1]-$end/$size");
    $body = substr($body, (int) $range[1], $end - $range[1] + 1);
}
header('Content-Type: application/octet-stream');
header('Content-Length: ' . strlen($body));
if ($method === 'GET') echo $body;
return true;
