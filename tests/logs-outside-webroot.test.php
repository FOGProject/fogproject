<?php
/**
 * Guards against FOG writing a log file inside the web tree.
 *
 * The web server serves any file under the web tree, with no session, and
 * FOG's logs can carry bound values, credentials among them. So every log
 * FOG writes goes to FOGBase::webLogDir() (FOG_LOG_DIR/web, which the
 * installer creates as $servicelogs/web), never under FOG_WEB_DIR.
 *
 * Static checks:
 *
 *   1. no PHP statement under packages/web or packages/service builds a log
 *      path from FOG_WEB_DIR, BASEPATH or WEBROOT, or names management/logs;
 *   2. no installer line names a .log file or management/logs under
 *      $webdirdest, except the rm that deletes the old copies;
 *   3. the installer deletes those old copies on upgrade: management/logs,
 *      fog_schema_update_error.log, lib/hooks/*.log and lib/events/*.log;
 *   4. the installer creates $servicelogs/web with mode 2750, so each log
 *      file carries the web group and no other account can read it (a root
 *      daemon has its own folder, tests/service-log-links.test.php);
 *   5. FOGLogPaths::FOG_SUBDIRS does not name that directory, so the Log
 *      Viewer, which any signed-in account can use, never lists it.
 *
 * Usage: php tests/logs-outside-webroot.test.php [path/to/repo]
 * Exit status 0 = pass, 1 = fail.
 */

$root = $argv[1] ?? dirname(__DIR__);
$failures = [];

// A statement that names the web tree's root and a log target.
$webRoot = '#\b(FOG_WEB_DIR|BASEPATH|WEBROOT)\b#';
$logTarget = '#\.log\b|management/logs#i';

$scanned = 0;
foreach (['packages/web', 'packages/service'] as $dir) {
    $it = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator(
            $root . '/' . $dir,
            \FilesystemIterator::SKIP_DOTS
        )
    );
    foreach ($it as $file) {
        $path = $file->getPathname();
        // vendor/ is third-party; lib/plugins/ holds installed plugin
        // artifacts, not repo source (ADR 0009).
        if (!$file->isFile()
            || 'php' !== $file->getExtension()
            || false !== strpos($path, '/vendor/')
            || false !== strpos($path, '/packages/web/lib/plugins/')
        ) {
            continue;
        }
        $scanned++;
        // Code only: a comment that names the old path is not a writer.
        $code = '';
        $line = 1;
        $starts = [];
        foreach (token_get_all((string)file_get_contents($path)) as $tok) {
            if (is_array($tok)) {
                $line = $tok[2];
                if (T_COMMENT === $tok[0] || T_DOC_COMMENT === $tok[0]) {
                    continue;
                }
                $text = $tok[1];
            } else {
                $text = $tok;
            }
            if ('' === trim($code)) {
                $starts[] = $line;
            }
            $code .= $text;
            if (';' === $text) {
                $stmt = $code;
                $code = '';
                $at = array_pop($starts) ?? $line;
                $starts = [];
                $names = preg_match($webRoot, $stmt)
                    && preg_match($logTarget, $stmt);
                if ($names || false !== stripos($stmt, 'management/logs')) {
                    $failures[] = sprintf(
                        '%s:%d writes a log under the web tree -- use'
                        . ' FOGBase::webLogDir()',
                        substr($path, strlen($root) + 1),
                        $at
                    );
                }
            }
        }
    }
}
if ($scanned < 400) {
    $failures[] = "only $scanned PHP files scanned; the scan is not reaching"
        . ' the tree';
}

// The installer. Backslash continuations are joined so that one command is
// one logical line.
$funcs = $root . '/lib/common/functions.sh';
$src = (string)@file_get_contents($funcs);
if ('' === $src) {
    $failures[] = "cannot read $funcs";
}
$logical = [];
$buf = '';
$bufStart = 0;
foreach (explode("\n", $src) as $i => $raw) {
    if ('' === $buf) {
        $bufStart = $i + 1;
    }
    if (preg_match('#^\s*\##', $raw)) {
        continue;
    }
    if ('\\' === substr(rtrim($raw), -1)) {
        $buf .= substr(rtrim($raw), 0, -1) . ' ';
        continue;
    }
    $logical[$bufStart] = $buf . $raw;
    $buf = '';
}
// The directory's name, read from FOGBase rather than repeated here.
$webSub = '';
$base = (string)@file_get_contents(
    $root . '/packages/web/src/Base/FOGBase.php'
);
if (preg_match("#const WEB_LOG_SUBDIR = '([^']+)';#", $base, $m)) {
    $webSub = $m[1];
} else {
    $failures[] = 'FOGBase::WEB_LOG_SUBDIR is not defined';
}

// Each old copy the installer must delete, keyed by what it is.
$oldCopies = [
    'management/logs' => '"${webdirdest%/}/management/logs"',
    'fog_schema_update_error.log'
        => '"${webdirdest%/}/fog_schema_update_error.log"',
    'lib/hooks/*.log' => '"${webdirdest%/}"/lib/hooks/*.log',
    'lib/events/*.log' => '"${webdirdest%/}"/lib/events/*.log',
];
$deleted = [];
$madeDir = false;
foreach ($logical as $n => $cmd) {
    $isRm = (bool)preg_match('#^\s*rm\s#', $cmd);
    foreach ($oldCopies as $what => $needle) {
        if ($isRm && false !== strpos($cmd, $needle)) {
            $deleted[$what] = true;
        }
    }
    if ('' !== $webSub
        && preg_match(
            '#^\s*chmod 2750 \$servicelogs/' . preg_quote($webSub, '#') . '\s#',
            $cmd
        )
    ) {
        $madeDir = true;
    }
    if (!$isRm
        && preg_match('#webdirdest\S*(\.log\b|management/logs)#', $cmd)
    ) {
        $failures[] = sprintf(
            'lib/common/functions.sh:%d names a log under the web tree: %s',
            $n,
            trim($cmd)
        );
    }
}
foreach (array_keys($oldCopies) as $what) {
    if (empty($deleted[$what])) {
        $failures[] = "the installer does not delete the old $what in the"
            . ' web tree, so an upgraded server keeps serving it';
    }
}
if (!$madeDir) {
    $failures[] = "the installer does not chmod 2750 \$servicelogs/$webSub,"
        . ' so other accounts can read the web logs, or a log does not carry'
        . ' the web group';
}

// The Log Viewer offers every FOG_SUBDIRS entry to any signed-in account.
require_once $root . '/packages/web/src/Util/FOGLogPaths.php';
if ('' !== $webSub
    && in_array($webSub, \FOG\Util\FOGLogPaths::FOG_SUBDIRS, true)
) {
    $failures[] = "FOGLogPaths::FOG_SUBDIRS lists '$webSub', so the Log"
        . ' Viewer offers the web logs to every signed-in account';
}

if ($failures) {
    fwrite(STDERR, "FAIL\n  " . implode("\n  ", $failures) . "\n");
    exit(1);
}
echo "ok: no log written under the web tree ($scanned PHP files, installer"
    . " checked); old copies are deleted on upgrade\n";
exit(0);
