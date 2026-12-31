<?php
/**
 * The named schema step gh4077-module-description-text takes "on this specific
 * host" out of the stock module descriptions, and out of no other (#4077).
 *
 * THE RISK. A pattern that does not match the text the schema seeds changes
 * nothing, and the updater still records the step as done. A pattern that is
 * too wide rewrites the text of an administrator or of a plugin.
 *
 * WHAT THIS RUNS, on a scratch database that holds the schema at the
 * positional cutoff, so the nine stock rows are the ones a server has: the
 * step twice on the stock rows and a plugin row, then twice with one stock row
 * edited. `short_name` is unique, so the edited row takes the place of a stock
 * one.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/client-settings-texts-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP client settings texts DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/capone-retire-db.php';

/**
 * The step under test. The rig builds the database before it.
 */
class ModuleTextRig extends CaponeRetireRig
{
    const STEP = 'gh4077-module-description-text';
}

$rig = new ModuleTextRig('client-settings-texts-db', 'fog_named_' . getmypid());
$pdo = $rig->pdo;
$t = $rig->t;

const HOST_TEXT = ' on this specific host';

$read = static function () use ($pdo): array {
    return $pdo->query('SELECT `short_name`, `description` FROM `modules` ORDER BY `short_name`')
        ->fetchAll(\PDO::FETCH_KEY_PAIR);
};
$write = static function (string $name, string $text) use ($pdo): void {
    $pdo->prepare(
        'INSERT INTO `modules` (`name`, `short_name`, `description`) VALUES (?, ?, ?)'
        . ' ON DUPLICATE KEY UPDATE `description` = VALUES(`description`)'
    )->execute([$name, $name, $text]);
};
// Each run must leave exactly $want.
$twice = static function (string $case, array $want) use ($rig, $t, $read): void {
    foreach (['first', 'second'] as $run) {
        $err = $rig->runStep();
        $got = $read();
        $t->check(
            "$case, $run run: " . json_encode([$err, array_diff_assoc($got, $want)]),
            null === $err && $want === $got
        );
    }
};

$stock = $read();
$names = [
    'autologout', 'hostnamechanger', 'hostregister', 'powermanagement',
    'printermanager', 'snapinclient', 'software', 'taskreboot', 'usertracker',
];
$t->check('the schema seeds the nine modules: ' . json_encode(array_keys($stock)), $names === array_keys($stock));
$t->check('and each stock text names one host', 9 === count(preg_grep('/' . HOST_TEXT . '\./', $stock)));

// A plugin module with a text of the stock shape: only its name protects it.
$plugin = 'This setting will enable or disable the zebra module on this specific host. '
    . 'If the module is globally disabled, this setting is ignored.';
$write('zzplugin', $plugin);
$want = str_replace(HOST_TEXT, '', $stock);
$t->check(
    'the example of the issue: ' . $want['snapinclient'],
    'This setting will enable or disable the snapin service module. '
    . 'If the module is globally disabled, this setting is ignored.' === $want['snapinclient']
);
$twice('nine stock rows and a plugin row', $want + ['zzplugin' => $plugin]);

// An edited text that still holds the phrase: only the pattern protects it.
$edited = $stock['snapinclient'] . ' Ask the lab team first.';
foreach ($stock as $name => $text) {
    $write($name, $text);
}
$write('snapinclient', $edited);
$twice(
    'eight stock rows, an edited row and a plugin row',
    array_replace($want, ['snapinclient' => $edited, 'zzplugin' => $plugin])
);

$t->finish();
