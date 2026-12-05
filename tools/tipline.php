<?php
declare(strict_types=1);

/**
 * AstrX tip-line offline crypto helper — `php tools/tipline.php <command>`
 *
 * Deliberately STANDALONE: it pulls in no AstrX bootstrap, no database, no
 * autoloader — nothing but ext-sodium. Copy this one file to an offline machine
 * and run it there, so the tip-line SECRET key never has to exist on the public
 * server (whose compromise is exactly what the sealed-box design defends against).
 *
 * On the operator's computer:
 *   (umask 077; php tools/tipline.php keygen > keys.txt)
 *   php tools/tipline.php decrypt keys.txt ~/Downloads/tip-1.b64
 *
 * Existing bare base64 secret keys and batches on stdin are also supported.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("This tool runs on the command line only.\n");
}

if (!extension_loaded('sodium')) {
    fwrite(STDERR, "ERROR: ext-sodium is required (php-sodium).\n");
    exit(1);
}

/** @var list<string> $argv */
$argv = $argv ?? [];
$cmd  = $argv[1] ?? 'help';

function tl_out(string $s): void { fwrite(STDOUT, $s); }
function tl_err(string $s): void { fwrite(STDERR, $s); }

/** @return never */
function tl_fail(string $msg): void
{
    tl_err("ERROR: {$msg}\n");
    exit(1);
}

function tl_usage(): void
{
    tl_out(
        "AstrX tip-line offline helper\n\n" .
        "  php tools/tipline.php keygen\n" .
        "  php tools/tipline.php decrypt <secret-key-file> [downloaded-tip.b64]   (or pipe tips on stdin)\n"
    );
}

switch ($cmd) {
    case 'keygen':
        $kp  = sodium_crypto_box_keypair();
        $pub = sodium_crypto_box_publickey($kp);
        $sec = sodium_crypto_box_secretkey($kp);
        tl_out("# AstrX tip-line keypair\n");
        tl_out("# PUBLIC KEY — paste into admin -> Tip line:\n");
        tl_out(base64_encode($pub) . "\n\n");
        tl_out("# SECRET KEY — keep OFFLINE, never on the server:\n");
        tl_out(base64_encode($sec) . "\n");
        sodium_memzero($sec);
        sodium_memzero($kp);
        exit(0);

    case 'decrypt':
        if (count($argv) > 4) {
            tl_fail('usage: decrypt <secret-key-file> [downloaded-tip.b64]');
        }
        $file = $argv[2] ?? '';
        if ($file === '' || !is_file($file) || !is_readable($file)) {
            tl_fail('first supply the original offline secret-key file, then the downloaded tip: decrypt KEYFILE TIP.b64');
        }
        $raw = file_get_contents($file);
        if ($raw === false) {
            tl_fail('could not read the secret-key file.');
        }
        // Accept the complete labeled output of keygen as well as a bare secret.
        if (str_starts_with(trim($raw), '# AstrX tip-line keypair')) {
            if (!preg_match('/^# SECRET KEY[^\r\n]*\R([^\r\n]+)\s*\z/m', trim($raw), $match)) {
                tl_fail('keygen file is missing its SECRET KEY line.');
            }
            $sec = base64_decode(trim($match[1]), true);
            unset($match);
        } else {
            $sec = base64_decode(trim($raw), true);
        }
        sodium_memzero($raw); // don't leave the base64 secret lingering in memory
        if ($sec === false || strlen($sec) !== SODIUM_CRYPTO_BOX_SECRETKEYBYTES) {
            tl_fail('the first file must contain the original tipline secret key or complete keygen output. Put the encrypted tip second: decrypt KEYFILE TIP.b64');
        }
        $pub = sodium_crypto_box_publickey_from_secretkey($sec);
        $kp  = sodium_crypto_box_keypair_from_secretkey_and_publickey($sec, $pub);

        $input = STDIN;
        if (isset($argv[3])) {
            if (!is_file($argv[3]) || ($input = @fopen($argv[3], 'rb')) === false) {
                tl_fail('could not open the downloaded tip file.');
            }
        } elseif (stream_isatty(STDIN)) {
            tl_err("Paste one encrypted tip per line, then press Ctrl-D, or pass its filename after the key.\n");
        }
        $n = 0; $ok = 0;
        while (($line = fgets($input)) !== false) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $n++;
            $cipher = base64_decode($line, true);
            if ($cipher === false) {
                tl_out("----- tip {$n}: SKIPPED (not base64) -----\n");
                continue;
            }
            // Some libsodium builds throw SodiumException on malformed ciphertext
            // instead of returning false — catch it so one bad line doesn't abort
            // the whole batch.
            try {
                $plain = sodium_crypto_box_seal_open($cipher, $kp);
            } catch (\SodiumException) {
                $plain = false;
            }
            if ($plain === false) {
                tl_out("----- tip {$n}: FAILED to open (wrong key or corrupt) -----\n");
                continue;
            }
            // A submitter controls the plaintext. Do not execute terminal escape sequences.
            if (stream_isatty(STDOUT)) {
                $plain = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '?', $plain) ?? '';
            }
            $ok++;
            tl_out("----- tip {$n} -----\n{$plain}\n\n");
        }
        sodium_memzero($sec);
        sodium_memzero($kp);
        if (!feof($input)) {
            tl_fail('could not finish reading the encrypted tips.');
        }
        if ($n === 0) {
            tl_fail('no encrypted tips found in the input.');
        }
        tl_out("# {$ok}/{$n} decrypted\n");
        exit($ok === $n ? 0 : 1);

    case 'help':
    default:
        tl_usage();
        exit($cmd === 'help' ? 0 : 2);
}
