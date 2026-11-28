<?php
declare(strict_types=1);

/**
 * ConfigWriter edits a config file in place (no bootstrap, no database).
 *
 *   1. A changed value is rewritten where it stands; the comments, the layout
 *      and the values computed by code (getenv()) that the save leaves alone
 *      stay as they are, also when the save passes them unchanged.
 *   2. New keys go at the end of their section, in the order given, after a
 *      comment that ends the last entry's line; a last entry without a comma
 *      gets one; an empty section opens onto lines of its own.
 *   3. A new section goes at the end of the file.
 *   4. A section built by code is replaced whole; a file that is not a plain
 *      `return [ ... ];` (array(), double-quoted keys) is written out whole.
 *   5. Every result reads back as the merged values, and the file keeps its
 *      permissions.
 *
 * Run:  php tests/config_writer_test.php
 */

use AstrX\Config\ConfigDomainResolver;
use AstrX\Config\ConfigWriter;

require_once dirname(__DIR__) . '/src/classloader.php';
require_once dirname(__DIR__) . '/src/support.php';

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

$DIR = sys_get_temp_dir() . '/astrx_config_writer_' . bin2hex(random_bytes(4));
mkdir($DIR);
register_shutdown_function(static function () use ($DIR): void {
    foreach (glob($DIR . '/*') ?: [] as $f) {
        unlink($f);
    }
    rmdir($DIR);
});

/**
 * Write $source as Demo.config.php, save $save over it, and return the new
 * source and what it reads back as.
 *
 * @param array<string, array<string, mixed>> $save
 * @return array{string, mixed}
 */
function saveOver(string $source, array $save): array
{
    global $DIR;
    $file = $DIR . '/Demo.config.php';
    file_put_contents($file, $source);
    $result = (new ConfigWriter(new ConfigDomainResolver($DIR)))->write('Demo', $save);
    if (!$result->isOk()) {
        return ['(write failed)', null];
    }
    if (function_exists('opcache_invalidate')) {
        opcache_invalidate($file, true);
    }
    $text = (string) file_get_contents($file);
    return [$text, include $file];
}

putenv('ASTRX_CW_NAME');

echo "1. Changed values only\n";
$src = <<<'PHP'
<?php
declare(strict_types=1);

return [
    'Demo' => [
        // The site's name, from the environment.
        'name'  => getenv('ASTRX_CW_NAME') ?: 'AstrX',
        'url'   => '',      // set in Admin > System
        'limit' => 10,
        'list'  => ['a', 'b'],
    ],
];
PHP;
[$out, $read] = saveOver($src, ['Demo' => ['name' => 'AstrX', 'url' => 'http://example.onion', 'limit' => 10]]);
check('the changed value is rewritten in place', str_contains($out, "'url'   => 'http://example.onion',      // set in Admin > System"), $out);
check('a value passed unchanged keeps its code', str_contains($out, "getenv('ASTRX_CW_NAME') ?: 'AstrX'"));
check('comments stay', str_contains($out, "// The site's name, from the environment."));
check('nothing else moves', substr_count($out, "\n") === substr_count($src, "\n"));
check('it reads back as the merged values', $read === ['Demo' => ['name' => 'AstrX', 'url' => 'http://example.onion', 'limit' => 10, 'list' => ['a', 'b']]]);
[$out] = saveOver($src, ['Demo' => ['list' => ['a', 'b', 'c']]]);
check('a nested value is written at its own depth', str_contains($out, "        'list'  => [\n            'a',\n            'b',\n            'c',\n        ],\n"), $out);

echo "\n2. New keys\n";
$src = <<<'PHP'
<?php
return [
    'Demo' => [
        'a' => 1,
        'b' => 2 // the last one, no comma
    ],
    'Empty' => [],
];
PHP;
[$out, $read] = saveOver($src, ['Demo' => ['c' => 3, 'd' => ['x' => true]], 'Empty' => ['k' => null]]);
check('new keys follow the last entry, in order, after its comment', str_contains($out,
    "        'b' => 2, // the last one, no comma\n        'c' => 3,\n        'd' => [\n            'x' => true,\n        ],\n    ],"), $out);
check('an empty section opens onto lines of its own', str_contains($out, "    'Empty' => [\n        'k' => null,\n    ],"), $out);
check('it reads back as the merged values', $read === ['Demo' => ['a' => 1, 'b' => 2, 'c' => 3, 'd' => ['x' => true]], 'Empty' => ['k' => null]]);

echo "\n3. New section\n";
[$out, $read] = saveOver($src, ['Fresh' => ['on' => false, 'quote' => "it's"]]);
check('a new section goes at the end of the file', str_ends_with(rtrim($out), "    'Fresh' => [\n        'on' => false,\n        'quote' => 'it\\'s',\n    ],\n];"), $out);
check('the others are kept as written', str_contains($out, "'b' => 2 // the last one, no comma"));
check('it reads back as the merged values', is_array($read) && ($read['Fresh'] ?? null) === ['on' => false, 'quote' => "it's"] && count($read) === 3);

echo "\n4. Files written whole\n";
$src = <<<'PHP'
<?php
return [
    // Built by code: replaced whole when it changes.
    'Demo' => array_merge(['a' => 1], ['b' => 2]),
];
PHP;
[$out, $read] = saveOver($src, ['Demo' => ['b' => 3]]);
check('a section built by code is replaced whole', $read === ['Demo' => ['a' => 1, 'b' => 3]] && str_contains($out, "// Built by code"), $out);
foreach ([
    'array()' => "<?php\nreturn array('Demo' => array('a' => 1));\n",
    'double-quoted keys' => "<?php\nreturn [\"Demo\" => [\"a\" => 1]];\n",
] as $label => $src) {
    [$out, $read] = saveOver($src, ['Demo' => ['b' => 2]]);
    check("{$label}: written whole, with every value", $read === ['Demo' => ['a' => 1, 'b' => 2]] && str_starts_with($out, "<?php\ndeclare(strict_types=1);"), $out);
}

echo "\n5. Permissions\n";
$file = $DIR . '/Demo.config.php';
file_put_contents($file, "<?php\nreturn ['Demo' => ['a' => 1]];\n");
chmod($file, 0640);
(new ConfigWriter(new ConfigDomainResolver($DIR)))->write('Demo', ['Demo' => ['a' => 2]]);
clearstatcache();
check('the file keeps its permissions', (fileperms($file) & 0777) === 0640, sprintf('%o', fileperms($file) & 0777));

echo "\n" . str_repeat('=', 40) . "\n{$PASS} passed, {$FAIL} failed\n";
exit($FAIL === 0 ? 0 : 1);
