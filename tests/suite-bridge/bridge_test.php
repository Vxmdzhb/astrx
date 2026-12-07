<?php
declare(strict_types=1);

/**
 * Standalone bridge test — NO AstrX bootstrap.
 *
 * Boots tests/mock_search_server.php on the PHP built-in server, then drives the
 * real WebSearchClient / OnionSearchClient fetch+parse+sanitise path against it
 * and asserts:
 *   1. untrusted result fields come back tag-free (no <script>, no <mark>);
 *   2. entity-encoded text is decoded to clean plain text;
 *   3. a javascript: result URL is reduced to a safe href '#';
 *   4. paging metadata (total/page/page_size) is read per engine spelling;
 *   5. an unreachable backend returns ok=false (no crash / no warning-to-500);
 *   6. a non-JSON body returns ok=false.
 *
 * Run:  php tests/bridge_test.php
 */

// --- minimal stub so the holders' #[InjectConfig] attribute always resolves ---
namespace AstrX\Config {
    if (!\class_exists(InjectConfig::class)) {
        #[\Attribute(\Attribute::TARGET_METHOD)]
        final class InjectConfig
        {
            public function __construct(public string $key) {}
        }
    }
}

namespace {

    use AstrX\WebSearch\WebSearchConfig;
    use AstrX\WebSearch\WebSearchClient;
    use AstrX\OnionSearch\OnionSearchConfig;
    use AstrX\OnionSearch\OnionSearchClient;

    // The holders under test, loaded on demand (the stub above stands in for
    // the real attribute, so nothing else of the framework is needed).
    require_once dirname(__DIR__, 2) . '/src/classloader.php';

    $PASS = 0;
    $FAIL = 0;
    function check(string $label, bool $cond): void
    {
        global $PASS, $FAIL;
        if ($cond) { $PASS++; echo "  ok   - $label\n"; }
        else       { $FAIL++; echo "  FAIL - $label\n"; }
    }
    function eq(string $label, mixed $got, mixed $want): void
    {
        check($label . " (got: " . var_export($got, true) . ")", $got === $want);
    }
    function noMarkup(string $label, string $s): void
    {
        check(
            $label . " tag-free (value: " . var_export($s, true) . ")",
            !str_contains($s, '<') && !str_contains($s, '>')
        );
    }

    /**
     * A localhost port nothing is listening on, looking upward from $from, so a
     * busy port doesn't make the test fail for unrelated reasons.
     */
    function freePort(int $from): int
    {
        for ($port = $from; $port < $from + 200; $port++) {
            $probe = @stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $errstr);
            if ($probe !== false) {
                fclose($probe);          // released; the child binds it a moment later
                return $port;
            }
        }
        fwrite(STDERR, "no free port in [{$from}, " . ($from + 200) . ")\n");
        exit(2);
    }

    // ---- boot the mock server -------------------------------------------------
    // escapeshellarg(PHP_BINARY), not a bare `php`: $PATH can resolve to a
    // different interpreter than the one running this test (a system 8.1 next to
    // the 8.4 under test), and the mock is written against this one.
    $mock  = __DIR__ . '/mock_search_server.php';
    $proc  = null;
    $pipes = [];
    $port  = 0;
    $ready = false;

    for ($attempt = 0; $attempt < 5 && !$ready; $attempt++) {
        $port = freePort(8811);
        $cmd  = sprintf('exec %s -S 127.0.0.1:%d %s', escapeshellarg(PHP_BINARY), $port, escapeshellarg($mock));
        $proc = proc_open($cmd, [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
        if (!is_resource($proc)) {
            fwrite(STDERR, "could not start mock server\n");
            exit(2);
        }
        // wait for readiness
        for ($i = 0; $i < 50; $i++) {
            $h = @file_get_contents("http://127.0.0.1:$port/healthz");
            if ($h === 'ok') { $ready = true; break; }
            // Child gone = it lost the race for the port between our probe
            // closing and its own bind(). Take another port instead of calling
            // that a mock-server failure.
            if (proc_get_status($proc)['running'] === false) { break; }
            usleep(100_000);
        }
        if (!$ready) {
            proc_terminate($proc);
            foreach ($pipes as $p) { if (is_resource($p)) { fclose($p); } }
            proc_close($proc);
            $proc = null;
        }
    }
    if (!$ready || !is_resource($proc)) {
        fwrite(STDERR, "mock server never became ready\n");
        exit(2);
    }

    try {
        // ---- 1. clear-web client against the live mock -----------------------
        echo "[websearch] live backend\n";
        $wc = new WebSearchConfig();
        $wc->setBaseUrl("http://127.0.0.1:$port");
        $web = new WebSearchClient($wc);
        $r = $web->search('hello', 2);

        eq('ok=true',            $r['ok'],        true);
        eq('total=35',           $r['total'],     35);
        eq('page=2',             $r['page'],      2);
        eq('page_size=10',       $r['page_size'], 10);
        eq('2 results',          count($r['results']), 2);

        $r0 = $r['results'][0];
        eq('title decoded+stripped', $r0['title'], 'Hello World & friends');
        eq('href kept (http)',       $r0['href'],  'https://example.com/a');
        eq('snippet cleaned',        $r0['snippet'], 'an intro hello and alert(1) tail');
        noMarkup('snippet', $r0['snippet']);
        check('snippet has no <mark>',  !str_contains($r0['snippet'], 'mark'));
        check('snippet has no <script>',!str_contains($r0['snippet'], 'script'));

        $r1 = $r['results'][1];
        eq('javascript: href neutralised', $r1['href'], '#');
        eq('malicious snippet cleaned',    $r1['snippet'], 'steal()plain');
        noMarkup('malicious snippet', $r1['snippet']);
        eq('a peer\'s page says which peer, cleaned', [$r0['peer'], $r1['peer']], ['', 'Peer One']);
        $x = $web->exchange();
        eq('exchange: the public key', [$x['ok'], $x['publishing'], $x['key'], $x['pulling']], [true, true, str_repeat('ab', 32), true]);
        eq('exchange: peers with a good key, cleaned', array_map(static fn (array $p): array => [$p['name'], $p['docs'], $p['last_error']], $x['peers']),
            [['Peer One', 12, ''], ['Two', 0, 'HTTP 503']]);

        // ---- 1b. site report and cached text ---------------------------------
        echo "[websearch] site report and cached text\n";
        $site = $web->site('Example.com');
        eq('site: found', [$site['ok'], $site['found'], $site['host'], $site['pages']], [true, true, 'example.com', 12]);
        eq('site: authority clamped to 0..1', $site['authority'], 1.0);
        eq('site: a javascript: page dropped, title stripped of tags', array_column($site['top_pages'], 'title'), ['xA']);
        eq('site: a malformed host dropped, case folded', [array_column($site['linked_from'], 'host'), array_column($site['links_to'], 'host')],
            [['b.example'], ['c.example']]);
        noMarkup('site: language', $site['languages'][0]['lang']);
        eq('site: unknown host is "not found", not "down"', [$web->site('nope.example')['ok'], $web->site('nope.example')['found']], [true, false]);
        eq('site: a malformed host is refused before any request', $web->site('a b/../c')['found'], false);
        $cached = $web->cached('https://example.com/a');
        eq('cached: found, title decoded', [$cached['found'], $cached['title']], [true, 'A & B']);
        eq('cached: markup and controls dropped, paragraphs kept', $cached['text'], "First line steal()\n\nSecond");
        eq('cached: truncated passed on', $cached['truncated'], true);
        eq('cached: a javascript: URL is refused', $web->cached('javascript:alert(1)')['found'], false);
        eq('cached: unknown page is "not found"', [$web->cached('https://example.com/zz')['ok'], $web->cached('https://example.com/zz')['found']], [true, false]);

        // ---- 1b'. images and the crawl report -------------------------------
        echo "[websearch] images and the crawl report\n";
        $im = $web->images('boat', 2, 4);
        eq('images: answered, next page known', [$im['ok'], $im['page'], $im['has_more']], [true, 2, true]);
        eq('images: a javascript: picture and a data: page dropped', array_column($im['results'], 'src'),
            ['https://img.example/a.png', 'https://img.example/dir/c.jpg']);
        eq('images: caption decoded and tag-free; the file name when there is none', array_column($im['results'], 'caption'), ['A & boat', 'c.jpg']);
        eq('images: host folded, a malformed one emptied', array_column($im['results'], 'host'), ['img.example', '']);
        $cr = $web->crawl();
        eq('crawl: the last run read', [$cr['ok'], $cr['seeds'], $cr['last']['fetched'] ?? null, $cr['last']['docs'] ?? null, $cr['last']['running'] ?? null],
            [true, 3, 40, 1234, false]);
        eq('crawl: a problem without a host dropped, the reason tag-free', array_column($cr['last']['problems'] ?? [], 'example'),
            ['tls: SSL certificate problem']);
        eq('crawl: the curl it used, cleaned; the request', [$cr['last']['https_via'] ?? null, $cr['requested']],
            ['/nix/store/x-curl/bin/curl', 1700000900]);
        eq('crawl now: asked', $web->crawlNow(), ['ok' => true, 'requested' => 1700000900, 'already' => false]);

        echo "[metasearch] SearXNG's answer\n";
        $mc = new \AstrX\WebSearch\MetaSearchConfig();
        $mc->setBaseUrl("http://127.0.0.1:$port");
        $meta = new \AstrX\WebSearch\MetaSearchClient($mc);
        $m = $meta->search('lighthouse', 1);
        eq('meta: answered; javascript: and the duplicate dropped', [$m['ok'], array_column($m['results'], 'href')],
            [true, ['https://a.example/x', 'http://b.example/']]);
        eq('meta: text without markup, engines once each, the date only when it is one',
            [$m['results'][0]['title'], $m['results'][0]['snippet'], $m['results'][0]['engines'], $m['results'][0]['date'], $m['results'][1]['engines'], $m['results'][1]['date']],
            ['A & co', 'see xhere', ['google', 'bing'], '2026-11-02', ['wikipedia'], '']);
        eq('meta: the engines that did not answer', $m['unresponsive'], [['engine' => 'google', 'reason' => 'CAPTCHA']]);
        $q = $meta->search('silence', 1);
        eq('meta: silence: nameless engines dropped, reasons cleaned', [$q['results'], $q['unresponsive'], $q['suggestions']],
            [[], [['engine' => 'google', 'reason' => 'CAPTCHA'], ['engine' => 'bing', 'reason' => 'timeout']], ['a', 'b']]);
        eq('meta: healthy', $meta->healthy(), true);
        $mdown = new \AstrX\WebSearch\MetaSearchConfig();
        $mdown->setBaseUrl('http://127.0.0.1:1');
        eq('meta: down is ok=false and unhealthy', [(new \AstrX\WebSearch\MetaSearchClient($mdown))->search('x', 1)['ok'], (new \AstrX\WebSearch\MetaSearchClient($mdown))->healthy()], [false, false]);
        $bad = new \AstrX\WebSearch\MetaSearchConfig();
        $bad->setBaseUrl('file:///etc/passwd');
        eq('meta: a base URL that is not http(s) falls back to loopback', $bad->baseUrl(), 'http://127.0.0.1:8888');

        $oldC = new WebSearchConfig();
        $oldC->setBaseUrl("http://localhost:$port");
        $old = (new WebSearchClient($oldC))->crawl();
        eq('crawl: an engine without the report is "old", not "down"', [$old['ok'], $old['old'], $old['last']], [false, true, null]);
        eq('crawl: a live engine is not "old"', $cr['old'], false);
        $downC = new WebSearchConfig();
        $downC->setBaseUrl('http://127.0.0.1:1');
        eq('crawl/images: engine down is ok=false, and not "old"', [(new WebSearchClient($downC))->crawl()['ok'], (new WebSearchClient($downC))->crawl()['old'], (new WebSearchClient($downC))->images('x', 1)['ok']], [false, false, false]);

        // ---- 1b''. the admin's lists of the index ---------------------------
        echo "[websearch] the admin's lists (Admin → Engines), and taking things out\n";
        $sac = new \AstrX\SuiteAdmin\SuiteAdminConfig();
        $sac->setWebsearchBaseUrl("http://127.0.0.1:$port");
        $sa = new \AstrX\SuiteAdmin\SuiteAdminClient($sac);
        $hs = $sa->webHosts('co ast', 'host', 3);
        eq('hosts: answered, malformed hosts dropped, case folded, counts clamped',
            [$hs['ok'], $hs['total'], array_column($hs['hosts'], 'host'), array_column($hs['hosts'], 'pages'), array_column($hs['hosts'], 'last_fetched')],
            [true, 120, ['coast.test', 'b.example'], [12, 0], [1700000000, 0]]);
        eq('hosts: the title, tag-free; none is empty', array_column($hs['hosts'], 'title'), ['Coast & walks', '']);
        $ps = $sa->webPages('', '', 1);
        eq('pages (all sites): markup stripped, each with its site, an empty one dropped',
            [array_column($ps['pages'], 'title'), array_column($ps['pages'], 'url'), array_column($ps['pages'], 'host')],
            [['Walks & lights', 'evil'], ['http://coast.test/a', 'javascript:alert(1)'], ['coast.test', '']]);
        eq('a javascript: page gets no link', array_map([\AstrX\SuiteAdmin\SuiteAdminClient::class, 'safeHref'], array_column($ps['pages'], 'url')),
            ['http://coast.test/a', '#']);
        eq('seeds: strings only, tag-free, empties dropped', $web->seeds(), ['ok' => true, 'seeds' => ['https://a.example/', 'x']]);
        eq('remove seeds: one request, the count answered', $web->removeSeeds(['https://a.example/', 'https://b.example/']), ['ok' => true, 'removed' => 2]);
        eq('remove seeds: nothing sends nothing', $web->removeSeeds([]), ['ok' => true, 'removed' => 0]);
        eq('remove a site: it leaves the seed file too', $sa->webRemove('host', 'Coast.Test', true), ['status' => 'done', 'seeds' => 2]);
        eq('allow a page', $sa->webRemove('url', 'https://ex.com/p', false), ['status' => 'done', 'seeds' => 0]);
        eq('refused: by the engine, or before asking', [$sa->webRemove('host', 'bad', true)['status'], $sa->webRemove('host', 'a b', true)['status'],
            $sa->webRemove('url', 'javascript:alert(1)', true)['status']], ['invalid', 'invalid', 'invalid']);
        eq('taken out: malformed hosts and non-strings dropped', $sa->webRemoved(), ['ok' => true, 'hosts' => ['reddit.com'], 'urls' => ['https://ex.com/p']]);
        $dsc = new \AstrX\SuiteAdmin\SuiteAdminConfig();
        $dsc->setWebsearchBaseUrl('http://127.0.0.1:1');
        $dsa = new \AstrX\SuiteAdmin\SuiteAdminClient($dsc);
        $dead2 = new WebSearchConfig();
        $dead2->setBaseUrl('http://127.0.0.1:1');
        $d2 = new WebSearchClient($dead2);
        eq('lists and removals: engine down', [$dsa->webHosts('', '', 1)['ok'], $dsa->webPages('a.example', '', 1)['ok'], $d2->seeds()['ok'],
            $dsa->webRemoved()['ok'], $dsa->webRemove('host', 'a.example', true)['status'], $d2->removeSeeds(['x'])['ok']], [false, false, false, false, 'unreachable', false]);

        // ---- 1c. seeding and explore ----------------------------------------
        echo "[websearch] seeding and explore\n";
        $seeded = $web->seed(['https://small.example/', 'ftp://x/']);
        eq('seed: POST answered, lists kept, markup stripped', [$seeded['ok'], $seeded['queued'], $seeded['refused']],
            [true, ['https://small.example/'], ['ftp://x/']]);
        eq('seed: nothing to send is fine and sends nothing', $web->seed([]), ['ok' => true, 'queued' => [], 'known' => [], 'refused' => []]);
        $ex = $web->explore(5, 42);
        eq('explore: a javascript: page and a malformed host dropped, title cleaned',
            [$ex['ok'], array_column($ex['sites'], 'host'), $ex['sites'][0]['title']], [true, ['small.example'], 'Small site']);
        $downCfg = new WebSearchConfig();
        $downCfg->setBaseUrl('http://127.0.0.1:1');
        eq('seed: engine down is ok=false', (new WebSearchClient($downCfg))->seed(['https://a.example/'])['ok'], false);

        // ---- 2. onion client (reads snippet + per_page) ----------------------
        echo "[onionsearch] live backend\n";
        $oc = new OnionSearchConfig();
        $oc->setBaseUrl("http://127.0.0.1:$port");
        $onion = new OnionSearchClient($oc);
        $o = $onion->search('hello', 1);
        eq('ok=true',           $o['ok'],        true);
        eq('page_size=10 (per_page)', $o['page_size'], 10);
        eq('title cleaned',     $o['results'][0]['title'], 'Hello World & friends');
        eq('snippet cleaned',   $o['results'][0]['snippet'], 'an intro hello and alert(1) tail');
        noMarkup('onion snippet', $o['results'][0]['snippet']);
        eq('js href neutralised', $o['results'][1]['href'], '#');
        $m = $o['results'][0]['mirrors'];
        eq('mirrors: each kept, cleaned of markup', array_column($m, 'url'),
            ['http://mirror-one.onion/a', 'javascript:alert(1)', 'http://two.onion/a', '42']);
        eq('mirrors: a javascript: mirror gets no link', $m[1]['href'], '#');
        eq('mirrors: an http mirror keeps its link', $m[0]['href'], 'http://mirror-one.onion/a');
        eq('no mirrors is an empty list', $o['results'][1]['mirrors'], []);
        eq('the engine\'s next-page answer is kept', $o['more'], false);
        eq('mirror set: a listed address says so', [$o['results'][0]['status'], $o['results'][0]['mirror_of']], ['primary', '']);
        eq('mirror set: unlisted copies are text only, cleaned', $o['results'][0]['clones'],
            [['url' => 'http://clone.onion/a'], ['url' => 'javascript:alert(2)']]);
        eq('mirror set: a clone names the site it copies, lowercased',
            [$o['results'][2]['status'], $o['results'][2]['mirror_of']], ['clone', str_repeat('a', 56) . '.onion']);
        eq('mirror set: an unknown status and a non-onion site are dropped',
            [$o['results'][3]['status'], $o['results'][3]['mirror_of'], $o['results'][3]['clones']], ['', '', []]);
        eq('mirror set: an older engine says nothing', [$o['results'][1]['status'], $o['results'][1]['clones']], ['', []]);

        // ---- 3. non-JSON body degrades gracefully ----------------------------
        echo "[websearch] non-JSON body\n";
        $bad = $web->search('html', 1);
        eq('ok=false on non-JSON', $bad['ok'], false);
        eq('no results on non-JSON', count($bad['results']), 0);

        // ---- 4. unreachable backend degrades gracefully ----------------------
        echo "[websearch] unreachable backend (no warning-to-500)\n";
        $dc = new WebSearchConfig();
        $dc->setBaseUrl('http://127.0.0.1:1');   // connection refused
        $dead = (new WebSearchClient($dc))->search('hello', 1);
        eq('ok=false when down', $dead['ok'], false);
        eq('no results when down', count($dead['results']), 0);

        // ---- 5. config hardening: non-http scheme rejected to default --------
        echo "[config] scheme hardening\n";
        $ev = new WebSearchConfig();
        $ev->setBaseUrl('file:///etc/passwd');
        eq('file:// rejected to default', $ev->baseUrl(), WebSearchConfig::DEFAULT_BASE_URL);
        $ev->setBaseUrl('http://127.0.0.1:8803/');
        eq('trailing slash trimmed', $ev->baseUrl(), 'http://127.0.0.1:8803');
        $ev->setTimeoutSeconds(999);
        eq('timeout clamped', $ev->timeoutSeconds(), WebSearchConfig::MAX_TIMEOUT);

    } finally {
        proc_terminate($proc);
        foreach ($pipes as $p) { if (is_resource($p)) { fclose($p); } }
        proc_close($proc);
    }

    echo "\n==== $PASS passed, $FAIL failed ====\n";
    exit($FAIL === 0 ? 0 : 1);
}
