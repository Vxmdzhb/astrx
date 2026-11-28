<?php
declare(strict_types=1);

namespace AstrX\Site\Controller;

use AstrX\User\Ban\SiteBans;
use AstrX\Config\Config;
use AstrX\Http\Request;
use AstrX\I18n\Translator;
use AstrX\Result\DiagnosticsCollector;
use AstrX\Result\Result;
use AstrX\Routing\CurrentUrl;
use AstrX\Theme\ThemeService;
use AstrX\Page\SiteAddress;
use AstrX\Site\Js\JsPageCatalog;
use AstrX\Site\Js\JsRuntimeScript;
use AstrX\Site\Js\JsTemplateBundle;
use AstrX\Kernel\AbstractController;
use AstrX\Kernel\ReadsPathSegments;

/**
 * Experimental client-side browser/runtime.
 *
 * URL namespace:
 *   /<locale>/js/               shell document
 *   /<locale>/js/<page...>      shell document for a JS-side route
 *   /<locale>/js/runtime.js     generated runtime
 *   /<locale>/js/manifest.json  page/site manifest
 *   /<locale>/js/templates.js   compiled template bundle for the runtime
 *   /<locale>/js/templates.json raw template cache/debug fallback
 *   /<locale>/js/api.json       API endpoint index for the JS runtime/debugging
 *
 * This intentionally does NOT replace the normal PHP-rendered site. The
 * ordinary /<locale>/<page> pages remain the canonical, JS-less path. The
 * /js/ namespace is a miniLOL-inspired browser: one boot page, a small
 * resource loader, a client template renderer, and a router that browses the
 * PHP site from inside the client runtime.
 *
 * This class serves those URLs; what they carry is built elsewhere: the client
 * script (Js\JsRuntimeScript), the page lists (Js\JsPageCatalog) and the
 * template bundle (Js\JsTemplateBundle).
 */
final class JsController extends AbstractController implements ReadsPathSegments
{
    private const ASSET_RUNTIME  = 'runtime.js';
    private const ASSET_MANIFEST = 'manifest.json';
    private const ASSET_TPLS     = 'templates.json';
    private const ASSET_TPLS_JS  = 'templates.js';
    private const ASSET_API      = 'api.json';

    private const CACHE_RUNTIME_MAX_AGE   = 604800;   // 7 days; ETag still gates upgrades.
    private const CACHE_MANIFEST_MAX_AGE  = 86400;    // 1 day; page DB changes are ETag-gated.
    private const CACHE_TEMPLATES_MAX_AGE = 2592000;  // 30 days; template fingerprint is content-derived.
    private const CACHE_API_INDEX_MAX_AGE = 3600;     // 1 hour; admin/API exposure can change.

    public function __construct(
        DiagnosticsCollector      $collector,
        private readonly Request  $request,
        private readonly CurrentUrl $currentUrl,
        private readonly Config   $config,
        private readonly Translator $translator,
        private readonly ThemeService $themeService,
        private readonly SiteBans $siteBans,
        private readonly SiteAddress $site,
        private readonly JsPageCatalog $pages,
        private readonly JsTemplateBundle $templates,
    ) {
        parent::__construct($collector);
    }

    /** @return Result<mixed> */
    public function handle(): Result
    {
        $tail = $this->currentUrl->tail();
        // `?? null` guards the bare /js shell route (empty tail): reading $tail[0]
        // when it is absent raises an "Undefined array key" E_WARNING on every
        // request to /<locale>/js. null falls to the shell (match default) — the
        // intended behaviour for the shell entry point.
        $first = $tail[0] ?? null;

        match ($first) {
            self::ASSET_RUNTIME  => $this->emitRuntimeJs(),
            self::ASSET_MANIFEST => $this->emitManifestJson(),
            self::ASSET_TPLS     => $this->emitTemplatesJson(),
            self::ASSET_TPLS_JS  => $this->emitTemplatesJs(),
            self::ASSET_API      => $this->emitApiIndexJson(),
            default              => $this->emitShell(),
        };

        exit;
    }

    private function locale(): string
    {
        $lang = $this->currentUrl->get('lang', $this->translator->getLocale());
        return is_scalar($lang) && (string) $lang !== '' ? (string) $lang : 'en';
    }

    private function routePrefix(): string
    {
        if (!defined('ASTRX_COMPILED_ROUTE_PREFIX')) {
            return '';
        }
        $prefixValue = constant('ASTRX_COMPILED_ROUTE_PREFIX');
        $prefixString = is_scalar($prefixValue) ? (string) $prefixValue : '';
        $prefix = '/' . trim($prefixString, '/');
        return $prefix === '/' ? '' : $prefix;
    }

    private function jsBasePath(): string
    {
        $basePath = rtrim($this->config->getConfigString('Routing', 'base_path', '/'), '/');
        if ($basePath === '') {
            $basePath = '';
        }
        return $this->routePrefix() . $basePath . '/' . rawurlencode($this->locale()) . '/js';
    }

    private function siteLocaleBasePath(): string
    {
        $basePath = rtrim($this->config->getConfigString('Routing', 'base_path', '/'), '/');
        if ($basePath === '') {
            $basePath = '';
        }
        return $this->routePrefix() . $basePath . '/' . rawurlencode($this->locale());
    }

    private function currentRoutePath(): string
    {
        $tail = $this->currentUrl->tail();
        if ($tail === []) {
            return '';
        }
        $first = $tail[0];
        if (in_array($first, [self::ASSET_RUNTIME, self::ASSET_MANIFEST, self::ASSET_TPLS, self::ASSET_TPLS_JS, self::ASSET_API], true)) {
            return '';
        }
        return implode('/', array_map('rawurlencode', $tail));
    }

    private function emitShell(): void
    {
        $started = microtime(true);
        $locale = $this->html($this->locale());
        $siteName = $this->html($this->siteName());
        $runtime = $this->html($this->jsBasePath() . '/' . self::ASSET_RUNTIME);
        $templatesJs = $this->html($this->jsBasePath() . '/' . self::ASSET_TPLS_JS);
        $route = $this->html($this->currentRoutePath());

        // Per-response nonce for the single inline bootstrap <script> below. The
        // strict CSP emitted for this shell uses script-src 'self' plus this
        // nonce so the inline manifest is allowed while everything else stays
        // locked down.
        $nonce     = base64_encode(random_bytes(16));
        $nonceHtml = $this->html($nonce);

        $manifestPayload = [
            'ok'           => true,
            'version'      => 3,
            'locale'       => $this->locale(),
            'siteName'     => $this->siteName(),
            'siteBase'     => $this->siteLocaleBasePath(),
            'jsBase'       => $this->jsBasePath(),
            'defaultRoute' => $this->defaultRouteSlug(),
            'pages'        => $this->pages->manifestPages($this->jsBasePath(), $this->siteLocaleBasePath()),
            'api'          => [
                'index' => $this->jsBasePath() . '/' . self::ASSET_API,
                'base'  => $this->siteLocaleBasePath() . '/api',
            ],
        ];
        $manifestPayload['shellContext'] = $this->shellContext($manifestPayload['pages']);
        $manifestJson = $this->json($manifestPayload);

        http_response_code(200);
        if (!headers_sent()) {
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: no-store');
            header('X-AstrX-JS-Browser: shell');
            // The normal site emits a strict default-src 'none' CSP; the /js/
            // shell needs its own permissive-but-scoped policy or it breaks.
            // Only the shell's own inline bootstrap (nonce), same-origin scripts
            // (runtime + templates.js), same-origin XHR (connect-src), inline
            // styles from rendered site templates, and data:/self images are
            // allowed — nothing else.
            header(
                "Content-Security-Policy: default-src 'none'; "
                . "script-src 'self' 'nonce-{$nonce}'; "
                . "style-src 'self' 'unsafe-inline'; "
                . "img-src 'self' data:; "
                . "connect-src 'self'; "
                . "form-action 'self'"
            );
            $this->emitServerTiming('astrx_js_shell', $started);
        }

        echo <<<HTML
<!DOCTYPE html>
<html lang="{$locale}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <link rel="preload" href="{$templatesJs}" as="script">
  <link rel="preload" href="{$runtime}" as="script">
  <title>{$siteName} — JS</title>
  <script nonce="{$nonceHtml}">
  window.AstrXJSInlineManifest = {$manifestJson};
  window.AstrXJSEarlyPreload = { startedAt: Date.now(), manifest: Promise.resolve(window.AstrXJSInlineManifest) };
  </script>
</head>
<body data-astrx-js-route="{$route}">
  <noscript>To use the /js/ browser you need JavaScript enabled. The normal site remains available without JavaScript.</noscript>
  <div id="astrx-js-boot">Loading templates…</div>
  <script defer src="{$templatesJs}"></script>
  <script defer src="{$runtime}"></script>
</body>
</html>
HTML;
    }

    private function emitRuntimeJs(): void
    {
        $started = microtime(true);
        $boot = [
            'locale'       => $this->locale(),
            'jsBase'       => $this->jsBasePath(),
            'siteBase'     => $this->siteLocaleBasePath(),
            'siteName'     => $this->siteName(),
            'defaultRoute' => $this->defaultRouteSlug(),
            'assets'       => [
                'manifest'    => $this->jsBasePath() . '/' . self::ASSET_MANIFEST,
                'templates'   => $this->jsBasePath() . '/' . self::ASSET_TPLS,
                'templatesJs' => $this->jsBasePath() . '/' . self::ASSET_TPLS_JS,
                'api'         => $this->jsBasePath() . '/' . self::ASSET_API,
            ],
        ];
        $bootJson = $this->json($boot);
        // The script's own hash, so an edit to it reaches browsers without a
        // version to bump by hand.
        $etag = '"astrx-js-runtime-' . sha1($bootJson . '|' . sha1(JsRuntimeScript::SOURCE)) . '"';

        if ($this->etagMatches($etag)) {
            http_response_code(304);
            if (!headers_sent()) {
                $this->emitServerTiming('astrx_js_runtime', $started);
            }
            exit;
        }

        http_response_code(200);
        if (!headers_sent()) {
            header('Content-Type: application/javascript; charset=utf-8');
            header('Cache-Control: private, max-age=' . self::CACHE_RUNTIME_MAX_AGE . ', stale-while-revalidate=86400');
            header('ETag: ' . $etag);
            header('X-AstrX-JS-Browser: runtime');
            $this->emitServerTiming('astrx_js_runtime', $started);
        }

        echo 'window.AstrXJSBoot = ' . $bootJson . ";\n";
        echo JsRuntimeScript::SOURCE;
    }

    private function emitManifestJson(): void
    {
        $pages = $this->pages->manifestPages($this->jsBasePath(), $this->siteLocaleBasePath());
        $shell = $this->shellContext($pages);
        $payload = [
            'ok'           => true,
            'version'      => 2,
            'locale'       => $this->locale(),
            'siteName'     => $this->siteName(),
            'siteBase'     => $this->siteLocaleBasePath(),
            'jsBase'       => $this->jsBasePath(),
            'defaultRoute' => $this->defaultRouteSlug(),
            'pages'        => $pages,
            'api'          => [
                'index' => $this->jsBasePath() . '/' . self::ASSET_API,
                'base'  => $this->siteLocaleBasePath() . '/api',
            ],
            'shellContext' => $shell,
        ];
        $this->emitJson($payload, privateMaxAge: self::CACHE_MANIFEST_MAX_AGE, browserLabel: 'manifest');
    }

    private function emitTemplatesJson(): void
    {
        $payload = $this->templates->build();
        $this->emitJson($payload, privateMaxAge: self::CACHE_TEMPLATES_MAX_AGE, browserLabel: 'templates');
    }

    private function emitTemplatesJs(): void
    {
        $started = microtime(true);
        $payload = $this->templates->build();
        $payload['module'] = 'astrx.templates';
        $payload['format'] = 'js-template-bundle';
        $payload['compiledBy'] = 'AstrX\\Site\\Js\\JsTemplateBundle';

        $body = "window.AstrXJSTemplateBundle=" . $this->json($payload) . ";\n"
            . "window.AstrXJSTemplates=window.AstrXJSTemplateBundle.templates||{};\n";
        $etag = '"astrx-js-templates-js-' . sha1($body) . '"';
        if ($this->etagMatches($etag)) {
            http_response_code(304);
            if (!headers_sent()) {
                $this->emitServerTiming('astrx_js_templates_js', $started);
            }
            exit;
        }

        http_response_code(200);
        if (!headers_sent()) {
            header('Content-Type: application/javascript; charset=utf-8');
            header('Cache-Control: private, max-age=' . self::CACHE_TEMPLATES_MAX_AGE . ', stale-while-revalidate=86400');
            header('ETag: ' . $etag);
            header('X-AstrX-JS-Browser: templates-js');
            $this->emitServerTiming('astrx_js_templates_js', $started);
        }
        echo $body;
    }

    private function emitApiIndexJson(): void
    {
        $payload = [
            'ok'          => true,
            'version'     => 1,
            'locale'      => $this->locale(),
            'apiBase'     => $this->siteLocaleBasePath() . '/api',
            'queryMode'   => $this->siteLocaleBasePath() . '?api=1',
            'description' => 'AstrX API endpoints are regular pages with page.api_enabled = 1. Values in data are filtered through ContextScope; rendered HTML is included unless ?html=0 is sent.',
            'endpoints'   => $this->pages->apiEndpoints($this->siteLocaleBasePath()),
        ];

        $this->emitJson($payload, privateMaxAge: self::CACHE_API_INDEX_MAX_AGE, browserLabel: 'api');
    }

    /**
     * @param list<array<string,mixed>> $pages
     * @return array<string,mixed>
     */
    private function shellContext(array $pages): array
    {
        $css = $this->minifyCss($this->themeService->activeStylesheetContent());
        $now = $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true);
        $time = is_float($now) ? round(microtime(true) - $now, 4) : 0;

        return [
            'lang'         => $this->locale(),
            'year'         => date('Y'),
            'title'        => 'JS',
            'description'  => 'Client-side browser for ' . $this->siteName(),
            'keywords'     => '',
            'index'        => false,
            'follow'       => false,
            'include'      => '__astrx_js_content',
            'captcha'      => 'partials/captcha',
            'website_name' => $this->siteName(),
            'title_url'    => $this->jsBasePath() . '/' . $this->defaultRouteSlug(),
            'icon'         => $this->config->getConfigString('ContentManager', 'icon', '/favicon.ico'),
            'visitor_ip'   => $this->siteBans->isSharedAddress($this->request->ip()) ? '' : $this->request->ip(),
            'visitor_ip_label' => $this->translator->t('footer.your_address', fallback: 'Your address'),
            'nav_main_label'   => $this->translator->t('nav.main_label', fallback: 'Site'),
            'nav_user_label'   => $this->translator->t('nav.user_label', fallback: 'Account'),
            'messages_label'   => $this->translator->t('messages_label', fallback: 'Messages'),
            'css'          => $css,
            'generated_in' => $this->translator->t('generated_in', fallback: 'Generated in:'),
            'table_scroll_label' => $this->translator->t('table_scroll_label', fallback: 'Scrollable data table'),
            'skip_content' => $this->translator->t('skip_content', fallback: 'Skip to content'),
            'go_top'       => $this->translator->t('go_top', fallback: 'Go top'),
            'navbar'       => $pages,
            'has_messages' => false,
            'messages'     => [],
            'got_results'  => false,
            'results'      => [],
            'user_logged_in' => false,
            'user_nav'       => [],
            'user_page_url'  => $this->jsBasePath() . '/' . $this->translator->t('WORDING_USER', fallback: 'user'),
            'user_nav_guest_label' => $this->translator->t('user.nav.guest', fallback: 'Login'),
            'user_nav_guest_highlight' => false,
            'is_admin'      => false,
            'admin_nav'     => [],
            'page_comments' => false,
            'comments_html' => '',
            'time'          => $time,
        ];
    }

    private function defaultRouteSlug(): string
    {
        $default = $this->config->getConfigString('Routing', 'default_page', 'WORDING_MAIN');
        return $this->translator->t($default, fallback: 'main');
    }

    private function siteName(): string
    {
        return $this->site->name();
    }

    /** @param array<string,mixed> $payload */
    private function emitJson(array $payload, int $privateMaxAge, string $browserLabel): void
    {
        $started = microtime(true);
        $body = $this->json($payload);
        $etag = '"astrx-js-' . $browserLabel . '-' . sha1($body) . '"';
        if ($this->etagMatches($etag)) {
            http_response_code(304);
            if (!headers_sent()) {
                $this->emitServerTiming('astrx_js_' . $browserLabel, $started);
            }
            exit;
        }
        http_response_code(200);
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: private, max-age=' . $privateMaxAge . ', stale-while-revalidate=86400');
            header('ETag: ' . $etag);
            header('X-AstrX-JS-Browser: ' . $browserLabel);
            $this->emitServerTiming('astrx_js_' . $browserLabel, $started);
        }
        echo $body;
    }

    private function emitServerTiming(string $name, float $started): void
    {
        $safe = preg_replace('/[^A-Za-z0-9_\-]/', '_', $name) ?: 'astrx';
        $dur = max(0.0, (microtime(true) - $started) * 1000.0);
        header('Server-Timing: ' . $safe . ';dur=' . number_format($dur, 2, '.', ''), false);
        header('X-AstrX-Elapsed-Ms: ' . number_format($dur, 2, '.', ''));
    }

    /** @param mixed $value */
    private function json(mixed $value): string
    {
        return json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        ) ?: '{}';
    }

    private function etagMatches(string $etag): bool
    {
        $raw = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';
        if (!is_string($raw) || $raw === '') {
            return false;
        }
        foreach (array_map('trim', explode(',', $raw)) as $candidate) {
            if ($candidate === $etag || $candidate === 'W/' . $etag) {
                return true;
            }
        }
        return false;
    }

    private function html(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function minifyCss(string $cssRaw): string
    {
        $withoutComments = preg_replace('!/\*[^*]*\*+([^/][^*]*\*+)*/!', '', $cssRaw) ?? $cssRaw;
        $css = str_replace(["\r\n", "\r", "\n", "\t"], '', $withoutComments);
        $css = preg_replace('/\s{2,}/', ' ', $css) ?? $css;
        $css = str_replace([': ', '; ', ', ', ' {', '{ ', '} '], [':', ';', ',', '{', '{', '}'], $css);
        return trim($css);
    }
}
