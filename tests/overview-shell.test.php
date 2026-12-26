<?php
/**
 * The shared Overview shell: FOGPageRender::renderOverviewShell() and
 * js/fog/fog.overview.js ($.fogOverview).
 *
 * Groups -> Overview and Images -> Overview used to carry a copy each of the
 * list-left, pane-right shell and of the list and pane script. The rules
 * pinned:
 *
 *   - The shell has every element id the script reads, built from the slug.
 *   - The root div carries the node, list sub, JSON keys, selected id and
 *     the i18n JSON as data-* attributes, each escaped. The i18n JSON has
 *     noItems, more and loadFail.
 *   - Apart from those attributes the markup is what the Images page emitted
 *     before the move (no visible change).
 *   - fog.overview.js is in the app script list after fog.common.js, and not
 *     in the login list.
 *   - Both pages call the shared script and build their shell with it.
 *
 * Usage: php tests/overview-shell.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Pages\ImageManagement;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('overview-shell');

$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

$bad = '"<>&';
$html = ImageManagement::renderOverviewShell(
    [
        'slug' => 'things',
        'node' => 'thing',
        'listSub' => 'getOverviewThings',
        'itemsKey' => 'things',
        'badgeKey' => 'widgets',
        'selected' => 7,
        'listTitle' => 'Things ' . $bad,
        'searchLabel' => 'Search things',
        'emptyText' => 'Select a thing.',
        'i18n' => [
            'noItems' => 'No thing matches.',
            'more' => 'Showing the first %d things.',
            'loadFail' => 'Unable to load this thing.'
        ]
    ]
);

// 1. Every id the script reads exists with the slug.
foreach (['overview', 'overview-search', 'overview-list', 'overview-more',
    'overview-pane', 'overview-empty'] as $part) {
    $t->check(
        "the shell has id things-$part",
        1 === substr_count($html, ' id="things-' . $part . '"')
    );
}

// 2. The data attributes, escaped.
foreach ([
    'data-node="thing"',
    'data-list-sub="getOverviewThings"',
    'data-items-key="things"',
    'data-badge-key="widgets"',
    'data-selected="7"'
] as $attr) {
    $t->check("the root carries $attr", false !== strpos($html, $attr));
}
$t->check(
    'the list title is escaped',
    false !== strpos($html, 'Things &quot;&lt;&gt;&amp;</h4>')
        && false === strpos($html, $bad)
);
$odd = ImageManagement::renderOverviewShell(
    [
        'slug' => 'a' . $bad, 'node' => 'n' . $bad, 'listSub' => 's' . $bad,
        'itemsKey' => 'i' . $bad, 'badgeKey' => 'b' . $bad, 'selected' => 0,
        'listTitle' => '', 'searchLabel' => 'l' . $bad, 'emptyText' => 'e' . $bad,
        'i18n' => ['noItems' => 'x' . $bad, 'more' => '', 'loadFail' => '']
    ]
);
$t->check(
    'slug, node, sub, keys, label and empty text are escaped',
    false === strpos($odd, $bad)
        && false !== strpos($odd, 'data-node="n&quot;&lt;&gt;&amp;"')
        && false !== strpos($odd, 'data-list-sub="s&quot;&lt;&gt;&amp;"')
        && false !== strpos($odd, 'data-items-key="i&quot;&lt;&gt;&amp;"')
        && false !== strpos($odd, 'data-badge-key="b&quot;&lt;&gt;&amp;"')
        && false !== strpos($odd, 'id="a&quot;&lt;&gt;&amp;-overview"')
        && false !== strpos($odd, 'aria-label="l&quot;&lt;&gt;&amp;"')
        && false !== strpos($odd, '>e&quot;&lt;&gt;&amp;</p>')
);
preg_match('/data-i18n="([^"]*)"/', $html, $m);
$i18n = json_decode(html_entity_decode($m[1] ?? '', ENT_QUOTES), true);
$t->check(
    'the i18n JSON has noItems, more and loadFail',
    is_array($i18n)
        && 'No thing matches.' === ($i18n['noItems'] ?? null)
        && 'Showing the first %d things.' === ($i18n['more'] ?? null)
        && 'Unable to load this thing.' === ($i18n['loadFail'] ?? null)
);

// 3. The Images markup before the move, plus the data-*. The one later
//    change: the list scrolls inside the card (max-height, overflow-y), and
//    is position-relative so the selected item can be scrolled into view.
$img = ImageManagement::renderOverviewShell(
    [
        'slug' => 'images', 'node' => 'image',
        'listSub' => 'getOverviewImages', 'itemsKey' => 'images',
        'badgeKey' => 'hosts', 'selected' => 3, 'listTitle' => 'Images',
        'searchLabel' => 'Search images',
        'emptyText' => 'Select an image to see its summary.',
        'i18n' => ['noItems' => 'N']
    ]
);
$old = '<div id="images-overview" data-selected="3" data-i18n="'
    . '{&quot;noItems&quot;:&quot;N&quot;}"><div class="row row-gap-3">'
    . '<div class="col-lg-3"><div class="card card-primary card-outline">'
    . '<div class="card-header"><h4 class="card-title">Images</h4></div>'
    . '<div class="card-body p-2"><input type="search" '
    . 'class="form-control form-control-sm mb-2" id="images-overview-search" '
    . 'placeholder="Search images" aria-label="Search images">'
    . '<div class="list-group list-group-flush position-relative" '
    . 'id="images-overview-list" style="max-height: 65vh; overflow-y: auto;">'
    . '</div><p class="small text-muted mb-0 mt-2" id="images-overview-more">'
    . '</p></div></div></div><div class="col-lg-9" id="images-overview-pane">'
    . '<p class="text-muted" id="images-overview-empty">'
    . 'Select an image to see its summary.</p></div></div></div>';
$t->check(
    'the markup is the old Images markup apart from the row gap, the root data-* '
    . 'attributes and the scrolling list',
    $old === preg_replace(
        '/ data-(?:node|list-sub|items-key|badge-key)="[^"]*"/',
        '',
        $img
    )
);

// 4. The script is in the app list after fog.common.js, not the login list.
$app = FogTestHarness::getStatic('Page', 'commonJavascripts');
$login = FogTestHarness::getStatic('Page', 'loginJavascripts');
$common = array_search('js/fog/fog.common.js', $app, true);
$ov = array_search('js/fog/fog.overview.js', $app, true);
$t->check(
    'fog.overview.js is in Page::$commonJavascripts after fog.common.js',
    false !== $common && false !== $ov && $ov > $common
);
$t->check(
    'fog.overview.js is not in $loginJavascripts',
    !in_array('js/fog/fog.overview.js', $login, true)
);
$t->check(
    'the script file exists and defines $.fogOverview',
    1 === preg_match(
        '/\$\.fogOverview = function\(opts\)/',
        (string)file_get_contents($web . '/management/js/fog/fog.overview.js')
    )
);

// 5. Both pages use it.
foreach (
    [
        'image' => 'ImageManagement',
        'group' => 'GroupManagement',
        'snapin' => 'SnapinManagement',
        'storagegroup' => 'StorageGroupManagement',
        'storagenode' => 'StorageNodeManagement'
    ] as $node => $cls
) {
    $page = (string)file_get_contents($web . '/src/Pages/' . $cls . '.php');
    $t->check(
        "$cls::overview() builds its shell with renderOverviewShell",
        false !== strpos($page, 'echo self::renderOverviewShell(')
    );
    $js = (string)file_get_contents(
        $web . '/management/js/fog/' . $node . '/fog.' . $node . '.overview.js'
    );
    $t->check(
        "fog.$node.overview.js calls \$.fogOverview and keeps no copy of the list",
        false !== strpos($js, '$.fogOverview({')
            && false === strpos($js, 'function renderList')
    );
}

// 6. The shared stacked chart and tile setter live in fog.overview.js, and
// keep what the Images chart did: dispose before re-render, the escaped
// tooltip lines joined by <br>, flex-fill bars, a legend of totals and the
// noActivity text.
$shared = (string)file_get_contents($web . '/management/js/fog/fog.overview.js');
$t->check(
    'fog.overview.js defines $.fogOverview.renderStackedChart and setTile',
    false !== strpos($shared, '$.fogOverview.renderStackedChart = function(')
        && false !== strpos($shared, '$.fogOverview.setTile = function(')
);
$t->check(
    'the shared chart takes the chart, legend, kinds, color map and i18n',
    1 === preg_match(
        '/renderStackedChart = function\(\s*chartSel,\s*legendSel,\s*kinds,'
        . '\s*kindColor,\s*i18n\s*\)/',
        $shared
    )
);
$t->check(
    'the shared chart disposes its tooltips before it redraws',
    1 === preg_match("/tooltip\('dispose'\);.*?chart\.html\(/s", $shared)
);
$t->check(
    'the shared chart escapes each tooltip line and joins them with <br>',
    false !== strpos($shared, "\$.escapeHtml(lines.join('<br>'))")
        && false !== strpos($shared, "lines.push(\$.escapeHtml(p.label + ': ' + p.n))")
);
$t->check(
    'the shared chart keeps flex-fill bars, the legend and noActivity',
    false !== strpos($shared, 'justify-content-end flex-fill ')
        && false !== strpos($shared, "\$(legendSel).html(legend.join(' &nbsp; '))")
        && false !== strpos($shared, 'i18n.noActivity')
);
foreach (['image', 'snapin', 'storagegroup', 'storagenode'] as $node) {
    $js = (string)file_get_contents(
        $web . '/management/js/fog/' . $node . '/fog.' . $node . '.overview.js'
    );
    $t->check(
        "fog.$node.overview.js draws its chart with the shared function",
        false !== strpos($js, '$.fogOverview.renderStackedChart(')
            && false === strpos($js, 'function renderChart')
    );
}

// 7. The imaging runs chart's kind colors are one shared map (#2503): the
// Dashboard's hex values. The Dashboard and the Images, Storage Group and
// Storage Node Overviews read it and keep no copy.
$t->check(
    'fog.overview.js defines $.fogOverview.IMAGING_KIND_COLORS with the Dashboard hex values',
    1 === preg_match(
        "/\\\$\\.fogOverview\\.IMAGING_KIND_COLORS = \\{\\s*deploy: '#3c8dbc',"
        . "\\s*capture: '#00a65a',\\s*multicast: '#f39c12',"
        . "\\s*other: '#999999'\\s*\\};/",
        $shared
    )
);
$dash = (string)file_get_contents(
    $web . '/management/js/fog/dashboard/fog.dashboard.js'
);
// Only the map is refused. Other Dashboard charts use #3c8dbc on their own.
$t->check(
    'fog.dashboard.js reads the shared kind colors and keeps no copy',
    false !== strpos($dash, '$.fogOverview.IMAGING_KIND_COLORS')
        && false === strpos($dash, 'KIND_COLORS = {')
        && false === strpos($dash, "deploy: '#3c8dbc'")
);
foreach (['image', 'storagegroup', 'storagenode'] as $node) {
    $js = (string)file_get_contents(
        $web . '/management/js/fog/' . $node . '/fog.' . $node . '.overview.js'
    );
    // A quoted hex color, so an issue number such as #2429 in a comment
    // does not match.
    $t->check(
        "fog.$node.overview.js draws with the shared kind colors, not its own map",
        false !== strpos($js, '$.fogOverview.IMAGING_KIND_COLORS')
            && false === strpos($js, "'bg-primary'")
            && 0 === preg_match("/'#[0-9a-fA-F]{6}'/", $js)
    );
}
// The chart paints with the colors inline, falls back to the secondary
// color, and keeps exactly one date row after its div.
$t->check(
    'renderStackedChart paints inline colors and redraws one date row',
    1 === preg_match(
        '/renderStackedChart = function\(.*?\n    \};/s',
        $shared,
        $chartFn
    )
        && false !== strpos($chartFn[0], 'background-color')
        && false !== strpos($chartFn[0], 'var(--bs-secondary)')
        && false !== strpos($chartFn[0], ".fog-chart-dates').remove()")
        && false !== strpos($chartFn[0], '$.fogOverview.dateRowHtml(')
);

// 8. Optional filters and idParam. A call with neither renders the markup
// checked above ($img), so only the new options are pinned here.
$args = [
    'slug' => 'images', 'node' => 'image',
    'listSub' => 'getOverviewImages', 'itemsKey' => 'images',
    'badgeKey' => 'hosts', 'selected' => 3, 'listTitle' => 'Images',
    'searchLabel' => 'Search images',
    'emptyText' => 'Select an image to see its summary.',
    'i18n' => ['noItems' => 'N']
];
$t->check(
    'no filters and no idParam: no select and no data-id-param',
    false === strpos($img, '<select') && false === strpos($img, 'data-id-param')
);
$t->check(
    'empty filters render the same markup as none',
    $img === ImageManagement::renderOverviewShell($args + ['filters' => []])
);
$f = ImageManagement::renderOverviewShell(
    $args + [
        'idParam' => 'item',
        'filters' => [
            [
                'name' => 'group',
                'label' => 'Group <script>"x"',
                'options' => [[4, 'Main <script>alert("x")</script>']]
            ],
            [
                'name' => 'node',
                'label' => 'Node',
                'options' => [
                    [9, "O'Brien & Co", ['group' => '4"><b>']],
                    [10, 'Plain']
                ]
            ]
        ]
    ]
);
$t->check('idParam emits data-id-param', false !== strpos($f, ' data-id-param="item"'));
$t->check(
    'no defaultKind: no data-default-kind, and the markup is unchanged',
    false === strpos($img, 'data-default-kind') && false === strpos($f, 'data-default-kind')
);
$dk = ImageManagement::renderOverviewShell($args + ['defaultKind' => 'sync"path']);
$t->check(
    'defaultKind emits an escaped data-default-kind',
    false !== strpos($dk, ' data-default-kind="sync&quot;path"')
        && false === strpos($dk, 'sync"path')
);
$t->check(
    'each filter renders a select above the search box with All first',
    false !== strpos($f, 'id="images-overview-filter-group"')
        && false !== strpos($f, 'data-filter-name="node"')
        && strpos($f, 'id="images-overview-filter-node"') < strpos($f, 'type="search"')
        && false !== strpos($f, '<option value="0">All</option><option value="4">')
);
$t->check(
    'filter labels, option names and extra data-* values are escaped',
    false === strpos($f, '<script>')
        && false === strpos($f, '<b>')
        && false !== strpos($f, 'Main &lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;')
        && false !== strpos($f, 'aria-label="Group &lt;script&gt;&quot;x&quot;"')
        && false !== strpos($f, 'for="images-overview-filter-group">Group &lt;script&gt;&quot;x&quot;</label>')
        && false !== strpos($f, 'O&#039;Brien &amp; Co')
        && false !== strpos($f, 'data-group="4&quot;&gt;&lt;b&gt;"')
);

// 9. fog.overview.js: the optional kind, badgeClass allowlist, idParam,
// filters and the extended return object.
foreach ([
    'data-id-param' => "root.attr('data-id-param') || 'id'",
    'text-bg-danger' => "'text-bg-danger', 'text-bg-warning', 'text-bg-secondary'",
    'badge hidden at 0 with a badgeClass' => '(hasClass && !value)',
    'data-kind' => "' data-kind=\"'",
    'filters() return' => 'filters: filterValues',
    'selectedKind() return' => 'selectedKind: function()',
    'kind in the pane request' => 'extraQuery(selectedKind)'
] as $what => $needle) {
    $t->check("fog.overview.js has $what", false !== strpos($shared, $needle));
}

$t->finish();
