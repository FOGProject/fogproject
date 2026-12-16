<?php
/**
 * The schema half of boot files from a site node (#2892 phase 2, slice S0).
 *
 * A scope can serve the FOS kernel and init from a site node. That needs:
 *   networkScopes.nsBootFiles  the switch (0 by default)
 *   bootFileNodes              what the master proved about a file on a node
 *
 * This test needs no database. It pins what must exist, in the files that
 * carry it: the named step, the model field, the constraint and the
 * manifest. tests/site-boot-files-schema-db.test.php runs the step.
 *
 * Usage: php tests/site-boot-files-schema.test.php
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

require __DIR__ . '/lib/fog-test-harness.php';

$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

// The named step, after the phase 1 step.
$named = file_get_contents($web . '/commons/schema-named.php');
$t->check(
    'the named step gh2892-site-boot-files is in schema-named.php',
    1 === preg_match("/^\s*'id' => 'gh2892-site-boot-files',\s*$/m", $named)
);
$t->check(
    'the step comes after gh2892-multicast-site-node',
    (int)strpos($named, "'gh2892-multicast-site-node'") > 0
    && strpos($named, "'gh2892-multicast-site-node'") < strpos($named, "'gh2892-site-boot-files'")
);
foreach (['nsBootFiles', 'bootFileNodes', 'fk_bootFileNodes_bfnNodeID', 'bfnNodeName'] as $what) {
    $t->check("the step names $what", false !== strpos($named, $what));
}
$t->check(
    'the step reads information_schema before the foreign key ALTER',
    1 === preg_match('/information_schema.*?fk_bootFileNodes_bfnNodeID.*?ADD CONSTRAINT/s', $named)
);

// The model field.
$model = file_get_contents($web . '/src/Items/NetworkScope.php');
$t->check(
    'NetworkScope maps bootFiles to nsBootFiles',
    1 === preg_match("/'bootFiles' => 'nsBootFiles'/", $model)
);

// The constraint: a deleted node takes its rows.
$constraints = file_get_contents($web . '/commons/schema-constraints.php');
$t->check(
    'bfnNodeID references nfsGroupMembers.ngmID, junction, ON DELETE CASCADE',
    1 === preg_match(
        "/'child' => 'bootFileNodes', 'column' => 'bfnNodeID', 'parent' => 'nfsGroupMembers', 'pcolumn' => 'ngmID', 'class' => 'junction', 'action' => 'CASCADE', 'enabled' => true, 'group' => 15/",
        $constraints
    )
);

// The manifest a fresh install builds from.
$manifest = require $web . '/commons/schema-expected.php';
$ns = $manifest['tables']['networkScopes'];
$t->check(
    'the manifest has nsBootFiles, tinyint(1) NOT NULL DEFAULT 0',
    'tinyint(1) NOT NULL DEFAULT 0' === ($ns['columns']['nsBootFiles'] ?? null)
    && false !== strpos($ns['create'], '`nsBootFiles` tinyint(1) NOT NULL DEFAULT 0')
);
$bf = $manifest['tables']['bootFileNodes'] ?? null;
$t->check('the manifest has bootFileNodes', is_array($bf));
$want = [
    'bfnID' => 'int(10) unsigned NOT NULL',
    'bfnNodeID' => 'int(11) NOT NULL',
    'bfnName' => "varchar(191) NOT NULL DEFAULT ''",
    'bfnSHA256' => "char(64) NOT NULL DEFAULT ''",
    'bfnHttp' => 'tinyint(1) NOT NULL DEFAULT 0',
    'bfnHttps' => 'tinyint(1) NOT NULL DEFAULT 0',
    'bfnETagHttp' => "varchar(128) NOT NULL DEFAULT ''",
    'bfnETagHttps' => "varchar(128) NOT NULL DEFAULT ''",
    'bfnTlsPin' => "varchar(128) NOT NULL DEFAULT ''",
    'bfnCheckedAt' => 'datetime DEFAULT NULL',
];
$t->check(
    'the manifest has the ten bootFileNodes columns, bfnTlsPin included',
    is_array($bf) && $want === $bf['columns']
);
$t->check(
    'the manifest has the unique key on (bfnNodeID, bfnName)',
    is_array($bf) && false !== strpos($bf['create'], 'UNIQUE KEY `bfnNodeName` (`bfnNodeID`,`bfnName`)')
);

$t->finish();
