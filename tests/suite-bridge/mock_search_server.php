<?php
declare(strict_types=1);

/**
 * Tiny mock of the two Python search engines' JSON API, used only by
 * bridge_test.php. Run via:  php -S 127.0.0.1:<port> mock_search_server.php
 *
 * It returns ONE payload that carries BOTH engines' field spellings
 * (snippet_html + snippet, page_size + per_page) so the same mock exercises the
 * clear-web AND the onion client. The malicious fields (a <script>/<mark>
 * snippet and a javascript: URL) prove the sanitiser.
 */

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if ($path === '/healthz') {
    header('Content-Type: text/plain');
    echo 'ok';
    return true;
}

// The admin's lists of the index, and taking things out: hostile on purpose.
$json = static function (mixed $v): bool { header('Content-Type: application/json'); echo json_encode($v); return true; };
if ($path === '/api/hosts') {
    return $json(['total' => 120, 'page' => (int) ($_GET['page'] ?? 1), 'limit' => (int) ($_GET['limit'] ?? 50), 'hosts' => [
        ['host' => 'Coast.Test', 'title' => '<b>Coast</b> &amp; walks', 'pages' => 12, 'last_fetched' => 1700000000.7],
        ['host' => 'bad host<script>', 'pages' => 1, 'last_fetched' => 0],
        ['host' => 'b.example', 'pages' => -3, 'last_fetched' => 'x'],
        'nonsense',
    ], 'echo' => ($_GET['q'] ?? '') . '|' . ($_GET['sort'] ?? '')]);
}
if ($path === '/api/pages') {
    return $json(['total' => 2, 'page' => 1, 'limit' => 50, 'pages' => [
        ['url' => 'http://coast.test/<b>a</b>', 'title' => '<i>Walks</i> &amp; lights', 'fetched_at' => 1700000000, 'status' => 200],
        ['url' => 'javascript:alert(1)', 'title' => 'evil', 'fetched_at' => 1, 'status' => 200],
        ['url' => '', 'title' => 'no address'],
    ]]);
}
if ($path === '/api/seeds') {
    return $json(['seeds' => ['https://a.example/', '<script>x</script>', 7, '']]);
}
if ($path === '/api/excluded') {
    return $json(['hosts' => ['Reddit.com', 'bad host'], 'urls' => ['https://ex.com/p', ['x']]]);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($path, ['/api/seeds/remove', '/api/exclude', '/api/allow'], true)) {
    $q = (string) ($_SERVER['QUERY_STRING'] ?? '');
    if ($path === '/api/seeds/remove') {
        return $json(['removed' => substr_count($q, 'url=')]);
    }
    if (str_contains($q, 'host=bad')) {
        http_response_code(400);
        return $json(['error' => 'not a host']);
    }
    return $json(['changed' => true, 'seeds_removed' => $path === '/api/exclude' && str_contains($q, 'host=') ? 2 : 0]);
}

// Asking for a crawl run.
if ($path === '/api/crawl-now' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    echo json_encode(['requested' => 1700000900, 'already' => false]);
    return true;
}
// SearXNG's JSON answer (the Other engines tab): hostile on purpose.
if ($path === '/search' && ($_GET['format'] ?? '') === 'json') {
    header('Content-Type: application/json');
    if (($_GET['q'] ?? '') === 'silence') {
        echo json_encode(['results' => [], 'unresponsive_engines' => [['google', 'CAPTCHA'], ['', 'x'], ['bing', '<b>timeout</b>']],
            'suggestions' => ['a', '<i>b</i>']]);
        return true;
    }
    echo json_encode(['query' => $_GET['q'] ?? '', 'pageno' => (int) ($_GET['pageno'] ?? 1), 'results' => [
        ['url' => 'https://a.example/x', 'title' => '<b>A</b> &amp; co', 'content' => 'see <script>x</script>here',
         'engine' => 'google', 'engines' => ['google', 'bing', 'google'], 'publishedDate' => '2026-11-02T10:00:00'],
        ['url' => 'javascript:alert(1)', 'title' => 'evil', 'engine' => 'evil'],
        ['url' => 'https://a.example/x', 'title' => 'again', 'engine' => 'brave'],
        ['url' => 'http://b.example/', 'title' => '', 'content' => '', 'engine' => 'wikipedia', 'publishedDate' => 'yesterday'],
    ], 'unresponsive_engines' => [['google', 'CAPTCHA']], 'suggestions' => []]);
    return true;
}

// The clear-web engine's image vertical and crawl report: hostile on purpose.
if ($path === '/api/images') {
    header('Content-Type: application/json');
    echo json_encode(['query' => $_GET['q'] ?? '', 'page' => (int) ($_GET['page'] ?? 1), 'limit' => (int) ($_GET['limit'] ?? 30),
        'has_more' => true, 'results' => [
            ['src' => 'https://img.example/a.png', 'alt' => '<b>A</b> &amp; boat', 'title' => '', 'page_url' => 'https://img.example/p', 'host' => 'Img.Example'],
            ['src' => 'javascript:alert(1)', 'alt' => 'evil', 'title' => '', 'page_url' => 'https://img.example/p', 'host' => 'img.example'],
            ['src' => 'https://img.example/b.png', 'alt' => '', 'title' => '', 'page_url' => 'data:text/html,x', 'host' => 'img.example'],
            ['src' => 'https://img.example/dir/c.jpg', 'alt' => '', 'title' => '', 'page_url' => 'https://img.example/q', 'host' => 'bad host'],
        ]]);
    return true;
}
// Reached as "localhost", the mock plays an engine from before the crawl
// report: /api/crawl is an ordinary 404 page.
if ($path === '/api/crawl' && str_starts_with((string) ($_SERVER['HTTP_HOST'] ?? ''), 'localhost')) {
    http_response_code(404);
    echo '<html>not found</html>';
    return true;
}
if ($path === '/api/crawl') {
    header('Content-Type: application/json');
    echo json_encode(['seeds' => 3, 'requested' => 1700000900, 'last' => ['started' => 1700000000, 'finished' => 1700000600, 'error' => '',
        'seeded' => 3, 'fetched' => 40, 'indexed' => 35, 'errors' => 2, 'robots_blocked' => 1, 'unchanged' => 0, 'docs' => 1234,
        'https_via' => '/nix/store/x-curl/bin/curl<i>',
        'problems' => [['host' => 'news.example', 'errors' => 2, 'robots' => 0, 'example_url' => 'https://news.example/',
                        'example' => '<i>tls</i>: SSL certificate problem'], ['host' => '', 'errors' => 1]]]]);
    return true;
}

// The clear-web engine's site report and cached text: hostile on purpose.
if ($path === '/api/site') {
    header('Content-Type: application/json');
    if (($_GET['host'] ?? '') !== 'example.com') {
        http_response_code(404);
        echo '{"error":"not indexed"}';
        return true;
    }
    echo json_encode(['host' => 'example.com', 'pages' => 12, 'first_fetched' => 1700000000.5, 'last_fetched' => 1700100000,
        'authority' => 7.5, 'languages' => [['lang' => 'en<b>', 'count' => 10]],
        'top_pages' => [['url' => 'https://example.com/a', 'title' => '<script>x</script>A', 'fetched_at' => 1700000000],
                        ['url' => 'javascript:alert(1)', 'title' => 'evil', 'fetched_at' => 1]],
        'inbound_links' => 3, 'linked_from' => [['host' => 'b.example', 'count' => 2], ['host' => 'bad host/..', 'count' => 1]],
        'outbound_links' => 1, 'links_to' => [['host' => 'C.Example', 'count' => 1]], 'partial' => false]);
    return true;
}
if ($path === '/api/seed') {
    header('Content-Type: application/json');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(404);
        echo '{"error":"not found"}';
        return true;
    }
    parse_str((string) ($_SERVER['QUERY_STRING'] ?? ''), $qs);
    $raw = $_SERVER['QUERY_STRING'] ?? '';
    preg_match_all('/(?:^|&)url=([^&]*)/', $raw, $mm);
    $urls = array_map('rawurldecode', $mm[1]);
    $queued = array_values(array_filter($urls, static fn($u) => str_starts_with($u, 'http')));
    $refused = array_values(array_diff($urls, $queued));
    echo json_encode(['queued' => $queued, 'known' => [], 'refused' => array_map(static fn($u) => "<b>{$u}</b>", $refused)]);
    return true;
}
if ($path === '/api/explore') {
    header('Content-Type: application/json');
    echo json_encode(['seed' => (int) ($_GET['seed'] ?? 0), 'sites' => [
        ['host' => 'small.example', 'url' => 'https://small.example/', 'title' => 'Small <i>site</i>', 'description' => 'd', 'pages' => 3, 'quality' => 0.9],
        ['host' => 'evil.example', 'url' => 'javascript:alert(1)', 'title' => 'x', 'description' => '', 'pages' => 1, 'quality' => 1],
        ['host' => 'bad host', 'url' => 'https://ok.example/', 'title' => 'x', 'description' => '', 'pages' => 1, 'quality' => null],
    ]]);
    return true;
}
if ($path === '/api/exchange/status') {
    header('Content-Type: application/json');
    echo json_encode(['publishing' => true, 'key' => str_repeat('ab', 32), 'pulling' => true, 'peers' => [
        ['name' => 'Peer <i>One</i>', 'key' => str_repeat('cd', 32), 'url' => 'http://peerone.onion', 'docs' => 12,
         'last_try' => 1700000100, 'last_ok' => 1700000000, 'last_error' => ''],
        ['name' => 'bad key', 'key' => 'nothex', 'url' => 'x'],
        ['name' => 'Two', 'key' => str_repeat('ef', 32), 'url' => 'http://two.onion', 'docs' => -3,
         'last_try' => 5, 'last_ok' => 0, 'last_error' => 'HTTP <b>503</b>'],
    ]]);
    return true;
}
if ($path === '/api/cached') {
    header('Content-Type: application/json');
    if (($_GET['url'] ?? '') !== 'https://example.com/a') {
        http_response_code(404);
        echo '{"error":"not indexed"}';
        return true;
    }
    echo json_encode(['url' => 'https://example.com/a', 'title' => 'A &amp; B', 'description' => '',
        'text' => "First line <script>steal()</script>\u{7}\n\nSecond", 'truncated' => true, 'fetched_at' => 1700000000, 'lang' => 'en']);
    return true;
}

if ($path !== '/api/search') {
    http_response_code(404);
    echo 'not found';
    return true;
}

$q = isset($_GET['q']) && is_string($_GET['q']) ? $_GET['q'] : '';

// Special case: prove the "non-JSON body" branch degrades gracefully.
if ($q === 'html') {
    header('Content-Type: text/html');
    echo '<html><body>totally not json</body></html>';
    return true;
}

$page = isset($_GET['page']) && is_numeric($_GET['page']) ? (int) $_GET['page'] : 1;

$payload = [
    'query'     => $q,
    'page'      => $page,
    'page_size' => 10,   // clear-web spelling
    'per_page'  => 10,   // onion spelling
    'total'     => 35,
    'more'      => false, // onioncrawler: grouped mirrors, no next page
    'results'   => [
        [
            'url'          => 'https://example.com/a',
            'title'        => 'Hello <b>World</b> &amp; friends',
            'host'         => 'example.com',
            'snippet_html' => 'an intro <mark>hello</mark> and &lt;script&gt;alert(1)&lt;/script&gt; tail',
            'snippet'      => 'an intro <mark>hello</mark> and &lt;script&gt;alert(1)&lt;/script&gt; tail',
            // onioncrawler's grouped mirrors: the same page at other addresses.
            'mirrors'      => ['http://mirror-one.onion/a', 'javascript:alert(1)', '<b>http://two.onion/a</b>', 42],
            // onioncrawler's mirror sets: listed by the site, with an
            // unlisted copy filed apart.
            'mirror_status' => 'primary',
            'mirror_of'     => null,
            'clones'        => ['http://clone.onion/a', '<i>javascript:alert(2)</i>'],
        ],
        [
            'url'          => 'javascript:alert(document.cookie)',
            'title'        => 'evil result',
            'host'         => 'evil',
            'snippet_html' => '<script>steal()</script>plain',
            'snippet'      => '<script>steal()</script>plain',
            // a page a trusted peer crawled (websearch's index exchange)
            'peer'         => '<b>Peer</b> One',
        ],
    ],
];

// The onion client asks for grouped mirrors: give it a clone and a result
// with nonsense in the mirror-set fields as well.
if (isset($_GET['collapse'])) {
    array_push($payload['results'],
        [
            'url'           => 'http://' . str_repeat('c', 56) . '.onion/login',
            'title'         => 'Sign in',
            'host'          => str_repeat('c', 56) . '.onion',
            'snippet'       => 'sign in',
            'mirror_status' => 'clone',
            'mirror_of'     => str_repeat('A', 56) . '.onion',
        ],
        [
            'url'           => 'http://x.onion/',
            'title'         => 'odd',
            'host'          => 'x.onion',
            'snippet'       => '',
            'mirror_status' => 'boss<script>',
            'mirror_of'     => 'not an onion',
        ]
    );
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode($payload, JSON_UNESCAPED_SLASHES);
return true;
