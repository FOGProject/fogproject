<?php
/**
 * Guards that a link into FOG Settings opens what it names.
 *
 * A notice that names a setting ("FOG Settings > FOG_HOSTKEY_ALLOWED_SOURCES")
 * and links to the bare settings page leaves the admin to find the setting
 * among hundreds. The page already filters to a term (&search=, read by
 * fog.about.settings.js) and opens one category (&cat=). Every link to the
 * page in core source must use one of them.
 *
 * Usage: php tests/settings-links-name-a-setting.test.php [path/to/repo]
 * Exit status 0 = pass, 1 = fail.
 */

$root = $argv[1] ?? dirname(__DIR__);
$web = $root . '/packages/web';
$failures = [];
$scanned = 0;

$it = new \RecursiveIteratorIterator(
    new \RecursiveDirectoryIterator($web, \FilesystemIterator::SKIP_DOTS)
);
foreach ($it as $file) {
    $path = $file->getPathname();
    // vendor/ is third-party; lib/plugins/ holds installed plugin artifacts,
    // not repo source (ADR 0009).
    if (!$file->isFile()
        || !in_array($file->getExtension(), ['php', 'js'], true)
        || false !== strpos($path, '/vendor/')
        || false !== strpos($path, '/packages/web/lib/plugins/')
    ) {
        continue;
    }
    $scanned++;
    $lines = file($path);
    foreach ($lines as $n => $line) {
        // A comment may name the URL; only code links.
        if (preg_match('#^\s*(//|\*|/\*)#', $line)) {
            continue;
        }
        // Each link to the page itself (not sub=settingsContent), with
        // the & written plain or as &amp;.
        $amp = '&(?:amp;)?';
        // The next line joins on, so a term concatenated on it is seen.
        $text = rtrim($line) . ' ' . ltrim($lines[$n + 1] ?? '');
        preg_match_all(
            '/node=about' . $amp . 'sub=settings(?![A-Za-z])(.{0,40})/',
            $text,
            $m,
            PREG_OFFSET_CAPTURE
        );
        foreach ($m[1] as list($rest, $at)) {
            // A link that starts on the next line is that line's to judge.
            if ($at > strlen(rtrim($line))) {
                continue;
            }
            // It names a term: &search= or &cat= followed by a value, or
            // by the end of the literal and a concatenated value (a
            // variable, a call or another non-empty literal).
            if (preg_match('/^' . $amp . '(search|cat)=([^\'"&\s]|[\'"]\s*[.+]\s*([$\w(]|[\'"][^\'"]))/', $rest)) {
                continue;
            }
            $failures[] = substr($path, strlen($root) + 1) . ':' . ($n + 1)
                . ': links to FOG Settings without a &search= or &cat= term';
        }
    }
}

if ($scanned < 100) {
    $failures[] = "scanned only $scanned files under $web; wrong path?";
}
if ($failures) {
    fwrite(STDERR, "FAIL\n  " . implode("\n  ", $failures) . "\n");
    exit(1);
}
echo "ok  every FOG Settings link names its setting or category ($scanned files)\n";
exit(0);
