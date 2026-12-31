<?php
// Static checks on the app's source, run by e2e/static/code.spec.ts. Needs no database.
// Prints JSON: {"<check>": ["<problem>", ...], ...} — an empty list means the check passed.
//   php      - every PHP file in src/ and db/ passes `php -l` on the PHP running this script
//   includes - every `require`/`include` of __DIR__ . '<literal path>' points at a file that exists
//   twig     - every template in src/ compiles: syntax, and every filter, function, test and tag it uses exists
//   templates - every template named by a string literal (in render() calls and in extends/include/embed/import/from tags) exists
//   newTabs  - no <a>/<form> to an AdamRMS page ({{ CONFIG.ROOTURL }}) has target="_blank", except those in $newTabAllowed
require __DIR__ . '/../../vendor/autoload.php';

$root = realpath(__DIR__ . '/../..');
$src = "$root/src";

function files(string $dir, string $extension): array {
    $found = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === $extension) $found[] = $file->getPathname();
    }
    sort($found);
    return $found;
}
function relative(string $path): string {
    global $root;
    return substr($path, strlen($root) + 1);
}

$problems = ["php" => [], "includes" => [], "twig" => [], "templates" => [], "newTabs" => []];

// Links to AdamRMS pages open in the same tab (middle-click still gives a new one). These keep target="_blank":
// template => fragments of the href/action that may keep it, each with the reason
$newTabAllowed = [
    "project/project_index.twig" => ["/project/projectInvoice.php"], // generated document; the dialog stays open behind it
    "project/twigIncludes/quoteRevisionModals.twig" => ["/project/projectInvoice.php"], // the same, for change orders and call sheets
    "project/project_builderPrint.twig" => ["/project/builderPdf.php"], // the same, for all of them
    "purchaseOrder.twig" => ["/purchaseOrderPdf.php"], // generated document; the purchase order stays open behind it
    "project/project_files.twig" => ["/project/noteExport.php"], // print view of a note
    "reports/reports_report.twig" => ["format=print"], // print view of the report
    "cms/cms_edit.twig" => ["/cms/?p="], // previews; leaving the editor would lose unsaved work
    "server/files.twig" => ["/api/server/storedFile.php"], // a stored file, not a page: files open in a new tab everywhere
    "maintenance/barcode.twig" => ["/asset.php"], // leaving the scanner would end the scanning session
    "public/embed/jobsPublic.twig" => ["/project/crew/vacancies.php"], // shown in other sites' iframes, so must open outside the frame
];
$phpFiles = array_merge(files($src, "php"), files("$root/db", "php"));

// Many files to each `php -l`, as starting PHP takes far longer than checking a file. It names each file that passes,
// so one it says nothing about (if it stopped part way) counts as a problem too
foreach (array_chunk($phpFiles, 100) as $batch) {
    $output = [];
    exec(escapeshellarg(PHP_BINARY) . " -l " . implode(" ", array_map("escapeshellarg", $batch)) . " 2>&1", $output);
    foreach ($batch as $file) {
        if (in_array("No syntax errors detected in $file", $output, true)) continue;
        $errors = array_filter($output, fn($line) => str_contains($line, $file) && !str_starts_with($line, "Errors parsing"));
        $problems["php"][] = relative($file) . ": " . (trim(implode(" ", $errors)) ?: "not checked, as php -l stopped before it");
    }
}

foreach ($phpFiles as $file) {
    $code = file_get_contents($file);
    preg_match_all("/(?:require|include)(?:_once)?\s*\(?\s*__DIR__\s*\.\s*['\"]([^'\"]+)['\"]\s*\)?\s*;/", $code, $matches);
    foreach ($matches[1] as $path) {
        if (!file_exists(dirname($file) . $path)) $problems["includes"][] = relative($file) . " includes missing file " . $path;
    }
    preg_match_all("/TWIG->render\(\s*['\"]([^'\"]+)['\"]/", $code, $matches);
    foreach ($matches[1] as $template) {
        if (!file_exists("$src/$template")) $problems["templates"][] = relative($file) . " renders missing template " . $template;
    }
}

// The same environment head.php builds in DEV_MODE, with the same extensions
$TWIG = new \Twig\Environment(new \Twig\Loader\FilesystemLoader([$src]), ['debug' => true, 'charset' => 'utf-8']);
$TWIG->addExtension(new \Twig\Extension\DebugExtension());
$TWIG->addExtension(new \Twig\Extra\String\StringExtension());
require "$src/common/libs/twigExtensions.php";
// search.php registers these itself just before rendering search.twig
foreach (['generate_result_url', 'generate_result_tag'] as $name) $TWIG->addFunction(new \Twig\TwigFunction($name, fn() => null));

foreach (files($src, "twig") as $file) {
    $name = substr($file, strlen($src) + 1);
    try {
        $TWIG->compileSource($TWIG->getLoader()->getSourceContext($name));
    } catch (\Twig\Error\Error $e) {
        $problems["twig"][] = "$name: " . $e->getMessage();
    }
    preg_match_all("/\{%-?\s*(?:extends|include|embed|import|from)\s+['\"]([^'\"]+)['\"]/", file_get_contents($file), $matches);
    foreach ($matches[1] as $template) {
        if (!file_exists("$src/$template")) $problems["templates"][] = "$name uses missing template $template";
    }
    // <a> and <form> tags (Twig expressions inside them may contain ">") whose href/action is an AdamRMS page
    preg_match_all("/<(?:a|form)\b(?:\{\{.*?\}\}|\{%.*?%\}|[^>{]|\{(?![{%]))*>/s", file_get_contents($file), $matches);
    foreach ($matches[0] as $tag) {
        if (!preg_match("/\btarget\s*=\s*['\"]_blank['\"]/", $tag)) continue;
        if (!preg_match("/\b(?:href|action)\s*=\s*\"((?:\{\{.*?\}\}|[^\"])*)\"/s", $tag, $url) || !str_contains($url[1], "CONFIG.ROOTURL")) continue;
        $allowed = false;
        foreach ($newTabAllowed[$name] ?? [] as $fragment) $allowed = $allowed || str_contains($url[1], $fragment);
        if (!$allowed) $problems["newTabs"][] = "$name opens " . $url[1] . " in a new tab";
    }
}

echo json_encode($problems);
