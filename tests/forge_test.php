<?php
declare(strict_types=1);

/**
 * The forge (module-gitbrowse): members' repositories, push tokens, issues and
 * webhooks.
 *
 *   1. Webhook addresses: only public http(s) ones; the signature is
 *      GitHub's sha256= HMAC.
 *   2. The push report gitweb posts to /git-hook is checked field by field.
 *   3. With a database and a stand-in for gitweb's admin API and for webhook
 *      delivery: who may create a repository (trust, the limit, the
 *      username), what creating, describing and deleting ask gitweb, push
 *      tokens and the push check (owner, token, mirror, ban), issues
 *      (numbering, links for new accounts, who may close and triage), and
 *      what webhooks are sent, signed, for pushes and issues.
 *
 * Part 3 needs MariaDB/MySQL (ASTRX_TEST_DB_* or DB_*) and works in a scratch
 * database of its own, dropped afterwards; without one it is skipped.
 *
 * Run:  php tests/forge_test.php
 */

use AstrX\Config\Config;
use AstrX\GitBrowse\Controller\GitHookController;
use AstrX\GitBrowse\Forge\ForgeAdminClient;
use AstrX\GitBrowse\Forge\ForgeRepository;
use AstrX\GitBrowse\Forge\ForgeService;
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
}

/** Webhook delivery, played: records what would be sent. */
final class FakeSender extends WebhookSender
{
    /** @var list<array{url:string, secret:string, event:string, body:string}> */
    public array $sent = [];

    public function send(string $url, string $secret, string $event, string $body, string $proxy): array
    {
        $this->sent[] = ['url' => $url, 'secret' => $secret, 'event' => $event, 'body' => $body];
        return ['status' => 200, 'error' => ''];
    }
}

// ── 1. Webhook addresses ────────────────────────────────────────────────────
echo "1. Webhook addresses\n";
foreach (['http://203.0.113.9/hook', 'https://[2001:db8::1]/x', 'https://93.184.216.34:8443/hook'] as $ok) {
    check("accepted: {$ok}", WebhookSender::check($ok, '') === '', WebhookSender::check($ok, ''));
}
foreach ([
    'ftp://example.com/x'           => 'scheme',
    'javascript:alert(1)'           => 'scheme',
    'http://127.0.0.1/x'            => 'private',
    'http://10.1.2.3/x'             => 'private',
    'http://192.168.0.1/x'          => 'private',
    'http://169.254.169.254/latest' => 'private',
    'http://[::1]/x'                => 'private',
    'http://localhost:8080/x'       => 'private',
    'http://intranet/x'             => 'private',
    'http://printer.local/x'        => 'private',
    'http://user:pw@example.com/x'  => 'host',
    'http://abc.onion/x'            => 'onion',
] as $bad => $why) {
    check("refused ({$why}): {$bad}", WebhookSender::check($bad, '') === $why, WebhookSender::check($bad, ''));
}
check('through a proxy an onion address is fine', WebhookSender::check('http://abc.onion/x', 'socks5h://127.0.0.1:9050') === '');
check('through a proxy a private address is still refused', WebhookSender::check('http://127.0.0.1/x', 'socks5h://127.0.0.1:9050') === 'private');
check('a name that resolves nowhere is refused without a proxy', WebhookSender::check('http://no-such-host.invalid/x', '') === 'resolve');
check('an over-long address is refused', WebhookSender::check('https://example.com/' . str_repeat('a', 600), '') === 'length');
check('the signature is sha256= and the HMAC of the body',
    WebhookSender::signature('s3cret', '{"a":1}') === 'sha256=' . hash_hmac('sha256', '{"a":1}', 's3cret'));
check('a proxy address must be socks5h://, socks5:// or http://',
    GitBrowseConfig::proxyUrl('socks5h://127.0.0.1:9050') === 'socks5h://127.0.0.1:9050'
    && GitBrowseConfig::proxyUrl('file:///etc') === null && GitBrowseConfig::proxyUrl('socks5h://a b') === null);

// ── 2. The push report ──────────────────────────────────────────────────────
echo "\n2. The push report\n";
$z = str_repeat('0', 40);
$a = str_repeat('a', 40);
$good = json_encode(['repo' => 'alice.proj', 'user' => 'alice', 'updates' => [
    ['ref' => 'refs/heads/main', 'before' => $z, 'after' => $a],
    ['ref' => 'refs/heads/../../x', 'before' => $z, 'after' => $a],
    ['ref' => 'refs/tags/v1', 'before' => 'nothex', 'after' => $a],
    ['ref' => 'HEAD', 'before' => $z, 'after' => $a],
]]);
$p = GitHookController::parse((string) $good);
check('a good report is read', $p !== null && $p['repo'] === 'alice.proj' && $p['user'] === 'alice');
check('only well-formed updates are kept (no "..", no bad hex, refs/ only)', $p !== null && count($p['updates']) === 1
    && $p['updates'][0]['ref'] === 'refs/heads/main', json_encode($p));
foreach (['', 'junk', '{"repo":"../x","user":"a","updates":[]}', '{"repo":"a","user":"a b","updates":[]}', '{"repo":"a","user":"a"}'] as $bad) {
    check('refused: ' . json_encode($bad), GitHookController::parse($bad) === null);
}

// ── 3. Against a database ───────────────────────────────────────────────────
echo "\n3. Against a database\n";
if (!extension_loaded('pdo_mysql') || env('DB_USER') === '') {
    echo "  skipped: no database (set ASTRX_TEST_DB_USER or DB_USER)\n";
} else {
    $dsn = sprintf('mysql:host=%s;port=%s;charset=utf8mb4', env('DB_HOST') ?: '127.0.0.1', env('DB_PORT') ?: '3306');
    $pdo = new PDO($dsn, env('DB_USER'), env('DB_PASS') ?: env('DB_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    $pdo->exec("SET time_zone = '+00:00'");
    $scratch = 'astrx_forge_test';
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
    $forgeSql = (string) file_get_contents("{$root}/module-gitbrowse/resources/sql/migrate_zzzzzzz_gitbrowse_forge.sql");
    preg_match_all('/CREATE TABLE IF NOT EXISTS .*?ENGINE=InnoDB[^;]*;/s', $forgeSql, $tables);
    foreach ($tables[0] as $sql) {
        $pdo->exec($sql);
    }
    $msSql = (string) file_get_contents("{$root}/module-gitbrowse/resources/sql/migrate_zzzzzzzzz_gitbrowse_milestones.sql");
    foreach (array_filter(array_map('trim', explode(';', (string) preg_replace('/^--.*$/m', '', $msSql)))) as $sql) {
        $pdo->exec($sql);
    }

    $alice = str_repeat('a1', 16);
    $bob   = str_repeat('b2', 16);
    $newb  = str_repeat('c3', 16);
    $odd   = str_repeat('d4', 16);
    foreach ([[$alice, 'alice', 30], [$bob, 'bob', 30], [$newb, 'newb', 0], [$odd, 'o.dd', 30]] as [$id, $name, $days]) {
        $pdo->exec("INSERT INTO `user` (id, username, created_at) VALUES (UNHEX('{$id}'), '{$name}', NOW() - INTERVAL {$days} DAY)");
    }

    $cfgFile = tempnam(sys_get_temp_dir(), 'astrx_forge_cfg_');
    file_put_contents($cfgFile, '<?php return ' . var_export(['Trust' => ['link_level' => 1]], true) . ';');
    $config = new Config(new DiagnosticsCollector(), $cfgFile);
    unlink($cfgFile);
    $gb = new GitBrowseConfig();
    $gb->setForgeEnabled(true);
    $gb->setForgeSecret('0123456789abcdef0123');
    $gb->setForgeMaxRepos(2);
    $gb->setForgeMinTrust(1);
    $repos  = new ForgeRepository($pdo);
    $admin  = new FakeAdmin();
    $sender = new FakeSender();
    $trust  = new TrustService($pdo, $config);
    $bans   = new BanlistRepository($pdo);
    $bans->setRoutes([BanlistRepository::ROUTE_PERMANENT => []]);
    $forge  = new ForgeService($repos, $admin, $sender, $gb, $trust, new SiteBans($bans));

    // Who may create.
    check('a level-1 member may create', $forge->cannotCreate($alice, 'alice') === '');
    check('a brand-new account may not (trust)', $forge->cannotCreate($newb, 'newb') === 'trust');
    check('a username that cannot name a directory may not', $forge->cannotCreate($odd, 'o.dd') === 'username');
    $off = new GitBrowseConfig();
    check('with the forge off nobody may', (new ForgeService($repos, $admin, $sender, $off, $trust, new SiteBans($bans)))->cannotCreate($alice, 'alice') === 'off');

    // Creating.
    [$err, $dir] = $forge->create($alice, 'alice', 'Proj', 'My project', 'public');
    check('creating asks gitweb for <owner>.<name>, lowercased', $err === '' && $dir === 'alice.proj'
        && $admin->calls[0] === ['create', ['name' => 'alice.proj', 'description' => 'My project']], json_encode([$err, $dir, $admin->calls]));
    check('the same name again is taken (before gitweb is asked)', $forge->create($alice, 'alice', 'proj', '', 'public')[0] === 'taken' && count($admin->calls) === 1);
    check('a bad name is refused', $forge->create($alice, 'alice', '-x', '', 'public')[0] === 'name');
    check('a bad visibility is refused', $forge->create($alice, 'alice', 'x', '', 'private')[0] === 'visibility');
    check('a mirror address must be http(s)', $forge->create($alice, 'alice', 'x', '', 'public', 'file:///etc/passwd')[0] === 'mirror_url');
    $admin->answers['create'] = ['ok' => false, 'status' => 500, 'error' => 'disk full', 'data' => []];
    check('a gitweb failure is reported with its reason, and nothing is stored',
        $forge->create($alice, 'alice', 'two', '', 'public') === ['server', 'disk full'] && $repos->repoByDir('alice.two') === null);
    unset($admin->answers['create']);
    [$err] = $forge->create($alice, 'alice', 'mirror', '', 'unlisted', 'https://example.org/up.git');
    check('a mirror asks gitweb to mirror the address', $err === '' && end($admin->calls)[0] === 'mirror'
        && end($admin->calls)[1]['url'] === 'https://example.org/up.git');
    check('past the limit it is refused', $forge->create($alice, 'alice', 'third', '', 'public')[0] === 'limit');
    $proj = $repos->repoByDir('alice.proj');
    check('the row knows its owner', $proj !== null && $proj['owner'] === $alice && $proj['owner_name'] === 'alice');
    check('describing updates gitweb and the row', $proj !== null && $forge->update($proj, "New\ndescription", 'unlisted') === ''
        && ($repos->repoByDir('alice.proj')['description'] ?? '') === 'New description'
        && ($repos->repoByDir('alice.proj')['visibility'] ?? '') === 'unlisted');

    // Tokens and the push check.
    [$err, $token] = $forge->newToken($alice, 'laptop');
    check('a token is made and only its hash kept', $err === '' && str_starts_with($token, 'astrx_')
        && (int) $pdo->query("SELECT COUNT(*) FROM forge_token WHERE token_hash = '" . hash('sha256', $token) . "'")->fetchColumn() === 1);
    check('the owner with the token may push, under the canonical name', $forge->authorizePush('alice.proj', 'alice', $token) === 'alice');
    check('a wrong token may not', $forge->authorizePush('alice.proj', 'alice', 'astrx_nope') === null);
    [, $bobToken] = $forge->newToken($bob, 'bob');
    check('someone else, with their own token, may not', $forge->authorizePush('alice.proj', 'bob', $bobToken) === null);
    check('another account\'s token is not yours', $forge->authorizePush('alice.proj', 'alice', $bobToken) === null);
    check('nobody pushes to a mirror', $forge->authorizePush('alice.mirror', 'alice', $token) === null);
    check('nor to a repository the forge does not know', $forge->authorizePush('byhand.git', 'alice', $token) === null);
    check('the token was marked used', $repos->tokensOf($alice)[0]['last_used_at'] !== '');
    $bans->banUser($alice, 'test', BanlistRepository::ROUTE_PERMANENT);
    check('a banned owner may not push', $forge->authorizePush('alice.proj', 'alice', $token) === null);
    $pdo->exec('DELETE FROM banlist');
    check('…and may again once the ban is lifted', $forge->authorizePush('alice.proj', 'alice', $token) === 'alice');

    // Webhooks.
    $proj = $repos->repoByDir('alice.proj');
    assert($proj !== null);
    check('a private webhook address is refused', $forge->addWebhook($proj, 'http://127.0.0.1/hook', ['push']) === 'url:private');
    check('a webhook needs an event', $forge->addWebhook($proj, 'http://203.0.113.9/hook', ['nope']) === 'events');
    check('a public webhook address is added', $forge->addWebhook($proj, 'http://203.0.113.9/hook', ['push', 'issues']) === '');
    check('another, for pushes only', $forge->addWebhook($proj, 'http://203.0.113.10/hook', ['push']) === '');
    $sent = $forge->pushed('alice.proj', 'alice', [['ref' => 'refs/heads/main', 'before' => $z, 'after' => $a]]);
    check('a push reaches both hooks', $sent === 2 && count($sender->sent) === 2);
    $body = json_decode($sender->sent[0]['body'] ?? '', true);
    check('the push payload names the repository, the ref and the pusher', is_array($body) && $body['event'] === 'push'
        && $body['repository']['full_name'] === 'alice/proj' && $body['ref'] === 'refs/heads/main'
        && $body['after'] === $a && $body['pusher'] === 'alice', $sender->sent[0]['body'] ?? '');
    check('each hook signs with its own secret', ($sender->sent[0]['secret'] ?? '') !== '' && $sender->sent[0]['secret'] !== $sender->sent[1]['secret']);
    check('the delivery is recorded', ($repos->webhooks($proj['id'])[0]['last_status'] ?? 0) === 200);

    // Issues.
    $sender->sent = [];
    [$err, $n1] = $forge->openIssue($proj, $bob, 'It crashes', "Steps:\r\n1. run it");
    [, $n2] = $forge->openIssue($proj, $bob, 'Second', '');
    check('issues are numbered per repository', $err === '' && $n1 === 1 && $n2 === 2);
    check('opening an issue tells the issues hook only', count($sender->sent) === 2
        && json_decode($sender->sent[0]['body'], true)['action'] === 'opened', json_encode($sender->sent));
    check('CRLF becomes LF', ($repos->issue($proj['id'], 1)['body'] ?? '') === "Steps:\n1. run it");
    check('a new account cannot post links', $forge->openIssue($proj, $newb, 'spam', 'buy at https://spam.example')[0] === 'links');
    check('…but can post plain text', $forge->openIssue($proj, $newb, 'A question', 'how does it work?')[0] === '');
    check('a title is needed', $forge->openIssue($proj, $bob, '   ', 'x')[0] === 'title');
    $i1 = $repos->issue($proj['id'], 1);
    $i3 = $repos->issue($proj['id'], 3);
    assert($i1 !== null && $i3 !== null);
    check('the author may close their own issue', $forge->setState($proj, $i1, $bob, false, 'closed') === ''
        && ($repos->issue($proj['id'], 1)['state'] ?? '') === 'closed' && ($repos->issue($proj['id'], 1)['closed_at'] ?? '') !== '');
    check('someone else may not close it', $forge->setState($proj, $i3, $bob, false, 'closed') === 'forbidden');
    check('the owner may', $forge->setState($proj, $i3, $alice, false, 'closed') === '');

    // milestones
    check('a milestone needs a title', $forge->addMilestone($proj, ' / ', '') === 'milestone');
    check('…and a real due date', $forge->addMilestone($proj, 'v1', '2027-02-30') === 'due');
    check('a milestone is added', $forge->addMilestone($proj, 'v1', '2027-01-31') === '' && $forge->addMilestone($proj, 'Later', '') === '');
    $ms = $repos->milestones($proj['id']);
    check('dated milestones come first', array_column($ms, 'title') === ['v1', 'Later'] && $ms[0]['due'] === '2027-01-31' && $ms[1]['due'] === '');
    $v1 = $ms[0]['id'];
    $i1 = $repos->issue($proj['id'], 1);
    $i2 = $repos->issue($proj['id'], 2);
    assert($i1 !== null && $i2 !== null);
    check('only the owner puts an issue in a milestone', $forge->triage($proj, $i2, $bob, false, [], '', $v1) === 'forbidden');
    check('the owner does', $forge->triage($proj, $i1, $alice, false, [], '', $v1) === '' && $forge->triage($proj, $i2, $alice, false, [], '', $v1) === '');
    $ms = $repos->milestones($proj['id']);
    check('the milestone counts open and closed issues', $ms[0]['open'] === 1 && $ms[0]['closed'] === 1, json_encode($ms[0]));
    check('the issue list filters by milestone', $repos->issueCount($proj['id'], 'open', 0, $v1) === 1
        && count($repos->issues($proj['id'], 'closed', 0, 10, 0, $v1)) === 1
        && ($repos->issue($proj['id'], 1)['milestone'] ?? '') === 'v1');
    check('another repository\'s milestone is refused', $repos->setIssueMilestone($i2['id'], $proj['id'] + 1000, $v1)
        && ($repos->issue($proj['id'], 2)['milestone_id'] ?? -1) === 0);
    check('a milestone closes', $repos->setMilestoneState($v1, $proj['id'], 'closed') && $repos->milestones($proj['id'])[1]['state'] === 'closed');
    check('deleting it clears its issues', $repos->deleteMilestone($v1, $proj['id']) && ($repos->issue($proj['id'], 1)['milestone_id'] ?? -1) === 0);
    check('staff may reopen', $forge->setState($proj, $i3, $bob, true, 'open') === '');
    check('a comment is added', $forge->comment($proj, $i1, $alice, 'Thanks!') === '' && count($repos->comments($i1['id'])) === 1);
    check('an empty comment is refused', $forge->comment($proj, $i1, $alice, "  \n ") === 'body');
    check('labels: a good name is added', $forge->addLabel($proj, 'good first issue') === '' && $forge->addLabel($proj, 'bug') === '');
    check('labels: a bad name is refused', $forge->addLabel($proj, '<b>') === 'label');
    $labels = $repos->labels($proj['id']);
    $other = $forge->create($bob, 'bob', 'other', '', 'public');
    $otherRepo = $repos->repoByDir('bob.other');
    assert($otherRepo !== null);
    $forge->addLabel($otherRepo, 'foreign');
    $foreign = $repos->labels($otherRepo['id'])[0]['id'];
    check('triage by someone else is refused', $forge->triage($proj, $i3, $bob, false, [$labels[0]['id']], '') === 'forbidden');
    check('the owner triages: labels and assignee', $forge->triage($proj, $i3, $alice, false, [$labels[0]['id'], $foreign], 'bob') === '');
    $i3 = $repos->issue($proj['id'], 3);
    check('only the repository\'s own labels stick', $i3 !== null && $i3['labels'] === [$labels[0]['name']], json_encode($i3['labels'] ?? null));
    check('the assignee is set', $i3 !== null && $i3['assignee_name'] === 'bob');
    check('an unknown assignee is refused', $i3 !== null && $forge->triage($proj, $i3, $alice, false, [], 'nobody-here') === 'assignee');
    check('the list filters by state and label', $repos->issueCount($proj['id'], 'open') === 2 && $repos->issueCount($proj['id'], 'closed') === 1
        && $repos->issueCount($proj['id'], 'open', $labels[0]['id']) === 1);

    // Deleting.
    $admin->calls = [];
    check('deleting asks gitweb, then forgets the repository and its issues', $forge->delete($proj) === ''
        && $admin->calls[0] === ['delete', ['name' => 'alice.proj']] && $repos->repoByDir('alice.proj') === null
        && (int) $pdo->query('SELECT COUNT(*) FROM forge_issue')->fetchColumn() === 0);
    $admin->answers['delete'] = ['ok' => false, 'status' => 404, 'error' => 'no such repository', 'data' => []];
    $gone = $repos->repoByDir('alice.mirror');
    assert($gone !== null);
    check('a repository already gone from gitweb is forgotten all the same', $forge->delete($gone) === '' && $repos->repoByDir('alice.mirror') === null);
    unset($other);
}

echo "\n" . str_repeat('=', 40) . "\n{$PASS} passed, {$FAIL} failed\n";
exit($FAIL === 0 ? 0 : 1);
