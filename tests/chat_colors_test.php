<?php
declare(strict_types=1);

/**
 * The chat's colours and its post box.
 *
 *   1. Random colours: every hue comes out legible on black and on white
 *      (at least 4.3:1 against either), as #rrggbb.
 *   2. Someone who never chose a colour gets one fixed by their identity:
 *      the same every time, and different people mostly differ.
 *   3. The pickers: black or white text on each swatch, a background behind
 *      the colours that vanish on dark or light themes, the CSS that colours
 *      the closed picker, and only #hex or plain names ever reach a style.
 *   4. The post box keeps what was typed across a switch to multiline and
 *      back, once.
 *   5. With a database: whose colour a participant is shown in (their own
 *      choice, then the one picked at the entry form, then the room's default,
 *      then the random one), none at all when the room has colours off, and
 *      the roster's colour following a new choice.
 *
 * Part 5 needs MariaDB/MySQL (ASTRX_TEST_DB_* or DB_*) and works in a scratch
 * database of its own, dropped afterwards; without one it is skipped.
 *
 * Run:  php tests/chat_colors_test.php
 */

use AstrX\Chat\ChatConfig;
use AstrX\Chat\ChatPresenceRepository;
use AstrX\Chat\ChatPresenceService;
use AstrX\Chat\ChatSettingsRepository;
use AstrX\Chat\ChatSettingsService;
use AstrX\Chat\ChatStyles;
use AstrX\Support\Paths;
use AstrX\User\UserSession;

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

/** @return array{int, int, int} */
function rgb(string $hex): array
{
    return [(int) hexdec(substr($hex, 1, 2)), (int) hexdec(substr($hex, 3, 2)), (int) hexdec(substr($hex, 5, 2))];
}

$_SESSION = [];

echo "1. Random colours\n";
$worstBlack = 99.0;
$worstWhite = 99.0;
$allHex     = true;
for ($h = 0; $h < 360; $h++) {
    $c = ChatStyles::midTone($h);
    $allHex = $allHex && preg_match('/^#[0-9a-f]{6}$/', $c) === 1;
    $l = ChatStyles::luminance(rgb($c));
    $worstBlack = min($worstBlack, ($l + 0.05) / 0.05);
    $worstWhite = min($worstWhite, 1.05 / ($l + 0.05));
}
check('every hue gives a #rrggbb colour', $allHex);
check('every hue reads on black (≥ 4.3:1)', $worstBlack >= 4.3, (string) round($worstBlack, 2));
check('every hue reads on white (≥ 4.3:1)', $worstWhite >= 4.3, (string) round($worstWhite, 2));
$picks = [];
for ($i = 0; $i < 40; $i++) {
    $picks[ChatStyles::randomColor()] = true;
}
check('"Random" draws different colours', count($picks) >= 10, (string) count($picks));
check('a random pick is a colour, never the word', !isset($picks['random']) && !isset($picks['']));

echo "2. The colour of someone who never chose one\n";
check('the same identity gets the same colour', ChatStyles::colorFor('abc') === ChatStyles::colorFor('abc'));
$seen = [];
for ($i = 0; $i < 50; $i++) {
    $seen[ChatStyles::colorFor(bin2hex(random_bytes(16)))] = true;
}
check('different identities mostly get different colours', count($seen) >= 30, (string) count($seen));
$l = ChatStyles::luminance(rgb(ChatStyles::colorFor('abc')));
check('it is legible too', ($l + 0.05) / 0.05 >= 4.3 && 1.05 / ($l + 0.05) >= 4.3);

echo "3. The pickers\n";
check('black text on a yellow swatch', ChatStyles::textOn('yellow') === '#000000');
check('white text on a navy swatch', ChatStyles::textOn('navy') === '#ffffff');
check('black is listed on a light background', ChatStyles::swatchFor('black') === '#d0d0d0');
check('white is listed on a dark background', ChatStyles::swatchFor('white') === '#303030');
check('red is listed on the theme', ChatStyles::swatchFor('red') === '');
$opts = ChatStyles::pickerOptions();
check('the text picker lists the whole palette, with no "Default"',
    count($opts) === count(ChatStyles::palette()) && !in_array('', array_column($opts, 'value'), true));
$css = ChatStyles::pickerCss();
check('"Random" is drawn as a rainbow', str_contains($css, 'option.chat-rainbow') && str_contains($css, 'linear-gradient'));
check('the closed picker takes the chosen colour',
    str_contains($css, '.chat-color-pick:has(option[value="red"]:checked) { color: red; }'));
check('a chosen black keeps its light background when closed',
    str_contains($css, '.chat-color-pick:has(option[value="black"]:checked) { color: black; background-color: #d0d0d0; }'));
check('no "<" in the CSS', !str_contains($css, '<'));
check('a #hex colour is safe', ChatStyles::safeColor('#a1b2c3') === '#a1b2c3');
check('a colour name is safe', ChatStyles::safeColor('teal') === 'teal');
check('CSS smuggled in a colour is refused', ChatStyles::safeColor('red;background:url(x)') === '');
check('colorStyle() writes nothing for a refused colour', ChatStyles::colorStyle('red" onclick="x') === '');

echo "4. The post box's draft\n";
$presence = (new ReflectionClass(ChatPresenceService::class))->newInstanceWithoutConstructor();
$presence->keepDraft("line one\nline two", 'Nova');
check('the draft is kept', $presence->takeDraft() === ['content' => "line one\nline two", 'to' => 'Nova']);
check('and shown once only', $presence->takeDraft() === ['content' => '', 'to' => '']);
$presence->keepDraft('', '');
check('an empty draft keeps nothing', !isset($_SESSION['astrx_chat_draft']));

echo "5. Whose colour a participant is shown in\n";
$host = env('DB_HOST');
if ($host === '') {
    echo "  skip - no database (set DB_HOST, DB_USER, DB_PASS)\n";
} else {
    $dsn = 'mysql:host=' . $host . ';port=' . (env('DB_PORT') ?: '3306') . ';charset=utf8mb4';
    $pdo = new PDO($dsn, env('DB_USER'), env('DB_PASS') ?: env('DB_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    $scratch = 'astrx_chat_colors_test';
    $pdo->exec("DROP DATABASE IF EXISTS {$scratch}");
    $pdo->exec("CREATE DATABASE {$scratch}");
    $pdo->exec("USE {$scratch}");
    register_shutdown_function(static fn () => $pdo->exec("DROP DATABASE IF EXISTS {$scratch}"));

    // chat_settings and chat_presence as the module's migrations build them
    // (without the user table their foreign keys point at).
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $schema = dirname(__DIR__) . '/vendor/astrx/module-chat/resources/sql/schema/';
    foreach (['0010_chat_add_chat.sql', '0100_chat_parity_cde.sql', '0110_chat_profile.sql', '0120_chat_profile_tz.sql', '0280_chat_api_audiences.sql'] as $f) {
        $sql = (string) preg_replace('/^\s*--.*$/m', '', (string) file_get_contents($schema . $f));
        foreach (explode(';', $sql) as $stmt) {
            if (preg_match('/^\s*(CREATE TABLE IF NOT EXISTS|ALTER TABLE)\s+`chat_(settings|presence)`/i', $stmt) === 1) {
                $pdo->exec($stmt);
            }
        }
    }

    $make = static function (bool $allow, string $default) use ($pdo): ChatPresenceService {
        $config = new ChatConfig(Paths::standard(sys_get_temp_dir()));
        $config->setAllowUserColor($allow);
        $config->setDefaultColor($default);
        $settings = new ChatSettingsService(new ChatSettingsRepository($pdo), $config);
        return new ChatPresenceService(new ChatPresenceRepository($pdo), new UserSession(), $config, $settings);
    };
    // A member's session, as UserSession reads it.
    $member = static function (string $id): void {
        $_SESSION = ['logged_in' => true, 'user' => ['id' => $id, 'username' => 'm' . substr($id, 0, 4), 'type' => 1]];
    };
    $guest = static function (string $token, string $nick, ?string $color): void {
        $_SESSION = ['astrx_chat_token' => $token, 'astrx_chat_nick' => $nick];
        if ($color !== null) {
            $_SESSION['astrx_chat_color'] = $color;
        }
    };

    $a = str_repeat('a', 32);
    $member($a);
    $id = $make(true, '')->identity();
    check('a member is recognised', $id !== null && $id->isMember, $id === null ? 'no identity' : '');
    check('a member who never chose gets their random colour',
        $id !== null && $id->color === ChatStyles::colorFor($a), (string) ($id?->color));
    $id = $make(true, 'orange')->identity();
    check('…or the room\'s default, when there is one', $id !== null && $id->color === 'orange', (string) ($id?->color));
    $pdo->prepare('INSERT INTO chat_settings (ident, text_color) VALUES (?, ?)')->execute([$a, 'teal']);
    $id = $make(true, 'orange')->identity();
    check('a member\'s own choice wins (this was ignored before)', $id !== null && $id->color === 'teal', (string) ($id?->color));
    $id = $make(false, 'orange')->identity();
    check('no colour at all when the room has colours off', $id !== null && $id->color === null, (string) ($id?->color));

    // The roster: joined before choosing, then a new choice.
    $presence = $make(true, '');
    $pdo->prepare('UPDATE chat_settings SET text_color = NULL WHERE ident = ?')->execute([$a]);
    $presence->join($presence->identity() ?? throw new RuntimeException('no identity'), ChatPresenceService::STATUS_ACTIVE, null);
    $roster = static fn (): mixed => $pdo->query("SELECT color FROM chat_presence WHERE ident = '{$a}'")->fetchColumn();
    check('the roster shows the colour they joined with', $roster() === ChatStyles::colorFor($a), (string) $roster());
    $pdo->prepare('UPDATE chat_settings SET text_color = ? WHERE ident = ?')->execute(['magenta', $a]);
    $presence->syncColor($a);
    check('and their new colour once they choose one', $roster() === 'magenta', (string) $roster());

    $t = str_repeat('b', 32);
    $guest($t, 'visitor', 'red');
    $id = $make(true, 'orange')->identity();
    check('a guest is shown in the colour picked at the entry form', $id !== null && !$id->isMember && $id->color === 'red', (string) ($id?->color));
    $pdo->prepare('INSERT INTO chat_settings (ident, text_color) VALUES (?, ?)')->execute([$t, '#336699']);
    $id = $make(true, 'orange')->identity();
    check('…until they choose another on the Profile page', $id !== null && $id->color === '#336699', (string) ($id?->color));
    $guest(str_repeat('c', 32), 'other', null);
    $id = $make(true, '')->identity();
    check('a guest without a pick gets a random colour', $id !== null && $id->color === ChatStyles::colorFor(str_repeat('c', 32)), (string) ($id?->color));
}

echo "\n{$PASS} passed, {$FAIL} failed\n";
exit($FAIL === 0 ? 0 : 1);
