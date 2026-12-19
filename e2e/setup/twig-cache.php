<?php
// Test-only: renders a template with the Twig setup the app uses outside development mode, and prints, as JSON, what
// it rendered and where the compiled template is cached.
//   DEV_MODE= php twig-cache.php <template name>
ob_start(); // head.php is written for web requests; keep anything it prints out of the JSON
require __DIR__ . '/../../src/common/head.php';
ob_end_clean();
echo json_encode(["output" => $TWIG->render($argv[1], []), "cache" => $TWIG->getCache(true), "autoReload" => $TWIG->isAutoReload()]);
