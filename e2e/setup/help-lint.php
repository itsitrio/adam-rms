<?php
// Checks the in-app help's pages (src/common/libs/Help/Help.php) without a server or database, for
// static/help.spec.ts. Prints JSON: the pages it found, and for each check a list of problems.
//   links       - links to help pages that don't exist, and pictures that aren't there
//   helpFor     - help_for entries that name an app page with no file in src/
//   permissions - help_server_permission / help_instance_permission values that aren't permissions
//   rendering   - pages that failed to render
//   websiteOnly - links to pages only the website has (shown as plain text in the app): reported, not failed on
require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../../src/common/libs/Auth/serverActions.php';
require __DIR__ . '/../../src/common/libs/Auth/instanceActions.php';
require __DIR__ . '/../../src/common/libs/Help/Help.php';

$CONFIG = ['ROOTURL' => 'https://help.invalid'];
// Someone who may read every page
$AUTH = new class {
    public $login = true;
    function serverPermissionCheck($permission) { return true; }
    function instancePermissionCheck($permission) { return true; }
};

$problems = ["links" => [], "helpFor" => [], "permissions" => [], "rendering" => [], "websiteOnly" => []];
$src = realpath(__DIR__ . '/../../src');
foreach (Help::pages() as $id => $page) {
    try {
        Help::render($page, $AUTH);
        foreach (Help::$problems as $problem) {
            $problems[str_starts_with($problem, "link to a website-only page") ? "websiteOnly" : "links"][] = "$id: $problem";
        }
    } catch (\Throwable $e) {
        $problems["rendering"][] = "$id: " . $e->getMessage();
    }
    foreach ($page['helpFor'] as $appPage) {
        if (!is_file("$src/$appPage")) $problems["helpFor"][] = "$id: help_for names $appPage, which isn't a file in src/";
    }
    if ($page['serverPermission'] !== null and !isset($serverActions[$page['serverPermission']])) $problems["permissions"][] = "$id: no server permission " . $page['serverPermission'];
    if ($page['instancePermission'] !== null and !isset($instanceActions[$page['instancePermission']])) $problems["permissions"][] = "$id: no instance permission " . $page['instancePermission'];
}

echo json_encode(["pages" => array_keys(Help::pages()), "problems" => $problems]);
