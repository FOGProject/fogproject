<?php
/**
 * Every tag on a storage group edit input names the column the input writes
 * (#2748).
 *
 * The ratchet (edit-field-ratchet.test.php) proves each edit input carries a
 * declaration. It cannot prove a declaration is TRUE. This test proves it
 * against a real server, through the real page, one ELEMENT at a time:
 *
 * - the General form as rendered writes nothing;
 * - each declared element, changed alone, writes exactly its column
 *   (trustedcidrs writes ngTrustedCIDRs, the list of networks a node may
 *   report from; declaring it changes no behavior);
 * - a stale baseline is refused with a 409 that writes nothing, also when
 *   the post changes trustedcidrs.
 *
 * Storage group has no opt-out. The page reads no write before save().
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it,
 * as every database test does. It makes its own scratch database,
 * fog_editfield_storagegroup_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/edit-field-storagegroup-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP edit field storagegroup DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('storagegroup');
$t = new FogChecks();

/**
 * The real storage group page, stubbed as EfdPageStub says.
 */
class EfgPage extends \FOG\Pages\StorageGroupManagement
{
    use EfdPageStub;
}

$cfg = [
    'label' => 'storagegroup',
    'class' => EfgPage::class,
    'node' => 'storagegroup',
    'tab' => 'storagegroup-general',
    'model' => 'StorageGroup',
    'optClass' => 'StorageGroup',
    'table' => 'nfsGroups',
    'idCol' => 'ngID',
    'names' => ['storagegroup', 'description', 'trustedcidrs'],
    'states' => [true],
    // A valid network list. The page does no validation of its own.
    'known' => ['trustedcidrs' => '10.0.0.0/8'],
    'conflictKey' => 'description',
    'conflictInput' => 'description',
    'seed' => function (\PDO $pdo) {
        $pdo->exec('DELETE FROM `nfsGroups`');
        $pdo->exec(
            "INSERT INTO `nfsGroups` (`ngID`, `ngName`, `ngDesc`, `ngTrustedCIDRs`)"
            . " VALUES (1, 'efgroup', 'original description', '192.168.0.0/16')"
        );
    }
];

efdGeneralChecks($t, $pdo, $cfg);

// A stale baseline: another admin changes the description, this user changes
// it too. The save is refused and nothing is written. The storage group form
// holds no secret.
efdConflictChecks($t, $cfg, efdStaleConflict($pdo, $cfg));

// The same with a trusted network change in the post: the refusal still
// writes nothing, so the trust list is not moved by a refused save.
// The row check of efdConflictChecks covers the trust list column too.
efdConflictChecks(
    $t,
    ['label' => 'storagegroup (trustedcidrs changed)'] + $cfg,
    efdStaleConflict($pdo, $cfg, ['trustedcidrs' => '10.0.0.0/8'])
);

$t->finish();
