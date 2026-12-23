<?php
/**
 * The Webhooks pane under FOG Configuration (ADR 0051 section 6, slice D).
 *
 * The rules are in FOG\Webhook\Endpoints and are pinned through the real
 * router in tests/api-webhook-routes.test.php. This file pins the page and
 * its script, which are only reachable through a browser:
 *
 *  - every webhook sub that GLOBAL_SUB_OVERRIDES gates has a dispatch
 *    anchor in the page class, and every sub that changes something has a
 *    Post handler that asks for the SAME permission the gate names (a gate
 *    and a handler that disagree is how a view-only user reaches a write);
 *  - a write handler checks the CSRF token, and no handler reads a secret
 *    column or sends a stored secret back;
 *  - the secret is shown only in the one modal and the script clears it when
 *    the modal closes, keeps it in no storage, and uses no inline handler
 *    (the Content-Security-Policy blocks them);
 *  - the pane is in both menu lists, the live one and the dead copy.
 *
 * Source checks run on comment-stripped text, so a comment that names the
 * thing searched for cannot satisfy a gate.
 *
 * Usage: php tests/webhook-page.test.php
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

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('webhook-page');
$t = new FogChecks();

$web = dirname(__DIR__) . '/packages/web';
$strip = function ($src) {
    $src = preg_replace('#/\*.*?\*/#s', '', $src);
    return preg_replace('#(^|\s)//[^\n]*#', '$1', $src);
};
$page = $strip((string)file_get_contents($web . '/src/Pages/WebhookManagement.php'));
// The list script and the edit-page script (the row buttons moved there), read
// as one: a check names what the pair must do, not which file does it.
$listJs = $strip((string)file_get_contents($web . '/management/js/fog/webhooks/fog.webhooks.list.js'));
$editJs = $strip((string)file_get_contents($web . '/management/js/fog/webhooks/fog.webhooks.edit.js'));
$js = $listJs . "\n" . $editJs;
$menu = (string)file_get_contents($web . '/src/Base/FOGPage.php');
$dead = (string)file_get_contents($web . '/src/Hooks/SubMenuData.php');

$gate = (new \ReflectionClass('FOG\Auth\Authorization'))->getConstants()['GLOBAL_SUB_OVERRIDES'];
$subs = array_filter(
    $gate,
    function ($sub) {
        return 0 === strpos($sub, 'webhook');
    },
    ARRAY_FILTER_USE_KEY
);
$t->check('the nine webhook subs are gated', 9 === count($subs));

// A handler body, from its signature to the next method signature.
$body = function ($name) use ($page) {
    // The page body of the `webhooks` sub is index() on its own node now.
    if ('webhooks' === $name) {
        $name = 'index';
    }
    if (!preg_match('/function ' . $name . '\([^)]*\)\s*\{(.*?)(?:\n    (?:public |private |protected )|\n\}\s*$)/s', $page, $m)) {
        return null;
    }

    return $m[1];
};
$mutating = ['webhookcreate', 'webhookedit', 'webhookrotate', 'webhooktest', 'webhookredeliver', 'webhookdelete'];
foreach ($subs as $sub => $permission) {
    $t->check("$sub has a dispatch anchor", null !== $body($sub));
    if ('webhooks' === $sub) {
        $t->check('webhooks (the page) asks for ' . $permission, false !== strpos((string)$body($sub), "Authorization::can('$permission')"));
        continue;
    }
    $post = $body($sub . 'Post');
    $t->check("{$sub}Post exists", null !== $post);
    $t->check("{$sub}Post asks for $permission, the permission the gate names", null !== $post && false !== strpos($post, "_webhookRequire('$permission')"));
}
foreach ($mutating as $sub) {
    $t->check("the $sub anchor refuses a GET", false !== strpos((string)$body($sub), '_webhookPostOnly()'));
}
foreach (['webhooklist', 'webhookdeliveries'] as $sub) {
    $t->check("the $sub anchor is a read: it answers with the Post", false !== strpos((string)$body($sub), $sub . 'Post()'));
}
$require = $body('_webhookRequire');
$t->check('every handler goes through one gate that checks login and CSRF, then the permission', null !== $require && false !== strpos($require, 'self::checkAuthAndCSRF()') && false !== strpos($require, 'Authorization::refuses($permission)'));

// No handler touches a secret column. The page gets the secret only from the
// service, and only on create and rotate.
$handlers = '';
foreach (array_keys($subs) as $sub) {
    $handlers .= (string)$body($sub) . (string)$body($sub . 'Post');
}
$t->check('no handler names a stored secret column', !preg_match('/secretHash|secretEnc|prevSecretEnc|SecretBox/', $handlers));
$t->check('only create and rotate answer a secret', 2 === preg_match_all("/'secret' => \\\$secret/", $handlers) && false !== strpos((string)$body('webhookcreatePost'), "'secret' => \$secret") && false !== strpos((string)$body('webhookrotatePost'), "'secret' => \$secret"));
$t->check('the page reads its rows from the service, which lists an owner\'s endpoints', false !== strpos((string)$body('webhooklistPost'), 'Endpoints::rows(') && false !== strpos((string)$body('webhookdeliveriesPost'), 'Endpoints::deliveries('));
$t->check('the sender last run line has an unknown fallback', false !== strpos((string)$body('webhooks'), "Endpoints::senderLastRun()") && false !== strpos((string)$body('webhooks'), "_('unknown')"));

$t->check('a busy webhook answers its own status and the plain message', 1 === preg_match('/instanceof RouteProblem\) \{.*?getCode\(\);\s*\$message = \$e->text\(\);/s', (string)$body('_webhookFail')));

// The script.
$t->check('the script posts to every mutating sub and reads both lists', (function () use ($js, $mutating) {
    foreach (array_merge($mutating, ['webhooklist', 'webhookdeliveries']) as $sub) {
        if (false === strpos($js, "'" . $sub . "'")) {
            return false;
        }
    }

    return true;
})());
$t->check('the secret field is cleared when its modal closes', (bool)preg_match("/secretModal\.on\('hidden\.bs\.modal',\s*function\(\)\s*\{\s*secretField\.val\(''\)/", $js));
$t->check('the script keeps the secret in no storage', !preg_match('/localStorage|sessionStorage|document\.cookie|\.data\(\s*[\'"]secret/', $js));
$t->check('the script uses no inline handler and no eval', !preg_match('/\bon(?:click|change|submit)\s*=|javascript:|\beval\(|new Function\(/', $js));
$t->check('every typed column is escaped (the name link escapes its own text)', false !== strpos($listJs, "data: 'name',") && false !== strpos($listJs, '$.escapeHtml(data === null') && false !== strpos($js, "\$.escapedColumn('url')") && false !== strpos($js, "\$.escapedColumn('lastResponse')"));
$t->check('the name link casts the id to a number', false !== strpos($listJs, "'edit&id=' + (parseInt(row.id, 10) || 0)"));
$t->check('the delete confirm modal is its own, named for this grid', false !== strpos($js, "'#webhookDeleteModal'") && false !== strpos($page, "'webhookDeleteModal'"));
$t->check('the destructive button is danger, on the left', (bool)preg_match("/'deleteSelected',\s*_\('Delete selected'\),\s*'btn btn-danger float-start'/", $body('webhooks') ?? ''));
$t->check('the one primary is the rightmost create button', (bool)preg_match("/'webhookCreate',\s*_\('Create Webhook'\),\s*'btn btn-primary float-end'/", $body('webhooks') ?? ''));
$t->check('the secret modal says it is the only time, once', false !== strpos($page, 'cannot show it again') && false === strpos($page, 'You will not see this') && 1 === substr_count($page, "'webhookSecretModal'"));
// Responsive folds the highest responsivePriority first (forum 18357): the
// URL column is the highest, so it folds first. No Actions column is left.
$t->check('the endpoint grid folds the URL first and has no Actions column', 1 === preg_match('/responsivePriority:\s*10,\s*targets:\s*1\}/', $listJs) && false === strpos($listJs, 'webhook-act'));
$t->check('the delivery log grids keep Responsive and Scroller off (the attempts use the child-row slot)', 2 === substr_count($js, 'responsive: false,') && 2 === substr_count($js, 'scroller: false,'));
$t->check('the delivery log has no per-row Redeliver button', false === strpos($js, 'webhook-redeliver') && false !== strpos($editJs, 'select-checkbox') && false !== strpos($page, 'webhookRedeliverSelected'));
$t->check('the attempt error column is drawn with the response column only', false !== strpos($editJs, "(withResponse ? '<th>' + \$.escapeHtml(String(texts.errorcol"));
$t->check('the delivery log shows the response snippet column only with edit', false !== strpos($page, "(\$withEdit ? '<th>' . _('Last Response')"));

// The delivery log: one msgid for each confirm label, the redeliver flag the
// server sends, toast titles from the texts block, and the attempt history.
// The Revoke label belongs to the Boot PINs page, which is no longer in this
// file; the webhook page holds the Delete one.
$t->check('the delete confirm label is one msgid', 1 <= substr_count($page, "_('Delete {0} {node}')") && !preg_match("/_\('(?:Delete|Revoke)'\) \. ' \{0\} '/", $page));
$t->check('the deleted count uses ngettext', false !== strpos($page, "'%d webhook deleted.'") && false !== strpos($page, "'%d webhooks deleted.'") && false === strpos($page, 'webhook(s)'));
$t->check('the server still sends canRedeliver, and the checkbox column shows only when the page holds the button', false !== strpos($page, "'canRedeliver'") && false !== strpos($editJs, '#webhookRedeliverSelected'));
$t->check('no toast title is English in the script', !preg_match("/title:\s*'/", $js));
foreach (['webhook', 'webhookfailed', 'timecol', 'statuscol', 'durationcol', 'errorcol', 'responsecol', 'noattempts'] as $text) {
    $t->check("the texts block carries $text, and the script reads it", false !== strpos($page, "'$text' => _(") && false !== strpos($js, "texts.$text"));
}
$t->check('the delivery log expands a row into its attempts, all escaped', false !== strpos($js, 'row.child(attemptsHtml(') && false === strpos($js, "+ a.error") && false !== strpos($js, '$.escapeHtml(String(a.error))'));
$t->check('the grid column is the attempt count, not the attempts array', false !== strpos($js, "{data: 'attemptCount'}") && false === strpos($js, "{data: 'attempts'}"));

// The data format (ADR 0051): both forms send it, and the create form starts
// at v1. The grid shows it, and folds it before every column but the URL.
foreach (['list' => $listJs, 'edit' => $editJs] as $which => $source) {
    $t->check("the $which script reads and fills the data format", 1 === preg_match("/apiVersion: \\$\\('#(?:' \\+ prefix \\+ '|webhook-edit)-api-version'\\)\\.val\\(\\)/", $source) && 1 === preg_match("/-api-version'\\)\\.val\\(row\\.apiVersion\\)/", $source));
}
$t->check('the create form starts at v1', false !== strpos($listJs, "apiVersion: 'v1'"));
$t->check('the grid shows it', false !== strpos($listJs, "\$.escapedColumn('apiVersion')") && false !== strpos((string)$body('webhooklistPost'), "'apiVersion' =>") && 1 === preg_match('/responsivePriority:\s*7,\s*targets:\s*6\}/', $listJs));

// The menu.
// Webhooks is its own sidebar node now, in the live menu and in no copy of
// the About list.
$t->check('the live menu lists Webhooks as a node of its own', (bool)preg_match("/'webhooks' => \[\s*_\('Webhooks'\),/", $menu));
$t->check('and neither copy of the About list carries it any more', 0 === preg_match("/'webhooks' => _\('Webhooks'\)/", $menu) && 0 === preg_match("/'webhooks' => _\('Webhooks'\)/", $dead));

$t->finish();
