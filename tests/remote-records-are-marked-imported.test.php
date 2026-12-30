<?php
/**
 * Every place that brings in the records of another server is known, and a
 * host or a group that comes in is marked imported (#3089).
 *
 * The Remote FOG export sends only records whose origin is `local`, and a
 * create stores `local`. So a new way to bring in a host or a group that does
 * not call markImportedOrigin() would offer another server's records as the
 * records of this one, and nothing would show it. This test reads the source:
 *
 * - each call of importText(), the import of the pages, the REST API and
 *   Pull group;
 * - each path of another FOG server that core code asks for;
 * - importText() marks a host and a group before it saves the row.
 *
 * A new entry fails here. Mark what it brings in, then add it with the reason.
 *
 * Tokens, not text: a comment that names a path or a method is no caller.
 *
 * Usage: php tests/remote-records-are-marked-imported.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$root = dirname(__DIR__) . '/packages/';
$fails = [];
$check = static function (string $label, bool $ok) use (&$fails) {
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$ok) {
        $fails[] = $label;
    }
};

// file => [calls, why the records are marked]
$importers = [
    'web/src/Base/FOGPage.php' => [1, 'the upload on an import page: importText() marks each row'],
    'web/src/Router/RouteImportExport.php' => [1, 'POST /{class}/import: importText() marks each row'],
    'web/src/Pages/RemoteServerManagement.php' => [1, 'Pull group: importText() marks each row'],
];
// file => [paths, why no unmarked host or group comes in]
$fetchers = [
    'web/src/Agent/PeerApproval.php' => [
        ['/api/v1/agent-peer-approval'],
        'asks a peer for a yes or a no, and stores no record of it',
    ],
    'web/src/Service/RemoteApply.php' => [
        ['/api/v2'],
        'reads the Remote FOG export of v2: object() marks each new host and group',
    ],
    'web/src/Service/RemoteHostSnapinApply.php' => [
        ['/api/v2'],
        'reads host assignment references and writes only assignments of existing local hosts',
    ],
    'web/src/Service/RemoteApplySchedule.php' => [
        ['/api/v1/snapintransfer'],
        'reads Snapin catalog references for assignments of existing hosts',
    ],
    'web/src/Service/RemotePull.php' => [
        ['/api/v1/imagetransfer', '/api/v1/imagetransfer/', '/api/v1/imagetransfer/firmware'],
        'pulls images and firmware, no host and no group',
    ],
    'web/src/Service/RemotePrinterCatalog.php' => [
        ['/api/v1/printercatalog'],
        'reads printer names and types, no host and no group',
    ],
    'web/src/Service/RemoteSnapinSource.php' => [
        ['/api/v1/snapintransfer'],
        'reads and grants snapin files, no host and no group',
    ],
    'web/src/Pages/RemoteServerManagement.php' => [
        [
            '/api/v1/', '/api/v1/', '/api/v1/imagetransfer', '/api/v1/imagetransfer/',
            '/api/v1/imagetransfer/settings', '/api/v1/imagetransfer/versions',
        ],
        'reads the group and host export for Pull group, which imports with importText(), and for the token check, '
        . 'which stores nothing. The rest is images and versions',
    ],
];

$calls = [];
$paths = [];
$marker = [];
foreach (['web/src', 'web/service', 'web/commons', 'web/management', 'web/api', 'service'] as $dir) {
    $files = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($root . $dir, \FilesystemIterator::SKIP_DOTS)
    );
    foreach ($files as $file) {
        if ('php' !== $file->getExtension()) {
            continue;
        }
        $name = substr($file->getPathname(), strlen($root));
        $tokens = array_values(array_filter(
            token_get_all((string)file_get_contents($file->getPathname())),
            static function ($token) {
                return !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
            }
        ));
        foreach ($tokens as $i => $token) {
            if (!is_array($token)) {
                continue;
            }
            $before = $tokens[$i - 1][0] ?? null;
            if (T_STRING === $token[0] && 'importText' === $token[1] && T_FUNCTION !== $before) {
                $calls[$name] = ($calls[$name] ?? 0) + 1;
            }
            if (T_STRING === $token[0] && 'markImportedOrigin' === $token[1] && T_FUNCTION !== $before) {
                $marker[$name] = ($marker[$name] ?? 0) + 1;
            }
            if (in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)
                && 1 === preg_match('#^/api/v\d+(?:/[a-z/-]*)?$#D', trim($token[1], '\'"'))
            ) {
                $paths[$name][] = trim($token[1], '\'"');
            }
        }
    }
}

ksort($calls);
$known = array_map(static function (array $entry) {
    return $entry[0];
}, $importers);
ksort($known);
$check('the callers of importText() are the known ones, found ' . json_encode($calls), $known === $calls);

foreach ($paths as $name => $list) {
    sort($list);
    $paths[$name] = $list;
}
ksort($paths);
$known = array_map(static function (array $entry) {
    return $entry[0];
}, $fetchers);
ksort($known);
$check('the requests to another FOG server are the known ones, found ' . json_encode($paths), $known === $paths);

ksort($marker);
$check(
    'legacy import and manual apply mark incoming objects, found ' . json_encode($marker),
    ['web/src/Base/FOGPage.php' => 1, 'web/src/Service/RemoteApply.php' => 1] === $marker
);
// The mark counts only when the INSERT can read it.
$page = (string)file_get_contents($root . 'web/src/Base/FOGPage.php');
$check(
    'importText() marks a host and a group, and then saves the row',
    1 === preg_match(
        '/if \(\$isHost \|\| \$isGroup\) \{\s*\$Item->markImportedOrigin\(\$remote\);\s*\}(?:(?!->save\(|markImportedOrigin).)*?self::saveInSite\(\$Item, \$siteNode, \$rowSite\) : \$Item->save\(\)/s',
        $page
    )
);

exit($fails ? 1 : 0);
