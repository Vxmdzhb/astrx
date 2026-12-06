<?php
declare(strict_types=1);

/**
 * OAuth 2.0 and OpenID Connect (cms OAuth/).
 *
 *   1. Redirect URIs: registered ones exactly, loopback on any port for a
 *      client allowed it, nothing else (no fragment, no userinfo, no https
 *      on a loopback client's behalf); what an app may register; scopes;
 *      PKCE S256 (RFC 7636 B).
 *   2. With a database: the authorization request is checked; a code is
 *      exchanged once, with the right verifier and redirect URI only;
 *      refresh tokens rotate, and one used twice revokes its grant;
 *      introspection says active only for a live access token of an account
 *      that may use mail (not closed, not banned — a chat ban aside); a
 *      member revokes an app; the webmail's own token needs the
 *      introspection secret and reuses one grant.
 *   3. Any app: one registers itself (RFC 7591) and signs a member in; its ID
 *      token is signed with a key /oauth-jwks publishes, carries the nonce,
 *      and a member id that differs from app to app; a sign-in token opens
 *      no mailbox; the API scope; a switched-off app; a confidential app the
 *      member already allowed is not asked again, a public one always is.
 *
 * Part 2 needs MariaDB/MySQL (ASTRX_TEST_DB_* or DB_*) and works in a scratch
 * database of its own, dropped afterwards; without one it is skipped.
 *
 * Run:  php tests/oauth_test.php
 */

use AstrX\Config\Config;
use AstrX\Http\Request;
use AstrX\OAuth\OAuthConfig;
use AstrX\OAuth\OAuthKeys;
use AstrX\OAuth\OAuthRepository;
use AstrX\OAuth\OAuthScopes;
use AstrX\OAuth\OAuthService;
use AstrX\OAuth\OAuthSettings;
use AstrX\Page\SiteAddress;
use AstrX\Result\DiagnosticsCollector;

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
check('scopes: known ones kept, in order, unknown ones dropped',
    OAuthScopes::parse('email openid admin openid') === ['openid', 'email'] && OAuthScopes::parse('nothing') === []);
check('scopes: covers', OAuthScopes::covers('openid profile mail', 'mail openid') && !OAuthScopes::covers('openid', 'openid api'));
$mailApp = ['default_scope' => 'mail'];
$plainApp = ['default_scope' => 'openid'];
check('a mail app gets mail, whatever else it asks for',
    OAuthService::grantableScope($mailApp, '') === 'mail' && OAuthService::grantableScope($mailApp, 'openid email') === 'openid email mail'
    && OAuthService::grantableScope($mailApp, 'mail offline_access') === 'mail offline_access');
check('another app gets what it asks for, or its default',
    OAuthService::grantableScope($plainApp, 'profile openid') === 'openid profile' && OAuthService::grantableScope($plainApp, '') === 'openid');
check('nothing known asked for: refused', OAuthService::grantableScope($plainApp, 'admin') === null);
$reg = static fn (array $u, bool $native = true): bool => OAuthService::checkRedirects($u, $native)['ok'];
check('an app may register https, loopback http and (native) a reverse-domain scheme',
    $reg(['https://app.example/cb', 'http://127.0.0.1/cb', 'com.example.app:/oauth']));
check('…not plain http elsewhere, a fragment, credentials or a bare scheme',
    !$reg(['http://app.example/cb']) && !$reg(['https://app.example/cb#x']) && !$reg(['https://u:p@app.example/'])
    && !$reg(['myapp:/cb']) && !$reg(['javascript:alert(1)']) && !$reg(['com.example.app:/oauth'], false));
check('a loopback redirect turns on loopback', OAuthService::checkRedirects(['http://localhost:9/cb'], true)['loopback'] ?? false);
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
    $pdo->exec('CREATE TABLE `user` (`id` BINARY(16) PRIMARY KEY, `username` VARCHAR(64) NOT NULL DEFAULT \'\',
                `display_name` VARCHAR(64) NULL, `avatar` TINYINT NOT NULL DEFAULT 0, `mailbox` VARCHAR(64) NULL,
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
    $sql = (string) file_get_contents(dirname(__DIR__) . '/vendor/astrx/cms/resources/sql/migrate_zzzzzzzzzzzz_oauth_apps.sql');
    $sql = (string) preg_replace('/^\s*--.*$/m', '', $sql);
    foreach (explode(';', $sql) as $stmt) {
        if (preg_match('/^\s*(ALTER TABLE `oauth_|CREATE TABLE IF NOT EXISTS `oauth_|UPDATE `oauth_client`)/', $stmt) === 1) {
            $pdo->exec($stmt);
        }
    }

    $alice = str_repeat('a', 32);
    $bob   = str_repeat('b', 32);
    $pdo->exec("INSERT INTO `user` (id, username, display_name, mailbox)
                VALUES (UNHEX('{$alice}'), 'alice', 'Alice A.', 'alice'), (UNHEX('{$bob}'), 'bob', NULL, 'bob')");

    $config = new OAuthConfig();
    $config->setMailDomain('Example.ONION');
    $config->setIntrospectSecret('s3cret');
    $cfgFile = tempnam(sys_get_temp_dir(), 'astrx_oauth_') . '.php';
    file_put_contents($cfgFile, '<?php return ' . var_export(['ContentManager' => ['site_url' => 'https://example.org/']], true) . ';');
    $siteConfig = new Config(new DiagnosticsCollector(), $cfgFile);
    unlink($cfgFile);
    $_SERVER = ['HTTP_HOST' => 'example.org', 'HTTPS' => 'on', 'SERVER_PORT' => 443, 'REQUEST_URI' => '/en/oauth-token', 'REQUEST_METHOD' => 'POST'];
    $_GET = $_POST = $_COOKIE = $_FILES = [];
    $repo  = new OAuthRepository($pdo);
    $oauth = new OAuthService($repo, $config, new OAuthSettings($repo), new OAuthKeys($repo),
        new SiteAddress($siteConfig, Request::fromGlobals()->unwrap()));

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

    echo "3. Any app, and OpenID Connect\n";
    $app = $oauth->register(['client_name' => 'Notes', 'redirect_uris' => [$redirect], 'token_endpoint_auth_method' => 'none',
                             'scope' => 'openid profile email']);
    $appId = (string) ($app['body']['client_id'] ?? '');
    check('an app registers itself', $app['status'] === 201 && str_starts_with($appId, 'app-') && !isset($app['body']['client_secret']),
        json_encode($app['body']) ?: '');
    check('…badly: refused', $oauth->register(['redirect_uris' => ['http://evil.example/']])['status'] === 400
        && $oauth->register(['redirect_uris' => [$redirect], 'grant_types' => ['password']])['status'] === 400);
    $oauth->settings()->set('dynamic', 'off');
    check('…not when the admin says no', $oauth->register(['redirect_uris' => [$redirect]])['status'] === 403);
    $oauth->settings()->set('dynamic', 'on');
    $q3 = ['response_type' => 'code', 'client_id' => $appId, 'redirect_uri' => $redirect, 'scope' => 'openid profile email',
           'state' => 's', 'nonce' => 'n0nce', 'code_challenge' => $challenge, 'code_challenge_method' => 'S256'];
    $r = $oauth->checkAuthorize($q3);
    check('its request is accepted, as asked', $r['ok'] === true && $r['scope'] === 'openid profile email' && $r['nonce'] === 'n0nce');
    check('the answer names the issuer (RFC 9207)', str_contains($oauth->answer($redirect, ['code' => 'c']), 'iss=https%3A%2F%2Fexample.org'));
    check('a public app is always asked', !$oauth->alreadyAllowed($r['client'], $alice, $redirect, 'openid'));
    $code = $oauth->issueCode($appId, $alice, $redirect, 'openid profile email', $challenge, 'n0nce')->unwrap();
    $t = $oauth->token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirect,
                        'client_id' => $appId, 'code_verifier' => $verifier], null);
    $idToken = (string) ($t['body']['id_token'] ?? '');
    $claims  = $oauth->keys()->verify($idToken);
    check('an ID token, signed with a published key', $t['status'] === 200 && $claims !== null
        && count($oauth->keys()->jwks()['keys']) === 1, json_encode($t['body']) ?: '');
    check('…for this app, with the nonce and what the scopes allow', ($claims['aud'] ?? '') === $appId
        && ($claims['iss'] ?? '') === 'https://example.org' && ($claims['nonce'] ?? '') === 'n0nce'
        && ($claims['preferred_username'] ?? '') === 'alice' && ($claims['name'] ?? '') === 'Alice A.'
        && ($claims['email'] ?? '') === 'alice@example.onion', json_encode($claims) ?: '');
    $tampered = substr($idToken, 0, -4) . (substr($idToken, -4) === 'AAAA' ? 'BBBB' : 'AAAA');
    check('a tampered one does not verify', $oauth->keys()->verify($tampered) === null);
    $appAccess = (string) $t['body']['access_token'];
    $ui = $oauth->userinfo($appAccess);
    check('userinfo answers with the same member id', $ui['status'] === 200 && ($ui['body']['sub'] ?? '') === ($claims['sub'] ?? 'x'));
    check('each app sees another member id', $oauth->subjectFor($appId, $alice) !== $oauth->subjectFor('thunderbird', $alice)
        && $oauth->subjectFor($appId, $alice) === $oauth->subjectFor($appId, strtoupper($alice)));
    check('a sign-in opens no mailbox', $oauth->introspect($appAccess) === ['active' => false]);
    check('nor the API, nor the chat', $oauth->bearer($appAccess, OAuthScopes::API) === null
        && $oauth->bearer($appAccess, OAuthScopes::CHAT) === null && $oauth->bearer($appAccess, OAuthScopes::OPENID) === $alice);
    $code = $oauth->issueCode($appId, $bob, $redirect, 'openid api', $challenge)->unwrap();
    $t = $oauth->token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirect,
                        'client_id' => $appId, 'code_verifier' => $verifier], null);
    check('the api scope works as an API key', $oauth->bearer((string) $t['body']['access_token'], OAuthScopes::API) === $bob);

    $oauth->settings()->set('sensitive', 'verified');
    $r = $oauth->checkAuthorize(['scope' => 'openid mail'] + $q3);
    check('unverified apps can be kept from mail', $r['ok'] === false && $r['error'] === 'invalid_scope');
    $oauth->settings()->set('sensitive', 'allow');
    check('…and are not by default', $oauth->checkAuthorize(['scope' => 'openid mail'] + $q3)['ok'] === true);

    $repo->setFlags($appId, false, true);
    check('a switched-off app: its tokens stop, its requests are refused',
        $oauth->userinfo($appAccess)['status'] === 401 && $oauth->checkAuthorize($q3)['ok'] === false);

    $conf = $oauth->register(['client_name' => 'Forum', 'redirect_uris' => ['https://forum.example/cb']]);
    $confId = (string) $conf['body']['client_id'];
    $secret = (string) $conf['body']['client_secret'];
    $c = $repo->client($confId)->unwrap();
    check('a confidential app not yet allowed is asked', $c !== null && !$oauth->alreadyAllowed($c, $alice, 'https://forum.example/cb', 'openid'));
    $code = $oauth->issueCode($confId, $alice, 'https://forum.example/cb', 'openid', null)->unwrap();
    $t = $oauth->token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => 'https://forum.example/cb'], [$confId, $secret]);
    check('…its secret gets the tokens', $t['status'] === 200 && isset($t['body']['id_token']));
    check('…and once allowed, it is not asked again for as much', $c !== null
        && $oauth->alreadyAllowed($c, $alice, 'https://forum.example/cb', 'openid')
        && !$oauth->alreadyAllowed($c, $alice, 'https://forum.example/cb', 'openid mail'));
    check('a wrong secret gets nothing', $oauth->token(['grant_type' => 'refresh_token', 'refresh_token' => 'x'], [$confId, 'nope'])['status'] === 401);
}

echo "\n{$PASS} passed, {$FAIL} failed\n";
exit($FAIL === 0 ? 0 : 1);
