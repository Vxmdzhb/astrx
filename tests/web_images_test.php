<?php
declare(strict_types=1);

/**
 * Web search: the Images tab and the crawler report on Admin → Web search.
 *
 *   1. The Content-Security-Policy lets remote pictures in on the page that
 *      asks (request attribute csp_remote_images), and only pictures: img-src
 *      gains http: and https:, everything else is untouched, an operator's own
 *      policy included.
 *   2. The Images tab is a vertical of the web search page and asks for that
 *      policy only when it shows pictures; pictures load lazily without a
 *      referrer.
 *   3. Admin → Web search says what the crawler did and, for each approved
 *      site, whether it is in the index.
 *
 * Run:  php tests/web_images_test.php
 */

use AstrX\Site\SecurityHeaders;

require dirname(__DIR__) . '/src/autoload.php';

$PASS = 0;
$FAIL = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $PASS, $FAIL;
    if ($ok) {
        $PASS++;
        echo "  ok   - {$label}\n";
    } else {
        $FAIL++;
        echo "  FAIL - {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

echo "1. The policy for remote pictures\n";
$strict = "default-src 'none'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; "
        . "frame-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'";
$open = SecurityHeaders::withRemoteImages($strict);
check('img-src gains https: and http:', str_contains($open, "img-src 'self' data: https: http:;"), $open);
check('nothing else changes', str_replace(' https: http:', '', $open) === $strict, $open);
check("an img-src of 'none' becomes the two schemes",
    SecurityHeaders::withRemoteImages("img-src 'none'; frame-ancestors 'none'") === "img-src https: http:; frame-ancestors 'none'");
check('a policy without img-src gets one (default-src would decide otherwise)',
    SecurityHeaders::withRemoteImages("default-src 'self'") === "default-src 'self'; img-src 'self' data: https: http:");
check('schemes already there are not repeated',
    SecurityHeaders::withRemoteImages("img-src https: 'self'") === "img-src https: 'self' http:");
check('scripts stay forbidden', !str_contains($open, 'script-src') && str_contains($open, "default-src 'none'"));
$cm = (string) file_get_contents(dirname(__DIR__) . '/src/AstrX/ContentManager.php');
check('ContentManager opens it only for a page that asks',
    str_contains($cm, "\$this->emitSecurityHeaders(\$request->attributes()->get('csp_remote_images') === true);"));

echo "\n2. The Images tab\n";
$ws = dirname(__DIR__) . '/vendor/astrx/module-websearch/';
$ctl = (string) file_get_contents($ws . 'Controller/WebSearchController.php');
check('Images is a vertical, between News and Files', str_contains($ctl, "VERTICALS = ['web', 'news', 'images', 'files']"));
check('pictures go through the image proxy, so no remote picture policy is needed',
    str_contains($ctl, 'ImageProxy::params($im[\'src\'])') && !str_contains($ctl, "set('csp_remote_images', true)"));
session_start();
require_once $ws . 'ImageProxy.php';
$pp = \AstrX\WebSearch\ImageProxy::params('http://127.0.0.1/x.png');
check('the proxy refuses a wrong signature', \AstrX\WebSearch\ImageProxy::fetch($pp['img'], str_repeat('0', 32)) === null);
check('the proxy refuses an inward address even when signed', \AstrX\WebSearch\ImageProxy::fetch($pp['img'], $pp['sig']) === null);
session_start(); // a fetch lets the session go before it downloads
$pl = \AstrX\WebSearch\ImageProxy::params('file:///etc/passwd');
check('the proxy refuses anything but http(s)', \AstrX\WebSearch\ImageProxy::fetch($pl['img'], $pl['sig']) === null);
// Every fetch slot taken: a quick refusal marked busy, before any download.
$held = [];
foreach (range(1, 4) as $i) {
    $h = fopen(sys_get_temp_dir() . '/astrx-image-proxy.' . $i . '.lock', 'c');
    flock($h, LOCK_EX);
    $held[] = $h;
}
// In a fresh PHP process: this one has printed, so it can't start a session again.
$child = '<?php require ' . var_export($ws . 'ImageProxy.php', true) . '; session_save_path(sys_get_temp_dir()); session_start();'
    . ' $p = \\AstrX\\WebSearch\\ImageProxy::params("http://93.184.215.14/x.png"); $t = microtime(true);'
    . ' $r = \\AstrX\\WebSearch\\ImageProxy::fetch($p["img"], $p["sig"]);'
    . ' echo json_encode([$r === null, \\AstrX\\WebSearch\\ImageProxy::$busy, microtime(true) - $t < 0.5]);';
$childFile = tempnam(sys_get_temp_dir(), 'imgproxy');
file_put_contents($childFile, $child);
$out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($childFile));
unlink($childFile);
check('with every slot busy the proxy answers at once, marked busy', $out === '[true,true,true]');
foreach ($held as $h) { flock($h, LOCK_UN); fclose($h); }
$src = (string) file_get_contents($ws . 'ImageProxy.php');
check('no redirects, a size cap, pictures only (never SVG)', str_contains($src, 'CURLOPT_FOLLOWLOCATION  => false') && str_contains($src, 'MAX_BYTES')
    && !str_contains($src, 'image/svg'));
$tpl = (string) file_get_contents($ws . 'resources/template/web_search.html');
check('pictures load lazily, with no referrer', str_contains($tpl, 'loading="lazy" referrerpolicy="no-referrer"'));
check('captions are escaped, never raw', !str_contains($tpl, '{{{caption}}}') && str_contains($tpl, 'alt="{{caption}}"'));
foreach (['en', 'it'] as $lang) {
    $l = require $ws . "resources/lang/{$lang}/WebSearch.{$lang}.php";
    check("{$lang}: the tab and its lines are translated", is_array($l)
        && isset($l['websearch.vertical.images'], $l['websearch.images.count'], $l['websearch.images.none'], $l['websearch.images.note']));
}

echo "\n3. The crawler on Admin → Web search\n";
$adm = (string) file_get_contents($ws . 'Controller/AdminWebsearchController.php');
check('the last run is read from the engine', str_contains($adm, '$this->client->crawl()'));
check('a run that never ends is told apart from one going on', str_contains($adm, "'admin.websearch.crawler.stuck'")
    && str_contains($adm, "'admin.websearch.crawler.running'"));
check('an engine from before the report is told apart from one that is down',
    str_contains($adm, "if (\$c['old']) {") && str_contains($adm, "'admin.websearch.crawler.old'"));
check('approved sites say whether they are in the index', str_contains($adm, "'admin.websearch.in_index.pages'")
    && str_contains($adm, "'admin.websearch.in_index.failed'"));
$admTpl = (string) file_get_contents($ws . 'resources/template/admin/admin_websearch.html');
check('the decisions are open, with the index column', str_contains($admTpl, '<details open>') && str_contains($admTpl, '{{index_state}}'));
foreach (['en', 'it'] as $lang) {
    $l = require $ws . "resources/lang/{$lang}/WebSearch.{$lang}.php";
    $missing = array_filter(['admin.websearch.crawler', 'admin.websearch.crawler.never', 'admin.websearch.crawler.old', 'websearch.status.old', 'admin.websearch.crawler.last',
        'admin.websearch.crawler.failed', 'admin.websearch.crawler.how', 'admin.websearch.in_index.not_yet'],
        static fn(string $k): bool => !is_array($l) || !isset($l[$k]));
    check("{$lang}: the crawler's lines are translated", $missing === [], implode(', ', $missing));
}

echo "\n4. Crawl now, and Other engines\n";
check('Crawl now is a POST with CSRF, and approving a site asks for a crawl too',
    str_contains($admTpl, '<input type="hidden" name="action" value="crawl_now">') && str_contains($adm, "case 'crawl_now':")
    && str_contains($adm, "\$crawling = \$approve && \$this->client->crawlNow()['ok'];"));
check('a request nothing started is told apart (the server lacks the path unit)', str_contains($adm, "'admin.websearch.crawler.unheard'"));
check('a run without curl is the first thing said', str_contains($adm, "\$last['https_via'] === ''"));
$mod = (string) file_get_contents($ws . 'WebSearchModule.php');
check('Other engines is a tab of the Search page', str_contains($mod, '\\AstrX\\WebSearch\\MetaSearchTab::class'));
$tab = (string) file_get_contents($ws . 'MetaSearchTab.php');
check("its key is 'meta', so Admin → Search switches it", str_contains($tab, "return 'meta';"));
foreach (['en', 'it'] as $lang) {
    $l = require $ws . "resources/lang/{$lang}/WebSearch.{$lang}.php";
    $missing = array_filter(['metasearch.tab', 'metasearch.found_by', 'metasearch.silent', 'metasearch.status.up', 'metasearch.status.down',
        'admin.websearch.crawl_now', 'admin.websearch.crawl_now.asked', 'admin.websearch.crawler.no_curl', 'admin.websearch.approved_crawling'],
        static fn(string $k): bool => !is_array($l) || !isset($l[$k]));
    check("{$lang}: Other engines and Crawl now are translated", $missing === [], implode(', ', $missing));
}

echo "\n{$PASS} passed, {$FAIL} failed\n";
exit($FAIL === 0 ? 0 : 1);
