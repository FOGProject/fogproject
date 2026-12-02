<?php
/**
 * The imaging speed keeps its unit (#2286).
 *
 * FOS posts partclone's rate as the first field of its status line. FOG's
 * partclone patch writes it with "%6.2f%s": the number, padded to six, then
 * the unit partclone picked (KB, MB or GB; KiB, MiB or GiB with -B). Since
 * 2026-05 service/progress.php cast that field to a float, which dropped
 * the unit, so every page showed "13.11/min".
 *
 * - Task::normalizeRate() keeps the number and the unit, and drops anything
 *   else, because the value is shown in HTML.
 * - Task::rateBytes() and Task::formatRate() let the multicast session
 *   average rates that are in different units.
 *
 * Usage: php tests/task-rate-unit.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('task-rate-unit');
FogTestHarness::fakeDb();

use FOG\Items\Task;

$t = new FogChecks();

// The field exactly as partclone writes it: sprintf("%6.2f%s", ...).
$t->check(
    'a padded partclone rate keeps its unit',
    '13.11 GB' === Task::normalizeRate(sprintf('%6.2f%s', 13.11, 'GB'))
);
$t->check(
    'a rate under 100 is padded with a space and still parsed',
    '9.50 MB' === Task::normalizeRate(sprintf('%6.2f%s', 9.5, 'MB'))
);
$t->check(
    'a binary unit is kept',
    '12.21 GiB' === Task::normalizeRate('12.21GiB')
);
$t->check('the byte unit is kept', '512.00 byte' === Task::normalizeRate('512.00byte'));
$t->check('a bare number stays a bare number', '13.11' === Task::normalizeRate('13.11'));
$t->check(
    'markup is dropped',
    '' === Task::normalizeRate('13.11<script>alert(1)</script>')
);
$t->check('an unknown unit is dropped', '' === Task::normalizeRate('13.11TB'));
$t->check('an empty field is empty', '' === Task::normalizeRate(''));
$t->check(
    'a digit run too long for the column is dropped',
    '' === Task::normalizeRate(str_repeat('9', 300) . 'GB')
);

$t->check('GB is powers of 1000', 13.11e9 === Task::rateBytes('13.11 GB'));
$t->check('GiB is powers of 1024', 2.0 * 1073741824 === Task::rateBytes('2.00 GiB'));
$t->check('a bare number has no known size', null === Task::rateBytes('13.11'));
$t->check('an empty rate has no size', null === Task::rateBytes(''));

$t->check('formatRate picks GB', '1.50 GB' === Task::formatRate(1.5e9));
$t->check('formatRate picks MB', '750.00 MB' === Task::formatRate(7.5e8));
$t->check('formatRate picks KB', '2.00 KB' === Task::formatRate(2000.0));
$t->check('formatRate falls back to byte', '10.00 byte' === Task::formatRate(10.0));

// 500 MB and 1.5 GB average to 1 GB: the units are reconciled first.
$t->check(
    'mixed units average in bytes',
    '1.00 GB' === Task::formatRate(
        (Task::rateBytes('500.00 MB') + Task::rateBytes('1.50 GB')) / 2
    )
);

// The writer is driven for real in tests/boot-token-lookup.test.php, which
// runs the body of service/progress.php and reads back taskBPM.

$t->finish();
