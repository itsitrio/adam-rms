<?php
/**
 * The in-app help: the documentation's Markdown pages (website/docs, the same files the website is built from),
 * shown inside the app at help/?page=<page id>.
 *
 * A page's id is its path under website/docs without the extension, such as "user-guide/assets/maintenance".
 * Only the sections in Help::SECTIONS are shown. The "hosting" section is for server administrators: it is shown to
 * users with any server permission. These front matter keys, which the website ignores, are read too:
 *
 *   help_for: [maintenance/index.php, maintenance/job.php]   # the app pages this page explains, for their "?" link
 *   help_server_permission: CONFIG:SET                       # only shown to users with this server permission
 *   help_instance_permission: MAINTENANCE_JOBS:VIEW           # only shown to users with this permission in their business
 *   help_hide: true                                          # left out of the app (kept on the website)
 *
 * Pictures are served by help/file.php from website/static (for "/img/..." addresses) or next to the page.
 */

use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\Extension\Table\Table;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use Symfony\Component\Yaml\Yaml;

class Help
{
    // The sections shown in the app, in order. "admin" sections are only for users with a server permission.
    public const SECTIONS = [
        "user-guide" => ["name" => "User guide", "icon" => "fas fa-book", "admin" => false],
        "hosting" => ["name" => "Server administration", "icon" => "fas fa-server", "admin" => true],
    ];
    // The page shown when none is asked for, or when an app page has no help of its own
    public const HOME = "user-guide/intro";
    // The repository the pages' own links name, rewritten to the one this copy was built from (see website/repository.ts)
    private const DEFAULT_REPOSITORY_URL = "https://github.com/itsitrio/adam-rms";
    // Server permissions that don't make someone a server administrator: a development server gives USE-DEV to everyone
    private const NOT_ADMIN_PERMISSIONS = ["USE-DEV"];
    private const FILE_TYPES = ["png" => "image/png", "jpg" => "image/jpeg", "jpeg" => "image/jpeg", "gif" => "image/gif", "webp" => "image/webp", "svg" => "image/svg+xml"];

    private static ?array $pages = null;
    // What render() couldn't resolve on the last page it rendered: links to pages that don't exist and missing pictures
    public static array $problems = [];

    /** The website folder, which holds docs/ and static/ */
    public static function root(): string
    {
        return dirname(__DIR__, 4) . "/website";
    }

    /** Every help page, by id, in the order the menu shows them (see tree()) */
    public static function pages(): array
    {
        if (self::$pages !== null) return self::$pages;
        $pages = [];
        foreach (array_keys(self::SECTIONS) as $section) {
            $folder = self::root() . "/docs/" . $section;
            if (!is_dir($folder)) continue;
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!preg_match('/\.mdx?$/', $file->getFilename()) or str_starts_with($file->getFilename(), "_")) continue;
                $page = self::readPage($file->getPathname(), $section);
                if ($page !== null) $pages[$page['id']] = $page;
            }
        }
        uasort($pages, fn($a, $b) => self::compareKeys(self::sortKey($a), self::sortKey($b)));
        return self::$pages = $pages;
    }

    /** A page's details from its file: its id, title, place in the menu and who may see it */
    private static function readPage(string $path, string $section): ?array
    {
        [$frontMatter, $body] = self::splitFrontMatter(file_get_contents($path));
        if (!empty($frontMatter['help_hide']) or !empty($frontMatter['draft'])) return null;
        $relative = substr($path, strlen(self::root() . "/docs/")); // user-guide/assets/maintenance.md
        $folder = dirname($relative);
        $name = self::stripNumberPrefix(preg_replace('/\.mdx?$/', '', basename($relative)));
        if (isset($frontMatter['id']) and is_string($frontMatter['id'])) $name = $frontMatter['id'];
        $folders = array_map([self::class, 'stripNumberPrefix'], explode("/", $folder));
        $title = is_string($frontMatter['title'] ?? null) ? $frontMatter['title'] : (self::firstHeading($body) ?? ucfirst(str_replace("-", " ", $name)));
        $helpFor = [];
        foreach ((array) ($frontMatter['help_for'] ?? []) as $appPage) {
            if (is_string($appPage)) $helpFor[] = self::normaliseAppPath($appPage);
        }
        return [
            "id" => implode("/", $folders) . "/" . $name,
            "file" => $relative,
            "section" => $section,
            "folderPaths" => array_slice(explode("/", $folder), 1),
            "title" => $title,
            "label" => is_string($frontMatter['sidebar_label'] ?? null) ? $frontMatter['sidebar_label'] : $title,
            "position" => is_numeric($frontMatter['sidebar_position'] ?? null) ? (float) $frontMatter['sidebar_position'] : null,
            "helpFor" => $helpFor,
            "serverPermission" => is_string($frontMatter['help_server_permission'] ?? null) ? $frontMatter['help_server_permission'] : null,
            "instancePermission" => is_string($frontMatter['help_instance_permission'] ?? null) ? $frontMatter['help_instance_permission'] : null,
        ];
    }

    /** Docusaurus drops number prefixes such as "01-" from ids */
    private static function stripNumberPrefix(string $name): string
    {
        return preg_replace('/^\d+[-_.](?=.)/', '', $name);
    }

    /** [front matter, the rest of the file] */
    private static function splitFrontMatter(string $text): array
    {
        $text = str_replace("\r\n", "\n", $text);
        if (preg_match('/^---\n(.*?)\n---\n?(.*)$/s', $text, $match)) {
            try {
                $frontMatter = Yaml::parse($match[1]);
            } catch (\Throwable $e) {
                $frontMatter = [];
            }
            return [is_array($frontMatter) ? $frontMatter : [], $match[2]];
        }
        return [[], $text];
    }

    private static function firstHeading(string $body): ?string
    {
        $inCode = false;
        foreach (explode("\n", $body) as $line) {
            if (preg_match('/^\s*(```|~~~)/', $line)) $inCode = !$inCode;
            if (!$inCode and preg_match('/^#\s+(.+?)\s*(\{#[^}]*\})?\s*$/', $line, $match)) return $match[1];
        }
        return null;
    }

    /** A category's label and position, from the _category_.yml (or .json) in its folder */
    private static function category(string $folder): array
    {
        static $categories = [];
        if (isset($categories[$folder])) return $categories[$folder];
        $details = [];
        foreach (["_category_.yml", "_category_.yaml", "_category_.json"] as $file) {
            $path = self::root() . "/docs/" . $folder . "/" . $file;
            if (!file_exists($path)) continue;
            try {
                $details = str_ends_with($file, ".json") ? json_decode(file_get_contents($path), true) : Yaml::parseFile($path);
            } catch (\Throwable $e) {
                $details = [];
            }
            break;
        }
        $details = is_array($details) ? $details : [];
        return $categories[$folder] = [
            "label" => is_string($details['label'] ?? null) ? $details['label'] : ucfirst(str_replace("-", " ", self::stripNumberPrefix(basename($folder)))),
            "position" => is_numeric($details['position'] ?? null) ? (float) $details['position'] : null,
        ];
    }

    /**
     * Where a page sorts: by section, then through each category it's in, then by its own position.
     * As on the website, positioned items come first and the rest follow in file name order.
     */
    private static function sortKey(array $page): array
    {
        $key = [array_search($page['section'], array_keys(self::SECTIONS))];
        $folder = $page['section'];
        foreach ($page['folderPaths'] as $name) {
            $folder .= "/" . $name;
            $category = self::category($folder);
            $key[] = $category['position'] ?? INF;
            $key[] = $name;
        }
        // A page beside a category sorts against the category by position: put it at this depth with its own
        $key[] = $page['position'] ?? INF;
        $key[] = basename($page['file']);
        return $key;
    }

    /** Compares two sortKey()s item by item. PHP's own <=> would put the shorter one first, whatever is in it. */
    private static function compareKeys(array $a, array $b): int
    {
        for ($i = 0; $i < min(count($a), count($b)); $i++) {
            $order = is_string($a[$i]) && is_string($b[$i]) ? strnatcasecmp($a[$i], $b[$i]) : ($a[$i] <=> $b[$i]);
            if ($order !== 0) return $order;
        }
        return count($a) <=> count($b);
    }

    /** Whether this user has a server permission that makes them a server administrator */
    public static function isServerAdmin($auth): bool
    {
        global $serverActions;
        if (!$auth or !$auth->login) return false;
        foreach (array_keys($serverActions ?? []) as $permission) {
            if (!in_array($permission, self::NOT_ADMIN_PERMISSIONS) and $auth->serverPermissionCheck($permission)) return true;
        }
        return false;
    }

    /** Whether this user may read a page */
    public static function canSee(array $page, $auth): bool
    {
        if (!$auth or !$auth->login) return false;
        if (self::SECTIONS[$page['section']]['admin'] and !self::isServerAdmin($auth)) return false;
        if ($page['serverPermission'] !== null and !$auth->serverPermissionCheck($page['serverPermission'])) return false;
        if ($page['instancePermission'] !== null and !$auth->instancePermissionCheck($page['instancePermission'])) return false;
        return true;
    }

    /** A page this user may read, or null */
    public static function find(string $id, $auth): ?array
    {
        $page = self::pages()[$id] ?? null;
        return $page !== null && self::canSee($page, $auth) ? $page : null;
    }

    /**
     * The menu: for each section the user may see, its pages and categories, nested. Each item is
     * ["type" => "page", "page" => page] or ["type" => "category", "label", "children" => items]
     */
    public static function tree($auth): array
    {
        $sections = [];
        foreach (self::pages() as $page) {
            if (!self::canSee($page, $auth)) continue;
            if (!isset($sections[$page['section']])) $sections[$page['section']] = self::SECTIONS[$page['section']] + ["id" => $page['section'], "children" => []];
            $children = &$sections[$page['section']]['children'];
            $folder = $page['section'];
            foreach ($page['folderPaths'] as $name) {
                $folder .= "/" . $name;
                if (!isset($children[$folder])) $children[$folder] = ["type" => "category", "label" => self::category($folder)['label'], "folder" => $folder, "children" => []];
                $children = &$children[$folder]['children'];
            }
            $children[$page['id']] = ["type" => "page", "page" => $page];
            unset($children);
        }
        return array_values($sections);
    }

    /** "maintenance/" and "/maintenance/index.php" both become "maintenance/index.php" */
    public static function normaliseAppPath(string $path): string
    {
        $path = trim(strtok($path, "?#") ?: "", "/");
        if ($path === "" or !str_ends_with($path, ".php")) $path = ltrim($path . "/index.php", "/");
        return $path;
    }

    /** The app page being shown, as a path inside src/ (such as "maintenance/job.php") */
    public static function currentAppPath(): string
    {
        $script = realpath($_SERVER['SCRIPT_FILENAME'] ?? "");
        $src = realpath(__DIR__ . "/../../..");
        if ($script === false or $src === false or !str_starts_with($script, $src . DIRECTORY_SEPARATOR)) return "";
        return str_replace(DIRECTORY_SEPARATOR, "/", substr($script, strlen($src) + 1));
    }

    /** The first page (in menu order) this user may read that says it explains an app page, or null */
    public static function forAppPath(string $appPath, $auth): ?array
    {
        $appPath = self::normaliseAppPath($appPath);
        foreach (self::pages() as $page) {
            if (in_array($appPath, $page['helpFor']) and self::canSee($page, $auth)) return $page;
        }
        return null;
    }

    /** The address of a help page, or of the help for an app page */
    public static function url(string $id, ?string $anchor = null): string
    {
        global $CONFIG;
        return $CONFIG['ROOTURL'] . "/help/?page=" . implode("/", array_map("rawurlencode", explode("/", $id))) . ($anchor ? "#" . rawurlencode($anchor) : "");
    }

    public static function urlForAppPage(string $appPath): string
    {
        global $CONFIG;
        return $CONFIG['ROOTURL'] . "/help/?for=" . implode("/", array_map("rawurlencode", explode("/", self::normaliseAppPath($appPath))));
    }

    /** The page's Markdown, without its front matter and with the website-only MDX lines taken out */
    public static function markdown(array $page): string
    {
        [, $body] = self::splitFrontMatter(file_get_contents(self::root() . "/docs/" . $page['file']));
        $lines = [];
        $fence = null;
        foreach (explode("\n", $body) as $line) {
            if ($fence === null and preg_match('/^\s*(`{3,}|~{3,})/', $line, $match)) $fence = $match[1][0];
            elseif ($fence !== null and preg_match('/^\s*' . preg_quote($fence) . '{3,}\s*$/', $line)) $fence = null;
            elseif ($fence === null) {
                // MDX: imports, and the website's tabs, whose labels become headings in the app
                if (preg_match('/^(import|export)\s.+$/', $line)) continue;
                if (preg_match('/^\s*<\/?Tabs\b[^>]*>\s*$|^\s*<\/TabItem>\s*$/', $line)) continue;
                if (preg_match('/^\s*<TabItem\b[^>]*\blabel=["\']([^"\']*)["\'][^>]*>\s*$/', $line, $match)) $line = "\n#### " . $match[1] . "\n";
                elseif (preg_match('/^\s*<TabItem\b[^>]*>\s*$/', $line)) continue;
            }
            $lines[] = $line;
        }
        return implode("\n", $lines);
    }

    /**
     * The page as HTML, and whether it has a title of its own (a "#" heading). Links to other pages, and pictures,
     * point into the app; links to pages this user can't read, or that don't exist, become plain text.
     */
    public static function render(array $page, $auth): array
    {
        require_once __DIR__ . '/Admonition.php'; // here, not at the top, so the "?" link on every page doesn't load the Markdown library
        self::$problems = [];
        $hasTitle = false;
        $environment = new Environment([
            "html_input" => "escape",
            "allow_unsafe_links" => false,
            "max_nesting_level" => 50,
        ]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new GithubFlavoredMarkdownExtension());
        $environment->addExtension(new \Help\AdmonitionExtension());
        $environment->addEventListener(DocumentParsedEvent::class, function (DocumentParsedEvent $event) use ($page, $auth, &$hasTitle) {
            $hasTitle = self::processDocument($event->getDocument(), $page, $auth);
        });
        $html = (string) (new MarkdownConverter($environment))->convert(self::markdown($page));
        return ["html" => $html, "hasTitle" => $hasTitle];
    }

    /** Gives headings their ids, points links and pictures into the app and styles tables. Returns whether there's a "#" heading. */
    private static function processDocument(Document $document, array $page, $auth): bool
    {
        $hasTitle = false;
        $ids = [];
        $unlink = [];
        $walker = $document->walker();
        while ($event = $walker->next()) {
            $node = $event->getNode();
            if (!$event->isEntering()) continue;
            if ($node instanceof Heading) {
                if ($node->getLevel() === 1) $hasTitle = true;
                $id = self::customHeadingId($node) ?? self::slug(self::textOf($node));
                $unique = $id;
                for ($i = 1; isset($ids[$unique]); $i++) $unique = $id . "-" . $i;
                $ids[$unique] = true;
                $node->data->set("attributes/id", $unique);
            } elseif ($node instanceof Image) {
                $path = self::picturePath($node->getUrl(), $page);
                $url = self::fileUrl($node->getUrl(), $page);
                if ($url === null) self::$problems[] = "missing picture " . $node->getUrl();
                else $node->setUrl($url);
                // Its size, so the page keeps room for it before it loads and a link to a heading below it stays there
                $size = $path === null ? false : @getimagesize(self::filePath($path) ?? "");
                if ($size and $size[0] > 0 and $size[1] > 0) {
                    $node->data->set("attributes/width", (string) $size[0]);
                    $node->data->set("attributes/height", (string) $size[1]);
                }
                $node->data->append("attributes/class", "img-fluid help-image");
                $node->data->set("attributes/loading", "lazy");
            } elseif ($node instanceof Link) {
                $url = self::linkUrl($node->getUrl(), $page, $auth);
                if ($url === null) $unlink[] = $node;
                else {
                    $node->setUrl($url);
                    if (preg_match('#^https?://#i', $url) and !str_starts_with($url, self::url(""))) {
                        $node->data->set("attributes/target", "_blank");
                        $node->data->set("attributes/rel", "noopener noreferrer");
                    }
                }
            } elseif ($node instanceof Table) {
                $node->data->append("attributes/class", "table table-bordered table-sm help-table");
            }
        }
        foreach ($unlink as $link) {
            foreach ($link->children() as $child) $link->insertBefore($child);
            $link->detach();
        }
        return $hasTitle;
    }

    /** "## Calendar Sync {#calendar-export}": the id given, which is then taken out of the heading's text */
    private static function customHeadingId(Heading $heading): ?string
    {
        $last = $heading->lastChild();
        if (!$last instanceof Text or !preg_match('/^(.*?)\s*\{#([A-Za-z0-9_-]+)\}\s*$/s', $last->getLiteral(), $match)) return null;
        $last->setLiteral($match[1]);
        return $match[2];
    }

    private static function textOf(Node $node): string
    {
        $text = "";
        foreach ($node->iterator() as $child) {
            if ($child instanceof Text or $child instanceof Code) $text .= $child->getLiteral();
        }
        return $text;
    }

    /** A heading's id, made the way the website makes them, so links to "#a-heading" work in both */
    public static function slug(string $text): string
    {
        $slug = mb_strtolower(trim($text));
        $slug = preg_replace('/[^\p{L}\p{N}\p{M}\p{Pc} -]/u', '', $slug);
        return str_replace(" ", "-", $slug);
    }

    /** Joins a relative path onto a folder, resolving "." and "..". Null if it climbs out. */
    private static function join(string $folder, string $path): ?string
    {
        $parts = $folder === "" ? [] : explode("/", $folder);
        foreach (explode("/", $path) as $part) {
            if ($part === "" or $part === ".") continue;
            if ($part === "..") {
                if (count($parts) === 0) return null;
                array_pop($parts);
            } else $parts[] = $part;
        }
        return implode("/", $parts);
    }

    /** Where a link in a page goes in the app, or null to show its text without a link */
    private static function linkUrl(string $url, array $page, $auth): ?string
    {
        global $bCMS;
        if ($url === "" or str_starts_with($url, "#")) return $url;
        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $url)) {
            if (!preg_match('/^(https?|mailto):/i', $url)) return null;
            $source = isset($bCMS) ? $bCMS->getSourceUrl() : self::DEFAULT_REPOSITORY_URL;
            return str_starts_with($url, self::DEFAULT_REPOSITORY_URL) ? $source . substr($url, strlen(self::DEFAULT_REPOSITORY_URL)) : $url;
        }
        $anchor = null;
        if (str_contains($url, "#")) [$url, $anchor] = explode("#", $url, 2);
        $url = strtok($url, "?") ?: "";
        // A picture or other file, rather than a page
        if (preg_match('/\.(' . implode("|", array_keys(self::FILE_TYPES)) . ')$/i', $url)) return self::fileUrl($url, $page);
        if (str_starts_with($url, "/")) {
            // The website's own address for a page: /docs/v1/user-guide/... (or /docs/user-guide/...)
            if (!preg_match('#^/docs/(?:v1/)?(.+)$#', $url, $match)) {
                self::$problems[] = "link to a website-only page " . $url;
                return null;
            }
            $path = $match[1];
        } else {
            $path = self::join(dirname($page['file']), $url);
            if ($path === null) {
                self::$problems[] = "link outside the documentation " . $url;
                return null;
            }
        }
        $path = implode("/", array_map([self::class, 'stripNumberPrefix'], explode("/", preg_replace('/\.mdx?$/', '', rtrim($path, "/")))));
        // As on the website, a folder's address opens its index page: index.md, README.md or the page named after the folder
        foreach ([$path, $path . "/index", $path . "/README", $path . "/" . basename($path)] as $id) {
            if (!isset(self::pages()[$id])) continue;
            return self::canSee(self::pages()[$id], $auth) ? self::url($id, $anchor) : null;
        }
        // Pages that are only on the website, such as the contributor guide, are read on GitHub
        foreach (["", ".md", ".mdx"] as $extension) {
            if ($path !== "" and is_file(self::root() . "/docs/" . $path . $extension) and !isset(self::SECTIONS[explode("/", $path)[0]])) {
                $source = isset($bCMS) ? $bCMS->getSourceUrl() : self::DEFAULT_REPOSITORY_URL;
                return $source . "/blob/main/website/docs/" . $path . $extension . ($anchor ? "#" . $anchor : "");
            }
        }
        self::$problems[] = "link to a page that doesn't exist " . $url;
        return null;
    }

    /** The address help/file.php serves a picture at, or null if there's no such file */
    private static function fileUrl(string $url, array $page): ?string
    {
        global $CONFIG;
        if (preg_match('#^https?://#i', $url)) return $url;
        $path = self::picturePath($url, $page);
        if ($path === null) return null;
        return $CONFIG['ROOTURL'] . "/help/file.php?path=" . implode("/", array_map("rawurlencode", explode("/", $path)));
    }

    /** A picture's help/file.php path ("static/img/x.png" or "docs/user-guide/x.png"), or null if there's no such file */
    private static function picturePath(string $url, array $page): ?string
    {
        if (preg_match('#^https?://#i', $url)) return null;
        $url = rawurldecode(strtok($url, "?#") ?: "");
        $path = str_starts_with($url, "/") ? self::join("static", $url) : self::join("docs/" . dirname($page['file']), $url);
        if ($path === null or self::filePath($path) === null) return null;
        return $path;
    }

    /**
     * The file on disk for a help/file.php address ("static/img/x.png" or "docs/user-guide/x.png"), or null if it
     * isn't a picture inside website/static or website/docs
     */
    public static function filePath(string $path): ?string
    {
        if (!preg_match('#^(static|docs)/[A-Za-z0-9 ._()/-]+$#', $path) or preg_match('#(^|/)\.\.?(/|$)#', $path)) return null;
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!isset(self::FILE_TYPES[$extension])) return null;
        $file = realpath(self::root() . "/" . $path);
        $folder = realpath(self::root() . "/" . explode("/", $path)[0]);
        if ($file === false or $folder === false or !str_starts_with($file, $folder . DIRECTORY_SEPARATOR) or !is_file($file)) return null;
        return $file;
    }

    public static function fileType(string $file): string
    {
        return self::FILE_TYPES[strtolower(pathinfo($file, PATHINFO_EXTENSION))];
    }
}
