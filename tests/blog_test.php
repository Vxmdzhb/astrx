<?php
declare(strict_types=1);

/**
 * The blog (module-content).
 *
 *   1. Tags as typed, excerpts, reading time, YYYY-MM-DD.
 *   2. With a database: the list is pinned-then-newest, paged; a tag, a
 *      month and words filter it; drafts, private and unlisted posts stay
 *      out; the tag cloud and the months; older/newer and related posts; a
 *      renamed post's old slug leads to the new one; reads are counted.
 *
 * Part 2 needs MariaDB/MySQL (ASTRX_TEST_DB_* or DB_*) and works in a scratch
 * database of its own, dropped afterwards; without one it is skipped.
 *
 * Run:  php tests/blog_test.php
 */

use AstrX\Content\ContentPageRepository;
use AstrX\Content\ContentService;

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

echo "1. Tags, excerpts, reading time, dates\n";
check('tags: trimmed, lower-cased, de-duplicated, cleaned',
    ContentService::parseTags(' Tor, release  notes ,tor,<b>x</b>, , Ünicode!') === ['tor', 'release notes', 'bxb', 'ünicode']);
check('tags: at most 12', count(ContentService::parseTags(implode(',', range(1, 30)))) === 12);
$svc = (new ReflectionClass(ContentService::class))->newInstanceWithoutConstructor();
check('an excerpt is the summary when there is one', $svc->excerpt(['summary' => ' Short. ', 'body' => 'long']) === 'Short.');
check('…else the text without its markup',
    $svc->excerpt(['summary' => '', 'body' => "# Title\n\n- **Bold** see [[a-post]] and [[b|the B]], [x](http://y).\n```\ncode\n```"])
    === 'Title Bold see a-post and the B, x.');
$cut = $svc->excerpt(['summary' => '', 'body' => str_repeat('word ', 200)], 50);
check('…cut with an ellipsis', str_ends_with($cut, 'word…') && mb_strlen($cut) <= 51, $cut);
check('reading time: 200 words a minute, at least one',
    ContentService::readingMinutes(str_repeat('a ', 1000)) === 5 && ContentService::readingMinutes('') === 1);
check('a day is YYYY-MM-DD', ContentService::day('2026-12-06 13:45:00') === '2026-12-06' && ContentService::day('') === '');

echo "2. The list, with a database\n";
$host = env('DB_HOST');
if ($host === '') {
    echo "  skip - no database (set DB_HOST, DB_USER, DB_PASS)\n";
} else {
    $dsn = 'mysql:host=' . $host . ';port=' . (env('DB_PORT') ?: '3306') . ';charset=utf8mb4';
    $pdo = new PDO($dsn, env('DB_USER'), env('DB_PASS') ?: env('DB_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    $scratch = 'astrx_blog_test';
    $pdo->exec("DROP DATABASE IF EXISTS {$scratch}");
    $pdo->exec("CREATE DATABASE {$scratch}");
    $pdo->exec("USE {$scratch}");
    register_shutdown_function(static fn () => $pdo->exec("DROP DATABASE IF EXISTS {$scratch}"));
    $pdo->exec('CREATE TABLE `user` (`id` BINARY(16) PRIMARY KEY, `username` VARCHAR(64), `display_name` VARCHAR(64)) ENGINE=InnoDB');
    $sqlDir = dirname(__DIR__) . '/vendor/astrx/module-content/resources/sql/';
    foreach (['migrate_zz_content_module.sql', 'migrate_zz_content_visibility.sql', 'migrate_zzzzzzzz_content_blog.sql'] as $f) {
        $sql = (string) preg_replace('/^\s*--.*$/m', '', (string) file_get_contents($sqlDir . $f));
        foreach (explode(';', $sql) as $stmt) {
            if (preg_match('/^\s*(CREATE TABLE IF NOT EXISTS `content_|ALTER TABLE `content_page`|UPDATE `content_page` SET `post_date`)/', $stmt) === 1) {
                $pdo->exec($stmt);
            }
        }
    }
    $author = str_repeat('a', 32);
    $pdo->exec("INSERT INTO `user` VALUES (UNHEX('{$author}'), 'ash', 'Ash')");
    $repo = new ContentPageRepository($pdo);
    $save = static function (string $slug, string $date, array $tags, array $more = []) use ($repo, $author): int {
        $id = $repo->save(0, $slug, ucfirst($slug), $more['body'] ?? "Text of {$slug}.", $more['visible'] ?? true,
            $more['visibility'] ?? 'public', null, null,
            ['post_date' => $date . ' 12:00:00', 'pinned' => $more['pinned'] ?? false, 'author' => $author])->unwrap();
        $repo->setTags($id, $tags);
        return $id;
    };
    $a = $save('alpha', '2026-10-05', ['tor', 'news']);
    $b = $save('beta', '2026-11-20', ['tor']);
    $c = $save('gamma', '2026-12-01', ['news'], ['pinned' => true]);
    $d = $save('delta', '2026-12-03', ['tor', 'mirrors'], ['body' => 'Onion mirrors, and see [[beta]].']);
    $save('draft', '2026-12-05', ['tor'], ['visible' => false]);
    $save('members', '2026-12-04', ['tor'], ['visibility' => 'private']);
    $save('hidden', '2026-12-04', ['tor'], ['visibility' => 'unlisted']);
    $now = time();
    $slugs = static fn (array $rows): string => implode(',', array_map(static fn (array $p): string => $p['slug'], $rows));

    check('pinned first, then newest; drafts, members-only and unlisted out',
        $slugs($repo->posts(false, $now, [], 10, 0)->unwrap()) === 'gamma,delta,beta,alpha', $slugs($repo->posts(false, $now, [], 10, 0)->unwrap()));
    check('a member also sees members-only posts', str_contains($slugs($repo->posts(true, $now, [], 10, 0)->unwrap()), 'members'));
    check('paged', $slugs($repo->posts(false, $now, [], 2, 2)->unwrap()) === 'beta,alpha' && $repo->countPosts(false, $now, [])->unwrap() === 4);
    check('a tag', $slugs($repo->posts(false, $now, ['tag' => 'tor'], 10, 0)->unwrap()) === 'delta,beta,alpha');
    check('a month', $slugs($repo->posts(false, $now, ['month' => '2026-12'], 10, 0)->unwrap()) === 'gamma,delta'
        && $slugs($repo->posts(false, $now, ['month' => '2026-11'], 10, 0)->unwrap()) === 'beta');
    check('words (all of them)', $slugs($repo->posts(false, $now, ['q' => 'onion MIRRORS'], 10, 0)->unwrap()) === 'delta'
        && $repo->posts(false, $now, ['q' => 'onion nothing'], 10, 0)->unwrap() === []);
    check('a % in the words is a percent sign', $repo->posts(false, $now, ['q' => '%'], 10, 0)->unwrap() === []);
    $row = $repo->byId($d)->unwrap();
    check('a post knows its author and date', $row !== null && $row['author_name'] === 'Ash' && $row['post_date'] === '2026-12-03 12:00:00');
    check('the tag cloud, most used first', $repo->tagCloud(false, $now)->unwrap() === [
        ['tag' => 'tor', 'count' => 3], ['tag' => 'news', 'count' => 2], ['tag' => 'mirrors', 'count' => 1]]);
    check('the months', $repo->archive(false, $now)->unwrap() === [
        ['month' => '2026-12', 'count' => 2], ['month' => '2026-11', 'count' => 1], ['month' => '2026-10', 'count' => 1]]);
    [$older, $newer] = $repo->neighbours($b, '2026-11-20 12:00:00', false, $now)->unwrap();
    check('older and newer skip what the reader cannot see', ($older['slug'] ?? '') === 'alpha' && ($newer['slug'] ?? '') === 'gamma');
    check('related: sharing tags, the most first', $slugs($repo->related($d, false, $now, 5)->unwrap()) === 'beta,alpha');
    check('backlinks', $slugs($repo->backlinks($b, $now)->unwrap()) === 'delta');

    $repo->save($b, 'beta-renamed', 'Beta', 'x', true, 'public', null, null, ['post_date' => '2026-11-20 12:00:00']);
    check('a renamed post: its old slug leads to the new one', $repo->aliasTarget('beta')->unwrap() === 'beta-renamed');
    check('…and keeps its author', ($repo->byId($b)->unwrap()['author_name'] ?? '') === 'Ash');
    $repo->save($b, 'beta', 'Beta', 'x', true, 'public', null, null);
    check('…and renamed back, no alias loops', $repo->aliasTarget('beta')->unwrap() === null
        && $repo->aliasTarget('beta-renamed')->unwrap() === 'beta');
    $repo->countView($a);
    $repo->countView($a);
    $after = $repo->byId($a)->unwrap();
    check('reads are counted, the post not marked updated', $after !== null && $after['views'] === 2);
    $repo->delete($a);
    check('a deleted post takes its tags with it',
        (int) $pdo->query("SELECT COUNT(*) FROM content_tag WHERE page_id = {$a}")->fetchColumn() === 0);
}

echo "\n{$PASS} passed, {$FAIL} failed\n";
exit($FAIL === 0 ? 0 : 1);
