<?php
declare(strict_types=1);

/**
 * Site bans (AstrX\User\Ban\SiteBans over BanlistRepository): which bans apply
 * where, the shared-address exemption (Tor), and the escalation of offences.
 *
 *   1. Shared addresses: loopback, no IP at all (a Unix socket) and configured
 *      ranges are never matched against IP bans nor counted.
 *   2. Lookups: an IP, range, account or email ban in force is found; an
 *      expired, inactive or module-route (chat) one is not; the chat's own
 *      lookups still see the chat's bans.
 *   3. Escalation: offences count in a window, the window resets once its time
 *      has passed, the round's last offence bans for its penalty and moves on
 *      to the next enabled round, the last round repeats, a permanent round
 *      bans for good, and offences from a shared address are not counted.
 *
 * Needs MariaDB/MySQL: ASTRX_TEST_DB_HOST / _PORT / _USER / _PASS, else
 * DB_HOST / DB_PORT / DB_USER / DB_PASS. Without one it skips (exit 0). It
 * works in a scratch database of its own, dropped afterwards.
 */

use AstrX\User\Ban\Ban;
use AstrX\User\Ban\BanlistRepository;
use AstrX\User\Ban\SiteBans;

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
        echo "  FAIL - {$label}" . ($detail !== '' ? "\n         {$detail}" : '') . "\n";
    }
}

function env(string $name): string
{
    $value = getenv('ASTRX_TEST_' . $name);
    if ($value === false || $value === '') {
        $value = getenv($name);
    }
    return $value === false ? '' : $value;
}

if (!extension_loaded('pdo_mysql') || env('DB_USER') === '') {
    echo "skipped: no database (set ASTRX_TEST_DB_USER or DB_USER)\n";
    exit(0);
}

const SCRATCH = 'astrx_site_bans_test';
$dsn = sprintf('mysql:host=%s;port=%s;charset=utf8mb4', env('DB_HOST') ?: '127.0.0.1', env('DB_PORT') ?: '3306');
try {
    $pdo = new PDO($dsn, env('DB_USER'), env('DB_PASS') ?: env('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
    echo "skipped: cannot connect ({$e->getMessage()})\n";
    exit(0);
}
$pdo->exec('DROP DATABASE IF EXISTS ' . SCRATCH);
$pdo->exec('CREATE DATABASE ' . SCRATCH);
$pdo->exec('USE ' . SCRATCH);
$pdo->exec("SET time_zone = '+00:00'");
register_shutdown_function(static fn () => $pdo->exec('DROP DATABASE IF EXISTS ' . SCRATCH));

// The banlist tables as the installer builds them (the base schema, then the
// pieces that alter them), plus a stand-in user table for banlist_user's key.
$pdo->exec('CREATE TABLE `user` (`id` BINARY(16) NOT NULL PRIMARY KEY)');
$schemaDir = dirname(__DIR__, 2) . '/cms/resources/sql/schema';
if (!is_dir($schemaDir)) {
    $schemaDir = dirname(__DIR__) . '/vendor/astrx/cms/resources/sql/schema';
}
$pieces = glob($schemaDir . '/*.sql') ?: [];
sort($pieces);
$created = 0;
foreach ($pieces as $piece) {
    preg_match_all('/(?:CREATE TABLE(?: IF NOT EXISTS)?|ALTER TABLE) `banlist(?:_[a-z]+)?`.*?;/s', (string) file_get_contents($piece), $ddl);
    foreach ($ddl[0] as $statement) {
        $pdo->exec($statement);
        $created += str_starts_with($statement, 'CREATE') ? 1 : 0;
    }
}
check('the five banlist tables exist', $created === 5, (string) $created);

$repo = new BanlistRepository($pdo);
$repo->setRoutes([
    'permanent'    => [['penalty' => 0, 'max_tries' => 0, 'check_time' => 0, 'enabled' => true]],
    'failed_login' => [
        ['penalty' => 300,  'max_tries' => 3, 'check_time' => 3600, 'enabled' => true],
        ['penalty' => 3600, 'max_tries' => 2, 'check_time' => 3600, 'enabled' => false],
        ['penalty' => 7200, 'max_tries' => 2, 'check_time' => 0,    'enabled' => true],
    ],
    'bad_comment'  => [['penalty' => 60, 'max_tries' => 1, 'check_time' => 0, 'enabled' => true],
                       ['penalty' => 0,  'max_tries' => 0, 'check_time' => 0, 'enabled' => true]],
]);
$bans = new SiteBans($repo);
$bans->setSharedAddresses(['198.51.100.0/24']);

echo "1. Shared addresses\n";
foreach (['127.0.0.1', '127.8.9.10', '::1', '::ffff:127.0.0.1', '', 'unix:', '0.0.0.0', '198.51.100.7'] as $ip) {
    check("'{$ip}' is shared", $bans->isSharedAddress($ip));
}
foreach (['203.0.113.5', '10.1.2.3', '2001:db8::1'] as $ip) {
    check("'{$ip}' is one visitor's", !$bans->isSharedAddress($ip));
}

echo "\n2. Lookups\n";
$future = gmdate('Y-m-d H:i:s', time() + 3600);
$past   = gmdate('Y-m-d H:i:s', time() - 3600);
$repo->banCidr('203.0.113.0/24', 'range', 'permanent', $future);
$repo->banCidr('127.0.0.1', 'loopback', 'permanent');
$repo->banCidr('192.0.2.9', 'old', 'permanent', $past);
$repo->banCidr('192.0.2.10', 'kick', 'chat', $future);
$inactive = $repo->banCidr('192.0.2.11', 'pardoned', 'permanent')->unwrap();
$repo->setActive($inactive, false);
$uid = str_repeat('ab', 16);
$pdo->exec("INSERT INTO user (id) VALUES (UNHEX('{$uid}'))");
$repo->banUser($uid, 'account', 'permanent');
$repo->banEmail('Spam@Example.org', 'email', 'permanent', $future);
$repo->banNick('troll', 'nick', 'chat');

$found = $bans->forAddress('203.0.113.77')->unwrap();
check('an address inside a banned range is banned', $found instanceof Ban && $found->reason === 'range' && $found->end !== null);
check('a loopback ban is never matched (Tor)', $bans->forAddress('127.0.0.1')->unwrap() === null);
check('an expired ban is not in force', $bans->forAddress('192.0.2.9')->unwrap() === null);
check('an inactive ban is not in force', $bans->forAddress('192.0.2.11')->unwrap() === null);
check('a chat ban does not keep anyone off the site', $bans->forAddress('192.0.2.10')->unwrap() === null);
check('…but the chat sees it (any route)', $repo->activeBanForIp('192.0.2.10')->unwrap() !== null
    && $repo->activeBanFor('nick', 'TROLL')->unwrap() !== null);
$account = $bans->forUser($uid)->unwrap();
check('a banned account is found, permanently', $account instanceof Ban && $account->end === null);
check('an email ban ignores case', $bans->forEmail('spam@example.ORG')->unwrap() instanceof Ban);
check('find() checks address, account and email in turn',
    $bans->find(ip: '192.0.2.200', email: 'spam@example.org')->unwrap() instanceof Ban
    && $bans->find(ip: '192.0.2.200', hexUserId: str_repeat('cd', 16), email: 'ok@example.org')->unwrap() === null);

echo "\n3. Escalation\n";
$ip = '192.0.2.50';
$r1 = $bans->offence('failed_login', $ip)->unwrap();
$r2 = $bans->offence('failed_login', $ip)->unwrap();
check('offences below the round\'s count ban nobody', $r1 === null && $r2 === null && $bans->forAddress($ip)->unwrap() === null);
$record = $repo->offenceRecord('failed_login', 'ip', $ip)->unwrap();
check('…and are counted on one record', $record !== null && $record['tries'] === 2 && $record['round'] === 0);

// The window passes: the count starts again.
$pdo->exec('UPDATE banlist SET check_time = check_time - INTERVAL 2 HOUR WHERE id = ' . (int) ($record['id'] ?? 0));
$bans->offence('failed_login', $ip);
$record = $repo->offenceRecord('failed_login', 'ip', $ip)->unwrap();
check('after the window, the count starts again', $record !== null && $record['tries'] === 1);
$bans->offence('failed_login', $ip);
$ban = $bans->offence('failed_login', $ip)->unwrap();
check('the round\'s last offence bans for its penalty', $ban instanceof Ban && $ban->end !== null
    && abs($ban->end - (time() + 300)) <= 5);
check('…which is in force', $bans->forAddress($ip)->unwrap() instanceof Ban);
$record = $repo->offenceRecord('failed_login', 'ip', $ip)->unwrap();
check('…and moves on to the next enabled round (1 is disabled)', $record !== null && $record['round'] === 2 && $record['tries'] === 0);

// The ban runs out; the last round repeats.
$pdo->exec('UPDATE banlist SET end = NOW() - INTERVAL 1 SECOND WHERE id = ' . (int) $record['id']);
$bans->offence('failed_login', $ip);
$ban = $bans->offence('failed_login', $ip)->unwrap();
$record = $repo->offenceRecord('failed_login', 'ip', $ip)->unwrap();
check('the last round bans again and stays the last', $ban instanceof Ban && $ban->end !== null
    && abs($ban->end - (time() + 7200)) <= 5 && $record !== null && $record['round'] === 2);

$member = str_repeat('ef', 16);
$pdo->exec("INSERT INTO user (id) VALUES (UNHEX('{$member}'))");
$first = $bans->offence('bad_comment', '127.0.0.1', $member)->unwrap();
check('a member\'s offence counts against the account, even on a shared address',
    $first instanceof Ban && $bans->forUser($member)->unwrap() instanceof Ban);
$pdo->exec('UPDATE banlist b JOIN banlist_user u ON u.ban_id = b.id SET b.end = NOW() - INTERVAL 1 SECOND'
    . " WHERE u.user_id = UNHEX('{$member}')");
$final = $bans->offence('bad_comment', '127.0.0.1', $member)->unwrap();
check('a round with penalty 0 bans for good', $final instanceof Ban && $final->end === null);

$before = (int) $pdo->query('SELECT COUNT(*) FROM banlist')->fetchColumn();
for ($i = 0; $i < 5; $i++) {
    $bans->offence('failed_login', '127.0.0.1');
    $bans->offence('failed_login', 'unix:');
}
check('offences from a shared address are not counted', (int) $pdo->query('SELECT COUNT(*) FROM banlist')->fetchColumn() === $before);
check('an unknown route counts nothing', $bans->offence('no_such_route', '192.0.2.60')->unwrap() === null
    && $repo->offenceRecord('no_such_route', 'ip', '192.0.2.60')->unwrap() === null);

echo "\n" . str_repeat('=', 40) . "\n{$PASS} passed, {$FAIL} failed\n";
exit($FAIL === 0 ? 0 : 1);
