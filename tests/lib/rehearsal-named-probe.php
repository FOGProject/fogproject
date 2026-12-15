<?php
/**
 * A named step for the upgrade rehearsal to run (#2894).
 *
 * tests/upgrade-rehearsal-ci.test.sh copies packages/web, writes this file
 * over the copy's commons/schema-named.php, and rehearses the upgrade. The
 * shipped tree carries no named step yet, so without it the rehearsal would
 * never run the named half of RehearsalRunner::run() and the boot workaround
 * in bin/upgrade-rehearsal.php.
 *
 * The step guards itself, as every named step must: CREATE TABLE IF NOT EXISTS.
 *
 * Included, never run: run-all.sh globs tests/*.test.php at the top level
 * only, so a helper in tests/lib/ is invisible to it.
 */
return [
    'steps' => [
        [
            'id' => 'gh0-rehearsal-probe',
            'run' => function (): array {
                return [
                    'CREATE TABLE IF NOT EXISTS `rehearsalNamedProbe` (`id` int NOT NULL)',
                    'INSERT INTO `rehearsalNamedProbe` (`id`) VALUES (1)',
                ];
            },
        ],
    ],
];
