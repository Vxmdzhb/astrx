<?php
declare(strict_types=1);

/**
 * Tiny mock of the astrx-suite engines' HTTP surfaces, used only by
 * suite_bridge_test.php. Run via:  php -S 127.0.0.1:<port> mock_suite_server.php
 *
 * It emulates, from ONE process (all engine base URLs point here):
 *   torrentds : GET /api/search   (JSON results + pagination; a result NAME
 *                                   carries <script>/entities and one row has a
 *                                   bogus infohash to prove it is dropped)
 *               GET /api/torrent/<ih> (JSON detail; file PATHS carry markup)
 *               GET /api/stats    (JSON metrics — exercises the JSON parser)
 *               GET /health       (JSON liveness)
 *   engines   : GET /healthz      (text "ok" liveness)
 *               GET /metrics      (Prometheus text — exercises the text parser,
 *                                   incl. a labelled series)
 *   onioncrawler control :
 *               POST /add         (records method/path/url to $MOCK_ADD_LOG and
 *                                   returns the submit_many counts JSON)
 *               GET /api/mirrors, GET /api/mirror-sets, POST /purge-set, POST /purge,
 *               POST /mirrors/pin (mirror sets; the POSTs need the Bearer
 *                                   token "mirror-token-0123456789")
 */

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path   = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$path   = is_string($path) ? $path : '/';

$IH1 = str_repeat('a', 40);   // valid 40-hex infohash
$IH2 = str_repeat('b', 40);   // valid 40-hex infohash

function send_json(mixed $obj, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($obj, JSON_UNESCAPED_SLASHES);
}

// ── liveness ────────────────────────────────────────────────────────────────
if ($path === '/healthz') {
    header('Content-Type: text/plain');
    echo 'ok';
    return true;
}
if ($path === '/health') {
    send_json(['status' => 'ok', 'torrents' => 1234, 'pending' => 5, 'uptime_seconds' => 42.5]);
    return true;
}

// ── metrics: Prometheus text (gitweb/onioncrawler/websearch) ──────────────────
if ($path === '/metrics') {
    header('Content-Type: text/plain; version=0.0.4; charset=utf-8');
    echo implode("\n", [
        '# HELP gitweb_requests_total total requests',
        '# TYPE gitweb_requests_total counter',
        'gitweb_requests_total 907',
        'gitweb_requests_in_flight 2',
        'gitweb_uptime_seconds 3600.5',
        'onioncrawler_pages 4096',
        'onioncrawler_hosts 128',
        'onioncrawler_frontier_queued 77',
        'websearch_docs 55000',
        'websearch_hosts 900',
        'websearch_searches_total 12345',
        // a labelled series — the base name must still resolve
        'http_requests_total{code="200"} 500',
        'not_a_number NaN',
    ]) . "\n";
    return true;
}

// ── metrics: JSON (torrentds /api/stats) ──────────────────────────────────────
if ($path === '/api/stats') {
    send_json([
        'torrents'   => 1234,
        'files'      => 56789,
        'total_size' => 9876543210,
        'pending'    => 5,
        'dht_nodes'  => 42,
    ]);
    return true;
}

// ── torrentds search ──────────────────────────────────────────────────────────
if ($path === '/api/search') {
    global $IH1, $IH2;
    send_json([
        'query'  => isset($_GET['q']) && is_string($_GET['q']) ? $_GET['q'] : '',
        'count'  => 3,
        'total'  => 42,
        'limit'  => isset($_GET['limit']) && is_numeric($_GET['limit']) ? (int) $_GET['limit'] : 25,
        'offset' => isset($_GET['offset']) && is_numeric($_GET['offset']) ? (int) $_GET['offset'] : 0,
        'results' => [
            [
                'infohash'   => $IH1,
                'name'       => 'Ubuntu <script>alert(1)</script> &amp; more',
                'total_size' => 1610612736,   // 1.5 GiB
                'file_count' => 3,
                'piece_count'=> 100,
                'seen_count' => 17,
                'category'   => 'software',
                'magnet'     => 'magnet:?xt=urn:btih:' . $IH1 . '&dn=whatever',
                'seeders'    => 12,
                'leechers'   => 3,
                'completed'  => 40,
                // Link-style fields (consumed by the federated web/onion parsers).
                'title'      => 'Ubuntu <script>alert(1)</script> download page',
                'url'        => 'http://example.com/ubuntu',
                'host'       => 'example.com',
                'snippet_html' => 'the <mark>ubuntu</mark> release &amp; notes',
                'snippet'    => 'the ubuntu release &amp; <b>notes</b>',
            ] + (isset($_GET['files']) ? [
                // Only when the client asks for files=N, as torrentds does.
                'first_seen' => 1700000000,
                'files'      => [
                    ['path' => 'ubuntu/ubuntu-24.04.iso', 'length' => 1610612000],
                    ['path' => 'ubuntu/<script>x</script>notes.txt', 'length' => 736],
                ],
            ] : []),
            [
                'infohash'   => $IH2,
                'name'       => 'Debian &lt;b&gt;netinst&lt;/b&gt;',
                'total_size' => 402653184,    // 384 MiB
                'file_count' => 1,
                'piece_count'=> 40,
                'seen_count' => 9,
                'category'   => 'software',
                'magnet'     => 'magnet:?xt=urn:btih:' . $IH2,
                'title'      => 'Debian &lt;b&gt;netinst&lt;/b&gt; mirror',
                'url'        => 'http://onion.example/deb',
                'host'       => 'onion.example',
                'snippet_html' => 'debian net installer',
                'snippet'    => 'debian net installer',
            ],
            [
                // Bogus infohash — the client MUST drop this row (no safe links).
                'infohash'   => 'not-a-real-infohash',
                'name'       => 'poisoned <img src=x onerror=alert(1)>',
                'total_size' => 1,
                'file_count' => 1,
                'seen_count' => 1,
                'category'   => 'other',
                'magnet'     => 'javascript:alert(1)',
                // A hostile link row: javascript: URL must be reduced to '#'.
                'title'      => 'poisoned <img src=x onerror=alert(1)> link',
                'url'        => 'javascript:alert(1)',
                'host'       => 'evil',
                'snippet_html' => 'x',
                'snippet'    => 'x',
            ],
        ],
    ]);
    return true;
}

// ── gitweb JSON API (module gitbrowse) ───────────────────────────────────────
// Hostile on purpose: a repository name the client must refuse, markup and
// control characters in text, an entry path that climbs out of the tree.
if ($path === '/repos.json') {
    send_json(['repos' => [
        ['name' => 'site.git', 'description' => "The site <script>x</script>\u{7}", 'bare' => true, 'last_commit_ts' => 1700000100],
        ['name' => '../etc', 'description' => 'escape', 'bare' => true, 'last_commit_ts' => 1],
        ['name' => 'old.git', 'description' => 'Old', 'bare' => true, 'last_commit_ts' => 1600000000],
    ]]);
    return true;
}
if ($path === '/site.git/blame.json') {
    if (($_GET['path'] ?? '') !== 'README.md') {
        send_json(['error' => 'no such path'], 404);
        return true;
    }
    send_json(['ref' => 'main', 'path' => 'README.md', 'truncated' => false, 'lines' => [
        ['n' => 1, 'sha' => str_repeat('c', 40), 'short' => 'cccccccc', 'author' => "ann\u{7}", 'ts' => 1700000100, 'text' => "\tindented <b>x</b>\u{1}"],
        ['n' => 2, 'sha' => 'not-a-sha', 'short' => 'x', 'author' => 'bob', 'ts' => 1, 'text' => 'dropped'],
        ['n' => 3, 'sha' => str_repeat('d', 40), 'short' => 'dddddddd', 'author' => 'bob', 'ts' => -5, 'text' => '  two spaces'],
    ]]);
    return true;
}
if ($path === '/site.git/releases.json') {
    send_json(['releases' => [
        ['name' => 'v2', 'annotated' => true, 'target' => str_repeat('e', 40), 'ts' => 1700000200, 'author' => 'ann',
         'subject' => "Two\nlines", 'notes' => "Notes <script>x</script>\n\n- item\u{1}"],
        ['name' => '--upload-pack=x', 'annotated' => false, 'target' => str_repeat('f', 40), 'ts' => 1, 'author' => 'x', 'subject' => 'evil', 'notes' => ''],
    ]]);
    return true;
}
if ($path === '/site.git/raw') {
    if (($_GET['path'] ?? '') !== 'README.md') {
        send_json(['error' => 'no such path'], 404);
        return true;
    }
    header('Content-Type: text/plain; charset=utf-8');
    echo "raw bytes\n";
    return true;
}
if ($path === '/site.git/archive') {
    header('Content-Type: application/gzip');
    echo gzencode('tar');
    return true;
}
if (preg_match('#^/site\.git/(summary|tree|blob|log|commit)\.json$#', $path, $gm) === 1) {
    $commit = ['sha' => str_repeat('c', 40), 'short' => 'ccccccc', 'author' => 'ann', 'ts' => 1700000100, 'subject' => "Fix <b>it</b>\nnow"];
    switch ($gm[1]) {
        case 'summary':
            send_json(['name' => 'site.git', 'description' => 'The site', 'default_branch' => 'main',
                       'branches' => ['main', '--upload-pack=x'], 'tags' => ['v1'], 'commit_count' => 7, 'commits' => [$commit]]);
            return true;
        case 'tree':
            if (($_GET['path'] ?? '') === 'README.md') {
                send_json(['error' => 'not a directory'], 400);
                return true;
            }
            send_json(['ref' => 'main', 'commit' => str_repeat('c', 40), 'path' => '', 'total' => 3, 'truncated' => false,
                       'entries' => [
                           ['name' => 'src', 'path' => 'src', 'type' => 'tree', 'mode' => '040000', 'size' => null],
                           ['name' => 'README.md', 'path' => 'README.md', 'type' => 'blob', 'mode' => '100644', 'size' => 12],
                           ['name' => 'up', 'path' => '../up', 'type' => 'blob', 'mode' => '100644', 'size' => 1],
                       ],
                       'readme' => ['name' => 'README.md', 'text' => "# Site\n<script>alert(1)</script>\u{1}", 'truncated' => false]]);
            return true;
        case 'blob':
            send_json(['ref' => 'main', 'path' => 'README.md', 'size' => 30, 'binary' => false, 'truncated' => false,
                       'text' => "line one\n\t<script>two</script>\u{8}\n"]);
            return true;
        case 'log':
            send_json(['ref' => 'main', 'page' => 1, 'has_more' => true, 'commits' => [$commit, ['sha' => 'zz', 'subject' => 'bad sha']]]);
            return true;
        default:
            send_json(['sha' => str_repeat('c', 40), 'short' => 'ccccccc', 'author_name' => 'ann', 'author_email' => 'a@x',
                       'author_date' => '2026-10-27T10:00:00+01:00', 'parents' => [str_repeat('d', 40), 'nope'],
                       'subject' => 'Fix it', 'body' => '', 'signed' => true, 'signature_verified' => true,
                       'diff' => "diff --git a/x b/x\n-old\n+new\n", 'diff_truncated' => false]);
            return true;
    }
}
if (preg_match('#^/[^/]+/(summary|tree|blob|log|commit)\.json$#', $path) === 1) {
    send_json(['error' => 'no such repository'], 404);
    return true;
}

// ── torrentds detail ──────────────────────────────────────────────────────────
if (str_starts_with($path, '/api/torrent/')) {
    global $IH1;
    $ih = strtolower(trim(substr($path, strlen('/api/torrent/')), '/'));
    if ($ih !== $IH1) {
        send_json(['error' => 'not found'], 404);
        return true;
    }
    send_json([
        'infohash'    => $IH1,
        'name'        => 'Ubuntu <script>alert(1)</script> &amp; more',
        'total_size'  => 1610612736,
        'file_count'  => 2,
        'seen_count'  => 17,
        'category'    => 'software',
        'piece_length'=> 262144,
        'first_seen'  => 1700000000,
        'last_seen'   => 1710000000,
        'has_torrent' => true,
        'torrent'     => '/torrent/' . $IH1 . '.torrent',
        'magnet'      => 'magnet:?xt=urn:btih:' . $IH1 . '&dn=whatever',
        'files'       => [
            ['path' => 'ubuntu/<script>evil.txt</script>', 'length' => 1048576],
            ['path' => 'ubuntu/install &amp; readme.txt',  'length' => 2048],
        ],
    ]);
    return true;
}

// ── torrentds .torrent files: IH1 a real one, IH2 an HTML page ────────────────
if (str_starts_with($path, '/torrent/')) {
    global $IH1, $IH2;
    if ($path === '/torrent/' . $IH1 . '.torrent') {
        header('Content-Type: application/x-bittorrent');
        echo 'd8:announce0:4:infod6:lengthi1e4:name4:test12:piece lengthi16384e6:pieces20:' . str_repeat('x', 20) . 'ee';
        return true;
    }
    if ($path === '/torrent/' . $IH2 . '.torrent') {
        header('Content-Type: text/html');
        echo '<html><script>alert(1)</script></html>';
        return true;
    }
    send_json(['error' => 'not found'], 404);
    return true;
}

// ── onioncrawler control: POST /add ───────────────────────────────────────────
if ($path === '/add') {
    if ($method !== 'POST') {
        send_json(['error' => 'method not allowed'], 405);
        return true;
    }
    $raw = file_get_contents('php://input');
    $raw = is_string($raw) ? $raw : '';
    // Repeated url= fields, as onioncrawler reads them (parse_str keeps only
    // the last one).
    $urls = [];
    foreach (explode('&', $raw) as $pair) {
        [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
        if ($k === 'url') {
            $urls[] = rawurldecode($v);
        }
    }
    $url = $urls[0] ?? '';

    // Record what we actually received so the test can assert "posts to /add".
    $log = getenv('MOCK_ADD_LOG');
    if (is_string($log) && $log !== '') {
        @file_put_contents($log, json_encode([
            'method' => $method,
            'path'   => $path,
            'url'    => $url,
        ], JSON_UNESCAPED_SLASHES));
    }

    // Seeds that make the mock answer like a busy engine.
    if (str_contains($url, 'busy')) {
        send_json(['error' => 'store writer unavailable; retry'], 503);
        return true;
    }
    if (str_contains($url, 'full')) {
        send_json(['error' => 'the seed queue is full until the crawl takes it in; retry later'], 503);
        return true;
    }
    // submit_many's aggregate counts: every seed queued, except one whose URL
    // says "dup" and one that is not an onion. "crawl" in the first seed
    // answers as onioncrawler does while a crawl holds the store.
    $dup = count(array_filter($urls, static fn (string $u): bool => str_contains($u, 'dup')));
    $bad = count(array_filter($urls, static fn (string $u): bool => !str_contains($u, '.onion')));
    send_json([
        'ok' => count($urls) - $dup - $bad, 'dup' => $dup, 'not-onion' => $bad, 'blocked' => 0,
        'capped' => 0, 'skipped' => 0,
        'results' => [['status' => 'ok', 'url' => $url]],
    ] + (str_contains($url, 'crawl') ? ['persisted' => false, 'queued_for_crawl' => true] : []),
        str_contains($url, 'crawl') ? 202 : 200);
    return true;
}

// ── blocklist control: onioncrawler POST /blocklist, torrentds POST /api/block ─
// ── onion mirror sets ───────────────────────────────────────────────────────
$MA = str_repeat('a', 56) . '.onion';
$MB = str_repeat('b', 56) . '.onion';
$MD = str_repeat('d', 56) . '.onion';
$mirrorSet = [
    'primary' => $MB, 'declared' => true, 'pinned' => false, 'contested' => false, 'clones' => 1,
    'members' => [
        ['host' => $MB, 'status' => 'primary', 'up' => true, 'last_ok' => 1700000000.5, 'listed_by' => 1, 'publishes_list' => true],
        ['host' => $MA, 'status' => 'mirror', 'up' => false, 'last_ok' => null, 'listed_by' => 1, 'publishes_list' => true, 'pinned' => true],
        ['host' => $MD, 'status' => 'clone', 'up' => true, 'last_ok' => 1700000100, 'listed_by' => 0, 'publishes_list' => false],
        // hostile rows: dropped by the client
        ['host' => '<b>x</b>.onion', 'status' => 'mirror', 'up' => true],
        ['host' => $MA, 'status' => 'boss'],
        'junk',
    ],
];
if ($path === '/api/mirrors') {
    $host = isset($_GET['host']) && is_string($_GET['host']) ? $_GET['host'] : '';
    send_json(['host' => $host, 'set' => in_array($host, [$MA, $MB, $MD], true) ? $mirrorSet : null, 'mirrors_txt' => null]);
    return true;
}
if ($path === '/api/mirror-sets') {
    $filter = $_GET['filter'] ?? '';
    send_json($filter === 'contested' ? ['total' => 0, 'sets' => []] : ['total' => 1, 'sets' => [$mirrorSet, ['members' => []]]]);
    return true;
}
// onioncrawler: the admin's lists, the seed file and removals; torrentds:
// removals. Hostile on purpose; the POSTs of /remove and /allow need the token.
$authOk = (isset($_SERVER['HTTP_AUTHORIZATION']) ? $_SERVER['HTTP_AUTHORIZATION'] : '') === 'Bearer mirror-token-0123456789';
if ($path === '/api/hosts') {
    send_json(['total' => 3, 'page' => 1, 'limit' => 50, 'hosts' => [
        ['host' => $MA, 'title' => "Market\x07 <i>home</i>", 'state' => 'active', 'reason' => null, 'pages' => 4, 'errors' => 0, 'up' => true, 'last_ok' => 1700000000.5],
        ['host' => 'evil<script>.onion', 'state' => 'active', 'pages' => 1],
        ['host' => $MB, 'state' => 'blocked', 'reason' => '<b>admin-removed</b>', 'pages' => -1, 'errors' => 2, 'up' => 'yes', 'last_ok' => null],
    ], 'echo' => ($_GET['state'] ?? '') . '|' . ($_GET['sort'] ?? '')]);
    return true;
}
if ($path === '/api/pages') {
    send_json(['total' => 1, 'pages' => [['url' => 'http://' . $MA . '/<i>x</i>', 'host' => $MA, 'title' => "A\x01 <b>page</b>", 'fetched_at' => 1700000000, 'status' => 200], ['url' => null]]]);
    return true;
}
if ($path === '/api/seeds') {
    send_json(['file' => true, 'seeds' => ['http://' . $MA . '/', '<s>', 5], 'queued_total' => 7, 'queued' => [
        ['url' => 'http://' . $MB . '/', 'status' => 'error', 'error' => '<b>host-blocked</b>', 'enqueued_at' => 1700000000.9],
        ['url' => '', 'status' => 'done'],
    ]]);
    return true;
}
if ($path === '/seeds/add' || $path === '/seeds/remove') {
    $raw = (string) file_get_contents('php://input');
    if (str_contains($raw, 'example.com')) {
        send_json(['error' => 'not an onion address'], 400);
    } elseif (str_contains($raw, 'big')) {
        send_json(['error' => 'too big'], 413);
    } else {
        send_json(['changed' => !str_contains($raw, 'again')]);
    }
    return true;
}
if ($path === '/api/removed') {
    if (isset($_GET['torrents'])) {
        send_json(['infohashes' => [$IH1, 'zz', strtoupper($IH2)]]);
    } else {
        send_json(['hosts' => [$MA, '<b>x</b>'], 'urls' => ['http://' . $MA . '/p', 9]]);
    }
    return true;
}
if ($path === '/remove' || $path === '/allow') {
    if (!$authOk) {
        send_json(['error' => 'auth required'], 401);
        return true;
    }
    $raw = (string) file_get_contents('php://input');
    $log = getenv('MOCK_MIRROR_LOG');
    if (is_string($log) && $log !== '') {
        @file_put_contents($log, json_encode(['path' => $path, 'body' => $raw], JSON_UNESCAPED_SLASHES));
    }
    send_json(['changed' => true, 'pages_removed' => $path === '/remove' ? 4 : 0]);
    return true;
}
if ($path === '/api/remove' && $method === 'POST') {
    $ih = $_GET['infohash'] ?? '';
    send_json($ih === $IH1 ? ['added' => true, 'gone' => true] : ['error' => 'not an infohash'], $ih === $IH1 ? 200 : 400);
    return true;
}

if ($path === '/purge-set' || $path === '/purge' || $path === '/mirrors/pin') {
    $authHdr = isset($_SERVER['HTTP_AUTHORIZATION']) && is_string($_SERVER['HTTP_AUTHORIZATION']) ? $_SERVER['HTTP_AUTHORIZATION'] : '';
    if ($method !== 'POST' || $authHdr !== 'Bearer mirror-token-0123456789') {
        send_json(['error' => 'unauthorized'], 401);
        return true;
    }
    $raw = file_get_contents('php://input');
    parse_str(is_string($raw) ? $raw : '', $fields);
    $log = getenv('MOCK_MIRROR_LOG');
    if (is_string($log) && $log !== '') {
        @file_put_contents($log, json_encode(['path' => $path, 'fields' => $fields], JSON_UNESCAPED_SLASHES));
    }
    if ($path === '/mirrors/pin') {
        send_json(['host' => $fields['host'] ?? '', 'pinned' => ($fields['pin'] ?? '') === '1', 'set' => $mirrorSet, 'committed' => true]);
        return true;
    }
    if ($path === '/purge') {
        send_json(['purged' => [['host' => $fields['host'] ?? '', 'pages_removed' => 2]], 'committed' => true]);
        return true;
    }
    send_json(['purged' => [
        ['host' => $MB, 'pages_removed' => 7], ['host' => $MA, 'pages_removed' => 0],
        ['host' => $MD, 'pages_removed' => 2], ['host' => 'evil<script>', 'pages_removed' => 99],
    ], 'committed' => true]);
    return true;
}

// onioncrawler GET /api/blocklist: the lists, behind the token (Bearer)
if ($path === '/api/blocklist') {
    $expected = getenv('MOCK_ADMIN_TOKEN');
    $expected = is_string($expected) && $expected !== '' ? $expected : 's3cr3t-token';
    $authHdr  = isset($_SERVER['HTTP_AUTHORIZATION']) && is_string($_SERVER['HTTP_AUTHORIZATION']) ? $_SERVER['HTTP_AUTHORIZATION'] : '';
    if ($authHdr !== 'Bearer ' . $expected) {
        send_json(['error' => 'auth required'], 401);
        return true;
    }
    send_json([
        'host'    => ['editable' => true, 'entries' => [str_repeat('e', 56) . '.onion']],
        'keyword' => ['editable' => true, 'entries' => ['bad words', '<script>', 42]],
        'media'   => ['editable' => false, 'entries' => []],
        'pattern' => ['editable' => true, 'entries' => ['url:/wp-admin/', '(broken']],
        'pattern_invalid' => [['entry' => '(broken', 'why' => "(broken: a '(' is not closed"], 'junk'],
        'host_md5_count' => 1234,
    ]);
    return true;
}

if ($path === '/blocklist' || $path === '/api/block') {
    if ($method !== 'POST') {
        send_json(['error' => 'method not allowed'], 405);
        return true;
    }
    $raw = file_get_contents('php://input');
    $raw = is_string($raw) ? $raw : '';
    parse_str($raw, $fields);
    $kind       = isset($fields['kind'])  && is_string($fields['kind'])  ? $fields['kind']  : '';
    $value      = isset($fields['value']) && is_string($fields['value']) ? $fields['value'] : '';
    $fieldToken = isset($fields['token']) && is_string($fields['token']) ? $fields['token'] : '';

    $hdrToken = isset($_SERVER['HTTP_X_ADMIN_TOKEN']) && is_string($_SERVER['HTTP_X_ADMIN_TOKEN']) ? $_SERVER['HTTP_X_ADMIN_TOKEN'] : '';
    $authHdr  = isset($_SERVER['HTTP_AUTHORIZATION']) && is_string($_SERVER['HTTP_AUTHORIZATION']) ? $_SERVER['HTTP_AUTHORIZATION'] : '';
    $bearer   = stripos($authHdr, 'Bearer ') === 0 ? trim(substr($authHdr, 7)) : '';

    $expected = getenv('MOCK_ADMIN_TOKEN');
    $expected = is_string($expected) && $expected !== '' ? $expected : 's3cr3t-token';

    $presented = $fieldToken !== '' ? $fieldToken : ($hdrToken !== '' ? $hdrToken : $bearer);

    // Record what arrived so the test can assert kind/value + the auth shapes.
    $log = getenv('MOCK_BLOCK_LOG');
    if (is_string($log) && $log !== '') {
        @file_put_contents($log, json_encode([
            'method'     => $method,
            'path'       => $path,
            'kind'       => $kind,
            'value'      => $value,
            'token'      => $presented,
            'via_field'  => $fieldToken === $expected,
            'via_header' => $hdrToken === $expected,
            'via_bearer' => $bearer === $expected,
        ], JSON_UNESCAPED_SLASHES));
    }

    if ($presented !== $expected) {
        send_json(['error' => 'forbidden'], 403);
        return true;
    }
    // A "dupe" value lets the test exercise the client's duplicate sniff.
    if (strtolower($value) === 'dupe') {
        send_json(['ok' => true, 'status' => 'duplicate', 'kind' => $kind, 'value' => $value]);
        return true;
    }
    // A pattern that does not compile is refused, with the engine's reason.
    if ($kind === 'pattern' && substr_count($value, '(') !== substr_count($value, ')')) {
        send_json(['error' => $value . ": a '(' is not closed\x01"], 400);
        return true;
    }
    if (($fields['op'] ?? '') === 'test') {
        send_json(['ok' => true, 'kind' => $kind, 'value' => $value, 'op' => 'test', 'pages_matching' => 12,
                   'sample' => ['http://a.onion/1', 'http://a.onion/2', 7]]);
        return true;
    }
    if (($fields['op'] ?? '') === 'remove') {
        send_json(['ok' => true, 'kind' => $kind, 'value' => $value, 'op' => 'remove', 'removed' => $value !== 'absent', 'pages_removed' => 0]);
        return true;
    }
    send_json(['ok' => true, 'status' => 'added', 'kind' => $kind, 'value' => $value, 'added' => true, 'pages_removed' => $path === '/blocklist' ? 3 : 0]);
    return true;
}

http_response_code(404);
echo 'not found';
return true;
