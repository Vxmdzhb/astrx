<?php
declare(strict_types=1);

/**
 * Search: the sections Admin → Search switches, and blog posts in "This site".
 *
 *   1. SearchSections: what the config says, cleaned; the default tab falls
 *      back to one that is on; the kinds "This site" searches.
 *   2. Every engine page obeys its switch (it asks SearchSections), and the
 *      Search page and Admin → Search use it.
 *   3. With a database: blog posts are crawled and found live, public ones
 *      only, with their Markdown as words; a hidden post drops out of
 *      the index on revalidation; a search that the index misses entirely
 *      still finds the post live.
 *
 * Part 3 needs MariaDB/MySQL (ASTRX_TEST_DB_* or DB_*) and works in a scratch
 * database of its own, dropped afterwards; without one it is skipped.
 *
 * Run:  php tests/search_sections_test.php
 */

use AstrX\Config\Config;
use AstrX\Module\ModuleRegistry;
use AstrX\Result\DiagnosticsCollector;
use AstrX\Routing\CurrentUrl;
use AstrX\Routing\UrlGenerator;
use AstrX\I18n\Translator;
use AstrX\Search\SearchSections;
use AstrX\Search\SearchSources;
use AstrX\Search\SiteSearchService;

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

function env(string $name): string
{
    $v = getenv('ASTRX_TEST_' . $name);
    if ($v === false || $v === '') {
        $v = getenv($name);
    }
    return $v === false ? '' : $v;
}

echo "1. SearchSections\n";
$s = new SearchSections();
check('everything is on by default', $s->isOn('site') && $s->isOn('web') && $s->kinds() === SearchSections::KINDS);
check('the default tab is This site', $s->default() === 'site' && $s->defaultOf(['site', 'web']) === 'site');
$s->setOff([' Torrents', 'onion', 'onion', 'Bad Key!', 7]);
check('off: lower-cased, valid keys, once each', $s->off() === ['torrents', 'onion'], var_export($s->off(), true));
check('a section that is off is off', !$s->isOn('torrents') && !$s->isOn('onion') && $s->isOn('web'));
check('their modules\' pages are closed; the git browser never is',
    $s->closedModules() === ['onionsearch', 'torrentsearch'] && !in_array('gitbrowse', SearchSections::MODULE_OF, true));
$s->setDefault('web');
check('the default is kept when it is on', $s->defaultOf(['site', 'web']) === 'web');
check('…else the first tab that is on', $s->defaultOf(['git', 'site']) === 'git');
check('…and This site when nothing is on', $s->defaultOf([]) === 'site');
$s->setDefault('<script>');
check('a default that is not a key is This site', $s->default() === 'site');
$s->setKindsOff(['comments', 'chat', 'BLOG']);
check('kinds off: only known kinds', $s->kindsOff() === ['comments', 'blog'], var_export($s->kindsOff(), true));
check('the kinds This site searches', $s->kinds() === ['news', 'pages', 'board'] && !$s->kindIsOn('blog') && $s->kindIsOn('news'));
check('every kind of SearchSources can be switched', SearchSections::KINDS === SearchSources::TYPES);
check('the Search page offers every kind', array_slice(SiteSearchService::TYPES, 1) === SearchSources::TYPES);

echo "\n2. The pages obey the switches\n";
$vendor = dirname(__DIR__) . '/vendor/astrx/';
foreach ([
    'module-websearch/Controller/WebSearchController.php'      => 'web',
    'module-websearch/Controller/WebExploreController.php'     => 'web',
    'module-websearch/Controller/WebPrefsController.php'       => 'web',
    'module-websearch/Controller/WebSubmitController.php'      => 'web',
    'module-onionsearch/Controller/OnionSearchController.php'  => 'onion',
    'module-torrentsearch/Controller/TorrentSearchController.php' => 'torrents',
    'module-torrentsearch/Controller/TorrentFileController.php'   => 'torrents',
] as $file => $key) {
    $src = (string) file_get_contents($vendor . $file);
    $handle = substr($src, (int) strpos($src, 'public function handle'), 400);
    check(basename($file) . " answers not found when '{$key}' is off",
        str_contains($handle, "\$this->sections->isOn('{$key}')") && str_contains($handle, 'notFound()'));
}
$page = (string) file_get_contents($vendor . 'module-search/Controller/SiteSearchController.php');
check('the Search page drops tabs that are off', str_contains($page, '$this->sections->isOn($key)'));
check('…and is not found with none on', str_contains($page, "if (\$available === []) {\n            return \$this->notFound();"));
// An external bang leaves by a page of ours that moves on (Refresh), never by
// a redirect: a browser holds a form's redirects to form-action 'self', and
// Chrome and Firefox refused every external bang.
check('an external bang leaves by a Refresh page, not a redirect',
    preg_match('/external\(\)\[\$bang\[.name.\]\]\) && \$bang\[.rest.\] !== \'\'\) \{\s+\$this->leaveFor\(/', $page) === 1
    && str_contains($page, "->set('Refresh', '0; url=' . \$to)"));
$admin = (string) file_get_contents($vendor . 'module-search/Controller/AdminSearchController.php');
check('Admin → Search saves the sections, gated on config.system',
    str_contains($admin, "'save_sections'") && preg_match('/function saveSections.*?CONFIG_SYSTEM.*?SearchSections/s', $admin) === 1);

echo "\n3. Blog posts, with a database\n";
$host = env('DB_HOST');
if ($host === '') {
    echo "  skip - no database (set DB_HOST, DB_USER, DB_PASS)\n";
} else {
    $dsn = 'mysql:host=' . $host . ';port=' . (env('DB_PORT') ?: '3306') . ';charset=utf8mb4';
    $pdo = new PDO($dsn, env('DB_USER'), env('DB_PASS') ?: env('DB_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    $scratch = 'astrx_search_sections_test';
    $pdo->exec("DROP DATABASE IF EXISTS {$scratch}");
    $pdo->exec("CREATE DATABASE {$scratch}");
    $pdo->exec("USE {$scratch}");
    register_shutdown_function(static fn () => $pdo->exec("DROP DATABASE IF EXISTS {$scratch}"));

    $file = tempnam(sys_get_temp_dir(), 'astrx_routing_') . '.php';
    file_put_contents($file, '<?php return ' . var_export(['Routing' => ['url_rewrite' => true]], true) . ';');
    $config = new Config(new DiagnosticsCollector(), $file);
    unlink($file);
    $current = new CurrentUrl();
    $current->set('lang', 'en');
    $sources = new SearchSources($pdo, new UrlGenerator($config, $current), new Translator(new DiagnosticsCollector()));

    check('no blog table: nothing, and no error',
        $sources->crawlBlog(0, 10) === [] && $sources->liveBlog('%x%', 10, 0) === []);

    $pdo->exec('CREATE TABLE `user` (`id` BINARY(16) PRIMARY KEY, `username` VARCHAR(64), `display_name` VARCHAR(64)) ENGINE=InnoDB');
    $sqlDir = dirname(__DIR__) . '/vendor/astrx/module-content/resources/sql/';
    foreach (['migrate_zz_content_module.sql', 'migrate_zz_content_visibility.sql', 'migrate_zzzzzzzz_content_blog.sql'] as $f) {
        $sql = (string) preg_replace('/^\s*--.*$/m', '', (string) file_get_contents($sqlDir . $f));
        foreach (explode(';', $sql) as $stmt) {
            if (preg_match('/^\s*(CREATE TABLE IF NOT EXISTS `content_|ALTER TABLE `content_page`)/', $stmt) === 1) {
                $pdo->exec($stmt);
            }
        }
    }
    $ins = $pdo->prepare('INSERT INTO content_page (slug, title, summary, body, visible, visibility, publish_at, post_date)
                          VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $ins->execute(['garden', 'The garden', '', "# Tomatoes\n\nSee [[seeds|the seed list]] and **compost**.", 1, 'public', null, '2026-05-01']);
    $ins->execute(['draft', 'A draft about tomatoes', '', 'tomatoes', 0, 'public', null, null]);
    $ins->execute(['secret', 'Private tomatoes', '', 'tomatoes', 1, 'private', null, null]);
    $ins->execute(['hidden-link', 'Unlisted tomatoes', '', 'tomatoes', 1, 'unlisted', null, null]);
    $ins->execute(['later', 'Tomatoes next year', '', 'tomatoes', 1, 'public', time() + 86400, null]);
    $ins->execute(['seeds', 'Seeds', 'Which seeds we keep.', 'tomato seeds_list', 1, 'public', null, null]);

    $crawl = $sources->crawlBlog(0, 10);
    $slugs = array_map(static fn(array $d): string => basename($d['url']), $crawl);
    check('crawled: public, published posts only', $slugs === ['garden', 'seeds'], implode(',', $slugs));
    check('the post\'s address is the blog\'s, then its slug', str_starts_with($crawl[0]['url'], '/en/') && str_ends_with($crawl[0]['url'], '/garden'), $crawl[0]['url']);
    check('indexed as words: links, headings and emphasis gone, underscores kept',
        str_contains($crawl[0]['body'], 'See the seed list and compost.') && !str_contains($crawl[0]['body'], '#')
        && str_contains($crawl[1]['body'], 'seeds_list'), $crawl[0]['body']);
    check('its time is its date', $crawl[0]['doc_time'] === (int) $pdo->query("SELECT UNIX_TIMESTAMP('2026-05-01')")->fetchColumn());
    check('paged by id', count($sources->crawlBlog($crawl[0]['ref_id'], 10)) === 1);

    $live = $sources->liveBlog('%tomato%', 10, 0);
    check('found live: public, published posts only', array_column($live, 'title') === ['The garden', 'Seeds'] || array_column($live, 'title') === ['Seeds', 'The garden'],
        implode(',', array_column($live, 'title')));
    check('the summary is the excerpt when there is one',
        in_array('Which seeds we keep.', array_column($live, 'excerpt'), true));
    check('live, only what is newer than the cutoff', $sources->liveBlog('%tomato%', 10, time() + 3600) === []);

    $hits = [['type' => 'blog', 'ref_id' => $crawl[0]['ref_id'], 'title' => '', 'excerpt' => '', 'url' => '', 'time' => 0]];
    check('revalidated: a public post stays', count($sources->revalidate($hits)) === 1);
    $pdo->exec("UPDATE content_page SET visibility = 'private' WHERE slug = 'garden'");
    check('…a post made private since the crawl drops out', $sources->revalidate($hits) === []);
    $pdo->exec("UPDATE content_page SET visibility = 'public' WHERE slug = 'garden'");

    // An index from before the blog was searched: it holds other things, and
    // nothing about the garden. The search still finds the post, live.
    $pdo->exec((string) preg_replace('/^\s*--.*$/m', '', (string) file_get_contents(
        dirname(__DIR__) . '/vendor/astrx/module-search/resources/sql/schema/0320_search_index_tables.sql')));
    $pdo->exec("INSERT INTO search_index (doc_type, ref_id, title, body, url, doc_time, indexed_at)
                VALUES ('news', 1, 'Old news', 'nothing here', '/en/main#news_1', 0, NOW() + INTERVAL 1 DAY)");
    $pdo->exec('CREATE TABLE news (id INT PRIMARY KEY, title VARCHAR(255), content TEXT, hidden TINYINT, created_at TIMESTAMP)');
    $pdo->exec("INSERT INTO news VALUES (1, 'Old news', 'nothing here', 0, NOW())");
    $pdo->exec('CREATE TABLE comment (id INT PRIMARY KEY, page_id INT, content TEXT, hidden TINYINT, created_at TIMESTAMP)');
    $pdo->exec('CREATE TABLE page (id INT PRIMARY KEY, url_id VARCHAR(64), i18n TINYINT, file_name VARCHAR(64), template TINYINT, hidden TINYINT)');
    $pdo->exec('CREATE TABLE page_meta (page_id INT, title VARCHAR(255), description VARCHAR(255))');
    $pdo->exec('CREATE TABLE page_robots (page_id INT, `index` TINYINT)');
    $pdo->exec('CREATE TABLE board (id INT PRIMARY KEY, slug VARCHAR(16), active TINYINT)');
    $pdo->exec('CREATE TABLE board_post (id INT PRIMARY KEY, board_id INT, thread_id INT, `no` INT, subject VARCHAR(255), body_raw TEXT, body_html TEXT, banned TINYINT, created_at TIMESTAMP)');

    $registry = new ModuleRegistry($config, new AstrX\Injector\Injector(), []);
    $search = new SiteSearchService($pdo, $sources, $registry);
    $res = $search->search('compost', 'all', 20);
    if (!$res->isOk()) {
        foreach ($res->diagnostics() as $d) { echo '  ', var_export($d, true), "\n"; }
    }
    $r = $res->unwrap();
    check('a stale index that misses it: still found live', array_column($r, 'title') === ['The garden'], var_export($r, true));
    $r = $search->search('compost', 'all', 20, ['news', 'pages'])->unwrap();
    check('…but not when the admin left blog posts out', $r === []);
    $pdo->exec("INSERT INTO page VALUES (5, 'onionsearch', 0, 'onion_search', 1, 0), (6, 'seeds', 0, 'seeds', 1, 0)");
    $pdo->exec("ALTER TABLE page ADD COLUMN module VARCHAR(64) NULL");
    $pdo->exec("UPDATE page SET module = 'onionsearch' WHERE id = 5");
    $pdo->exec("INSERT INTO page_meta VALUES (5, 'Onion search', 'Search onion seeds'), (6, 'Seed page', 'All about seeds')");
    $titles = static fn(array $r): array => array_column($r, 'title');
    $r = $search->search('seeds', 'pages', 20)->unwrap();
    check('pages found while their tab is on', in_array('Onion search', $titles($r), true), implode(',', $titles($r)));
    $r = $search->search('seeds', 'pages', 20, null, ['onionsearch'])->unwrap();
    check('…the closed module\'s page is not a result, the others still are',
        !in_array('Onion search', $titles($r), true) && in_array('Seed page', $titles($r), true), implode(',', $titles($r)));
    $r = $search->search('seeds', 'blog', 20)->unwrap();
    check('"Search in: Blog posts" finds only posts', $r !== [] && array_unique(array_column($r, 'type')) === ['blog']);
}

echo "\n{$PASS} passed, {$FAIL} failed\n";
exit($FAIL === 0 ? 0 : 1);
