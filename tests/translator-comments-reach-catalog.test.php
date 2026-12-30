<?php
/**
 * Every `translators:` comment in the core source reaches messages.pot (#2681).
 *
 * xgettext carries a translator comment into the catalog only when it is
 * asked to (--add-comments=translators:) AND the comment sits where it reads
 * it. GNU xgettext 0.26 drops a comment that sits BEFORE the keyword when the
 * keyword's `(` ends its line:
 *
 *     /* translators: %d is a number of hosts * /
 *     ngettext(
 *         '%d host ...'
 *
 * It keeps the comment when the comment is INSIDE the parentheses, right
 * before the first string. That shape also survives php-cs-fixer @PSR2.
 *
 * Five checks:
 *   (a) update-language.sh passes the flag and sorts its file list.
 *   (b) source shape, needs no gettext: no translators comment is followed by
 *       a bare `keyword(` line.
 *   (c) when xgettext is installed, run it with the script's flags and assert
 *       each comment's first line is in a `#. translators:` line of the output.
 *   (d) update-language.sh keeps the header (no --omit-header) and deletes
 *       the POT-Creation-Date line. Without a header xgettext writes pure
 *       ASCII and drops every non-ASCII character from a msgid.
 *   (e) the committed messages.pot holds two non-ASCII msgids byte-exact and
 *       no POT-Creation-Date line.
 *
 * Needs no database and no other test. Temp file via tempnam().
 */

$root = dirname(__DIR__);

/**
 * Print a failure and count it.
 */
function fail(string $msg): void
{
    failCount(1);
    echo "FAIL: $msg\n";
}

/**
 * The number of failures so far. Pass an amount to add to it.
 */
function failCount(int $add = 0): int
{
    static $count = 0;
    $count += $add;
    return $count;
}

// (a) the script's contract.
$script = file_get_contents($root . '/.githooks/lib/update-language.sh');
if ($script === false) {
    fail('cannot read .githooks/lib/update-language.sh');
    $script = '';
}
// Drop comment lines: the script's own prose names the flag, which would
// satisfy a plain substring check with the flag itself gone.
$code = preg_replace('/^\s*#.*$/m', '', $script);
if (strpos($code, '--add-comments=translators:') === false) {
    fail('update-language.sh does not pass --add-comments=translators:');
}
if (!preg_match('/find\b[^\n]*\|\s*LC_ALL=C sort/', $code)) {
    fail('update-language.sh does not sort the find list with LC_ALL=C sort');
}

// (d) the header stays, the creation date goes.
if (strpos($code, '--omit-header') !== false) {
    fail('update-language.sh passes --omit-header; xgettext then writes pure '
        . 'ASCII and drops every non-ASCII character from a msgid');
}
if (!preg_match('~sed\b[^\n]*POT-Creation-Date[^\n]*\bd\b~', $code)) {
    fail('update-language.sh does not delete the POT-Creation-Date line');
}

// (e) the committed catalog.
$potText = file_get_contents(
    $root . '/packages/web/management/languages/messages.pot'
);
if ($potText === false) {
    fail('cannot read messages.pot');
    $potText = '';
}
foreach (['Temp (°C)', 'Network → Settings'] as $msgid) {
    if (strpos($potText, "\nmsgid \"$msgid\"\n") === false) {
        fail('messages.pot lacks the byte-exact msgid "' . $msgid . '"');
    }
}
if (strpos($potText, "\n\"POT-Creation-Date:") !== false) {
    fail('messages.pot holds a POT-Creation-Date line');
}

// Collect the core PHP files.
$files = [];
$iterator = new \RecursiveIteratorIterator(
    new \RecursiveDirectoryIterator(
        $root . '/packages/web',
        \FilesystemIterator::SKIP_DOTS
    )
);
foreach ($iterator as $fileInfo) {
    $path = $fileInfo->getPathname();
    if (substr($path, -4) !== '.php') {
        continue;
    }
    if (strpos($path, '/vendor/') !== false) {
        continue;
    }
    if (strpos($path, '/packages/web/lib/plugins/') !== false) {
        continue;
    }
    $files[] = $path;
}
sort($files);

// (b) source shape, and the list of comments for (c).
$keywordPattern = '(?:_|gettext|ngettext|dgettext|dngettext|dcgettext|dcngettext'
    . '|npgettext|pgettext)';
$comments = [];
$withComment = [];
foreach ($files as $path) {
    $lines = file($path, FILE_IGNORE_NEW_LINES);
    $lineCount = count($lines);
    for ($start = 0; $start < $lineCount; $start++) {
        if (!preg_match('~(?://|/\*)\s*translators:\s*(.*)$~', $lines[$start], $match)) {
            continue;
        }
        $first = trim(preg_replace('~\s*\*/\s*$~', '', $match[1]));
        $rel = substr($path, strlen($root) + 1);
        $withComment[$path] = true;
        // Find the end of the comment.
        $end = $start;
        if (strpos($lines[$start], '/*') !== false) {
            while ($end < $lineCount && strpos($lines[$end], '*/') === false) {
                $end++;
            }
        } else {
            // A `//` comment may continue on following `//` lines.
            while ($end + 1 < $lineCount && preg_match('~^\s*//~', $lines[$end + 1])) {
                $end++;
            }
        }
        // Next non-blank line.
        $next = $end + 1;
        while ($next < $lineCount && trim($lines[$next]) === '') {
            $next++;
        }
        // xgettext merges the same text and comment of two files into one entry,
        // so the pair counts once.
        $comments[$first . "\n" . trim($lines[$next] ?? '')] = [$path, $first, $rel . ':' . ($start + 1)];
        if ($next < $lineCount && preg_match('~^\s*' . $keywordPattern . '\(\s*$~', $lines[$next])) {
            fail(
                $rel . ':' . ($start + 1) . ' translators comment sits above a '
                . 'bare keyword( line; xgettext drops it. Move it inside '
                . 'the parentheses, before the first string.'
            );
        }
    }
}
if (count($comments) === 0) {
    fail('found no translators comments at all; the scan is broken');
}

// (c) the real extractor.
$xgettext = trim((string) shell_exec('command -v xgettext 2>/dev/null'));
if ($xgettext === '') {
    echo "SKIP (c): xgettext is not installed\n";
} else {
    $out = tempnam(sys_get_temp_dir(), 'fogpot');
    $args = implode(' ', array_map('escapeshellarg', array_keys($withComment)));
    // Take the flags from the script itself, so dropping one there fails here.
    $flags = '';
    if (preg_match('/\bxgettext\b(.*?)\$\(find/s', $code, $flagBlock)) {
        preg_match_all('/--[a-z-]+(?:=\S+)?/', $flagBlock[1], $flagMatches);
        foreach ($flagMatches[0] as $flag) {
            if (strpos($flag, '--output=') !== 0) {
                $flags .= ' ' . $flag;
            }
        }
    }
    $cmd = 'LC_ALL=C xgettext --output=' . escapeshellarg($out) . $flags
        . ' ' . $args . ' 2>&1';
    exec($cmd, $output, $rc);
    if ($rc !== 0) {
        fail('xgettext exited ' . $rc . ': ' . implode("\n", array_slice($output, 0, 5)));
    }
    $pot = (string) file_get_contents($out);
    unlink($out);
    $got = [];
    foreach (explode("\n", $pot) as $potLine) {
        if (strpos($potLine, '#. translators:') === 0) {
            $got[] = trim(substr($potLine, strlen('#. translators:')));
        }
    }
    // Count, do not just look up: two sites can carry the same first line
    // ("%d is a number of hosts"), and one surviving must not vouch for both.
    $have = array_count_values($got);
    foreach ($comments as [$path, $first, $where]) {
        if ($first === '') {
            continue;
        }
        if (($have[$first] ?? 0) < 1) {
            fail($where . ' comment did not reach the catalog: ' . $first);
            continue;
        }
        $have[$first]--;
    }
}

$failures = failCount();
if ($failures > 0) {
    echo "$failures failure(s)\n";
    exit(1);
}
echo 'ok: ' . count($comments) . " translators comments checked\n";
exit(0);
