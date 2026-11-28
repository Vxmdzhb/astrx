<?php
declare(strict_types=1);

namespace AstrX\Site\Js;

use AstrX\I18n\Translator;
use AstrX\Module\ModuleRegistry;
use AstrX\Routing\UrlGenerator;
use PDO;

/**
 * The pages the JS browser may know about: the manifest's page list, the API
 * index, and the rows the template bundle is built from.
 *
 * The /js artifacts are served without a session, so the whole admin subtree
 * (the 'admin' page and everything under it) is left out of all three, as are
 * hidden pages and pages owned by a module that is not live.
 */
final class JsPageCatalog
{
    /** @var array<int,true>|null see disabledPageIds() */
    private ?array $disabledPageIdsMemo = null;

    public function __construct(
        private readonly PDO            $pdo,
        private readonly ModuleRegistry $modules,
        private readonly Translator     $translator,
        private readonly UrlGenerator   $urlGenerator,
    ) {}

    /**
     * Page ids owned by a module that is not live (disabled or not installed) —
     * excluded from the manifest so the shell doesn't advertise slugs / API
     * endpoints (incl. the bot-trap honeypot) that 404. Same rule as the page
     * gate and NavbarHandler: ModuleRegistry::pageOwnerEnabled().
     *
     * @return array<int,true>
     */
    public function disabledPageIds(): array
    {
        // Several lists are built per request; the page table is read once.
        if ($this->disabledPageIdsMemo !== null) {
            return $this->disabledPageIdsMemo;
        }
        $ids = [];
        try {
            $rows = $this->pdo->query("SELECT `id`, `module` FROM `page` WHERE `module` <> ''");
            foreach (($rows === false ? [] : $rows->fetchAll(PDO::FETCH_ASSOC)) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $id     = $row['id'] ?? null;
                $module = $row['module'] ?? '';
                if (is_int($id) && is_string($module) && !$this->modules->pageOwnerEnabled($module)) {
                    $ids[$id] = true;
                }
            }
        } catch (\PDOException) {
            // page.module predates the ownership migration — no filtering yet.
            return $this->disabledPageIdsMemo = [];
        }
        return $this->disabledPageIdsMemo = $ids;
    }

    /**
     * The page rows an anonymous caller of /<locale>/js/* may see.
     *
     * Nothing under the admin root may list admin slugs, titles or API URLs.
     * Those pages are permission-gated anyway; this keeps them from being
     * enumerated. The manifest and the template bundle share this one query,
     * so a page can't be hidden from one and visible in the other.
     *
     * @return list<array<string,mixed>>
     */
    public function visibleRows(): array
    {
        $stmt = $this->pdo->query(
            "SELECT id, url_id, i18n, file_name, template, controller, hidden,
                    api_enabled, title, `index`, template_file_name
               FROM resolved_page
              WHERE hidden = 0
                AND template = 1
                AND id NOT IN (
                    SELECT c.descendant FROM `page_closure` c
                      JOIN `page` a ON a.id = c.ancestor
                     WHERE a.file_name = 'admin'
                )
              ORDER BY id ASC"
        );
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        /** @var list<array<string,mixed>> $rows */
        return $rows;
    }

    /**
     * The manifest's pages: each visible page's slug, title and its URLs in the
     * JS browser, on the normal site and in the API.
     *
     * @return list<array<string,mixed>>
     */
    public function manifestPages(string $jsBase, string $siteBase): array
    {
        $pages = [];
        foreach ($this->visibleRows() as $row) {
            $page = $this->describe($row);
            if ($page === null) {
                continue;
            }
            $api = $siteBase . '/api/' . rawurlencode($page['slug']);
            $pages[] = [
                'id'           => $page['id'],
                'url_id'       => $page['url_id'],
                'file_name'    => $page['file_name'],
                'slug'         => $page['slug'],
                'name'         => $page['name'],
                'title'        => $page['name'],
                'url'          => $jsBase . '/' . rawurlencode($page['slug']),
                'normal_url'   => $page['normal_url'],
                'api_enabled'  => (bool) ($row['api_enabled'] ?? false),
                'api_url'      => $api,
                'api_data_url' => $api . '?html=0',
                'highlight'    => false,
            ];
        }
        return $pages;
    }

    /**
     * The API index: every visible page with api_enabled set. Like the
     * manifest, it never enumerates the admin subtree, even if an admin page
     * were ever marked api_enabled.
     *
     * @return list<array<string,mixed>>
     */
    public function apiEndpoints(string $siteBase): array
    {
        $stmt = $this->pdo->query(
            "SELECT id, url_id, i18n, file_name, template, controller, hidden, api_enabled, title
               FROM resolved_page
              WHERE hidden = 0
                AND api_enabled = 1
                AND id NOT IN (
                    SELECT c.descendant FROM `page_closure` c
                      JOIN `page` a ON a.id = c.ancestor
                     WHERE a.file_name = 'admin'
                )
              ORDER BY id ASC"
        );
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        /** @var list<array<string,mixed>> $rows */

        $endpoints = [];
        foreach ($rows as $row) {
            $page = $this->describe($row);
            if ($page === null) {
                continue;
            }
            $url = $siteBase . '/api/' . rawurlencode($page['slug']);
            $endpoints[] = [
                'id'         => $page['id'],
                'url_id'     => $page['url_id'],
                'file_name'  => $page['file_name'],
                'slug'       => $page['slug'],
                'name'       => $page['name'],
                'methods'    => ['GET'],
                'url'        => $url,
                'data_url'   => $url . '?html=0',
                'html_url'   => $url,
                'normal_url' => $page['normal_url'],
                'note'       => 'Data keys depend on ContextScope tags in the controller. Add ?html=0 to omit rendered HTML.',
            ];
        }
        return $endpoints;
    }

    /**
     * A page row's id, names, slug in this locale, title and normal URL; null
     * for a row the JS browser leaves out (the error page, the /js page
     * itself, a page of a module that is not live, one without a slug).
     *
     * @param array<string,mixed> $row
     * @return array{id:int, url_id:string, file_name:string, slug:string, name:string, normal_url:string}|null
     */
    private function describe(array $row): ?array
    {
        $urlId    = is_scalar($row['url_id'] ?? null) ? (string) $row['url_id'] : '';
        $fileName = is_scalar($row['file_name'] ?? null) ? (string) $row['file_name'] : '';
        $pageId   = is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0;
        if ($urlId === '' || $fileName === 'error' || $fileName === 'js' || isset($this->disabledPageIds()[$pageId])) {
            return null;
        }

        $i18n = (bool) ($row['i18n'] ?? false);
        $slug = $i18n ? $this->translator->t($urlId, fallback: $fileName) : $urlId;
        if ($slug === '' || $slug === 'js') {
            return null;
        }

        $titleFallback = is_scalar($row['title'] ?? null) ? (string) $row['title'] : $slug;
        $name = $i18n ? $this->translator->t($urlId . '.title', fallback: $titleFallback) : $titleFallback;
        if ($name === '') {
            $name = ucfirst(str_replace(['_', '-'], ' ', $slug));
        }

        return [
            'id'         => $pageId,
            'url_id'     => $urlId,
            'file_name'  => $fileName,
            'slug'       => $slug,
            'name'       => $name,
            'normal_url' => $this->urlGenerator->toPage($slug),
        ];
    }
}
