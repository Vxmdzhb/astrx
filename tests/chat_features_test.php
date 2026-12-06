<?php
declare(strict_types=1);

/**
 * The chat's audiences, sounds, sealed images, mentions and who takes
 * private messages (module-chat; le-chat-php's issues).
 *
 *   1. Audiences: who reads and writes members-only and staff-only messages,
 *      and what the send box's values mean.
 *   2. The sounds are real WAV files, each different.
 *   3. A sealed image opens with its key only, and not once a byte changed;
 *      the key must be 64 hex characters.
 *   4. A mention is the nick as a word of its own, @ or not, any case.
 *   5. With a database: who may send someone a private message, by their
 *      setting (staff always may).
 *
 * Part 5 needs MariaDB/MySQL (ASTRX_TEST_DB_* or DB_*) and works in a scratch
 * database of its own, dropped afterwards; without one it is skipped.
 *
 * Run:  php tests/chat_features_test.php
 */

use AstrX\Chat\ChatAttachmentService;
use AstrX\Chat\ChatAudience;
use AstrX\Chat\ChatConfig;
use AstrX\Chat\ChatSettingsRepository;
use AstrX\Chat\ChatSettingsService;
use AstrX\Chat\ChatSound;
use AstrX\Chat\Controller\ChatStreamController;
use AstrX\Support\Paths;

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

echo "1. Audiences\n";
check('guests read and write only what is for everyone', ChatAudience::capOf(false, false) === ChatAudience::EVERYONE);
check('members also members-only, staff everything',
    ChatAudience::capOf(true, false) === ChatAudience::MEMBERS && ChatAudience::capOf(true, true) === ChatAudience::STAFF);
check('the send box: everyone, members, staff, or a nick',
    ChatAudience::fromTo('') === 0 && ChatAudience::fromTo('@members') === 1 && ChatAudience::fromTo('@staff') === 2
    && ChatAudience::fromTo('members') === null && ChatAudience::fromTo('Ash') === null);
check('tags', ChatAudience::tag(0) === '' && ChatAudience::tag(1) === '[M]' && ChatAudience::tag(2) === '[S]');

echo "2. Sounds\n";
$wavs = [];
foreach ([ChatSound::PM, ChatSound::MENTION, ChatSound::MESSAGE] as $k) {
    $w = ChatSound::wav($k);
    $wavs[$k] = $w;
    $len = unpack('V', substr($w, 40, 4));
    check("{$k}: a RIFF/WAVE file whose sizes add up, under 6 KiB",
        str_starts_with($w, 'RIFF') && substr($w, 8, 4) === 'WAVE' && is_array($len) && $len[1] === strlen($w) - 44 && strlen($w) < 6144);
}
check('three different sounds', count(array_unique($wavs)) === 3);
check('as a data: URI', str_starts_with(ChatSound::dataUri(ChatSound::PM), 'data:audio/wav;base64,UklGR'));

echo "3. Sealed images\n";
$key   = random_bytes(32);
$img   = random_bytes(5000);
$box   = ChatAttachmentService::seal($img, $key);
check('sealed, it is not the image', !str_contains($box, substr($img, 0, 64)) && strlen($box) > strlen($img));
check('opened with the key', ChatAttachmentService::open($box, $key) === $img);
check('not with another', ChatAttachmentService::open($box, random_bytes(32)) === null);
$bad = $box;
$bad[100] = chr(ord($bad[100]) ^ 1);
check('not once a byte changed', ChatAttachmentService::open($bad, $key) === null);
check('nor a stub', ChatAttachmentService::open('short', $key) === null);
check('two seals of one image differ (fresh nonce)', ChatAttachmentService::seal($img, $key) !== $box);
$config = new ChatConfig(Paths::standard(sys_get_temp_dir()));
check('no key: files stay plain', $config->uploadKey() === null);
$config->setUploadKey(str_repeat('ab', 32));
check('a 64-hex key is 32 bytes', $config->uploadKey() === str_repeat("\xab", 32));
$config->setUploadKey('not hex at all');
check('anything else is no key', $config->uploadKey() === null);

echo "4. Mentions\n";
check('the nick as a word', ChatStreamController::mentions('hi Ash, welcome', 'Ash') && ChatStreamController::mentions('@ash look', 'Ash'));
check('not inside another word', !ChatStreamController::mentions('Ashley is here', 'Ash') && !ChatStreamController::mentions('trash', 'Ash'));
check('unicode and punctuation', ChatStreamController::mentions('ciao Ève!', 'Ève') && !ChatStreamController::mentions('anything', ''));

echo "5. Who takes private messages\n";
$host = env('DB_HOST');
if ($host === '') {
    echo "  skip - no database (set DB_HOST, DB_USER, DB_PASS)\n";
} else {
    $dsn = 'mysql:host=' . $host . ';port=' . (env('DB_PORT') ?: '3306') . ';charset=utf8mb4';
    $pdo = new PDO($dsn, env('DB_USER'), env('DB_PASS') ?: env('DB_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    $scratch = 'astrx_chat_features_test';
    $pdo->exec("DROP DATABASE IF EXISTS {$scratch}");
    $pdo->exec("CREATE DATABASE {$scratch}");
    $pdo->exec("USE {$scratch}");
    register_shutdown_function(static fn () => $pdo->exec("DROP DATABASE IF EXISTS {$scratch}"));
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $schema = dirname(__DIR__) . '/vendor/astrx/module-chat/resources/sql/schema/';
    foreach (['0010_chat_add_chat.sql', '0100_chat_parity_cde.sql', '0110_chat_profile.sql', '0120_chat_profile_tz.sql',
              '0280_chat_api_audiences.sql'] as $f) {
        $sql = (string) preg_replace('/^\s*--.*$/m', '', (string) file_get_contents($schema . $f));
        foreach (explode(';', $sql) as $stmt) {
            if (preg_match('/^\s*(CREATE TABLE IF NOT EXISTS|ALTER TABLE)\s+`chat_settings`/i', $stmt) === 1) {
                $pdo->exec($stmt);
            }
        }
    }
    $settings = new ChatSettingsService(new ChatSettingsRepository($pdo), new ChatConfig(Paths::standard(sys_get_temp_dir())));
    $to = str_repeat('c', 32);
    check('by default, from anyone', $settings->acceptsPmFrom($to, false, false));
    $settings->saveExtras($to, ChatSettingsService::PM_FROM_MEMBERS, ChatSettingsService::SOUND_PM);
    $eff = $settings->effective($to);
    check('the setting is kept, with the sound', $eff['pm_from'] === 1 && $eff['sound'] === 1);
    check('members only: a guest is refused, a member is not',
        !$settings->acceptsPmFrom($to, false, false) && $settings->acceptsPmFrom($to, true, false));
    $settings->saveExtras($to, ChatSettingsService::PM_FROM_NOBODY, 0);
    check('nobody: not even members, but staff', !$settings->acceptsPmFrom($to, true, false) && $settings->acceptsPmFrom($to, false, true));
    $settings->saveExtras($to, 99, -5);
    $eff = $settings->effective($to);
    check('out-of-range values are clamped', $eff['pm_from'] === 3 && $eff['sound'] === 0);
}

echo "\n{$PASS} passed, {$FAIL} failed\n";
exit($FAIL === 0 ? 0 : 1);
