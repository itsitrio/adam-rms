<?php
// Test-only: a stand-in for Google's side of "Login with Google", run with PHP's built-in server
// (`php -S host:port fakeOAuth.php`). login/oauth/google.php sends Hybridauth here in DEV_MODE when
// E2E_FAKE_OAUTH_URL is set. POST /_profile with a JSON body sets the profile the next logins get.
$dir = getenv('FAKE_OAUTH_DIR') ?: sys_get_temp_dir() . '/adamrms-e2e-fake-oauth';
if (!is_dir($dir)) mkdir($dir, 0777, true);
$profileFile = $dir . '/profile.json';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
header('Content-Type: application/json');

if ($path === '/_profile') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') file_put_contents($profileFile, file_get_contents('php://input'));
    echo is_file($profileFile) ? file_get_contents($profileFile) : '{}';
} elseif ($path === '/authorize') {
    // Signs in straight away, as Google does for a user who has already agreed
    $separator = str_contains($_GET['redirect_uri'], '?') ? '&' : '?';
    header('Location: ' . $_GET['redirect_uri'] . $separator . http_build_query(["code" => "e2e-code", "state" => $_GET['state'] ?? '']));
} elseif ($path === '/token') {
    echo json_encode(["access_token" => "e2e-access-token", "token_type" => "Bearer", "expires_in" => 3600]);
} elseif ($path === '/oauth2/v3/userinfo') {
    echo is_file($profileFile) ? file_get_contents($profileFile) : '{}';
} else {
    http_response_code(404);
    echo '{}';
}
