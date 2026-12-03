<?php
declare(strict_types=1);

/**
 * Trust levels, reports and moderating the invitation tree.
 *
 *   1. TrustService::compute(): age and comments raise the level, upheld
 *      reports lower it, staff are always 3, an admin's fixed level wins.
 *   2. What counts as a link in a comment.
 *   3. Reports' address rules: `back` is only ever a path on this site; a
 *      reported result must be an http(s) address.
 *   4. InviteService::reachOf(): who a ban of an account, its invitees or its
 *      branch reaches, cycles included.
 *   5. With a database: filing reports (once per member, never one's own,
 *      the daily limit), the queue, decisions, an upheld report lowering the
 *      owner's trust level, and the tree's notes.
 *
 * Part 5 needs MariaDB/MySQL (ASTRX_TEST_DB_* or DB_*) and works in a scratch
 * database of its own, dropped afterwards; without one it is skipped.
 *
 * Run:  php tests/community_test.php
 */

use AstrX\Comment\CommentRepository;
use AstrX\Config\Config;
use AstrX\Invite\InviteRepository;
use AstrX\Invite\InviteService;
use AstrX\Result\DiagnosticsCollector;
use AstrX\Comment\Report\ReportRepository;
use AstrX\Comment\Report\ReportService;
use AstrX\User\Community\TrustService;
use AstrX\User\UserGroup;
use AstrX\User\UserRepository;

require dirname(__DIR__) . '/src/autoload.php';

$PASS = 0;
$FAIL = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $PASS, $FAIL;
    if ($ok) {
        $PASS++;
        echo "  ok    {$label}\n";
    } else {
        $FAIL++;
        echo "  FAIL  {$label}" . ($detail !== '' ? "\n        {$detail}" : '') . "\n";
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

function config(array $sections): Config
{
    $file = tempnam(sys_get_temp_dir(), 'astrx_community_cfg_');
    file_put_contents($file, '<?php return ' . var_export($sections, true) . ';');
    $config = new Config(new DiagnosticsCollector(), $file);
    unlink($file);
    return $config;
}

// ── 1. Trust levels ─────────────────────────────────────────────────────────
echo "1. Trust levels\n";
$rules = ['l1_days' => 1, 'l2_days' => 14, 'l2_comments' => 3, 'l3_days' => 60, 'l3_comments' => 20];
$now   = 1_800_000_000;
$facts = static fn (int $days, int $comments = 0, int $upheld = 0, int $group = UserGroup::USER->value, ?int $override = null): array =>
    ['group' => $group, 'created' => $now - $days * 86400 - 60, 'comments' => $comments, 'upheld' => $upheld, 'override' => $override];
check('a brand-new account is level 0', TrustService::compute($facts(0), $rules, $now) === 0);
check('a day old: level 1', TrustService::compute($facts(1), $rules, $now) === 1);
check('old but silent stays at 1', TrustService::compute($facts(400), $rules, $now) === 1);
check('14 days and 3 comments: level 2', TrustService::compute($facts(14, 3), $rules, $now) === 2);
check('many comments do not skip the age', TrustService::compute($facts(5, 100), $rules, $now) === 1);
check('60 days and 20 comments: level 3', TrustService::compute($facts(60, 20), $rules, $now) === 3);
check('each upheld report takes a level off', TrustService::compute($facts(60, 20, 2), $rules, $now) === 1);
check('never below 0', TrustService::compute($facts(2, 0, 5), $rules, $now) === 0);
check('admins are 3', TrustService::compute($facts(0, 0, 3, UserGroup::ADMIN->value), $rules, $now) === 3);
check('moderators are 3', TrustService::compute($facts(0, 0, 0, UserGroup::MOD->value), $rules, $now) === 3);
check('an admin\'s fixed level wins, both ways',
    TrustService::compute($facts(0, 0, 0, UserGroup::USER->value, 3), $rules, $now) === 3
    && TrustService::compute($facts(90, 50, 0, UserGroup::USER->value, 0), $rules, $now) === 0);
check('a fixed level out of range is clamped', TrustService::compute($facts(0, 0, 0, UserGroup::USER->value, 9), $rules, $now) === 3);
$noRules = ['l1_days' => 0, 'l2_days' => 0, 'l2_comments' => 0, 'l3_days' => 0, 'l3_comments' => 0];
check('all thresholds 0: everyone is 3', TrustService::compute($facts(0), $noRules, $now) === 3);

// ── 2. Links ────────────────────────────────────────────────────────────────
echo "\n2. Links\n";
foreach (['see https://example.com', 'HTTP://x.y', 'www.example.org', 'go to ' . str_repeat('a', 56) . '.onion now', 'ftp://files'] as $t) {
    check("a link: {$t}", TrustService::hasLink($t));
}
foreach (['plain words', 'an email me@example.com', 'version 1.2.3', 'https', 'awww.nope', 'short.onion'] as $t) {
    check("not a link: {$t}", !TrustService::hasLink($t));
}

// ── 3. Addresses ────────────────────────────────────────────────────────────
echo "\n3. Addresses\n";
check('the query-mode entry point is a local return address', ReportService::localPath('index.php?page=news') === 'index.php?page=news');
check('a path on this site is kept', ReportService::localPath('/en/news?x=1') === '/en/news?x=1');
foreach (['https://evil.example/', '//evil.example/', '/\\evil.example', 'javascript:alert(1)', "/a\nb", 'relative', ''] as $bad) {
    check('not followed: ' . json_encode($bad), ReportService::localPath($bad) === '');
}
check('an http(s) result address is accepted', ReportService::isWebAddress('http://alpha.test/a?b') && ReportService::isWebAddress('https://x.onion/'));
foreach (['javascript:alert(1)', 'file:///etc/passwd', 'https://', 'http://a b/', 'gopher://x/'] as $bad) {
    check('not a result address: ' . $bad, !ReportService::isWebAddress($bad));
}
check('a result address over 512 bytes is refused', !ReportService::isWebAddress('https://x.test/' . str_repeat('a', 600)));

// ── 4. Who a tree ban reaches ───────────────────────────────────────────────
echo "\n4. Who a tree ban reaches\n";
$node = static fn (array $children): array => ['name' => '', 'deleted' => false, 'children' => $children];
$nodes = ['a' => $node(['b', 'c']), 'b' => $node(['d']), 'c' => $node([]), 'd' => $node(['e']), 'e' => $node([])];
check('self: the account alone', InviteService::reachOf($nodes, 'a', 'self') === ['a']);
check('direct: and whom it invited', InviteService::reachOf($nodes, 'a', 'direct') === ['a', 'b', 'c']);
check('branch: everything below it', InviteService::reachOf($nodes, 'a', 'branch') === ['a', 'b', 'c', 'd', 'e']);
check('a leaf reaches only itself', InviteService::reachOf($nodes, 'e', 'branch') === ['e']);
$loop = ['p' => $node(['q']), 'q' => $node(['p'])];
check('a cycle ends', InviteService::reachOf($loop, 'p', 'branch') === ['p', 'q']);

// ── 5. Against a database ───────────────────────────────────────────────────
echo "\n5. Against a database\n";
if (!extension_loaded('pdo_mysql') || env('DB_USER') === '') {
    echo "  skipped: no database (set ASTRX_TEST_DB_USER or DB_USER)\n";
} else {
    $dsn = sprintf('mysql:host=%s;port=%s;charset=utf8mb4', env('DB_HOST') ?: '127.0.0.1', env('DB_PORT') ?: '3306');
    $pdo = new PDO($dsn, env('DB_USER'), env('DB_PASS') ?: env('DB_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    $pdo->exec("SET time_zone = '+00:00'");
    $scratch = 'astrx_community_test';
    $pdo->exec("DROP DATABASE IF EXISTS {$scratch}");
    $pdo->exec("CREATE DATABASE {$scratch}");
    $pdo->exec("USE {$scratch}");
    register_shutdown_function(static fn () => $pdo->exec("DROP DATABASE IF EXISTS {$scratch}"));

    $pdo->exec('CREATE TABLE `user` (`id` BINARY(16) NOT NULL PRIMARY KEY, `username` VARCHAR(64) NOT NULL,
                `display_name` VARCHAR(64) NOT NULL DEFAULT \'\', `type` TINYINT NOT NULL DEFAULT 0,
                `trust_override` TINYINT NULL, `deleted` TINYINT NOT NULL DEFAULT 0,
                `verified` TINYINT NOT NULL DEFAULT 1, `avatar` TINYINT NOT NULL DEFAULT 0,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE `comment` (`id` INT AUTO_INCREMENT PRIMARY KEY, `page_id` INT NOT NULL DEFAULT 1,
                `item_id` INT NULL, `user_id` BINARY(16) NULL, `name` VARCHAR(64) NULL, `email` VARCHAR(255) NULL, `content` TEXT NOT NULL,
                `reply_to` INT NULL, `hidden` TINYINT NOT NULL DEFAULT 0, `flagged` TINYINT NOT NULL DEFAULT 0,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE page (id INT PRIMARY KEY, url_id VARCHAR(128), i18n TINYINT)');
    $pdo->exec("INSERT INTO page VALUES (1, 'news', 0)");
    $community = (string) file_get_contents(dirname(__DIR__) . '/vendor/astrx/cms/resources/sql/migrate_zzzzzzzzz_community.sql');
    foreach (['invite_branch_note', 'report'] as $table) {
        preg_match('/CREATE TABLE IF NOT EXISTS `' . $table . '`.*?;/s', $community, $m);
        $pdo->exec($m[0]);
    }

    $alice = str_repeat('a1', 16);
    $bob   = str_repeat('b2', 16);
    $carol = str_repeat('c3', 16);
    $add = static function (string $id, string $name, int $days, int $type = 0) use ($pdo): void {
        $pdo->exec("INSERT INTO `user` (id, username, type, created_at) VALUES (UNHEX('{$id}'), '{$name}', {$type}, NOW() - INTERVAL {$days} DAY)");
    };
    $add($alice, 'alice', 100);
    $add($bob, 'bob', 30);
    $add($carol, 'carol', 0);
    $pdo->exec("INSERT INTO `comment` (user_id, content) VALUES (UNHEX('{$bob}'), 'buy cheap pills'),
                (UNHEX('{$bob}'), 'more'), (UNHEX('{$bob}'), 'and more')");

    $cfg     = config(['Report' => ['daily_limit' => 3]]);
    $trust   = new TrustService($pdo, $cfg);
    $reports = new ReportService(new ReportRepository($pdo), new CommentRepository($pdo), new UserRepository($pdo), $cfg);

    check('bob starts at level 2 (30 days, 3 comments)', $trust->levelOf($bob) === 2, (string) $trust->levelOf($bob));
    check('carol, new, is level 0', $trust->levelOf($carol) === 0);
    check('an unknown account is level 0', $trust->levelOf(str_repeat('ff', 16)) === 0);

    $r = $reports->file($alice, 'comment', '1', 'spam', 'selling pills', '/en/news', '');
    check('a member reports a comment', $r->isOk());
    check('reporting a comment flags it', (int) $pdo->query('SELECT flagged FROM `comment` WHERE id = 1')->fetchColumn() === 1);
    check('the same member cannot report it twice', $reports->file($alice, 'comment', '1', 'abuse', '')->error() === 'duplicate');
    check('nobody reports their own comment', $reports->file($bob, 'comment', '1', 'spam', '')->error() === 'own');
    check('nobody reports their own profile', $reports->file($bob, 'user', $bob, 'spam', '')->error() === 'own');
    check('a reason off the list is refused', $reports->file($carol, 'comment', '1', 'because', '')->error() === 'bad_reason');
    check('a missing comment is refused', $reports->file($carol, 'comment', '99', 'spam', '')->error() === 'bad_target');
    check('a result that is not a web address is refused', $reports->file($carol, 'result', 'javascript:alert(1)', 'spam', '')->error() === 'bad_target');
    check('a second member reports the same comment', $reports->file($carol, 'comment', '1', 'abuse', 'rude', 'https://evil.example/')->isOk());
    check('a member reports a result', $reports->file($carol, 'result', 'http://beta.test/', 'illegal', '', '', 'Beta recipes')->isOk());
    check('and a profile', $reports->file($carol, 'user', $bob, 'other', 'spam account')->isOk());
    check('past the daily limit it is refused', $reports->file($carol, 'user', $alice, 'other', '')->error() === 'too_many');

    // On MariaDB 11.4 a numeric id cast to CHAR inherits the connection's
    // collation, which can differ from report.target_id's utf8mb4_unicode_ci.
    $pdo->exec("SET collation_connection = 'utf8mb4_general_ci'");
    $queue = $reports->queue('open')->valueOr([]);
    check('the queue has one row per target', count($queue) === 3, (string) count($queue));
    $top = $queue[0] ?? [];
    check('the most reported target comes first, with both reasons', ($top['target_type'] ?? '') === 'comment'
        && ($top['reports'] ?? 0) === 2 && ($top['reasons'] ?? []) === ['abuse', 'spam'], json_encode($top));
    check('it names the owner and both reporters', ($top['owner_name'] ?? '') === 'bob' && ($top['reporters'] ?? []) === ['alice', 'carol']);
    check('a local report keeps only its canonical page identity', ($top['url'] ?? null) === '' && ($top['page_slug'] ?? '') === 'news');
    check('the comment\'s text is quoted', ($top['excerpt'] ?? '') === 'buy cheap pills');
    $result = array_values(array_filter($queue, static fn ($q) => $q['target_type'] === 'result'))[0] ?? [];
    check('a result is stored by its address\'s hash, with its title',
        ($result['target_id'] ?? '') === hash('sha256', 'http://beta.test/') && ($result['excerpt'] ?? '') === 'Beta recipes'
        && ($result['url'] ?? '') === 'http://beta.test/' && ($result['owner'] ?? 'x') === '');

    check('upholding decides every report on the target', $reports->decide('comment', '1', 'upheld', $alice)->valueOr(0) === 2);
    check('a decided comment is no longer flagged', (int) $pdo->query('SELECT flagged FROM `comment` WHERE id = 1')->fetchColumn() === 0);
    check('the target leaves the open queue', count($reports->queue('open')->valueOr([])) === 2);
    check('and shows under upheld, with who decided', ($reports->queue('upheld')->valueOr([])[0]['resolved_by_name'] ?? '') === 'alice');
    $trust2 = new TrustService($pdo, $cfg);
    check('the upheld report takes a level off bob', $trust2->levelOf($bob) === 1, (string) $trust2->levelOf($bob));
    $reports->decide('user', $bob, 'dismissed', $alice);
    check('a dismissed report costs nothing', (new TrustService($pdo, $cfg))->levelOf($bob) === 1);
    check('deciding again changes nothing', $reports->decide('comment', '1', 'dismissed', $alice)->valueOr(-1) === 0);
    check('the owner of a target is known from its reports', $reports->ownerOf('comment', '1')->valueOr('') === $bob);

    check('an admin fixes a level', $trust2->setOverride($bob, 3) && $trust2->levelOf($bob) === 3);
    check('and sets it back to automatic', $trust2->setOverride($bob, null) && $trust2->levelOf($bob) === 1);

    // The tree's notes.
    $repo = new InviteRepository($pdo);
    check('a note is saved', $repo->setBranchNote($bob, 'watch this branch', $alice)->valueOr(false) === true
        && ($repo->branchNotes()->valueOr([])[$bob] ?? '') === 'watch this branch');
    $repo->setBranchNote($bob, 'changed', $alice);
    check('saving again replaces it', ($repo->branchNotes()->valueOr([])[$bob] ?? '') === 'changed');
    $repo->setBranchNote($bob, '', $alice);
    check('an empty note removes it', !isset($repo->branchNotes()->valueOr(['x' => 'y'])[$bob]));
    $pdo->exec("UPDATE `user` SET `type` = " . UserGroup::ADMIN->value . " WHERE id = UNHEX('{$alice}')");
    $groups = $repo->groupsOf([$alice, $bob, 'nothex', str_repeat('ee', 16)])->valueOr([]);
    ksort($groups);
    check('groups are read for the ban\'s safety check, and nothing else',
        $groups === [$alice => UserGroup::ADMIN->value, $bob => UserGroup::USER->value], json_encode($groups));
    check('banning an account deletes its unused codes', (static function () use ($pdo, $repo, $bob): bool {
        $pdo->exec("CREATE TABLE `invite` (`id` INT AUTO_INCREMENT PRIMARY KEY, `code` VARCHAR(64), `created_by` BINARY(16) NULL,
                    `used_at` TIMESTAMP NULL)");
        $pdo->exec("INSERT INTO `invite` (code, created_by, used_at) VALUES ('a', UNHEX('{$bob}'), NULL), ('b', UNHEX('{$bob}'), NOW())");
        return $repo->revokeUnusedBy($bob)->valueOr(0) === 1
            && (int) $pdo->query('SELECT COUNT(*) FROM `invite`')->fetchColumn() === 1;
    })());
}

echo "\n" . str_repeat('=', 40) . "\n{$PASS} passed, {$FAIL} failed\n";
exit($FAIL === 0 ? 0 : 1);
