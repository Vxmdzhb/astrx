<?php
declare(strict_types=1);

/**
 * OAuth 2.0 for mail apps (cms OAuth/).
 *
 *   1. Redirect URIs: registered ones exactly, loopback on any port for a
 *      client allowed it, nothing else (no fragment, no userinfo, no https
 *      on a loopback client's behalf); scopes; PKCE S256 (RFC 7636 B).
 *   2. With a database: the authorization request is checked; a code is
 *      exchanged once, with the right verifier and redirect URI only;
 *      refresh tokens rotate, and one used twice revokes its grant;
 *      introspection says active only for a live access token of an account
 *      that may use mail (not closed, not banned — a chat ban aside); a
 *      member revokes an app; the webmail's own token needs the
 *      introspection secret and reuses one grant.
 *
 * Part 2 needs MariaDB/MySQL (ASTRX_TEST_DB_* or DB_*) and works in a scratch
 * database of its own, dropped afterwards; without one it is skipped.
 *
 * Run:  php tests/oauth_test.php
 */

use AstrX\OAuth\OAuthConfig;
use AstrX\OAuth\OAuthRepository;
use AstrX\OAuth\OAuthService;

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

echo "1. Redirect URIs, scopes, PKCE\n";
$tb = ['redirect_uris' => ['https://localhost'], 'allow_loopback' => true];
$svc = ['redirect_uris' => ['https://app.example/cb'], 'allow_loopback' => false];
check('a registered URI', OAuthService::redirectAllowed($tb, 'https://localhost'));
check('loopback, any port', OAuthService::redirectAllowed($tb, 'http://127.0.0.1:49152/'));
check('loopback by name and IPv6', OAuthService::redirectAllowed($tb, 'http://localhost:8080/cb')
    && OAuthService::redirectAllowed($tb, 'http://[::1]:1234/'));
check('not loopback over https unless registered', !OAuthService::redirectAllowed($tb, 'https://127.0.0.1:443/'));
check('a look-alike host is not loopback', !OAuthService::redirectAllowed($tb, 'http://127.0.0.1.evil.example/'));
check('userinfo is refused', !OAuthService::redirectAllowed($tb, 'http://x@127.0.0.1:5/'));
check('a fragment is refused', !OAuthService::redirectAllowed($svc, 'https://app.example/cb#x'));
check('a confidential client gets exact matches only',
    OAuthService::redirectAllowed($svc, 'https://app.example/cb') && !OAuthService::redirectAllowed($svc, 'https://app.example/cb2')
    && !OAuthService::redirectAllowed($svc, 'http://127.0.0.1:5/'));
check('scope: mail, or none at all, or with offline_access', OAuthService::scopeOf('mail') === 'mail'
    && OAuthService::scopeOf('') === 'mail' && OAuthService::scopeOf('mail offline_access') === 'mail');
check('scope: anything else is refused', OAuthService::scopeOf('admin') === null);
check('PKCE S256, as RFC 7636 appendix B computes it',
    OAuthService::s256('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk') === 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM');
check('redirectWith adds to an existing query, leaving out empty values',
    OAuthService::redirectWith('http://127.0.0.1:5/cb?x=1', ['code' => 'a b', 'state' => '']) === 'http://127.0.0.1:5/cb?x=1&code=a+b');

echo "2. The flow, with a database\n";
$host = env('DB_HOST');
if ($host === '') {
    echo "  skip - no database (set DB_HOST, DB_USER, DB_PASS)\n";
} else {
    $dsn = 'mysql:host=' . $host . ';port=' . (env('DB_PORT') ?: '3306') . ';charset=utf8mb4';
    $pdo = new PDO($dsn, env('DB_USER'), env('DB_PASS') ?: env('DB_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    $scratch = 'astrx_oauth_test';
    $pdo->exec("DROP DATABASE IF EXISTS {$scratch}");
    $pdo->exec("CREATE DATABASE {$scratch}");
    $pdo->exec("USE {$scratch}");
    register_shutdown_function(static fn () => $pdo->exec("DROP DATABASE IF EXISTS {$scratch}"));

    // The columns of user/banlist the account check reads, then the
    // migration's own tables and clients.
    $pdo->exec('CREATE TABLE `user` (`id` BINARY(16) PRIMARY KEY, `mailbox` VARCHAR(64) NULL,
                `deleted` TINYINT NOT NULL DEFAULT 0, `deletion_mode` VARCHAR(32) NULL) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE `banlist` (`id` INT PRIMARY KEY AUTO_INCREMENT, `ban_route` VARCHAR(32) NOT NULL,
                `end` DATETIME NULL, `active` TINYINT NOT NULL DEFAULT 1) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE `banlist_user` (`ban_id` INT NOT NULL, `user_id` BINARY(16) NOT NULL) ENGINE=InnoDB');
    $sql = (string) file_get_contents(dirname(__DIR__) . '/vendor/astrx/cms/resources/sql/migrate_zzzzzzzzzzz_oauth.sql');
    $sql = (string) preg_replace('/^\s*--.*$/m', '', $sql);
    foreach (explode(';', $sql) as $stmt) {
        if (preg_match('/^\s*(CREATE TABLE IF NOT EXISTS `oauth_|INSERT IGNORE INTO `oauth_client`)/', $stmt) === 1) {
            $pdo->exec($stmt);
        }
    }

    $alice = str_repeat('a', 32);
    $bob   = str_repeat('b', 32);
    $pdo->exec("INSERT INTO `user` (id, mailbox) VALUES (UNHEX('{$alice}'), 'alice'), (UNHEX('{$bob}'), 'bob')");

    $config = new OAuthConfig();
    $config->setMailDomain('Example.ONION');
    $config->setIntrospectSecret('s3cret');
    $oauth = new OAuthService(new OAuthRepository($pdo), $config);

    $verifier  = rtrim(strtr(base64_encode(random_bytes(40)), '+/', '-_'), '=');
    $challenge = OAuthService::s256($verifier);
    $redirect  = 'http://127.0.0.1:40123/';
    $q = ['response_type' => 'code', 'client_id' => 'thunderbird', 'redirect_uri' => $redirect, 'scope' => 'mail',
          'state' => 'xyz', 'code_challenge' => $challenge, 'code_challenge_method' => 'S256'];

    $r = $oauth->checkAuthorize($q);
    check('a good request is accepted', $r['ok'] === true && $r['client']['name'] === 'Thunderbird');
    $r = $oauth->checkAuthorize(['client_id' => 'nobody'] + $q);
    check('an unknown client is shown on the site, not sent anywhere', $r['ok'] === false && $r['redirect'] === false);
    $r = $oauth->checkAuthorize(['redirect_uri' => 'https://evil.example/'] + $q);
    check('an unregistered redirect too', $r['ok'] === false && $r['redirect'] === false);
    $r = $oauth->checkAuthorize(['code_challenge' => ''] + $q);
    check('no PKCE: refused, back to the app', $r['ok'] === false && $r['redirect'] === true && $r['error'] === 'invalid_request');
    $r = $oauth->checkAuthorize(['code_challenge_method' => 'plain'] + $q);
    check('plain PKCE is refused', $r['ok'] === false && $r['error'] === 'invalid_request');
    $r = $oauth->checkAuthorize(['response_type' => 'token'] + $q);
    check('the implicit flow is refused', $r['ok'] === false && $r['error'] === 'unsupported_response_type');

    $code = $oauth->issueCode('thunderbird', $alice, $redirect, 'mail', $challenge)->unwrap();
    $form = ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirect, 'client_id' => 'thunderbird'];
    $t = $oauth->token(['code_verifier' => $verifier, 'redirect_uri' => 'http://127.0.0.1:1/'] + $form, null);
    check('another redirect URI at the exchange is refused', $t['status'] === 400 && ($t['body']['error'] ?? '') === 'invalid_grant');
    $code = $oauth->issueCode('thunderbird', $alice, $redirect, 'mail', $challenge)->unwrap();
    $form['code'] = $code;
    $t = $oauth->token(['code_verifier' => strrev($verifier)] + $form, null);
    check('a wrong verifier is refused', $t['status'] === 400);
    $t = $oauth->token(['code_verifier' => $verifier] + $form, null);
    check('…and spends the code', $t['status'] === 400, json_encode($t['body']) ?: '');
    $code = $oauth->issueCode('thunderbird', $alice, $redirect, 'mail', $challenge)->unwrap();
    $form['code'] = $code;
    $t = $oauth->token(['code_verifier' => $verifier] + $form, null);
    $access  = (string) ($t['body']['access_token'] ?? '');
    $refresh = (string) ($t['body']['refresh_token'] ?? '');
    check('the right verifier gets tokens', $t['status'] === 200 && $access !== '' && $refresh !== ''
        && ($t['body']['token_type'] ?? '') === 'Bearer' && ($t['body']['scope'] ?? '') === 'mail');
    check('a code works once', $oauth->token(['code_verifier' => $verifier] + $form, null)['status'] === 400);
    check('another client cannot use it',
        $oauth->token(['client_id' => 'mail-app', 'code_verifier' => $verifier] + $form, null)['status'] === 400);

    $i = $oauth->introspect($access);
    check('introspection: active, with the address the app signs in as',
        $i['active'] === true && $i['username'] === 'alice@example.onion' && $i['scope'] === 'mail', json_encode($i) ?: '');
    check('a refresh token is not an access token', $oauth->introspect($refresh) === ['active' => false]);
    check('nor is nonsense', $oauth->introspect('nope') === ['active' => false]);
    check('only the mail server may ask',
        $oauth->introspectorOk('dovecot', 's3cret') && !$oauth->introspectorOk('dovecot', 'x') && !$oauth->introspectorOk('root', 's3cret'));

    $r1 = $oauth->token(['grant_type' => 'refresh_token', 'refresh_token' => $refresh, 'client_id' => 'thunderbird'], null);
    $refresh2 = (string) ($r1['body']['refresh_token'] ?? '');
    check('a refresh gives new tokens', $r1['status'] === 200 && $refresh2 !== '' && $refresh2 !== $refresh);
    $r2 = $oauth->token(['grant_type' => 'refresh_token', 'refresh_token' => $refresh, 'client_id' => 'thunderbird'], null);
    check('a refresh token used twice is refused…', $r2['status'] === 400);
    check('…and the whole grant with it', $oauth->introspect((string) $r1['body']['access_token'])['active'] === false
        && $oauth->token(['grant_type' => 'refresh_token', 'refresh_token' => $refresh2, 'client_id' => 'thunderbird'], null)['status'] === 400);

    // A member revokes an app; a ban or a closed account stops mail.
    $code = $oauth->issueCode('thunderbird', $alice, $redirect, 'mail', $challenge)->unwrap();
    $t = $oauth->token(['code' => $code, 'code_verifier' => $verifier] + $form, null);
    $access = (string) $t['body']['access_token'];
    $grants = $oauth->grantsOf($alice);
    check('the member sees the app', count($grants) === 1 && $grants[0]['client_name'] === 'Thunderbird');
    check('another member cannot revoke it', !$oauth->revokeForUser($grants[0]['grant_id'], $bob));
    $pdo->exec("INSERT INTO banlist (ban_route, active) VALUES ('chat', 1)");
    $pdo->exec("INSERT INTO banlist_user VALUES (LAST_INSERT_ID(), UNHEX('{$alice}'))");
    check('a chat ban leaves mail alone', $oauth->introspect($access)['active'] === true);
    $pdo->exec("INSERT INTO banlist (ban_route, active) VALUES ('site', 1)");
    $pdo->exec("INSERT INTO banlist_user VALUES (LAST_INSERT_ID(), UNHEX('{$alice}'))");
    check('a site ban stops it', $oauth->introspect($access)['active'] === false);
    $pdo->exec("UPDATE banlist SET active = 0 WHERE ban_route = 'site'");
    $pdo->exec("UPDATE `user` SET deletion_mode = 'keep_visible' WHERE id = UNHEX('{$alice}')");
    check('so does closing the account', $oauth->introspect($access)['active'] === false);
    $pdo->exec("UPDATE `user` SET deletion_mode = NULL WHERE id = UNHEX('{$alice}')");
    check('the member revokes it', $oauth->revokeForUser($grants[0]['grant_id'], $alice)
        && $oauth->introspect($access)['active'] === false && $oauth->grantsOf($alice) === []);

    $w1 = $oauth->mintInternal($bob)->unwrap();
    $w2 = $oauth->mintInternal($bob)->unwrap();
    check('the webmail gets a token for a member…', is_string($w1) && $oauth->introspect($w1)['username'] === 'bob@example.onion');
    $n = (int) $pdo->query("SELECT COUNT(*) FROM oauth_grant WHERE client_id = 'site-webmail'")->fetchColumn();
    check('…under one grant, however often', is_string($w2) && $w2 !== $w1 && $n === 1, (string) $n);
    check('…not shown among the member\'s apps', $oauth->grantsOf($bob) === []);
    $config->setIntrospectSecret('');
    check('without the introspection secret, none', $oauth->mintInternal($bob)->unwrap() === null);
}

echo "\n{$PASS} passed, {$FAIL} failed\n";
exit($FAIL === 0 ? 0 : 1);
