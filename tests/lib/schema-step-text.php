<?php
/**
 * Reads one step of commons/schema.php as text, with no database (#2489).
 *
 * Included, never run: run-all.sh globs tests/*.test.php at the top level
 * only. A test that pins what a step seeds reads the source text, so it
 * never skips for want of a database.
 */

/**
 * The text of one schema step, from its `// N` label to the next label or
 * the end of the file, with the PHP string glue folded out.
 *
 * The statements are PHP string concatenations wrapped across lines, so the
 * `" . "` glue is removed first. A value that spans a wrap then reads as
 * one literal.
 *
 * @param string $schema the source of commons/schema.php
 * @param int    $n      the step label
 *
 * @return string the folded step text, or '' when the label is absent
 */
function fogSchemaStepText(string $schema, int $n): string
{
    $start = strpos($schema, "// $n\n");
    if (false === $start) {
        return '';
    }
    $rest = substr($schema, $start + strlen("// $n\n"));
    $end = preg_match('/^\/\/ ' . ($n + 1) . '$/m', $rest, $m, PREG_OFFSET_CAPTURE)
        ? $m[0][1]
        : strlen($rest);
    return (string)preg_replace('/"\s*\.\s*"/', '', substr($rest, 0, $end));
}
