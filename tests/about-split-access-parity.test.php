<?php
/**
 * Moving a page out of FOG Configuration changes nobody's access to it.
 *
 * License, API Tokens and Webhooks used to be subs of the `about` node. Each
 * is a node of its own now (`license`, `apitokens`, `webhooks`), reached
 * through Authorization::NODE_ALIASES onto the permission node the old URL
 * used. Whether that holds is a question about the resolver, so this asks the
 * REAL resolver, for both verbs, at the old URL and at the new one, and
 * requires the two answers to match each other AND the literal in the table.
 * A grep for an alias string would pass on a table that resolved wrong.
 *
 * Rows are [old node, old sub, new node, new sub, expected]. The default page
 * of a new node is reached with sub '' (the sidebar) or 'list' (FOGPage's
 * constructor turns an empty sub into 'list'), so both are rows.
 *
 * MUTATION CONTROL. A parity test that cannot fail proves nothing. The parent
 * re-runs this file in a child with a copy of Authorization.php that has one
 * alias or override made wrong, and requires the child to FAIL and to name the
 * row that broke.
 *
 * DB-free. Boots through FogTestHarness with a fake DB.
 *
 * Usage: php tests/about-split-access-parity.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

$aspMutant = getenv('FOG_PARITY_MUTANT');

FogTestHarness::boot('about-split-access-parity');
// Child mode: load a mutated copy of Authorization after the autoloader is up
// (the class extends FOGBase) but before anything has loaded the real one.
// The class then exists, and every call below runs on it.
if (false !== $aspMutant && '' !== $aspMutant) {
    require $aspMutant;
}
FogTestHarness::fakeDb();

use FOG\Auth\Authorization;

/**
 * The rows: old node, old sub, new node, new sub, expected GET, expected POST.
 *
 * @return array
 */
function aspRows()
{
    $rows = [];
    // The default page of each node, reached as '' and as 'list'.
    // License's default page is a read with no POST handler, and the
    // convention answers settings.view for a POST of the default sub, where
    // the old about&sub=license answered settings.edit. A POST there renders
    // the license text the same user can GET, so the POST half is not
    // compared (null) and the GET half is.
    foreach (['', 'list'] as $new) {
        $rows[] = ['about', 'license', 'license', $new, 'settings.view', null];
        $rows[] = ['about', 'apitokens', 'apitokens', $new, 'apitoken.view', 'apitoken.view'];
        $rows[] = ['about', 'webhooks', 'webhooks', $new, 'webhook.view', 'webhook.view'];
    }
    // The page's own named sub keeps its answer on the new node.
    $rows[] = ['about', 'license', 'license', 'license', 'settings.view', 'settings.edit'];
    // Every action sub. Global overrides ignore the node, so these are the
    // same at either, and are listed so a node-keyed override added later
    // cannot change one unseen.
    foreach ([
        'apitokenlist' => 'apitoken.view',
        'apitokenenable' => 'apitoken.edit',
        'apitokendelete' => 'apitoken.delete',
        'issueapitokenfor' => 'apitoken.create',
    ] as $sub => $perm) {
        $rows[] = ['about', $sub, 'apitokens', $sub, $perm, $perm];
    }
    foreach ([
        'webhooklist' => 'webhook.view',
        'webhookdeliveries' => 'webhook.view',
        'webhookcreate' => 'webhook.create',
        'webhookedit' => 'webhook.edit',
        'webhookrotate' => 'webhook.edit',
        'webhooktest' => 'webhook.edit',
        'webhookredeliver' => 'webhook.edit',
        'webhookdelete' => 'webhook.delete',
    ] as $sub => $perm) {
        $rows[] = ['about', $sub, 'webhooks', $sub, $perm, $perm];
    }

    // ---- The Boot group -------------------------------------------------
    // Kernels & Inits. The default page of the node is a redirect to the
    // kernel sub, so only its GET half is compared against the old kernel
    // page. The two pages themselves keep both verbs.
    foreach (['', 'list'] as $new) {
        $rows[] = ['about', 'kernel', 'kernels', $new, 'settings.view', null];
        $rows[] = ['about', 'secureBoot', 'secureboot', $new, 'settings.view', null];
        $rows[] = ['about', 'bootpins', 'bootpins', $new, 'task.task', 'task.task'];
    }
    foreach (['kernel', 'initrd'] as $sub) {
        $rows[] = ['about', $sub, 'kernels', $sub, 'settings.view', 'settings.edit'];
    }
    // The boot file actions are node-scoped overrides on `settings`, so the
    // alias is what carries them. Both verbs: the anchor refuses a GET, and
    // the POST needs settings.edit either way.
    foreach (['bootfilekeep', 'bootfiledefault', 'bootfiledelete'] as $sub) {
        $rows[] = ['about', $sub, 'kernels', $sub, 'settings.edit', 'settings.edit'];
    }
    // The fetch subs are global and take no node.
    foreach (['kernelfetch', 'initrdfetch'] as $sub) {
        $rows[] = ['about', $sub, 'kernels', $sub, 'settings.edit', 'settings.edit'];
    }
    // The release lists the Kernels & Inits pages call with no node. They
    // resolve the same at the old and the new node because the override is
    // global; what they resolve TO (settings.view, a narrowing) is tested on its own in
    // tests/getkernels-getinitrds-need-settings-view.test.php.
    foreach (['getkernels', 'getinitrds'] as $sub) {
        $rows[] = ['about', $sub, 'kernels', $sub, 'settings.view', 'settings.view'];
    }
    $rows[] = ['about', 'secureBoot', 'secureboot', 'secureBoot', 'settings.view', 'settings.edit'];
    foreach ([
        'bootpins' => 'task.task',
        'bootpinlist' => 'task.task',
        'bootpinrevoke' => 'task.task',
        'bootpinreveal' => 'bootpin.reveal',
    ] as $sub => $perm) {
        $rows[] = ['about', $sub, 'bootpins', $sub, $perm, $perm];
    }
    // Deleted Menu Items is a sub of the ipxe node. The old URL was a global
    // override, and the new one is the same sub on a real node, so both
    // answer the ipxe.* keys.
    foreach ([
        'recentlydeleted' => 'ipxe.view',
        'recentlydeletedlist' => 'ipxe.view',
        'recentlydeletedrestore' => 'ipxe.create',
        'recentlydeletedpurge' => 'ipxe.delete',
    ] as $sub => $perm) {
        $rows[] = ['about', $sub, 'ipxe', $sub, $perm, $perm];
    }
    return $rows;
}

/**
 * Runs every row and returns the failures.
 *
 * @return array label per failed row
 */
function aspFailures()
{
    $failed = [];
    foreach (aspRows() as $r) {
        list($oldNode, $oldSub, $newNode, $newSub, $get, $post) = $r;
        foreach ([false => $get, true => $post] as $isPost => $want) {
            $isPost = (bool)$isPost;
            if (null === $want) {
                continue;
            }
            $old = Authorization::resolvePagePermission($oldNode, $oldSub, $isPost);
            $new = Authorization::resolvePagePermission($newNode, $newSub, $isPost);
            $verb = $isPost ? 'POST' : 'GET';
            if ($old !== $want || $new !== $want || $old !== $new) {
                $failed[] = sprintf(
                    'row %s&sub=%s -> %s&sub=%s %s: old=%s new=%s want=%s',
                    $oldNode,
                    $oldSub,
                    $newNode,
                    $newSub,
                    $verb,
                    var_export($old, true),
                    var_export($new, true),
                    $want
                );
            }
        }
    }
    return $failed;
}

// Child: print each failure by name and exit non-zero, no further output.
if (false !== $aspMutant && '' !== $aspMutant) {
    $bad = aspFailures();
    foreach ($bad as $line) {
        echo 'PARITY-FAIL ' . $line . "\n";
    }
    FogTestHarness::verdict(count($bad) > 0 ? 1 : 0);
}

$t = new FogChecks();

$t->check('the table has at least 16 rows', count(aspRows()) > 15);
$bad = aspFailures();
$t->check(
    'every old URL and its new URL resolve to the same literal permission'
    . ($bad ? ': ' . implode('; ', $bad) : ''),
    count($bad) < 1
);

// ---------------------------------------------------------------------------
// Mutation control: break one alias or override at a time, in a copy.
// ---------------------------------------------------------------------------
$authPath = dirname(__DIR__) . '/packages/web/src/Auth/Authorization.php';
$authSrc = (string)file_get_contents($authPath);
$mutants = [
    // A wrong alias: license would resolve through the ipxe node.
    'license alias' => [
        "'license' => 'settings',",
        "'license' => 'ipxe',",
        'license',
    ],
    // A wrong alias for the token page.
    'apitokens alias' => [
        "'apitokens' => 'apitoken',",
        "'apitokens' => 'user',",
        'apitokens',
    ],
    // A wrong alias for the webhook page.
    'webhooks alias' => [
        "'webhooks' => 'webhook',\n",
        "'webhooks' => 'settings',\n",
        'webhooks',
    ],
    // The Boot group. A wrong alias for each of the three nodes.
    'kernels alias' => [
        "'kernels' => 'settings',",
        "'kernels' => 'ipxe',",
        'kernels',
    ],
    'secureboot alias' => [
        "'secureboot' => 'settings',",
        "'secureboot' => 'ipxe',",
        'secureboot',
    ],
    'bootpins alias' => [
        "'bootpins' => 'bootpin',\n",
        "'bootpins' => 'user',\n",
        'bootpins',
    ],
    // The default page of Boot PINs has no permission of its own on the
    // `bootpin` node, so dropping the '' override leaves it on a permission
    // nobody can hold.
    "bootpin '' override" => [
        "'' => 'task.task',\n",
        '',
        'bootpins',
    ],
    // The boot file actions ride the alias onto SUB_OVERRIDES['settings'].
    // Weakening one of them must show on the kernels row.
    'bootfiledelete override' => [
        "'bootfiledelete' => 'settings.edit'\n",
        "'bootfiledelete' => 'settings.view'\n",
        'kernels',
    ],
];
foreach ($mutants as $name => $m) {
    list($from, $to, $mustName) = $m;
    $count = substr_count($authSrc, $from);
    $t->check("mutant '$name' targets exactly one place in Authorization.php", 1 === $count);
    if (1 !== $count) {
        continue;
    }
    $tmp = tempnam(sys_get_temp_dir(), 'asp-mutant-');
    file_put_contents($tmp, str_replace($from, $to, $authSrc));
    $out = [];
    $rc = 0;
    exec(
        'FOG_PARITY_MUTANT=' . escapeshellarg($tmp) . ' '
        . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' 2>&1',
        $out,
        $rc
    );
    @unlink($tmp);
    $text = implode("\n", $out);
    $t->check(
        "mutant '$name' makes the parity run FAIL",
        0 !== $rc
    );
    $t->check(
        "and the failure names a $mustName row",
        false !== strpos($text, 'PARITY-FAIL')
        && (bool)preg_match('/PARITY-FAIL row .*-> ' . $mustName . '&sub=/', $text)
    );
}

$t->finish();
