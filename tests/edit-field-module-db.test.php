<?php
/**
 * Every tag on a module edit input names the column the input writes (#2748).
 *
 * The ratchet (edit-field-ratchet.test.php) proves each edit input carries a
 * declaration. It cannot prove a declaration is TRUE. This test proves it
 * against a real server, through the real page, one ELEMENT at a time, with
 * the default box checked and unchecked:
 *
 * - the General form as rendered writes nothing;
 * - each declared element, changed alone, writes exactly its column
 *   (shortname writes short_name, a key that differs from the input name);
 * - a stale baseline is refused with a 409 that writes nothing.
 *
 * Module has no opt-out. The page reads no write before save().
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it,
 * as every database test does. It makes its own scratch database,
 * fog_editfield_module_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/edit-field-module-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP edit field module DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('module');
$t = new FogChecks();

/**
 * The real module page, stubbed as EfdPageStub says.
 */
class EfmPage extends \FOG\Pages\ModuleManagement
{
    use EfdPageStub;
}

$cfg = [
    'label' => 'module',
    'class' => EfmPage::class,
    'node' => 'module',
    'tab' => 'module-general',
    'model' => 'Module',
    'optClass' => 'Module',
    'table' => 'modules',
    'idCol' => 'id',
    'names' => ['module', 'description', 'shortname', 'isDefault'],
    'conflictKey' => 'description',
    'conflictInput' => 'description',
    // true: the default module; false: not the default.
    'seed' => function (\PDO $pdo, $checked) {
        $pdo->exec('DELETE FROM `modules`');
        $q = $pdo->prepare(
            'INSERT INTO `modules` (`id`, `name`, `short_name`, `description`, `default`)'
            . " VALUES (1, 'efmodule', 'efmod', 'original description', ?)"
        );
        $q->execute([$checked ? 1 : 0]);
    }
];

efdGeneralChecks($t, $pdo, $cfg);

// A stale baseline: another admin changes the description, this user changes
// it too. The save is refused and nothing is written. The module form holds
// no secret.
efdConflictChecks($t, $cfg, efdStaleConflict($pdo, $cfg));

$t->finish();
