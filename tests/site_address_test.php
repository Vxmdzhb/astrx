<?php
declare(strict_types=1);

/**
 * The site's address for links that leave the page (emails, feeds, the
 * sitemap): AstrX\Page\SiteAddress.
 *
 * A visitor on one of the site's configured addresses (its clearnet URL, its
 * onion) gets links to that address; any other Host header gets the main
 * address; with nothing configured, the request's own address is used.
 *
 * Standalone: no bootstrap, no database.
 */

use AstrX\Config\Config;
use AstrX\Http\Request;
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
        echo "  FAIL - {$label}" . ($detail !== '' ? "\n         {$detail}" : '') . "\n";
    }
}

const ONION = 'http://abcdefghijklmnopqrstuvwxyz234567abcdefghijklmnopqrstuv.onion';

/** @param array<string, mixed> $contentManager */
function site(array $server, array $contentManager): SiteAddress
{
    $file = tempnam(sys_get_temp_dir(), 'astrx_site_') . '.php';
    file_put_contents($file, '<?php return ' . var_export(['ContentManager' => $contentManager], true) . ';');
    $config = new Config(new DiagnosticsCollector(), $file);
    unlink($file);
    $_SERVER = $server + ['REQUEST_URI' => '/en/register', 'REQUEST_METHOD' => 'GET'];
    $_GET = $_POST = $_COOKIE = $_FILES = [];
    return new SiteAddress($config, Request::fromGlobals()->unwrap());
}

$configured = ['site_url' => 'https://example.org/', 'alternate_urls' => [ONION, 'not a url'], 'website_name' => 'Example'];
$clearnet   = ['HTTP_HOST' => 'example.org', 'HTTPS' => 'on', 'SERVER_PORT' => 443];
$onion      = ['HTTP_HOST' => substr(ONION, 7), 'SERVER_PORT' => 80];

echo "1. Which address a link uses\n";
check('a visitor on the clearnet gets clearnet links', site($clearnet, $configured)->base() === 'https://example.org');
check('a visitor on the onion gets onion links', site($onion, $configured)->base() === ONION);
check('another Host header gets the main address',
    site(['HTTP_HOST' => 'evil.example', 'SERVER_PORT' => 80], $configured)->base() === 'https://example.org');
check('the onion over HTTPS is not the configured HTTP onion',
    site($onion + ['HTTPS' => 'on'], $configured)->base() === 'https://example.org');
check('with nothing configured, the request\'s own address',
    site(['HTTP_HOST' => 'localhost:8082', 'SERVER_PORT' => 8082], [])->base() === 'http://localhost:8082');

echo "\n2. The configured list\n";
check('main address first, trailing slash and non-URLs dropped',
    site($clearnet, $configured)->addresses() === ['https://example.org', ONION],
    json_encode(site($clearnet, $configured)->addresses()) ?: '');
check('the name is the one Admin > System sets', site($clearnet, $configured)->name() === 'Example');
check('…or AstrX when it is empty', site($clearnet, [])->name() === 'AstrX');

echo "\n" . str_repeat('=', 40) . "\n{$PASS} passed, {$FAIL} failed\n";
exit($FAIL === 0 ? 0 : 1);
