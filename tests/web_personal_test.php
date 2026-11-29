<?php
declare(strict_types=1);

/**
 * The web search's personal layer (module websearch, AstrX\WebSearch\Personal):
 *
 *   1. LensRules: parsing a lens, and the engine operators it becomes; a
 *      member's own rule for a host wins over a lens's.
 *   2. With a database: site preferences (set, change, limit, remove), lenses
 *      (who may use which, saving, ownership), submitted sites (checks,
 *      duplicates, the pending limit, a decision taken once).
 *
 * Part 2 needs MariaDB/MySQL (ASTRX_TEST_DB_* or DB_*) and works in a scratch
 * database of its own, dropped afterwards; without one it is skipped.
 *
 * Run:  php tests/web_personal_test.php
 */

use AstrX\WebSearch\Personal\Lenses;
use AstrX\WebSearch\Personal\LensRules;
use AstrX\WebSearch\Personal\SitePrefs;
use AstrX\WebSearch\Personal\Submissions;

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
        echo "  FAIL - {$label}" . ($detail !== '' ? "\n{$detail}" : '') . "\n";
    }
}

function env(string $name): string
{
    $v = getenv('ASTRX_TEST_' . $name);
    if (!is_string($v) || $v === '') {
        $v = getenv($name);
    }
    return is_string($v) ? $v : '';
}

echo "1. Lens rules\n";
$p = LensRules::parse("# docs\nboost docs.rs\nLOWER Pinterest.com\nblock example.com\npin wiki.archlinux.org\nonly lobste.rs\nonly x.org\nboost\nexplode a.b\nblock bad host!\nboost a.b c");
check('good lines kept, case folded', LensRules::format($p['rules']) === "boost docs.rs\nlower pinterest.com\nblock example.com\npin wiki.archlinux.org\nonly lobste.rs", LensRules::format($p['rules']));
check('a second only, a missing host, an unknown action, a bad host, extra words are named', $p['bad'] === [7, 8, 9, 10, 11], var_export($p['bad'], true));
check('rules become engine operators', LensRules::operators($p['rules'])
    === ['site:lobste.rs', 'boost:docs.rs', 'penalize:pinterest.com', '-site:example.com', 'pin:wiki.archlinux.org']);
$merged = LensRules::operators([['action' => 'boost', 'host' => 'a.example'], ['action' => 'block', 'host' => 'a.example']]);
check("a later rule for the same host replaces the earlier (the member's own wins)", $merged === ['-site:a.example']);
check('a host cannot smuggle an operator', LensRules::parse('boost a.example site:evil')['rules'] === []
    && LensRules::parse("boost a.example\tsite:x")['bad'] === [1]);
$many = implode("\n", array_map(static fn(int $i): string => "boost h{$i}.example", range(1, LensRules::MAX_RULES + 1)));
check('at most ' . LensRules::MAX_RULES . ' rules', count(LensRules::parse($many)['rules']) === LensRules::MAX_RULES);

echo "\n2. With a database\n";
if (!extension_loaded('pdo_mysql') || env('DB_USER') === '') {
    echo "  skipped: no database (set ASTRX_TEST_DB_USER or DB_USER)\n";
} else {
    $dsn = sprintf('mysql:host=%s;port=%s;charset=utf8mb4', env('DB_HOST') ?: '127.0.0.1', env('DB_PORT') ?: '3306');
    $pdo = new PDO($dsn, env('DB_USER'), env('DB_PASS') ?: env('DB_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    $scratch = 'astrx_web_personal_test';
    $pdo->exec("DROP DATABASE IF EXISTS {$scratch}");
    $pdo->exec("CREATE DATABASE {$scratch}");
    $pdo->exec("USE {$scratch}");
    register_shutdown_function(static fn () => $pdo->exec("DROP DATABASE IF EXISTS {$scratch}"));
    $pdo->exec('CREATE TABLE `user` (`id` BINARY(16) NOT NULL PRIMARY KEY, `username` VARCHAR(64) NOT NULL)
                ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $sql = (string) file_get_contents(dirname(__DIR__) . '/vendor/astrx/module-websearch/resources/sql/migrate_zzzzzz_websearch_personal.sql');
    preg_match_all('/CREATE TABLE IF NOT EXISTS .*?;/s', $sql, $m);
    foreach ($m[0] as $stmt) {
        $pdo->exec($stmt);
    }
    $ann = str_repeat('a1', 16);
    $bob = str_repeat('b2', 16);
    $adm = str_repeat('c3', 16);
    foreach (['ann' => $ann, 'bob' => $bob, 'admin' => $adm] as $name => $id) {
        $pdo->exec("INSERT INTO `user` (id, username) VALUES (UNHEX('{$id}'), '{$name}')");
    }

    $prefs = new SitePrefs($pdo);
    check('a member sets a rule', $prefs->set($ann, 'Example.COM', 'block') === '' && $prefs->rules($ann) === [['action' => 'block', 'host' => 'example.com']]);
    check('setting it again changes it, one row per host', $prefs->set($ann, 'example.com', 'pin') === '' && count($prefs->list($ann)) === 1
        && $prefs->list($ann)[0]['action'] === 'pin');
    check('a bad host or action is refused', $prefs->set($ann, 'not a host', 'block') === 'invalid' && $prefs->set($ann, 'a.example', 'nuke') === 'invalid');
    check("another member's rules are their own", $prefs->list($bob) === []);
    check('removing it', $prefs->remove($ann, 'example.com') && $prefs->list($ann) === [] && !$prefs->remove($ann, 'example.com'));
    $stmt = $pdo->prepare('INSERT INTO websearch_site_pref (user_id, host, action) VALUES (UNHEX(?), ?, ?)');
    for ($i = 0; $i < SitePrefs::MAX; $i++) {
        $stmt->execute([$bob, "h{$i}.example", 'lower']);
    }
    check('past ' . SitePrefs::MAX . ' rules a new host is refused, a held one can still change',
        $prefs->set($bob, 'new.example', 'boost') === 'full' && $prefs->set($bob, 'h3.example', 'boost') === '');

    $lenses = new Lenses($pdo);
    check('an admin lens is saved', $lenses->save(0, '', 'Docs', 'Documentation first', "boost docs.rs\nboost developer.mozilla.org") === []);
    check("a member's lens is saved", $lenses->save(0, $ann, 'Mine', '', 'block example.com') === []);
    check('a lens with a bad line is not saved, and the line is named', $lenses->save(0, $ann, 'Bad', '', "boost a.example\nnope") === [2]);
    check('a lens needs a name', $lenses->save(0, $ann, '  ', '', 'boost a.example') === [0]);
    $siteId = $lenses->site()[0]['id'];
    $annId = $lenses->ownedBy($ann)[0]['id'];
    check("a guest sees the site's lenses only", array_column($lenses->available(''), 'name') === ['Docs']);
    check("a member sees the site's and their own", array_column($lenses->available($ann), 'name') === ['Docs', 'Mine']);
    check("nobody else can use a member's lens", $lenses->usable($annId, $bob) === null && $lenses->usable($annId, '') === null
        && $lenses->usable($annId, $ann) !== null && $lenses->usable($siteId, '') !== null);
    check("a member cannot edit or delete someone else's lens, nor the site's",
        $lenses->save($annId, $bob, 'Hijack', '', 'boost x.example') === [0] && !$lenses->delete($annId, $bob)
        && $lenses->save($siteId, $ann, 'Hijack', '', 'boost x.example') === [0] && !$lenses->delete($siteId, $ann));
    check('the owner edits it', $lenses->save($annId, $ann, 'Mine, renamed', '', 'pin a.example') === []
        && $lenses->usable($annId, $ann)['name'] === 'Mine, renamed');
    for ($i = 1; $i < Lenses::MAX_PER_MEMBER; $i++) {
        $lenses->save(0, $ann, "L{$i}", '', 'boost a.example');
    }
    check('at most ' . Lenses::MAX_PER_MEMBER . ' lenses per member', $lenses->save(0, $ann, 'One too many', '', 'boost a.example') === [0]);

    $subs = new Submissions($pdo);
    check('a member suggests a site', $subs->submit($ann, 'https://small.example/', 'nice') === '');
    check('the same address twice is a duplicate', $subs->submit($bob, 'https://small.example/', '') === 'duplicate');
    check('an onion is sent to the onion search', $subs->submit($ann, 'http://abcdefgh.onion/', '') === 'onion');
    check('only http(s), no credentials, no spaces', $subs->submit($ann, 'javascript:alert(1)', '') === 'invalid'
        && $subs->submit($ann, 'https://u:p@x.example/', '') === 'invalid' && $subs->submit($ann, 'https://x.example/a b', '') === 'invalid');
    for ($i = 1; $i < Submissions::MAX_PENDING; $i++) {
        $subs->submit($ann, "https://s{$i}.example/", '');
    }
    check('at most ' . Submissions::MAX_PENDING . ' waiting per member', $subs->submit($ann, 'https://more.example/', '') === 'full');
    $first = $subs->ofUser($ann)[Submissions::MAX_PENDING - 1];
    check("the member sees their suggestions, the note kept", $first['url'] === 'https://small.example/' && $first['note'] === 'nice');
    check('the oldest waits first in the review list', $subs->pending()[0]['url'] === 'https://small.example/'
        && $subs->pending()[0]['user'] === 'ann');
    check('a decision is taken once', $subs->decide($first['id'], $adm, true) && !$subs->decide($first['id'], $adm, false)
        && $subs->find($first['id'])['status'] === 'approved');
    check('a rejected address can be suggested again', $subs->decide($subs->pending()[0]['id'], $adm, false)
        && $subs->submit($bob, $subs->reviewed()[0]['url'], '') === '');
    $pdo->exec("DELETE FROM `user` WHERE id = UNHEX('{$ann}')");
    check("deleting an account deletes its rules and lenses, and keeps its suggestions",
        $lenses->ownedBy($ann) === [] && $subs->find($first['id']) !== null && $subs->find($first['id'])['user'] === '');
}

echo "\n" . str_repeat('=', 40) . "\n{$PASS} passed, {$FAIL} failed\n";
exit($FAIL === 0 ? 0 : 1);
