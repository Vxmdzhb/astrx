<?php
declare(strict_types=1);

/**
 * Members' invites and the invitation tree (AstrX\Invite\InviteService).
 *
 *   1. Standing: a member may mint a code only while members can invite, the
 *      account is old enough, they hold fewer codes than the limit, and the
 *      cooldown since their newest code has passed; 0 turns each rule off.
 *   2. The tree: who invited whom, from the accounts nobody invited down; an
 *      account invited twice hangs under its first inviter; a deleted account
 *      keeps its place; a cycle in a broken database still shows every account.
 *   3. The chain of inviters above an account.
 *   4. With a database: createForUser() enforces the policy (the trust level
 *      included), codes expire, and eight requests of one member at once
 *      cannot pass the limit together.
 *
 * Part 4 needs MariaDB/MySQL (ASTRX_TEST_DB_* or DB_*) and works in a scratch
 * database of its own, dropped afterwards; without one it is skipped.
 *
 * Run:  php tests/invite_test.php
 */

use AstrX\Config\Config;
use AstrX\Invite\InviteRepository;
use AstrX\Invite\InviteService;
use AstrX\Result\DiagnosticsCollector;
use AstrX\User\Community\TrustService;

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

/** A service whose Invite settings are $invite, over $pdo (or none). */
function service(array $invite, ?PDO $pdo = null): InviteService
{
    $file = tempnam(sys_get_temp_dir(), 'astrx_invite_cfg_');
    file_put_contents($file, '<?php return ' . var_export(['Invite' => $invite], true) . ';');
    $config = new Config(new DiagnosticsCollector(), $file);
    unlink($file);
    return new InviteService(new InviteRepository($pdo ?? new PDO('sqlite::memory:')), $config);
}

// ── 1. Standing ─────────────────────────────────────────────────────────────
echo "1. Standing\n";
$now  = 1_800_000_000;
$day  = 86400;
$on   = ['users_can_invite' => true, 'user_invite_min_age_days' => 7, 'user_invite_limit' => 3, 'user_invite_cooldown_hours' => 24];
$none = ['count' => 0, 'last' => null];
$old  = $now - 30 * $day;

$s = service(['users_can_invite' => false] + $on)->standing($old, $none, $now);
check('members cannot invite while it is off', !$s['allowed'] && $s['reason'] === 'off');
$s = service($on)->standing($now - 2 * $day, $none, $now);
check('an account younger than the minimum cannot, and is told when it can',
    $s['reason'] === 'too_new' && $s['available_at'] === $now + 5 * $day);
$s = service($on)->standing($old, ['count' => 3, 'last' => $now - 5 * $day], $now);
check('a member holding the limit cannot', $s['reason'] === 'limit' && $s['remaining'] === 0);
$s = service($on)->standing($old, ['count' => 1, 'last' => $now - 3600], $now);
check('a member inside the cooldown cannot, and is told when it ends',
    $s['reason'] === 'cooldown' && $s['available_at'] === $now - 3600 + 24 * 3600);
$s = service($on)->standing($old, ['count' => 1, 'last' => $now - 2 * $day], $now);
check('otherwise a member can, and how many more', $s['allowed'] && $s['remaining'] === 2);
$zero = ['users_can_invite' => true, 'user_invite_min_age_days' => 0, 'user_invite_limit' => 0, 'user_invite_cooldown_hours' => 0];
$s = service($zero)->standing($now, ['count' => 500, 'last' => $now], $now);
check('0 turns each rule off: a new account with many codes, one a second ago', $s['allowed'] && $s['remaining'] === null);
check('negative settings count as 0', service(['user_invite_limit' => -4] + $zero)->policy()['limit'] === 0);

// ── 2. The tree ─────────────────────────────────────────────────────────────
echo "\n2. The tree\n";
$e = static fn (string $a, string $b, string $an = '', string $bn = ''): array =>
    ['inviter' => $a, 'inviter_name' => $an ?: $a, 'invitee' => $b, 'invitee_name' => $bn ?: $b, 'used_at' => ''];
$t = InviteService::buildTree([
    $e('admin', 'alice'), $e('alice', 'bob'), $e('alice', 'carol'), $e('bob', 'dave'),
    $e('mod', 'erin'),
    $e('carol', 'bob'),                 // bob invited a second time: stays under alice
    $e('ghost', 'fred', '', 'fred'),    // the inviter's account was deleted
]);
check('the roots are the accounts nobody invited', $t['roots'] === ['admin', 'mod', 'ghost'], var_export($t['roots'], true));
check('each account lists whom it invited, in order', $t['nodes']['alice']['children'] === ['bob', 'carol']);
check('an account invited twice hangs under its first inviter', $t['nodes']['carol']['children'] === []);
check('a deleted inviter keeps its place, without a name', $t['nodes']['ghost']['name'] === 'ghost'
    && InviteService::buildTree([$e('x', 'y', '-', 'y')])['nodes']['x']['name'] === '-');
$c = InviteService::buildTree([$e('p', 'q'), $e('q', 'r'), $e('r', 'p')]);
check('a cycle (a broken database) still shows every account, from one root', count($c['roots']) === 1
    && count($c['nodes']) === 3);
check('no edges, no tree', InviteService::buildTree([]) === ['nodes' => [], 'roots' => []]);

// ── 3. The chain ────────────────────────────────────────────────────────────
echo "\n3. The chain\n";
check('the chain runs from the top down to the account', InviteService::chainOf($t['nodes'], 'dave') === ['admin', 'alice', 'bob', 'dave']);
check('an account nobody invited is its own chain', InviteService::chainOf($t['nodes'], 'admin') === ['admin']);
check('a cycle ends the chain instead of looping', count(InviteService::chainOf($c['nodes'], 'q')) === 3);

// ── 4. createForUser() against a database ───────────────────────────────────
echo "\n4. Minting against a database\n";
if (!extension_loaded('pdo_mysql') || env('DB_USER') === '') {
    echo "  skipped: no database (set ASTRX_TEST_DB_USER or DB_USER)\n";
} else {
    $dsn = sprintf('mysql:host=%s;port=%s;charset=utf8mb4', env('DB_HOST') ?: '127.0.0.1', env('DB_PORT') ?: '3306');
    $connect = static function (?string $db = null) use ($dsn): PDO {
        $pdo = new PDO($dsn . ($db !== null ? ";dbname={$db}" : ''), env('DB_USER'), env('DB_PASS') ?: env('DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    };
    $scratch = 'astrx_invite_test';
    $pdo = $connect();
    $pdo->exec("DROP DATABASE IF EXISTS {$scratch}");
    $pdo->exec("CREATE DATABASE {$scratch}");
    $pdo->exec("USE {$scratch}");
    register_shutdown_function(static fn () => $pdo->exec("DROP DATABASE IF EXISTS {$scratch}"));
    $pdo->exec('CREATE TABLE `user` (`id` BINARY(16) NOT NULL PRIMARY KEY, `username` VARCHAR(64) NOT NULL,
                `type` TINYINT NOT NULL DEFAULT 0, `trust_override` TINYINT NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, `deleted` TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE `comment` (`id` INT AUTO_INCREMENT PRIMARY KEY, `user_id` BINARY(16) NULL,
                `hidden` TINYINT NOT NULL DEFAULT 0, `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
    $sql = (string) file_get_contents(dirname(__DIR__) . '/vendor/astrx/cms/resources/sql/migrate_zz_invites.sql');
    preg_match('/CREATE TABLE IF NOT EXISTS `invite`.*?;/s', $sql, $m);
    $pdo->exec($m[0]);
    $community = (string) file_get_contents(dirname(__DIR__) . '/vendor/astrx/cms/resources/sql/migrate_zzzzzzzzz_community.sql');
    preg_match('/ALTER TABLE `invite`.*?;/s', $community, $m);
    $pdo->exec($m[0]);
    preg_match('/CREATE TABLE IF NOT EXISTS `report`.*?;/s', $community, $m);
    $pdo->exec($m[0]);
    $member = str_repeat('ab', 16);
    $pdo->exec("INSERT INTO `user` (id, username, created_at) VALUES (UNHEX('{$member}'), 'member', NOW() - INTERVAL 30 DAY)");

    $limited = ['users_can_invite' => true, 'user_invite_min_age_days' => 7, 'user_invite_limit' => 2, 'user_invite_cooldown_hours' => 0];
    $svc = service($limited, $pdo);
    $one = $svc->createForUser($member, 'for a friend');
    check('a member in good standing gets a code', $one->isOk() && strlen((string) $one->valueOr('')) === 32);
    $svc->createForUser($member, '');
    $third = $svc->createForUser($member, '');
    check('past the limit it is refused, with the reason', !$third->isOk() && $third->error() === 'limit');
    $rows = $svc->listForUser($member)->valueOr([]);
    check('the member sees their codes, with the note', count($rows) === 2 && $rows[1]['note'] === 'for a friend', var_export($rows, true));
    check('revoking an unused code frees its place', $svc->revokeForUser($rows[0]['id'], $member)->valueOr(false) === true
        && $svc->createForUser($member, '')->isOk());
    check('a member cannot revoke a code that is not theirs', $svc->revokeForUser($rows[1]['id'], str_repeat('cd', 16))->valueOr(true) === false);
    check('an unknown account gets nothing', $svc->createForUser(str_repeat('ef', 16), '')->error() === 'error');
    $cool = service(['user_invite_limit' => 0, 'user_invite_cooldown_hours' => 24] + $limited, $pdo);
    check('inside the cooldown it is refused', $cool->createForUser($member, '')->error() === 'cooldown');

    // Trust: a 30-day-old account without comments is level 1 ("Basic").
    $pdo->exec('DELETE FROM `invite`');
    $trusting = service(['user_invite_min_trust' => 2] + $limited, $pdo);
    $level = static fn (): int => (new TrustService($pdo, new Config(new DiagnosticsCollector())))->levelOf($member);
    check('below the trust level it is refused, with the reason', $trusting->createForUser($member, '', $level())->error() === 'low_trust');
    check('the standing says so too', $trusting->standingOf($member, $level())->valueOr(['reason' => ''])['reason'] === 'low_trust');
    check('without a level the trust rule is skipped', $trusting->createForUser($member, '')->isOk());
    $pdo->exec('DELETE FROM `invite`');
    $pdo->exec("UPDATE `user` SET `trust_override` = 2 WHERE id = UNHEX('{$member}')");
    check('an admin\'s fixed level lets it through', $trusting->createForUser($member, '', $level())->isOk());
    $pdo->exec("UPDATE `user` SET `trust_override` = NULL WHERE id = UNHEX('{$member}')");

    // Expiry: a member's code carries its end; once past, it no longer works.
    $pdo->exec('DELETE FROM `invite`');
    $expiring = service(['user_invite_expiry_days' => 14] + $limited, $pdo);
    $code = (string) $expiring->createForUser($member, '')->valueOr('');
    $end  = $pdo->query("SELECT TIMESTAMPDIFF(DAY, NOW(), expires_at) FROM `invite`")->fetchColumn();
    check('a member\'s code expires after the configured days', (int) $end === 13 || (int) $end === 14, var_export($end, true));
    $repo = new InviteRepository($pdo);
    check('an unexpired code is valid', $repo->isValid($code)->valueOr(false) === true);
    $pdo->exec('UPDATE `invite` SET expires_at = NOW() - INTERVAL 1 MINUTE');
    check('an expired code is not valid', $repo->isValid($code)->valueOr(true) === false);
    check('an expired code cannot be claimed', $repo->claim($code)->valueOr(true) === false);
    check('the list says it expired', ($expiring->listForUser($member)->valueOr([])[0]['status'] ?? '') === 'expired');
    $never = service(['user_invite_expiry_days' => 0] + $limited, $pdo);
    $pdo->exec('DELETE FROM `invite`');
    $never->createForUser($member, '');
    check('0 days: the code never expires', $pdo->query('SELECT expires_at FROM `invite`')->fetchColumn() === null);

    // Eight requests at once, a limit of three codes: the row lock makes them
    // count one after the other.
    $pdo->exec('DELETE FROM `invite`');
    $three = ['users_can_invite' => true, 'user_invite_min_age_days' => 0, 'user_invite_limit' => 3, 'user_invite_cooldown_hours' => 0];
    $child = tempnam(sys_get_temp_dir(), 'astrx_invite_child_') . '.php';
    file_put_contents($child, '<?php
        require ' . var_export(dirname(__DIR__) . '/src/autoload.php', true) . ';
        $cfg = tempnam(sys_get_temp_dir(), "c"); file_put_contents($cfg, "<?php return " . var_export(["Invite" => ' . var_export($three, true) . '], true) . ";");
        $pdo = new PDO(' . var_export($dsn . ";dbname={$scratch}", true) . ', ' . var_export(env('DB_USER'), true) . ', ' . var_export(env('DB_PASS') ?: env('DB_PASSWORD'), true) . ', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $svc = new AstrX\Invite\InviteService(new AstrX\Invite\InviteRepository($pdo), new AstrX\Config\Config(new AstrX\Result\DiagnosticsCollector(), $cfg));
        unlink($cfg);
        $pdo->query("SELECT 1");                          // connected and warm
        while (microtime(true) < ' . (microtime(true) + 1.5) . ') {}   // all start together
        echo $svc->createForUser(' . var_export($member, true) . ', "")->isOk() ? "ok" : "no";');
    $procs = [];
    for ($i = 0; $i < 8; $i++) {
        $procs[] = proc_open([PHP_BINARY, $child], [1 => ['pipe', 'w']], $pipes);
        $outs[$i] = $pipes[1];
    }
    $answers = [];
    foreach ($procs as $i => $p) {
        $answers[] = trim((string) stream_get_contents($outs[$i]));
        proc_close($p);
    }
    unlink($child);
    $made = (int) $pdo->query('SELECT COUNT(*) FROM `invite`')->fetchColumn();
    check('eight requests at once with a limit of three make exactly three codes',
        $made === 3 && count(array_filter($answers, static fn ($a) => $a === 'ok')) === 3, implode(',', $answers) . " made={$made}");
}

echo "\n" . str_repeat('=', 40) . "\n{$PASS} passed, {$FAIL} failed\n";
exit($FAIL === 0 ? 0 : 1);
