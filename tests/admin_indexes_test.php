<?php
declare(strict_types=1);

/**
 * The admin's views of the engines' indexes: Admin → Web search (seeds, the
 * index, what was taken out) and Admin → Engines (the onion index, its seeds
 * and removals, the torrents).
 *
 *   1. Every form that changes something is a POST with the CSRF token and
 *      the PRG id, and names an action the controller handles.
 *   2. A form goes back to the view it came from, rebuilt from known fields
 *      (never a posted URL).
 *   3. Every label the views use is translated, in English and Italian.
 *   4. Engine text is printed escaped, never raw.
 *
 * The clients' handling of hostile engine answers is in
 * tests/suite-bridge/bridge_test.php and suite_bridge_test.php.
 *
 * Run:  php tests/admin_indexes_test.php
 */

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

$v = dirname(__DIR__) . '/vendor/astrx/';
$pages = [
    'websearch'  => [$v . 'module-websearch/resources/template/admin/admin_websearch.html', $v . 'module-websearch/Controller/AdminWebsearchController.php',
                     $v . 'module-websearch/resources/lang/%s/WebSearch.%s.php'],
    'suiteadmin' => [$v . 'module-suiteadmin/resources/template/admin/admin_suite.html', $v . 'module-suiteadmin/Controller/AdminSuiteController.php',
                     $v . 'module-suiteadmin/resources/lang/%s/SuiteAdmin.%s.php'],
];

foreach ($pages as $name => [$tplFile, $ctlFile, $langPattern]) {
    echo "[{$name}]\n";
    $tpl = (string) file_get_contents($tplFile);
    $ctl = (string) file_get_contents($ctlFile);

    // 1. forms
    preg_match_all('#<form method="POST"[^>]*>(.*?)</form>#s', $tpl, $forms);
    $bad = [];
    $actions = [];
    foreach ($forms[1] as $i => $body) {
        if (!str_contains($body, 'name="_csrf"') || !str_contains($body, 'name="prg_id"')) {
            $bad[] = $i;
        }
        if (preg_match_all('#name="action" value="([a-z_]+)"#', $body, $m) > 0) {
            array_push($actions, ...$m[1]);
        }
    }
    check('every POST form carries the CSRF token and the PRG id (' . count($forms[1]) . ' forms)', $bad === [], implode(',', $bad));
    $unknown = array_filter(array_unique($actions), static fn(string $a): bool => !str_contains($ctl, "'{$a}'"));
    check('every action is handled by the controller', $unknown === [], implode(', ', $unknown));
    check('no GET form changes anything', preg_match('#<form method="GET"[^>]*>(?:(?!</form>).)*name="action"#s', $tpl) !== 1);

    // 2. going back (Admin → Web search has no list forms now: its index is on Admin → Engines)
    check('the way back is rebuilt from known fields', $name === 'websearch' && !str_contains($tpl, 'back_view') || str_contains($ctl, 'private function backTo(array $posted')
        && str_contains($ctl, "self::mStr(\$posted, 'back_view', '')") && !preg_match("/redirect\\(self::mStr\\(\\\$posted/", $ctl));

    // 3. labels
    preg_match_all("/'((?:admin\\.websearch|suiteadmin)\\.[a-z0-9_.]+)'/", $ctl, $keys);
    $keys = array_unique($keys[1]);
    foreach (['en', 'it'] as $lang) {
        $l = require sprintf($langPattern, $lang, $lang);
        $missing = array_values(array_filter($keys, static fn(string $k): bool => !is_array($l) || !isset($l[$k])
            // keys built from a prefix ('….view.' . $v) are checked below
            && !str_ends_with($k, '.')));
        check("{$lang}: every key the controller names is translated (" . count($keys) . ')', $missing === [], implode(', ', $missing));
    }

    // 4. escaping
    check('engine text is never printed raw', preg_match('/\{\{\{|\{\{&(?!sid_input)/', $tpl) !== 1);
}

echo "[the web index is on Admin → Engines]\n";
$sTpl = (string) file_get_contents($pages['suiteadmin'][0]);
$sCtl = (string) file_get_contents($pages['suiteadmin'][1]);
$wCtl = (string) file_get_contents($pages['websearch'][1]);
check('Engines has the web index and what was taken out of it', str_contains($sCtl, "'web', 'web_removed'") && str_contains($sCtl, "'web', 'onion'  => \$this->indexView(\$view)"));
check('one list for both engines: sites, all pages together, or one site', str_contains($sTpl, '{{#idx_sites_mode}}') && str_contains($sTpl, '{{#idx_all}}')
    && str_contains($sTpl, '{{#idx_of_host}}') && str_contains($sCtl, "self::queryStr(\$this->request, 'show') === 'pages'"));
check('the title has its own column, for sites and pages', substr_count($sTpl, '<th>{{col_title}}</th>') === 2);
check('Admin → Web search links there instead of keeping a copy', str_contains($wCtl, "toPage(\$this->t->t('WORDING_ADMIN_SUITE'), ['view' => \$engineView])")
    && !str_contains($wCtl, 'function indexView'));

echo "[prefixed keys]\n";
foreach (['en', 'it'] as $lang) {
    $w = require $v . "module-websearch/resources/lang/{$lang}/WebSearch.{$lang}.php";
    $s = require $v . "module-suiteadmin/resources/lang/{$lang}/SuiteAdmin.{$lang}.php";
    $need = [];
    foreach (['overview', 'seeds', 'index', 'removed'] as $k) {
        $need[] = [$w, "admin.websearch.view.{$k}"];
    }
    foreach (['status', 'web', 'web_removed', 'onion', 'onion_seeds', 'onion_removed', 'torrents'] as $k) {
        $need[] = [$s, "suiteadmin.view.{$k}"];
    }
    foreach (['all', 'active', 'blocked', 'trapped', 'dead'] as $k) {
        $need[] = [$s, "suiteadmin.onion.state.{$k}"];
    }
    foreach (['queued', 'leased', 'done', 'error'] as $k) {
        $need[] = [$s, "suiteadmin.onion.seed_status.{$k}"];
    }
    $missing = array_map(static fn(array $n): string => $n[1], array_filter($need, static fn(array $n): bool => !is_array($n[0]) || !isset($n[0][$n[1]])));
    check("{$lang}: the views, states and seed statuses are translated", $missing === [], implode(', ', $missing));
}

echo "[the pagination element]\n";
$partial = (string) @file_get_contents($v . 'pagination/resources/template/partials/pagination.html');
check('astrx/pagination ships the partial', str_contains($partial, '{{#has_pagination}}') && str_contains($partial, 'rel="next"')
    && str_contains($partial, 'aria-current="page"'));
check('the site maps {{> pagination}} to it and sets its words', str_contains((string) file_get_contents(dirname(__DIR__) . '/src/AstrX/Site/DefaultTemplateContext.php'),
    "'pagination'   => 'partials/pagination'"));
check('the package is among the resource roots', str_contains((string) file_get_contents(dirname(__DIR__) . '/src/resources.php'), "vendor/astrx/pagination/resources"));
foreach ([
    'news'      => [dirname(__DIR__) . '/resources/template/main.html', '{{#news_pager}}{{> pagination}}{{/news_pager}}'],
    'comments'  => [$v . 'cms/resources/template/partials/comments.html', '{{#comments_pager}}{{> pagination}}{{/comments_pager}}'],
    'web search admin has no copy of the index' => [$pages['websearch'][0], '{{#view_seeds}}'],
    'engines'   => [$pages['suiteadmin'][0], '{{#list_pager}}{{> pagination}}{{/list_pager}}'],
] as $what => [$file, $needle]) {
    check("{$what} pages with it", str_contains((string) file_get_contents($file), $needle));
}
foreach (['en', 'it'] as $lang) {
    $l = require $v . "pagination/resources/lang/{$lang}/Pagination.{$lang}.php";
    $missing = array_filter(['label', 'first', 'prev', 'next', 'last', 'first_title', 'prev_title', 'next_title', 'last_title'],
        static fn(string $k): bool => !is_array($l) || !isset($l['pagination.' . $k]));
    check("{$lang}: its words are translated", $missing === [], implode(', ', $missing));
}
require_once $v . 'pagination/Pagination.php';
$p = \AstrX\Pagination\Pagination::pagerFor(2, 3, static fn(int $n): string => '/x?p=' . $n);
check('a pager is one item with the links around the page', count($p) === 1 && $p[0]['has_prev'] === true && $p[0]['next_url'] === '/x?p=3'
    && array_column($p[0]['pages'], 'number') === [1, 2, 3] && $p[0]['pages'][1]['url'] === '');
check('one page: nothing to show', \AstrX\Pagination\Pagination::pagerFor(1, 1, static fn(int $n): string => '')[0]['has_pagination'] === false);

echo "\n{$PASS} passed, {$FAIL} failed\n";
exit($FAIL === 0 ? 0 : 1);
