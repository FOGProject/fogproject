<?php
/**
 * The syntax and exit check for a FOS shell script.
 *
 * PHP version 7.4+
 *
 * @category ShellScriptCheck
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

/**
 * The syntax and exit check for a FOS shell script (#2322).
 *
 * FOS sources a post-download or post-init script. A syntax error there
 * stops the deploy on the client, with no message the administrator can read.
 * This class runs `bash -n` on the text when the script is saved and shows
 * the error with its line number. It never runs the script: -n only parses.
 *
 * An `exit` is a warning, not an error. FOS sources the script, so exit ends
 * FOS's own shell before FOG marks the task complete. `return` is the way out
 * of a sourced script. An exit in a subshell ends only that subshell, so it
 * gives no warning (#4602).
 *
 * The result has the shape IpxeScriptCheck::check() returns. Every method
 * reads the text it is given and nothing else, so a test loads the class by
 * itself.
 *
 * @category ShellScriptCheck
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class ShellScriptCheck
{
    /**
     * The most bash output kept, in bytes.
     *
     * @var int
     */
    public const MAX_OUTPUT = 65536;
    /**
     * Seconds bash gets to parse the script.
     *
     * @var int
     */
    public const TIMEOUT = 5;
    /**
     * Checks a script.
     *
     * @param string $script The script text.
     *
     * @return array ['errors' => [...], 'warnings' => [...]]. Each entry is
     *               ['line' => int, 'message' => string]; a warning also has
     *               'kind', 'exit' or 'syntax'.
     */
    public static function check(string $script): array
    {
        $script = StorageScripts::normalize($script);
        $errors = [];
        $warnings = [];
        $run = self::_bashSyntax($script);
        if (null === $run) {
            $warnings[] = [
                'line' => 1,
                'kind' => 'syntax',
                'message' => _('bash was not found on this server, so the syntax was not checked.')
            ];
        } elseif ($run['timedOut']) {
            $warnings[] = [
                'line' => 1,
                'kind' => 'syntax',
                'message' => _('The syntax check did not finish.')
            ];
        } else {
            $errors = $run['errors'];
        }
        $lines = explode("\n", $script);
        $subshellEnd = -1;
        foreach ($lines as $i => $text) {
            if ($i > $subshellEnd) {
                $subshellEnd = self::_subshellEnd($lines, $i);
            }
            if ($i > $subshellEnd
                && 1 === preg_match('/^\s*exit(\s|;|$)/', $text)
            ) {
                $warnings[] = [
                    'line' => $i + 1,
                    'kind' => 'exit',
                    'message' => _('FOS sources this script, so exit stops the task before FOG marks it complete. Use return.')
                ];
            }
        }
        return ['errors' => $errors, 'warnings' => $warnings];
    }
    /**
     * The last line of the subshell that a line opens.
     *
     * This reads the layout, it does not parse shell. It knows a line that
     * holds only `(` or `name=$(`, with a deeper body and its `)` at the same
     * indentation. Any other form keeps the warning: a warning too many is
     * safe, a missing one is not.
     *
     * @param string[] $lines The lines of the script.
     * @param int      $start The index of the line to look at.
     *
     * @return int The index of the closing line; -1 when the line opens none.
     */
    private static function _subshellEnd(array $lines, int $start): int
    {
        $open = '/^(\s*)(?:\w+="?\$)?\(\s*(?:#.*)?$/';
        if (1 !== preg_match($open, $lines[$start], $m)) {
            return -1;
        }
        for ($i = $start + 1, $n = count($lines); $i < $n; $i++) {
            if (0 === strpos($lines[$i], $m[1] . ')')) {
                return $i;
            }
            // The body is deeper than its parenthesis. Without this, a `)` in
            // another place is missed, and a later one hides a true exit.
            if ('' !== trim($lines[$i]) && strspn($lines[$i], " \t") <= strlen($m[1])) {
                return -1;
            }
        }
        return -1;
    }
    /**
     * Runs `bash -n` on the text.
     *
     * The command is an argv array, so no shell reads the temporary file
     * name. The process has no stdin, a fixed PATH, and a deadline, the same
     * as NetworkServiceRunner::runScript().
     *
     * @param string $script The normalized script.
     *
     * @return array|null null when bash cannot start; else errors and
     *                    timedOut.
     */
    private static function _bashSyntax(string $script): ?array
    {
        if (!is_executable('/bin/bash')) {
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'fog-shcheck-');
        if (false === $tmp) {
            return null;
        }
        try {
            chmod($tmp, 0600);
            file_put_contents($tmp, $script);
            $proc = @proc_open(
                ['/bin/bash', '-n', $tmp],
                [
                    0 => ['file', '/dev/null', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ],
                $pipes,
                '/',
                ['PATH' => '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG' => 'C']
            );
            if (!is_resource($proc)) {
                return null;
            }
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $out = '';
            $timedOut = false;
            $deadline = microtime(true) + self::TIMEOUT;
            $read = function () use (&$out, $pipes) {
                foreach ([$pipes[1], $pipes[2]] as $pipe) {
                    while (!feof($pipe)) {
                        $chunk = fread($pipe, 8192);
                        if (false === $chunk || '' === $chunk) {
                            break;
                        }
                        $out .= $chunk;
                        if (strlen($out) > self::MAX_OUTPUT) {
                            $out = substr($out, 0, self::MAX_OUTPUT);
                        }
                    }
                }
            };
            while (true) {
                $read();
                $status = proc_get_status($proc);
                if (!$status['running']) {
                    break;
                }
                if (microtime(true) >= $deadline) {
                    $timedOut = true;
                    proc_terminate($proc, 9);
                    break;
                }
                usleep(10000);
            }
            $read();
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
        } finally {
            @unlink($tmp);
        }
        return [
            'timedOut' => $timedOut,
            'errors' => $timedOut ? [] : self::_parse($out, $tmp)
        ];
    }
    /**
     * Turns bash's messages into errors with line numbers.
     *
     * Each message reads `<file>: line N: <text>`. A line that does not
     * match becomes one error on line 1, so no message is lost.
     *
     * @param string $out The bash output.
     * @param string $tmp The temporary file name to strip.
     *
     * @return array
     */
    private static function _parse(string $out, string $tmp): array
    {
        $errors = [];
        $other = [];
        $prefix = preg_quote($tmp, '/');
        foreach (preg_split('/\r?\n/', trim($out)) as $text) {
            if ('' === $text) {
                continue;
            }
            if (1 === preg_match(
                '/^' . $prefix . ': line (\d+): (.*)$/',
                $text,
                $m
            )) {
                // bash follows some messages with the source line in
                // backticks. It repeats the line number and adds no news.
                if ('`' !== substr($m[2], 0, 1)) {
                    $errors[] = ['line' => (int)$m[1], 'message' => $m[2]];
                }
                continue;
            }
            $other[] = trim(str_replace($tmp . ': ', '', $text));
        }
        if ($other) {
            $errors[] = ['line' => 1, 'message' => implode(' ', $other)];
        }
        return $errors;
    }
}
