<?php
declare(strict_types=1);

/**
 * Patches in the forge (module-gitbrowse).
 *
 *   1. Reading a diff: files, statuses, line numbers on both sides, which
 *      lines a comment may hang on; branch names.
 *   2. With a database and gitweb's admin API played: proposing (sources,
 *      branches, links, the open limit, mirrors), what gitweb is asked,
 *      revisions (and an unchanged branch), reviews (who may, on which
 *      revision), comments on lines that exist and replies, who may merge
 *      and when (approval, a newer revision), the merge request gitweb gets,
 *      closing and reopening, and the webhooks sent.
 *
 * Part 2 needs MariaDB/MySQL (ASTRX_TEST_DB_* or DB_*) and works in a scratch
 * database of its own, dropped afterwards; without one it is skipped.
 *
 * Run:  php tests/patches_test.php
 */

use AstrX\Config\Config;
use AstrX\GitBrowse\Forge\DiffParser;
use AstrX\GitBrowse\Forge\ForgeAdminClient;
use AstrX\GitBrowse\Forge\ForgeRepository;
use AstrX\GitBrowse\Forge\ForgeService;
use AstrX\GitBrowse\Forge\PatchRepository;
use AstrX\GitBrowse\Forge\PatchService;
use AstrX\GitBrowse\Forge\WebhookSender;
use AstrX\GitBrowse\GitBrowseConfig;
use AstrX\Result\DiagnosticsCollector;
use AstrX\User\Ban\BanlistRepository;
use AstrX\User\Ban\SiteBans;
use AstrX\User\Community\TrustService;

require dirname(__DIR__) . '/src/autoload.php';

$PASS = 0;
$FAIL = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $PASS, $FAIL;
    if ($ok) {
        $PASS++;
        echo "  ok    {$label}\n";
    } else {
        $FAIL++;
        echo "  FAIL  {$label}" . ($detail !== '' ? "\n        {$detail}" : '') . "\n";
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

/** gitweb's admin API, played: records every call and answers what it is told. */
final class FakeAdmin extends ForgeAdminClient
{
    /** @var list<array{string, array<string,string>}> */
    public array $calls = [];
    /** @var array<string, array{ok:bool, status:int, error:string, data:array<string,mixed>}> */
    public array $answers = [];

    public function __construct() {}

    public function call(string $op, array $form, int $maxBytes = 65536, int $timeout = 0): array
    {
        $this->calls[] = [$op, $form];
        return $this->answers[$op] ?? ['ok' => true, 'status' => 200, 'error' => '', 'data' => []];
    }

    public function answer(string $op, array $data, bool $ok = true, string $error = ''): void
    {
        $this->answers[$op] = ['ok' => $ok, 'status' => $ok ? 200 : 400, 'error' => $error, 'data' => $data];
    }

    /** @return array<string,string> the form of the last call to $op */
    public function last(string $op): array
    {
        foreach (array_reverse($this->calls) as [$o, $form]) {
            if ($o === $op) {
                return $form;
            }
        }
        return [];
    }
}

final class FakeSender extends WebhookSender
{
    /** @var list<array{event:string, body:string}> */
    public array $sent = [];

    public function send(string $url, string $secret, string $event, string $body, string $proxy): array
    {
        $this->sent[] = ['event' => $event, 'body' => $body];
        return ['status' => 200, 'error' => ''];
    }
}

// ── 1. Reading a diff ───────────────────────────────────────────────────────
echo "1. Reading a diff\n";
$diff = <<<'DIFF'
diff --git a/bin/backup.sh b/bin/backup.sh
index 1111111..2222222 100755
--- a/bin/backup.sh
+++ b/bin/backup.sh
@@ -1,4 +1,5 @@
 #!/bin/sh
-# keep a week
+# keep KEEP_DAYS days
+set -eu
 mysqldump x
 find y
diff --git a/NEW file.txt b/NEW file.txt
new file mode 100644
index 0000000..3333333
--- /dev/null
+++ b/NEW file.txt
@@ -0,0 +1,2 @@
+one
+two
\ No newline at end of file
diff --git a/old.txt b/new.txt
similarity index 90%
rename from old.txt
rename to new.txt
diff --git a/gone.bin b/gone.bin
deleted file mode 100644
Binary files a/gone.bin and /dev/null differ
DIFF;
$files = DiffParser::parse($diff);
check('four files', count($files) === 4, json_encode(array_column($files, 'path')));
check('paths and statuses', array_map(static fn (array $f): string => $f['path'] . ':' . $f['status'], $files)
    === ['bin/backup.sh:modified', 'NEW file.txt:added', 'new.txt:renamed', 'gone.bin:deleted'],
    json_encode(array_map(static fn (array $f): string => $f['path'] . ':' . $f['status'], $files)));
check('a rename keeps its old path', $files[2]['old_path'] === 'old.txt');
check('a binary file is marked', $files[3]['binary']);
check('added and removed are counted', [$files[0]['added'], $files[0]['removed'], $files[1]['added']] === [2, 1, 2]);
$rows = array_map(static fn (array $l): string => $l['kind'] . $l['old'] . '/' . $l['new'], $files[0]['lines']);
check('both sides are numbered', $rows === ['hunk0/0', 'ctx1/1', 'del2/0', 'add0/2', 'add0/3', 'ctx3/4', 'ctx4/5'], json_encode($rows));
check('the "no newline" note is kept apart', end($files[1]['lines'])['kind'] === 'note');
check('a comment may hang on a new line', DiffParser::hasLine($files[0], 'new', 3));
check('...on a removed line, by its old number', DiffParser::hasLine($files[0], 'old', 2));
check('...not on an old number that was kept (that is a new line)', !DiffParser::hasLine($files[0], 'old', 1));
check('...not past the end', !DiffParser::hasLine($files[0], 'new', 9) && !DiffParser::hasLine($files[0], 'new', 0));
check('an empty diff has no files', DiffParser::parse('') === []);
foreach (['main', 'feature/x-1', 'v1.2'] as $b) {
    check("branch '{$b}' is fine", PatchService::validBranch($b));
}
foreach (['', '-x', 'refs/heads/main', 'a..b', 'a b', 'x.lock', 'a/', 'a//b', 'a@{1}', str_repeat('a', 201)] as $b) {
    check("branch '" . substr($b, 0, 20) . "' is refused", !PatchService::validBranch($b));
}

// ── 2. Against a database ───────────────────────────────────────────────────
echo "\n2. Against a database\n";
if (!extension_loaded('pdo_mysql') || env('DB_USER') === '') {
    echo "  skipped: no database (set ASTRX_TEST_DB_USER or DB_USER)\n";
} else {
    $dsn = sprintf('mysql:host=%s;port=%s;charset=utf8mb4', env('DB_HOST') ?: '127.0.0.1', env('DB_PORT') ?: '3306');
    $pdo = new PDO($dsn, env('DB_USER'), env('DB_PASS') ?: env('DB_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    $pdo->exec("SET time_zone = '+00:00'");
    $scratch = 'astrx_patches_test';
    $pdo->exec("DROP DATABASE IF EXISTS {$scratch}");
    $pdo->exec("CREATE DATABASE {$scratch}");
    $pdo->exec("USE {$scratch}");
    register_shutdown_function(static fn () => $pdo->exec("DROP DATABASE IF EXISTS {$scratch}"));

    $pdo->exec('CREATE TABLE `user` (`id` BINARY(16) NOT NULL PRIMARY KEY, `username` VARCHAR(64) NOT NULL,
                `type` TINYINT NOT NULL DEFAULT 0, `trust_override` TINYINT NULL, `deleted` TINYINT NOT NULL DEFAULT 0,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE `comment` (`id` INT AUTO_INCREMENT PRIMARY KEY, `user_id` BINARY(16) NULL,
                `hidden` TINYINT NOT NULL DEFAULT 0, `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
    $root = dirname(__DIR__) . '/vendor/astrx';
    $community = (string) file_get_contents("{$root}/cms/resources/sql/migrate_zzzzzzzzz_community.sql");
    preg_match('/CREATE TABLE IF NOT EXISTS `report`.*?;/s', $community, $m);
    $pdo->exec($m[0]);
    $core = (string) file_get_contents("{$root}/cms/resources/sql/schema/0000_core_base.sql");
    foreach (['banlist', 'banlist_user'] as $t) {
        preg_match('/CREATE TABLE `' . $t . '`.*?\);/s', $core, $m);
        $pdo->exec($m[0]);
    }
    foreach (['migrate_zzzzzzz_gitbrowse_forge.sql', 'migrate_zzzzzzzz_gitbrowse_patches.sql'] as $file) {
        $sql = (string) file_get_contents("{$root}/module-gitbrowse/resources/sql/{$file}");
        preg_match_all('/(?:CREATE TABLE IF NOT EXISTS .*?ENGINE=InnoDB[^;]*|ALTER TABLE `forge_repo`[^;]*);/s', $sql, $stmts);
        foreach ($stmts[0] as $stmt) {
            $pdo->exec($stmt);
        }
    }

    $alice = str_repeat('a1', 16);   // owns alice.proj
    $bob   = str_repeat('b2', 16);   // proposes from bob.proj
    $newb  = str_repeat('c3', 16);   // a brand-new account
    foreach ([[$alice, 'alice', 30], [$bob, 'bob', 30], [$newb, 'newb', 0]] as [$id, $name, $days]) {
        $pdo->exec("INSERT INTO `user` (id, username, created_at) VALUES (UNHEX('{$id}'), '{$name}', NOW() - INTERVAL {$days} DAY)");
    }
    $cfgFile = tempnam(sys_get_temp_dir(), 'astrx_patch_cfg_');
    file_put_contents($cfgFile, '<?php return ' . var_export(['Trust' => ['link_level' => 1]], true) . ';');
    $config = new Config(new DiagnosticsCollector(), $cfgFile);
    unlink($cfgFile);
    $gb = new GitBrowseConfig();
    $gb->setForgeEnabled(true);
    $gb->setForgeSecret('0123456789abcdef0123');
    $gb->setPublicUrl('http://exampleonionaddress.onion/git');
    $gb->setWebhooksEnabled(true);
    $gb->setForgeMirrors(false);
    $repos   = new ForgeRepository($pdo);
    $patches = new PatchRepository($pdo);
    $admin   = new FakeAdmin();
    $sender  = new FakeSender();
    $trust   = new TrustService($pdo, $config);
    $bans    = new BanlistRepository($pdo);
    $bans->setRoutes([BanlistRepository::ROUTE_PERMANENT => []]);
    $forge   = new ForgeService($repos, $admin, $sender, $gb, $trust, new SiteBans($bans));
    $service = new PatchService($patches, $repos, $forge, $admin, $gb, $trust);

    $repos->createRepo($alice, 'proj', 'alice.proj', '', 'public', '');
    $repos->createRepo($bob, 'proj', 'bob.proj', '', 'public', '');
    $repos->createRepo($alice, 'mirror', 'alice.mirror', '', 'public', 'https://example.org/x.git');
    $proj = $repos->repoByDir('alice.proj');
    $mirror = $repos->repoByDir('alice.mirror');
    assert($proj !== null && $mirror !== null);
    $repos->addWebhook($proj['id'], 'https://hooks.example.org/x', 'secret', ['push', 'patches']);

    $H1 = str_repeat('1', 40);
    $H2 = str_repeat('2', 40);
    $T0 = str_repeat('7', 40);
    $M  = str_repeat('9', 40);

    // Proposing.
    check('a mirror takes no patches', $service->open($mirror, $bob, 'x', '', 'bob.proj', '', 'f', 'main')[0] === 'mirror');
    check('the source must be the proposer\'s own repository', $service->open($proj, $bob, 'x', '', 'alice.proj', '', 'f', 'main')[0] === 'source');
    check('a branch like an option is refused', $service->open($proj, $bob, 'x', '', 'bob.proj', '', '-f', 'main')[0] === 'branch');
    check('a title is needed', $service->open($proj, $bob, '  ', '', 'bob.proj', '', 'f', 'main')[0] === 'title');
    check('a new account can\'t post links in it', $service->open($proj, $newb, 'see https://x.example', '', 'bob.proj', '', 'f', 'main')[0] === 'links');
    check('an address source needs mirrors on', $service->open($proj, $bob, 'x', '', '', 'https://example.org/b.git', 'f', 'main')[0] === 'url');
    $admin->answer('patchfetch', [], false, 'no such branch');
    [$err, $n] = $service->open($proj, $bob, 'Retention', 'Keep N days', 'bob.proj', '', 'feature', 'main');
    check('a failed fetch says why and leaves no patch', $err === 'fetch:no such branch' && $patches->count($proj['id'], 'open') === 0, $err);
    $admin->answer('patchfetch', ['ok' => true, 'head' => $H1]);
    [$err, $n] = $service->open($proj, $bob, 'Retention', 'Keep N days', 'bob.proj', '', 'feature', 'main');
    $p = $patches->patch($proj['id'], $n);
    check('proposed: the next number, revision 1', $err === '' && $p !== null && $p['revisions'] === 1 && $n === 2, json_encode([$err, $n]));
    check('gitweb was asked to fetch bob.proj feature as revision 1 of that number',
        $admin->last('patchfetch') === ['name' => 'alice.proj', 'number' => (string) $n, 'revision' => '1', 'branch' => 'feature', 'from' => 'bob.proj'],
        json_encode($admin->last('patchfetch')));
    assert($p !== null);

    // Updating.
    check('someone else may not update it', $service->update($proj, $p, $newb, false) === 'forbidden');
    check('the same commit again is no new revision', $service->update($proj, $p, $bob, false) === 'unchanged');
    $admin->answer('patchfetch', ['ok' => true, 'head' => $H2]);
    check('a new commit is revision 2', $service->update($proj, $p, $bob, false) === '' && $patches->revisions($p['id'])[1]['head'] === $H2);
    $p = $patches->patch($proj['id'], $n);
    assert($p !== null);

    // Comments on lines.
    $admin->answer('patchdiff', ['diff' => $diff, 'truncated' => false]);
    check('a comment on a line that exists', $service->comment($proj, $p, $newb, 'why -eu?', 2, 'bin/backup.sh', 'new', 3) === '');
    check('...not on one that does not', $service->comment($proj, $p, $newb, 'x', 2, 'bin/backup.sh', 'new', 40) === 'line');
    check('...not on a file not in the diff', $service->comment($proj, $p, $newb, 'x', 2, 'nope', 'new', 1) === 'line');
    check('...not on a revision that does not exist', $service->comment($proj, $p, $newb, 'x', 3) === 'revision');
    $first = $patches->comments($p['id'])[0];
    check('a reply joins the thread, on its line', $service->comment($proj, $p, $bob, 'so it stops on errors', 1, '', 'new', 0, $first['id']) === ''
        && ($c = $patches->comments($p['id'])[1]) && $c['parent_id'] === $first['id'] && $c['line'] === 3 && $c['revision'] === 2);
    check('a reply to a reply still hangs under the first comment', $service->comment($proj, $p, $alice, 'fine', 1, '', 'new', 0, $patches->comments($p['id'])[1]['id']) === ''
        && $patches->comments($p['id'])[2]['parent_id'] === $first['id']);
    check('a general comment', $service->comment($proj, $p, $alice, 'Looks useful.', 2) === '' && $patches->comments($p['id'])[3]['path'] === '');

    // Reviews and merging.
    $admin->answer('patchstate', ['head' => $H1]);
    check('a mismatched recorded revision cannot be approved', $service->review($proj, $p, $alice, false, 2, 'approve', '') === 'revision');
    $admin->answer('patchstate', ['head' => $H2]);
    check('the author may not review their own patch', $service->review($proj, $p, $bob, false, 2, 'approve', '') === 'forbidden');
    check('a member who is not the owner may not review', $service->review($proj, $p, $newb, false, 2, 'approve', '') === 'forbidden');
    check('staff may', $service->review($proj, $p, $newb, true, 2, 'changes', 'Please add a test.') === '');
    check('asking for changes needs words', $service->review($proj, $p, $alice, false, 2, 'changes', ' ') === 'body');
    check('reviews are on the newest revision', $service->review($proj, $p, $alice, false, 1, 'approve', '') === 'revision');
    check('the owner approves', $service->review($proj, $p, $alice, false, 2, 'approve', 'Good.') === '');
    check('not approved while staff still asks for changes', !$service->approved($p) && $service->cannotMerge($proj, $p, $alice, false) === 'approval');
    $service->review($proj, $p, $newb, true, 2, 'approve', '');
    check('approved once every reviewer\'s latest verdict approves', $service->approved($p));
    check('the author may not merge', $service->cannotMerge($proj, $p, $bob, false) === 'forbidden');
    check('a merge of an older revision is refused', $service->merge($proj, $p, $alice, 'alice', false, false, 1, $H1, $T0) === 'revision');
    $admin->answer('patchmerge', [], false, 'the target branch moved: look at the patch again');
    check('gitweb\'s refusal comes back', $service->merge($proj, $p, $alice, 'alice', false, false, 2, $H2, $T0) === 'merge:the target branch moved: look at the patch again');
    $admin->answer('patchmerge', ['ok' => true, 'commit' => $M]);
    $sender->sent = [];
    check('merged', $service->merge($proj, $p, $alice, 'alice', false, false, 2, $H2, $T0) === '');
    $form = $admin->last('patchmerge');
    check('gitweb got the revision, what the page showed, and who merges',
        $form['revision'] === '2' && $form['expected_head'] === $H2 && $form['expected_target'] === $T0 && $form['method'] === 'merge'
        && $form['author_name'] === 'alice' && $form['author_email'] === 'alice@exampleonionaddress.onion'
        && str_starts_with($form['message'], 'Merge patch #' . $n . ': Retention') && str_contains($form['message'], 'Approved by alice, newb.'),
        json_encode($form));
    $p = $patches->patch($proj['id'], $n);
    check('the patch is merged, with its commit', $p !== null && $p['state'] === 'merged' && $p['merged_commit'] === $M);
    $events = array_column($sender->sent, 'event');
    check('webhooks: a push for the branch, then the patch merged', $events === ['push', 'patches']
        && str_contains($sender->sent[0]['body'], '"after":"' . $M . '"') && str_contains($sender->sent[1]['body'], '"action":"merged"'),
        json_encode($sender->sent));
    assert($p !== null);
    check('a merged patch can\'t be reopened or merged again', $service->setState($proj, $p, $alice, false, 'open') === 'state'
        && $service->cannotMerge($proj, $p, $alice, false) === 'state');

    // The owner's own patch, closing and reopening, the limit.
    $admin->answer('patchfetch', ['ok' => true, 'head' => $H1]);
    [$err, $own] = $service->open($proj, $alice, 'Tidy', '', 'alice.proj', '', 'tidy', 'main');
    $op = $patches->patch($proj['id'], $own);
    check('the owner may merge their own patch without an approval', $err === '' && $op !== null && $service->cannotMerge($proj, $op, $alice, false) === '');
    check('a branch into itself is refused', $service->open($proj, $alice, 'x', '', 'alice.proj', '', 'main', 'main')[0] === 'branch');
    assert($op !== null);
    check('someone else may not close it', $service->setState($proj, $op, $bob, false, 'closed') === 'forbidden');
    check('the author closes and reopens', $service->setState($proj, $op, $alice, false, 'closed') === ''
        && ($op = $patches->patch($proj['id'], $own)) !== null && $service->setState($proj, $op, $alice, false, 'open') === '');
    for ($i = 0; $i < PatchService::MAX_OPEN; $i++) {
        $service->open($proj, $bob, 'p' . $i, '', 'bob.proj', '', 'b' . $i, 'main');
    }
    check('at most ' . PatchService::MAX_OPEN . ' open patches each', $patches->openBy($proj['id'], $bob) === PatchService::MAX_OPEN
        && $service->open($proj, $bob, 'one more', '', 'bob.proj', '', 'b', 'main')[0] === 'limit');
}

echo "\n" . str_repeat('=', 40) . "\n{$PASS} passed, {$FAIL} failed\n";
exit($FAIL === 0 ? 0 : 1);
