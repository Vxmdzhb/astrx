<?php
declare(strict_types=1);

/**
 * Admin → System's "Deployed versions" (AstrX\Admin\DeployedVersions): the
 * site's commit from .git (loose ref, packed ref, detached HEAD, a worktree's
 * .git file) or Composer's record, the packages' commits, and the
 * deployment record. No database, no network.
 *
 * Run:  php tests/deployed_versions_test.php
 */

use AstrX\Admin\DeployedVersions;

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

$base = sys_get_temp_dir() . '/astrx_versions_' . getmypid();
register_shutdown_function(static function () use ($base): void {
    exec('rm -rf ' . escapeshellarg($base));
});
$a = str_repeat('a', 40);
$b = str_repeat('b', 40);
$c = str_repeat('c', 40);

$site = $base . '/site';
mkdir($site . '/.git/refs/heads', 0777, true);
mkdir($site . '/vendor/composer', 0777, true);
file_put_contents($site . '/.git/HEAD', "ref: refs/heads/main\n");
file_put_contents($site . '/.git/refs/heads/main', $a . "\n");
file_put_contents($site . '/vendor/composer/installed.json', json_encode(['packages' => [
    ['name' => 'astrx/cms', 'source' => ['type' => 'git', 'url' => 'https://github.com/Vxmdzhb/cms.git', 'reference' => $b]],
    ['name' => 'astrx/api', 'source' => ['url' => 'https://example.org/x', 'reference' => 'not-a-sha'], 'dist' => ['reference' => $c]],
    ['name' => 42],
]]));
file_put_contents($site . '/vendor/composer/installed.php', "<?php return ['root' => ['reference' => '{$c}']];");

echo "1. The site and its packages\n";
$v = (new DeployedVersions($site, $base . '/none.json'))->site();
check('the commit comes from the branch HEAD points at', $v['commit'] === $a, $v['commit']);
check('packages sorted by name, a bad entry skipped', array_column($v['packages'], 'name') === ['astrx/api', 'astrx/cms']);
check('a bad source reference falls back to the dist one', $v['packages'][0]['commit'] === $c);
check('a GitHub package links to its commit', $v['packages'][1]['url'] === "https://github.com/Vxmdzhb/cms/commit/{$b}");
check('another host gets no link', $v['packages'][0]['url'] === '');

unlink($site . '/.git/refs/heads/main');
file_put_contents($site . '/.git/packed-refs', "# pack-refs with: peeled\n{$b} refs/heads/other\n{$c} refs/heads/main\n");
check('a packed ref is found', DeployedVersions::gitHead($site . '/.git') === $c);
file_put_contents($site . '/.git/HEAD', $b . "\n");
check('a detached HEAD is the commit', DeployedVersions::gitHead($site . '/.git') === $b);
file_put_contents($site . '/.git/HEAD', "ref: refs/heads/../../../etc/passwd\n");
check('a ref climbing out of .git is refused', DeployedVersions::gitHead($site . '/.git') === '');

mkdir($base . '/wt');
file_put_contents($base . '/wt/.git', "gitdir: ../site/.git\n");
file_put_contents($site . '/.git/HEAD', $a . "\n");
check("a worktree's .git file is followed", DeployedVersions::gitHead($base . '/wt/.git') === $a);

exec('rm -rf ' . escapeshellarg($site . '/.git'));
check("without .git, Composer's record of the root is used", (new DeployedVersions($site))->site()['commit'] === $c);

echo "\n2. The deployment record\n";
check('no file, no record', (new DeployedVersions($site, $base . '/none.json'))->deployment() === null);
file_put_contents($base . '/bad.json', '{not json');
check('a broken file is no record', (new DeployedVersions($site, $base . '/bad.json'))->deployment() === null);
file_put_contents($base . '/v.json', json_encode([
    'host' => 'blackhost', 'infra' => ['rev' => $a, 'dirty' => false],
    'engines' => ['onioncrawler' => $b, 'nested' => ['x' => 1]], 'note' => "line\nbreak",
]));
$d = (new DeployedVersions($site, $base . '/v.json'))->deployment();
$labels = array_column($d ?? [], 'label');
check('flattened one level, deeper values skipped', $labels === ['host', 'infra · rev', 'infra · dirty', 'engines · onioncrawler', 'note'], var_export($labels, true));
check('booleans read yes/no, control characters dropped', ($d[2]['value'] ?? '') === 'no' && ($d[4]['value'] ?? '') === 'line break');
putenv('ASTRX_VERSIONS_FILE=' . $base . '/v.json');
check('ASTRX_VERSIONS_FILE moves the file', (new DeployedVersions($site))->deploymentFile() === $base . '/v.json');
putenv('ASTRX_VERSIONS_FILE');
check('the default is /etc/astrx/versions.json', (new DeployedVersions($site))->deploymentFile() === '/etc/astrx/versions.json');

echo "\n" . str_repeat('=', 40) . "\n{$PASS} passed, {$FAIL} failed\n";
exit($FAIL === 0 ? 0 : 1);
