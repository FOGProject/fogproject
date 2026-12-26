<?php
/**
 * Every language catalog compiles, and update-language.sh repairs one that
 * git merged badly.
 *
 * Two branches that add the same msgid can merge without a conflict into a .po
 * with two entries for it. msgfmt then refuses the whole file, so the
 * installer writes no .mo and that language shows English.
 *
 *   (a) no .po and no messages.pot holds a msgid twice. Needs no gettext.
 *   (b) msgfmt accepts each .po, when it is installed.
 *   (c) update-language.sh turns a .po with a duplicate into one that
 *       compiles and keeps its translation, when gettext is installed.
 *
 * Needs no database and no other test.
 */

$root = dirname(__DIR__);
$langdir = $root . '/packages/web/management/languages';
$failed = 0;
$fail = function (string $msg) use (&$failed): void {
    $failed++;
    echo "FAIL: $msg\n";
};

/**
 * The entries (msgctxt and msgid) that a catalog holds more than once.
 */
function duplicateMsgids(string $text): array
{
    $count = [];
    foreach (preg_split('/\n\s*\n/', $text) as $entry) {
        // An obsolete entry (#~) is a comment and does not count.
        if (preg_match('/^(?:msgctxt .*\n(?:".*\n)*)?msgid .*(?:\n".*)*/m', $entry, $match)) {
            $count[$match[0]] = ($count[$match[0]] ?? 0) + 1;
        }
    }
    return array_keys(array_filter($count, function ($times) {
        return $times > 1;
    }));
}

$has = function (string $tool): bool {
    return '' !== trim((string)shell_exec('command -v ' . $tool . ' 2>/dev/null'));
};

$catalogs = glob($langdir . '/*/LC_MESSAGES/messages.po');
if (count($catalogs) < 10) {
    $fail('found only ' . count($catalogs) . ' catalogs in ' . $langdir);
}
foreach (array_merge([$langdir . '/messages.pot'], $catalogs) as $file) {
    $name = substr($file, strlen($langdir) + 1);
    foreach (duplicateMsgids((string)file_get_contents($file)) as $entry) {
        $fail($name . ' holds this entry twice: ' . $entry);
    }
    if ($has('msgfmt') && substr($file, -3) === '.po') {
        $output = [];
        exec('LC_ALL=C msgfmt -o /dev/null ' . escapeshellarg($file) . ' 2>&1', $output, $code);
        if (0 !== $code) {
            $fail($name . ' does not compile: ' . implode(' ', $output));
        }
    }
}

if ($has('xgettext') && $has('msguniq') && $has('msgmerge') && $has('msgfmt')) {
    $dir = sys_get_temp_dir() . '/fog-catalogs-' . getmypid();
    $po = $dir . '/packages/web/management/languages/de_DE.UTF-8/LC_MESSAGES/messages.po';
    mkdir(dirname($po), 0700, true);
    mkdir($dir . '/packages/web/lib/plugins/one', 0700, true);
    file_put_contents($dir . '/packages/web/page.php', "<?php\necho _('Hello');\n");
    $entry = "msgid \"Hello\"\nmsgstr \"Hallo\"\n";
    file_put_contents(
        $po,
        "msgid \"\"\nmsgstr \"\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\n$entry\n$entry"
    );
    $output = [];
    exec(
        'sh ' . escapeshellarg($root . '/.githooks/lib/update-language.sh') . ' '
        . escapeshellarg($dir) . ' 2>&1; LC_ALL=C msgfmt -o /dev/null '
        . escapeshellarg($po) . ' 2>&1',
        $output,
        $code
    );
    if (0 !== $code) {
        $fail('update-language.sh does not repair a duplicate msgid: ' . implode(' ', $output));
    }
    if (1 !== substr_count((string)file_get_contents($po), $entry)) {
        $fail('update-language.sh lost the translation of the duplicate msgid');
    }
    exec('rm -rf ' . escapeshellarg($dir));
} else {
    echo "SKIP (c): gettext is not installed\n";
}

echo $failed ? "$failed failure(s)\n" : "OK\n";
exit($failed ? 1 : 0);
