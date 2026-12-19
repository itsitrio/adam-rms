<?php
/**
 * The in-app help: a documentation page (?page=user-guide/assets/maintenance), or the help for an app page
 * (?for=maintenance/job.php, which the "?" link in the top bar uses). See common/libs/Help/Help.php.
 */
require_once __DIR__ . '/../common/headSecure.php';

if (isset($_GET['for']) and is_string($_GET['for'])) {
    $page = Help::forAppPath($_GET['for'], $AUTH);
    header("Location: " . Help::url($page !== null ? $page['id'] : Help::HOME));
    exit;
}

$id = isset($_GET['page']) && is_string($_GET['page']) ? trim($_GET['page'], "/") : Help::HOME;
$page = Help::find($id, $AUTH);
if ($page === null) {
    http_response_code(404);
    die($TWIG->render('404.twig', $PAGEDATA));
}

$PAGEDATA['pageConfig'] = ["TITLE" => $page['title'] . " - Help", "BREADCRUMB" => false];
$PAGEDATA['help'] = [
    "page" => $page,
    "content" => Help::render($page, $AUTH),
    "tree" => Help::tree($AUTH),
    "source" => $bCMS->getSourceUrl() . "/blob/main/website/docs/" . $page['file'],
];

echo $TWIG->render('help/index.twig', $PAGEDATA);
