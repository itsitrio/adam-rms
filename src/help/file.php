<?php
/**
 * A picture for the in-app help: ?path=static/img/... (the website's /img/... addresses) or ?path=docs/... (next to
 * a page). Only pictures inside website/static and website/docs are served. See common/libs/Help/Help.php.
 */
require_once __DIR__ . '/../common/head.php';

// Like the help itself, only for people who are logged in (head.php, not headSecure.php, so pictures aren't counted as page views)
if (!$AUTH->login) {
    http_response_code(403);
    die("Log in to see this picture");
}

$file = isset($_GET['path']) && is_string($_GET['path']) ? Help::filePath($_GET['path']) : null;
if ($file === null) {
    http_response_code(404);
    die("Not found");
}

header("Content-Type: " . Help::fileType($file));
header("Content-Length: " . filesize($file));
header("Cache-Control: private, max-age=86400");
header("X-Content-Type-Options: nosniff");
// An SVG opened on its own could otherwise run scripts
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox");
readfile($file);
