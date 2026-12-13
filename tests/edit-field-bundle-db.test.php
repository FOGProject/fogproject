<?php
/**
 * Every tag on a bundle edit input names the column the input writes (#2748).
 *
 * The ratchet (edit-field-ratchet.test.php) proves each edit input carries a
 * declaration. It cannot prove a declaration is TRUE. This test proves it
 * against a real server, through the real page, one ELEMENT at a time:
 *
 * - the General form as rendered writes nothing;
 * - each declared element, changed alone, writes exactly its column;
 * - a stale baseline is refused with a 409 that writes nothing.
 *
 * Bundle has no opt-out. The page reads no write before save().
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it,
 * as every database test does. It makes its own scratch database,
 * fog_editfield_bundle_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/edit-field-bundle-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP edit field bundle DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('bundle');
$t = new FogChecks();

/**
 * The real bundle page, stubbed as EfdPageStub says.
 */
class EfbPage extends \FOG\Pages\BundleManagement
{
    use EfdPageStub;
}

$cfg = [
    'label' => 'bundle',
    'class' => EfbPage::class,
    'node' => 'bundle',
    'tab' => 'bundle-general',
    'model' => 'Bundle',
    'optClass' => 'Bundle',
    'table' => 'bundles',
    'idCol' => 'bID',
    'names' => ['bundle', 'description'],
    'states' => [true],
    'conflictKey' => 'description',
    'conflictInput' => 'description',
    'seed' => function (\PDO $pdo) {
        $pdo->exec('DELETE FROM `bundles`');
        $pdo->exec(
            "INSERT INTO `bundles` (`bID`, `bName`, `bDescription`) VALUES (1, 'efbundle', 'original description')"
        );
    }
];

efdGeneralChecks($t, $pdo, $cfg);

// A stale baseline: another admin changes the description, this user changes
// it too. The save is refused and nothing is written. The bundle form holds
// no secret.
efdConflictChecks($t, $cfg, efdStaleConflict($pdo, $cfg));

$t->finish();
