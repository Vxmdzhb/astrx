<?php
declare(strict_types=1);

/**
 * Bangs on the Search page (AstrX\Search\Bangs): finding the bang, building
 * the address, and the admin's list. No database, no server.
 *
 * Run:  php tests/bangs_test.php
 */

use AstrX\Search\Bangs;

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

echo "1. Finding the bang\n";
check('at the start', Bangs::parse('!w rust borrow checker') === ['name' => 'w', 'rest' => 'rust borrow checker']);
check('at the end', Bangs::parse('tor relays !Onion') === ['name' => 'onion', 'rest' => 'tor relays']);
check('the first wins over the last', Bangs::parse('!a middle !b') === ['name' => 'a', 'rest' => 'middle !b']);
check('alone, with nothing to search', Bangs::parse('  !git ') === ['name' => 'git', 'rest' => '']);
check('in the middle it is just a word', Bangs::parse('what is !important here') === null);
check('a lone "!" is not a bang', Bangs::parse('wow !') === null);
check('punctuation is not a bang name', Bangs::parse('!<script> x') === null);
check('no query, no bang', Bangs::parse('') === null);

echo "\n2. The address\n";
check('the query is URL-encoded into {q}', Bangs::target('https://x.example/s?q={q}', 'a&b c/d') === 'https://x.example/s?q=a%26b%20c%2Fd');
check('a CR/LF in the query cannot split the header', !str_contains(Bangs::target('https://x.example/?q={q}', "a\r\nSet-Cookie: x"), "\n"));

echo "\n3. Valid addresses\n";
check('https with {q}', Bangs::validTemplate('https://duckduckgo.com/?q={q}'));
check('http with {q} in the path', Bangs::validTemplate('http://abc.onion/search/{q}'));
check('no {q}', !Bangs::validTemplate('https://example.com/'));
check('javascript:', !Bangs::validTemplate('javascript:alert({q})'));
check('a space or control character', !Bangs::validTemplate("https://x.example/?q={q}\nX: y"));
check('credentials in the address', !Bangs::validTemplate('https://user:pw@x.example/?q={q}'));
check('no host', !Bangs::validTemplate('https:///?q={q}'));

echo "\n4. The admin's list\n";
$p = Bangs::parseLines("# mine\nddg https://duckduckgo.com/?q={q}\n\n!SX  https://searx.example/?q={q}\nbad\nwp ftp://x/{q}");
check('good lines kept, "!" and case dropped', $p['bangs'] === ['ddg' => 'https://duckduckgo.com/?q={q}', 'sx' => 'https://searx.example/?q={q}'], var_export($p, true));
check('bad lines named by number', $p['bad'] === [5, 6]);
check('format and parse round-trip', Bangs::parseLines(Bangs::format($p['bangs']))['bangs'] === $p['bangs']);
$b = new Bangs();
$numeric = Bangs::parseLines('42 https://x.example/?q={q}');
$b->setExternal($numeric['bangs']);
check('a numeric shortcut survives a config reload', $numeric['bad'] === [] && isset($b->external()['42']));
check('the defaults are all valid', count(array_filter(Bangs::DEFAULTS, [Bangs::class, 'validTemplate'])) === count(Bangs::DEFAULTS));
$b->setExternal(['ok' => 'https://x.example/?q={q}', 'Bad Name' => 'https://y.example/?q={q}', 'js' => 'javascript:{q}', 7 => 'https://z/{q}']);
check('the config keeps only valid bangs', $b->external() === ['ok' => 'https://x.example/?q={q}', 7 => 'https://z/{q}']);

echo "\n" . str_repeat('=', 40) . "\n{$PASS} passed, {$FAIL} failed\n";
exit($FAIL === 0 ? 0 : 1);
