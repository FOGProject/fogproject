<?php
/**
 * Row actions move out of the rows (grid consistency plan, rules R2 and R3).
 *
 * A grid with per-row action buttons used to hold them in a column. Every one
 * of those grids now selects rows, and the action sits below the rows: the
 * destructive one on the left, the commit on the right. This pins, by source
 * shape and, for the color of Link software, by the drawn footer, that:
 *
 *   - the software tab (host, group, bundle) has no Remove or Remove link
 *     button in a row, keeps Remove selected, and draws Link and Create in
 *     the card footer, not in the header above the rows; its exemption from
 *     registerTable (D9) is written down at the grid;
 *   - Active tasks has Force start selected, with no Force Start column;
 *   - Multicast sessions has Request PIN below the rows, on a single-select
 *     grid, with no Boot PIN column;
 *   - Kernels and initrds have no Download button in a row;
 *   - DHCP leases have Reserve selected and Create host from selected below
 *     the rows, and no button in a row;
 *   - Boot PINs have Reveal PIN below the rows;
 *   - Plugins show "Update available" as a badge, and Apply pending updates
 *     below the rows is the one way to apply them;
 *   - the webhook delivery log has Redeliver selected below the rows, over a
 *     checkbox column, and no Redeliver button in a row.
 *
 * Exempt by decision D9 and D16, and so NOT checked here: the software tab's
 * drag handles and move arrows (ordering handles, not actions), the iPXE menu
 * order arrows, the snapin order arrows, the agent-activity toggle and the
 * MAC description inline edit.
 *
 * Usage: php tests/grid-row-actions.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Base\FOGPage;
use FOG\Items\Group;
use FOG\Items\User;
use FOG\Pages\GroupManagement;

require_once __DIR__ . '/lib/fog-test-harness.php';

$root = dirname(__DIR__) . '/packages/web/';
$src = static function ($path) use ($root) {
    return (string)file_get_contents($root . $path);
};
/**
 * The body of one method, to its closing brace at class indent.
 *
 * @param string $source The class source.
 * @param string $name   The method name.
 *
 * @return string
 */
function rowActionsBody($source, $name)
{
    if (1 !== preg_match('/function ' . preg_quote($name, '/') . '\(.*?\n    \}\n/s', $source, $m)) {
        return '';
    }

    return $m[0];
}

$t = new FogChecks();
$common = $src('management/js/fog/fog.common.js');
$render = $src('src/Base/FOGPageRender.php');

// ---- software tab -----------------------------------------------------------
$sw = $common;
$a = strpos($sw, '$.registerSoftwareGrid = function');
$b = strpos($sw, '$.registerCreateAndSelect = function');
$sw = false === $a || false === $b ? '' : substr($sw, $a, $b - $a);
$t->check('the software grid source was found', strlen($sw) > 1000);
$t->check(
    'the software grid draws no Remove and no Remove link button in a row',
    false === strpos($sw, 'sw-remove"')
    && false === strpos($sw, 'sw-remove-link')
    && false === strpos($sw, "'.sw-remove'")
    && false === strpos($sw, 'i18n.removeLink')
);
$t->check(
    'Remove selected is the one way to remove, and it asks once for every selected row',
    false !== strpos($sw, 'removeSelBtn.on(')
    && false !== strpos($sw, 'askRemove(rows)')
);
$swDoc = substr($common, 0, (int)strpos($common, '$.registerSoftwareGrid = function'));
$swDoc = substr($swDoc, (int)strrpos($swDoc, '// $.registerSoftwareGrid(opts)'));
$t->check(
    'the exemption from registerTable (D9) is written at the grid, with its reason',
    false !== strpos($swDoc, 'exemption D9')
    && false !== strpos($swDoc, 'orderFixed')
    && false !== strpos($swDoc, 'ordering handles')
);
$grid = rowActionsBody($render, 'renderSoftwareGrid');
$t->check('renderSoftwareGrid() was found', strlen($grid) > 1000);
$t->check(
    'the software card has no .card-tools header buttons above the rows',
    false === strpos($grid, 'card-tools')
);
$footer = (string)substr($grid, (int)strpos($grid, "echo '<div class=\"card-footer\">'"));
$t->check(
    'Link and Create are emitted in the card footer, after Save and before Remove selected',
    false !== strpos($footer, 'echo $buttons;')
    && strpos($footer, "\"\$tabSlug-save\"") < strpos($footer, 'echo $buttons;')
    && strpos($footer, 'echo $buttons;') < strpos($footer, "\"\$tabSlug-remove-selected\"")
);
// The buttons on the right of the drawn footer, a button alone or in a group.
FogTestHarness::boot('grid-row-actions');
FogTestHarness::fakeDb();
$user = (new User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['*']]);
$GLOBALS['node'] = 'group';
$GLOBALS['sub'] = 'edit';
$page = (new \ReflectionClass(GroupManagement::class))->newInstanceWithoutConstructor();
$obj = new \ReflectionProperty(FOGPage::class, 'obj');
$obj->setAccessible(true);
$obj->setValue($page, (new Group())->set('id', 7));
$call = new \ReflectionMethod($page, 'renderSoftwareGrid');
$call->setAccessible(true);
ob_start();
$call->invoke($page, 'group-software', 'group', '');
$dom = new \DOMDocument();
@$dom->loadHTML('<?xml encoding="utf-8"?><body>' . ob_get_clean() . '</body>');
$right = "//div[@class='card-footer']/*[contains(concat(' ', @class, ' '), ' float-end ')]";
$colors = [];
foreach ((new \DOMXPath($dom))->query("$right/self::button | $right/button") as $button) {
    if ($button instanceof \DOMElement && $button->hasAttribute('id')) {
        preg_match('/\bbtn-\w+/', $button->getAttribute('class'), $m);
        $colors[$button->getAttribute('id')] = $m[0] ?? '';
    }
}
$t->check(
    'Link software is a gray button, so Save is the one blue button on the right, got ' . json_encode($colors),
    ['group-software-save' => 'btn-primary', 'group-software-link' => 'btn-secondary'] === $colors
);
$t->check(
    'the software grid has no trailing empty action header',
    false === strpos($grid, "\$heads[] = '';")
);

// ---- tasks ------------------------------------------------------------------
$taskJs = $src('management/js/fog/task/fog.task.list.js');
$taskPhp = $src('src/Pages/TaskManagement.php');
$t->check(
    'Active tasks has no Force start button in a row and no Force Start column',
    false === strpos($taskJs, 'btn btn-sm btn-warning')
    && false === strpos($taskJs, "'.force-start'")
    && false === strpos(rowActionsBody($taskPhp, '_activePane'), 'Force Start')
);
$t->check(
    'Force start selected sits in the pane buttons, for task.task and a type it takes, amber on the left',
    1 === preg_match(
        "/'active' === \\\$sub && self::_mayTaskAny\(self::FORCEABLE_TYPES\)\) \{\s*\\\$buttons \.= self::makeButton\(\s*'force-start-selected-' \. \\\$suffix,\s*_\('Force start selected'\),\s*'btn btn-warning force-start-selected float-start'/s",
        rowActionsBody($taskPhp, '_paneButtons')
    )
);
$t->check(
    'the JS forces only selected tasks that are forceable, one request each',
    false !== strpos($taskJs, 'function forceableRows(selected)')
    && false !== strpos($taskJs, "'.force-start-selected'")
    && 1 === preg_match('/\(function next\(i\)/', $taskJs)
);
$t->check(
    'Multicast sessions has no Request PIN button in a row and no Boot PIN column',
    false === strpos($taskJs, "'<button type=\"button\" class=\"btn btn-sm btn-primary '")
    && false === strpos(rowActionsBody($taskPhp, '_multicastPane'), 'Boot PIN')
    && false === strpos($taskJs, "columns.push({data: 'id', orderable: false})")
);
$t->check(
    'Request PIN is below the multicast rows, for task.task and the Multi-Cast type, and the grid still selects several for Cancel',
    1 === preg_match(
        "/'activemulticast' === \\\$sub && self::_mayTaskMulticast\(\)\) \{\s*\\\$buttons \.= self::makeButton\(\s*'request-pin-' \. \\\$suffix,\s*_\('Request PIN'\)/s",
        rowActionsBody($taskPhp, '_paneButtons')
    )
    && 1 === preg_match("/registerTable\(paneOnSelect\(pane\), \{\s*\/\/[^\n]*\s*select: \{style: 'multi\+shift'\}/", $taskJs)
);

// ---- kernels and initrds ----------------------------------------------------
foreach (['kernel', 'initrd'] as $role) {
    $js = $src("management/js/fog/kernels/fog.kernels.$role.js");
    $t->check(
        "the $role grid holds no Download button in a row",
        false === strpos($js, 'fog-row-download')
        && false === strpos($js, 'fog-row-action')
        && false === strpos($js, 'rowButtonLabel')
    );
}
$kernelPhp = $src('src/Pages/KernelManagement.php');
$t->check(
    'the download view has five columns, not six',
    1 === preg_match("/_\('Date'\)\s*\];\s*\\\$this->attributes = \[\[\], \[\], \[\], \[\], \[\]\];/", $kernelPhp)
);

// ---- DHCP leases ------------------------------------------------------------
$leaseJs = $src('management/js/fog/network/fog.network.netleases.js');
$netPhp = rowActionsBody($src('src/Pages/NetworkManagement.php'), 'netleases');
$t->check(
    'the lease grid selects one row and holds no button',
    false !== strpos($leaseJs, "select: {style: 'single'}")
    && false === strpos($leaseJs, '<button')
    && false === strpos($leaseJs, '<a class="btn')
);
$t->check(
    'Reserve selected is primary and Create host from selected is secondary, both below the rows',
    1 === preg_match("/'leaseReserve',\s*_\('Reserve selected'\),\s*'btn btn-primary float-end'/", $netPhp)
    && 1 === preg_match("/'leaseCreateHost',\s*_\('Create host from selected'\),\s*'btn btn-secondary float-end'/", $netPhp)
    && 1 === preg_match("/'dataTable',\s*\\\$buttons,/", $netPhp)
);
$t->check(
    'the lease table has seven columns: no Reserve and no Create host header',
    false === strpos($netPhp, "_('Reserve'),")
    && false === strpos($netPhp, "_('Create host')\n")
    && 1 === preg_match("/_\('FOG host'\)\s*\];/", $netPhp)
);

// ---- boot PINs --------------------------------------------------------------
$pinJs = $src('management/js/fog/bootpins/fog.bootpins.list.js');
$pinPhp = $src('src/Pages/BootPinManagement.php');
$t->check(
    'the Boot PINs grid holds no Reveal button in a row',
    false === strpos($pinJs, 'bootpin-reveal') && false === strpos($pinJs, '<button')
);
$t->check(
    'Reveal PIN is a gray button on the left below the rows, off until one revealable PIN is selected',
    false !== strpos($pinPhp, "'bootpinReveal',")
    && 1 === preg_match("/'bootpinReveal',\s*_\('Reveal PIN'\),\s*'btn btn-secondary float-start'/", $pinPhp)
    && false !== strpos($pinJs, 'selected.count() === 1')
    && false !== strpos($pinJs, '!row.canReveal')
);

// ---- plugins ----------------------------------------------------------------
$plugJs = $src('management/js/fog/plugin/fog.plugin.list.js');
$t->check(
    'Update available is a badge, not a button, and no row handler applies it',
    false === strpos($plugJs, 'plugin-update-btn')
    && false !== strpos($plugJs, 'badge text-bg-warning"')
);
$t->check(
    'Apply pending updates is the one way to apply them, below the rows',
    false !== strpos($src('src/Pages/PluginManagement.php'), "_('Apply pending updates')")
    && false !== strpos($plugJs, 'updateBtn.on(')
);

// ---- webhook edit page and deliveries ---------------------------------------
// The row buttons (Deliveries, Edit, Rotate, Test) moved to the edit page
// (sub=edit): General (Update, Test send), Secret (Rotate) and Deliveries
// (Redeliver selected). A viewer without webhook.edit keeps a read-only View
// deliveries below the rows.
$whList = $src('management/js/fog/webhooks/fog.webhooks.list.js');
$whEditJs = $src('management/js/fog/webhooks/fog.webhooks.edit.js');
$whPhp = $src('src/Pages/WebhookManagement.php');
$whEdit = (string)substr($whPhp, (int)strpos($whPhp, 'public function edit()'), 1800);
$t->check(
    'the webhook list holds no button in a row and no Actions column',
    false === strpos($whList, 'webhook-act')
    && false === strpos($whList, 'btn-sm')
    && false === strpos($whPhp, "_('Actions')")
    && false === strpos($whPhp, "'webhookEditModal'")
);
$t->check(
    'the list name links to sub=edit, only when the server says canEdit',
    false !== strpos($whList, "'edit&id=' + (parseInt(row.id, 10) || 0)")
    && false !== strpos($whList, '!row.canEdit')
);
$t->check(
    'the webhook list keeps Delete selected (remitems) and the page keeps its gate',
    false !== strpos($whList, "url: base + 'webhookdelete'")
    && false !== strpos($whPhp, "_webhookRequire('webhook.delete')")
);
$t->check(
    'edit() asks for webhook.edit itself, before it looks the id up',
    false !== strpos($whEdit, "Authorization::can('webhook.edit')")
    && strpos($whEdit, "Authorization::can('webhook.edit')") < strpos($whEdit, 'Endpoints::find(')
);
$t->check(
    'the edit page has the General, Secret and Deliveries tabs',
    1 === preg_match("/'id' => 'webhook-general'.*'id' => 'webhook-secret'.*'id' => 'webhook-deliveries'/s", $whEdit)
);
$t->check(
    'every edit-page action posts to the sub its row button posted to',
    false !== strpos($whEditJs, "base + 'webhookedit'")
    && false !== strpos($whEditJs, "base + 'webhooktest'")
    && false !== strpos($whEditJs, "base + 'webhookrotate'")
    && false !== strpos($whEditJs, "base + 'webhookredeliver'")
    && false !== strpos($whEditJs, "base + 'webhookdeliveries'")
);
$t->check(
    'Update is the one primary, and Test send sits left of it (first emitted lands rightmost)',
    1 === preg_match("/'webhook-edit-update',\s*_\('Update'\),\s*'btn btn-primary float-end'\s*\);\s*echo self::makeButton\(\s*'webhook-edit-test',\s*_\('Test send'\),\s*'btn btn-secondary float-end'/", $whPhp)
);
$t->check(
    'Rotate secret is a button on the Secret tab, behind a confirm modal',
    false !== strpos($whPhp, "'webhook-rotate'")
    && false !== strpos($whEditJs, "rotateModal.modal('show')")
);
$t->check(
    'View deliveries is below the rows, for a viewer without webhook.edit only, with the read-only modal',
    1 === preg_match("/if \(!\\\$mayEdit\) \{\s*\\\$buttons \.= self::makeButton\(\s*'webhookViewDeliveries'/", $whPhp)
    && 1 === preg_match("/if \(!\\\$mayEdit\) \{\s*\\\$modals \.= self::makeModal\(\s*'webhookDeliveriesModal'/", $whPhp)
    && false !== strpos($whList, "viewBtn.prop('disabled', selected.count() !== 1)")
);
$t->check(
    'the read-only log has no arrow column, no response column and no Redeliver',
    false === strpos($whList, 'webhook-attempts')
    && false === strpos($whList, 'lastResponse')
    && false === strpos($whList, 'webhookredeliver')
);
$t->check(
    'the delivery log holds no Redeliver button in a row',
    false === strpos($whEditJs, 'webhook-redeliver')
    && false === strpos($whEditJs, 'texts.redeliver')
    && false === strpos($whPhp, "'redeliver' =>")
);
$t->check(
    'the delivery log selects at a click on the row, and its arrow opens the attempts',
    false !== strpos($whEditJs, "selector: 'td:not(.webhook-attempts)'")
    && false !== strpos($whEditJs, "on('click', 'td.webhook-attempts'")
    && false === strpos($whEditJs, 'select-checkbox')
);
$t->check(
    'Redeliver selected is below the rows, gray on the left, and posts remitems with the open webhookid',
    1 === preg_match("/'webhookRedeliverSelected',\s*_\('Redeliver selected'\),\s*'btn btn-secondary float-start'/", $whPhp)
    && 1 === preg_match('/webhookid: webhookID, remitems: \$\.getSelectedIds\(deliveries\)/', $whEditJs)
);
$logTable = (string)substr(
    $whPhp,
    (int)strpos($whPhp, 'private static function _deliveriesTable'),
    1200
);
$t->check(
    'the log has no Actions header, and a leading checkbox header only for webhook.edit',
    strlen($logTable) > 200
    && false === strpos($logTable, "_('Actions')")
    && false !== strpos($logTable, "(\$withEdit ? '<th></th>' : '')")
);
// The gates of the edit page are driven by tests/webhook-edit-page-gate.test.php.

// ---- host list quick tasks and Recent tasks (PR6, D13) -----------------------
$hostListJs = $src('management/js/fog/host/fog.host.list.js');
$hostPhp = $src('src/Pages/HostManagement.php');
$pagePhp = $src('src/Base/FOGPage.php');
$quickItems = rowActionsBody($hostPhp, '_quickTaskItems');
// The loop behind it, shared with the group list.
$quickLoop = rowActionsBody($render, 'quickTaskItems');
$t->check(
    'the host list draws no quick task buttons into the grid header',
    false === strpos($hostListJs, 'extraButtons')
    && false === strpos($hostListJs, 'quickButtons')
    && false === strpos($hostListJs, "table.buttons('.")
    && false === strpos($hostListJs, 'quick-task-data')
);
$t->check(
    'the quick tasks are server-built buttons in the actionbox, read back by class',
    false !== strpos($hostListJs, "$('.btn-actionbox .quicktask')")
    && 1 === preg_match("/'class' => 'quicktask',\s*'props' => 'disabled=\"disabled\"'/", $quickLoop)
);
$t->check(
    'the quick tasks keep host.task and the per-type grant',
    1 === preg_match("/self::quickTaskItems\(\s*'host\.task',/", $quickItems)
    && false !== strpos($quickLoop, 'Authorization::can($permission)')
    && false !== strpos($quickLoop, 'Authorization::canTaskType($typeId)')
);
$t->check(
    'FOGPage puts the tasks in one button of the actionbox, with Queue Task last',
    false !== strpos($pagePhp, "\$actionbox .= self::makeActionGroup(\$queue['items'], 'right', 'success');")
    && false !== strpos($hostPhp, 'array_merge($this->_quickTaskItems(), [self::queueTaskItem()])')
);
$recentJs = (string)substr($taskJs, (int)strpos($taskJs, 'function recentRunTarget'), 5200);
$recentPhp = rowActionsBody($taskPhp, '_recentPane');
$t->check(
    'Recent tasks holds no Run this task again link in a row and no action column',
    false === strpos($taskJs, 'class="taskitem"')
    && false === strpos($taskJs, "'a.taskitem'")
    && false === strpos($recentPhp, "_('Completed'),\n            ''")
    && 1 === preg_match(
        "/\\\$this->attributes = \[(?:\s*\[\],){5}\s*\[\]\s*\];\s*"
        . "(?:if \(Authorization::can\('host\.view'\)\) \{\s*"
        . "\\\$this->appendHostAssetHeaders\(\);\s*\}\s*)?echo '<!-- Recent Tasks -->'/",
        $recentPhp
    )
);
$t->check(
    'Run this task again is a primary button below the rows, only for host.task, off until one row is selected',
    1 === preg_match(
        "/Authorization::can\('host\.task'\).*?'recent-run-again',\s*_\('Run this task again'\),\s*'btn btn-primary float-end',\s*' type=\"button\" disabled=\"disabled\"'/s",
        $recentPhp
    )
    && false !== strpos($taskJs, "select: {style: 'single'}")
    && false !== strpos($recentJs, "'#recent-run-again'")
);
$t->check(
    'the button runs the same deploy form URL from the selected row, ids cast to numbers',
    false !== strpos($recentJs, "node=host&sub=deploy&id=' + hostId")
    && false !== strpos($recentJs, "+ '&type=' + typeId")
    && false !== strpos($recentJs, "parseInt(row.hostid, 10)")
    && false !== strpos($recentJs, "parseInt(row.typeID, 10)")
    && false !== strpos($taskJs, "panes.recent.table.row({selected: true}).data()")
);

$t->finish();
