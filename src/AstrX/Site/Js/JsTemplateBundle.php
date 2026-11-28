<?php
declare(strict_types=1);

namespace AstrX\Site\Js;

use AstrX\Config\Config;
use AstrX\Support\Paths;
use AstrX\Support\ResourceRoots;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use function AstrX\Support\atomicWrite;

/**
 * The template bundle the JS browser renders pages with (/<locale>/js/
 * templates.js and templates.json): the templates of the pages a guest may
 * see, the layouts the runtime renders itself, and the shared partials —
 * never an admin surface or a noindex page's template.
 */
final class JsTemplateBundle
{
    public function __construct(
        private readonly JsPageCatalog $pages,
        private readonly PDO           $pdo,
        private readonly Config        $config,
        private readonly Paths         $paths,
        private readonly ResourceRoots $roots,
    ) {}

    /**
     * The bundle: every template the guest may get, by name, with a
     * fingerprint of the set. Cached under the template cache directory until
     * the fingerprint changes.
     *
     * @return array<string,mixed>
     */
    public function build(): array
    {
        $cacheRoot = $this->paths->templateCache . 'js';
        $cacheFile = $cacheRoot . DIRECTORY_SEPARATOR . 'templates.json';

        $sources = self::templateSources($this->templateRoots(), $this->bundledTemplateNames());
        // The fingerprint covers the ALLOWED set only, so it also changes when a
        // module is toggled or a page row is added/removed — not just when a file
        // is edited. A stale cache from before a module was disabled would
        // otherwise keep serving that module's templates.
        $fingerprint = sha1(self::json(array_map(
            static fn(array $s): array => [$s['name'], $s['mtime'], $s['size']],
            $sources
        )));

        // No template cache directory: build every time rather than write
        // a relative 'js/templates.json' wherever the working directory is.
        $cacheable = $this->paths->templateCache !== '';
        if ($cacheable && is_file($cacheFile)) {
            $cachedRaw = file_get_contents($cacheFile);
            if (is_string($cachedRaw) && $cachedRaw !== '') {
                $cached = json_decode($cachedRaw, true);
                if (is_array($cached) && ($cached['fingerprint'] ?? '') === $fingerprint) {
                    /** @var array<string,mixed> $cached */
                    return $cached;
                }
            }
        }

        $templates = [];
        foreach ($sources as $source) {
            $body = file_get_contents((string) $source['path']);
            if (is_string($body)) {
                $templates[(string) $source['name']] = $body;
            }
        }

        $payload = [
            'ok'          => true,
            'version'     => 2,
            'fingerprint' => $fingerprint,
            'generatedAt' => gmdate('c'),
            'templates'   => $templates,
        ];

        // atomicWrite(), not file_put_contents(+LOCK_EX): the reader a few lines
        // above is a bare file_get_contents() that takes no shared lock, so
        // LOCK_EX never protected it. Two requests that both miss this cache
        // (first hit after a deploy, or after a module toggle changes the
        // fingerprint) write it concurrently; a reader landing mid-write gets
        // truncated JSON, json_decode() returns null, and the bundle is rebuilt
        // from disk on every request until someone finishes a clean write.
        // atomicWrite() also creates the directory.
        if ($cacheable) {
            atomicWrite($cacheFile, self::json($payload));
        }

        return $payload;
    }

    /**
     * The template names the guest bundle may contain.
     *
     * They come from the page rows this caller may see, not from a list of
     * directories to skip, so a template is never bundled just because of where
     * the file happens to sit. A name gets in by one of three routes:
     *
     *   1. A visible page's include path, computed the way
     *      DefaultTemplateContext::buildIncludePath() does ('login' under the
     *      'user' root is 'user/login'). A page added under the admin root is
     *      left out automatically.
     *
     *   2. The layouts the runtime renders itself: ContentManager's
     *      default_template (the shell) and js_fragment.
     *
     *   3. partials/: shared chrome (nav, footer, comments, captcha). The slots
     *      that use them pick the name at runtime, so they can't be derived from
     *      page rows, and none of them is an admin surface.
     *
     * noindex pages are excluded as well. That matters for bot_trap.html: with
     * the trap's markup in a public bundle, a crawler could learn to avoid the
     * trap without ever visiting it.
     *
     * @return array<string,true>
     */
    private function bundledTemplateNames(): array
    {
        $disabledIds = $this->pages->disabledPageIds();

        $pageIds   = [];
        $fileNames = [];
        $names     = [];
        foreach ($this->pages->visibleRows() as $row) {
            $id = is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0;
            $fileName = is_scalar($row['file_name'] ?? null) ? (string) $row['file_name'] : '';
            if ($id <= 0 || $fileName === '' || isset($disabledIds[$id])) {
                continue;
            }
            // COALESCE'd to 1 by the resolved_page view when a page has no
            // page_robots row, so a page is only dropped when the operator
            // actually said noindex.
            $indexable = $row['index'] ?? 1;
            if (!is_numeric($indexable) || (int) $indexable !== 1) {
                continue;
            }
            $pageIds[]      = $id;
            $fileNames[$id] = $fileName;

            $layout = is_scalar($row['template_file_name'] ?? null) ? (string) $row['template_file_name'] : '';
            if ($layout !== '') {
                $names[$layout] = true;
            }
        }

        foreach ($this->includePaths($pageIds, $fileNames) as $include) {
            $names[$include] = true;
        }

        $names[$this->config->getConfigString('ContentManager', 'default_template', 'default')] = true;
        $names['js_fragment'] = true;

        foreach ($this->templateRoots() as $root) {
            foreach (glob($root . 'partials' . DIRECTORY_SEPARATOR . '*.html') ?: [] as $partial) {
                $names['partials/' . basename($partial, '.html')] = true;
            }
        }

        return $names;
    }

    /**
     * Template include path per page id: the page's closure ancestors ordered by
     * id, minus its own file_name, then its own file_name last.
     *
     * Mirrors DefaultTemplateContext::buildIncludePath() exactly — that is the
     * path the server renders for the page, so it is the path the bundle must
     * carry. One query for all pages rather than one per page: this runs on
     * every /js/templates.js request to compute the fingerprint.
     *
     * @param list<int>        $pageIds
     * @param array<int,string> $fileNames page id => own file_name
     * @return list<string>
     */
    private function includePaths(array $pageIds, array $fileNames): array
    {
        if ($pageIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($pageIds), '?'));
        try {
            $stmt = $this->pdo->prepare(
                "SELECT c.descendant AS page_id, a.file_name AS ancestor_file_name
                   FROM `page_closure` c
                   JOIN `page` a ON a.id = c.ancestor
                  WHERE c.descendant IN ({$placeholders})
                  ORDER BY c.descendant ASC, a.id ASC"
            );
            $stmt->execute(array_values($pageIds));
            /** @var list<array<string,mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException) {
            // A bundle with no page templates still boots the shell (layouts and
            // partials are added by the caller); an exception here would 500 the
            // whole /js namespace instead.
            return [];
        }

        return self::assembleIncludePaths($rows, $pageIds, $fileNames);
    }

    /**
     * Pure assembly half of includePaths(), split out so a test can assert it
     * agrees with DefaultTemplateContext::buildIncludePath() without a database.
     * If the two ever disagree the bundle ships a template under a name the
     * server never renders (and omits the one it does).
     *
     * @param list<array<string,mixed>> $rows       closure rows, ordered by descendant then ancestor id
     * @param list<int>                 $pageIds
     * @param array<int,string>         $fileNames  page id => own file_name
     * @return list<string>
     */
    private static function assembleIncludePaths(array $rows, array $pageIds, array $fileNames): array
    {
        /** @var array<int,list<string>> $parts */
        $parts = [];
        foreach ($rows as $row) {
            $id = is_numeric($row['page_id'] ?? null) ? (int) $row['page_id'] : 0;
            $fn = is_scalar($row['ancestor_file_name'] ?? null) ? (string) $row['ancestor_file_name'] : '';
            $own = $fileNames[$id] ?? '';
            if ($id === 0 || $fn === '' || $own === '' || $fn === $own) {
                continue;
            }
            $parts[$id][] = $fn;
        }

        $out = [];
        foreach ($pageIds as $id) {
            $own = $fileNames[$id] ?? '';
            if ($own === '') {
                continue;
            }
            $out[] = implode('/', [...($parts[$id] ?? []), $own]);
        }
        return $out;
    }

    /**
     * The directories templates are looked up in, in TemplateEngine's order:
     * the site's, then each installed module's template/.
     *
     * @return list<string>
     */
    private function templateRoots(): array
    {
        return [
            ...($this->paths->templates !== '' ? [$this->paths->templates] : []),
            ...$this->roots->of(ResourceRoots::TEMPLATE),
        ];
    }

    /**
     * The allowed templates found under $roots. A name found in more than one
     * root comes from the first — the site's file overrides a module's, as it
     * does when the server renders the page.
     *
     * @param list<string>       $roots   see templateRoots()
     * @param array<string,true> $allowed template name => true (see bundledTemplateNames())
     * @return list<array{name:string,path:string,mtime:int,size:int}>
     */
    private static function templateSources(array $roots, array $allowed): array
    {
        $out = [];
        foreach ($roots as $root) {
            if (!is_dir($root)) {
                continue;
            }
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($it as $file) {
                if (!$file instanceof SplFileInfo || !$file->isFile()) {
                    continue;
                }
                $path = $file->getPathname();
                if (!str_ends_with($path, '.html')) {
                    continue;
                }
                $rel  = str_replace('\\', '/', substr($path, strlen($root)));
                $name = substr($rel, 0, -5);
                // No page row resolves to a name under cache/, email/ or admin/.
                if (!isset($allowed[$name]) || isset($out[$name])) {
                    continue;
                }
                $out[$name] = [
                    'name'  => $name,
                    'path'  => $path,
                    'mtime' => (int) $file->getMTime(),
                    'size'  => (int) $file->getSize(),
                ];
            }
        }
        $out = array_values($out);
        usort($out, static fn(array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));
        return $out;
    }

    private static function json(mixed $value): string
    {
        return json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        ) ?: '{}';
    }
}
