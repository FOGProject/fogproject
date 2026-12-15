<?php
/**
 * Named schema steps.
 *
 * PHP version 7.4+
 *
 * @category Schema
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

/*
 * Every schema step after the positional cutoff (FOG_SCHEMA, 570) lives here.
 * Nothing is added to commons/schema.php after step 570, on any branch.
 *
 * WHY. A positional step has only its place in the array for an identity, and
 * schemaVersion.vValue counts them. Two branches that both append a step give
 * the same place to different steps: a database that ran one skips the other
 * after the merge, with no error (#2894). A named step has an ID. The table
 * schemaNamedSteps records the IDs a database has run, and the updater runs
 * every ID in this file that the table does not hold.
 *
 * HOW TO ADD A STEP. Append one element to `steps`, at the end of the list.
 *
 *   [
 *       'id' => 'gh2651-hardware-model',
 *       'requires' => ['gh2892-site-column'],
 *       'run' => function (): array {
 *           return ["ALTER TABLE ..."];
 *       },
 *   ],
 *
 *   - id: lowercase letters, digits and single hyphens. It starts with a
 *     letter and has 64 characters or fewer. Use gh<issue>-<slug>.
 *   - requires: optional. The IDs this step needs. Each one must appear
 *     EARLIER in this list, and the step runs after it. Steps from two
 *     branches must not require each other unless the required step has
 *     already merged.
 *   - run: a Closure that returns a list of statements, like one positional
 *     step. A statement is a SQL string or a callable. A callable returns
 *     true, or an error string. The Closure is called when the step runs, so
 *     it can read the database first.
 *
 * A step must guard itself: it must succeed whether or not a step from
 * another branch has run, and a second run must change nothing. Write
 * CREATE TABLE IF NOT EXISTS, INSERT IGNORE, and a check of
 * information_schema before an ALTER. A guard reads before it writes: it
 * never relies on an error such as a duplicate column to mean "already done".
 * tests/schema-named-self-guard-db.test.php enforces this.
 *
 * The list is in run order. Add a step at the end. Never reorder, rename or
 * remove one: a database records the ID.
 */
return [
    'steps' => [
    ],
];
