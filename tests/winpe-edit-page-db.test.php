<?php
/**
 * WinPE boot media: an Update with no change, and the file filters (#3786).
 *
 * THE RISK. An Update that writes nothing says "updated". A check for "no
 * change" that is too wide drops a real change, or drops an uploaded file.
 *
 * WHAT THIS DRIVES. The real page (editPost, and the add and edit forms) on a
 * real database, with a fake SFTP session (WinpeStore::useTransport). The
 * auth gate is off, the answer is captured, and a local file stands in for
 * an HTTP upload.
 *  - an unchanged Update answers "No changes to save." and writes nothing;
 *  - a change of only the name, the description or the switch saves;
 *  - a file alone is stored, also one with the content already stored;
 *  - the answer of a save with a file holds the new help lines, so the page
 *    can stay open, and a save with no file holds none (#3841);
 *  - boot.wim and boot.sdi have an accept filter, the BCD field has none,
 *    on the create form and on the edit page.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database, fog_editfield_winpeedit_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/winpe-edit-page-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Items\WinpeMedia;
use FOG\Pages\WinpeManagement;
use FOG\Util\WinpeStore;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP WinPE edit page DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/filter-input-fixture.php';

$pdo = efdBoot('winpeedit');
require_once __DIR__ . '/lib/winpe-fake-transport.php';

/** The real page. A file in $_FILES counts as an upload of this request. */
class WeeWinpePage extends WinpeManagement
{
    use EfdPageStub;

    protected function _postedFiles()
    {
        return WinpeStore::collectUploads($_FILES, 'is_file');
    }
}

$t = new FogChecks();

$fake = new WinpeFakeTransport();
/** @var \ArrayObject<int, int> $renames one entry per rename */
$renames = new \ArrayObject();
$fake->onRename = static function () use ($renames) {
    $renames[] = 1;
};
WinpeStore::useTransport(static function () use ($fake) {
    return $fake;
});

$wim = tempnam(sys_get_temp_dir(), 'winpe-edit-');
file_put_contents($wim, "MSWIM\0\0\0" . str_repeat('w', 40));
register_shutdown_function(static function () use ($wim) {
    @unlink($wim);
});

$media = (new WinpeMedia())
    ->set('name', 'lab pe')
    ->set('description', 'first')
    ->set('wimImaging', 0);
$media->save();
$id = (int)$media->get('id');
$t->check('the media is stored', $id > 0);

$row = static function () use ($pdo, $id): array {
    return (array)$pdo->query("SELECT * FROM `winpeMedia` WHERE `wpmID` = $id")
        ->fetch(\PDO::FETCH_ASSOC);
};
$send = static function (array $post, array $files = []) use ($id): array {
    efdRequest('winpe', 'winpe-general', $post);
    $GLOBALS['id'] = $id;
    $_FILES = $files;
    ob_start();
    try {
        (new WeeWinpePage())->editPost();
    } catch (EfdSent $sent) {
        return [(int)$sent->status, (array)$sent->body];
    } finally {
        ob_end_clean();
    }
    return [0, []];
};

// --- nothing changed ----------------------------------------------------------
// Any write of the row now fails, so "writes nothing" is not only "same values".
$pdo->exec(
    "CREATE TRIGGER `winpe_no_update` BEFORE UPDATE ON `winpeMedia` FOR EACH ROW "
    . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test: update refused'"
);
$before = $row();
$same = ['winpe' => 'lab pe', 'description' => 'first'];
$noFile = [];
foreach (WinpeStore::FIELDS as $field) {
    // A browser posts the file part even when no file is chosen.
    $noFile[$field] = ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0];
}
list($status, $body) = $send($same, $noFile);
$t->check('an unchanged Update is not an error', 202 === $status && !isset($body['error']) && !isset($body['warning']));
$t->check('an unchanged Update says so: ' . ($body['msg'] ?? ''), 'No changes to save.' === ($body['msg'] ?? ''));
list(, $body) = $send(['winpe' => ' lab pe ', 'description' => "first\r\n"], $noFile);
$t->check('spaces that the save would trim are no change', 'No changes to save.' === ($body['msg'] ?? ''));
$t->check('an unchanged Update writes nothing', $before === $row() && 0 === count($renames));
$pdo->exec('DROP TRIGGER `winpe_no_update`');
// The API stores what it is given. A browser posts the same text with CRLF.
$pdo->exec("UPDATE `winpeMedia` SET `wpmDescription` = ' one\\ntwo ' WHERE `wpmID` = $id");
$before = $row();
list(, $body) = $send(['winpe' => 'lab pe', 'description' => "one\r\ntwo"], $noFile);
$t->check('a stored LF line break is no change', 'No changes to save.' === ($body['msg'] ?? '') && $before === $row());

// --- each single change saves -------------------------------------------------
$updated = 'WinPE boot media updated!';
list(, $body) = $send(['winpe' => 'new name', 'description' => 'first']);
$t->check('a change of only the name saves', $updated === ($body['msg'] ?? '') && 'new name' === $row()['wpmName']);
list(, $body) = $send(['winpe' => 'new name', 'description' => 'second']);
$t->check('a change of only the description saves', $updated === ($body['msg'] ?? '') && 'second' === $row()['wpmDescription']);
list(, $body) = $send(['winpe' => 'new name', 'description' => 'second', 'wimImaging' => 'on']);
$t->check('turning the switch on saves', $updated === ($body['msg'] ?? '') && 1 === (int)$row()['wpmWimImaging']);
$on = ['winpe' => 'new name', 'description' => 'second', 'wimImaging' => 'on'];
list(, $body) = $send($on);
$t->check('a switch left on is no change', 'No changes to save.' === ($body['msg'] ?? ''));
list(, $body) = $send(['winpe' => 'new name', 'description' => 'second']);
$t->check('turning the switch off saves', $updated === ($body['msg'] ?? '') && 0 === (int)$row()['wpmWimImaging']);
$t->check('a save with no file answers no help lines', !isset($body['fileHelp']));

// --- a file alone -------------------------------------------------------------
$upload = [
    WinpeStore::FIELDS['wim'] => [
        'name' => 'boot.wim', 'type' => '', 'tmp_name' => $wim,
        'error' => UPLOAD_ERR_OK, 'size' => filesize($wim)
    ]
];
$fields = ['winpe' => 'new name', 'description' => 'second'];
list(, $body) = $send($fields, $upload);
$t->check(
    'a file alone is stored',
    $updated === ($body['msg'] ?? '') && count($renames) > 0 && hash_file('sha256', $wim) === $row()['wpmWimSHA256']
);
$help = (array)($body['fileHelp'] ?? []);
$t->check('the answer has the help line of each file', WinpeStore::KEYS === array_keys($help));
$t->check(
    'the line of boot.wim has the new size and hash: ' . ($help['wim'] ?? ''),
    0 === strpos($help['wim'] ?? '', '<p class="form-text" id="winpe-help-wim">')
    && false !== strpos($help['wim'], number_format((int)filesize($wim)))
    && false !== strpos($help['wim'], (string)hash_file('sha256', $wim))
);
$renames->exchangeArray([]);
list(, $body) = $send($fields, $upload);
$t->check('the same file again is stored again', $updated === ($body['msg'] ?? '') && count($renames) > 0);

// --- the accept filters -------------------------------------------------------
$accepts = static function (string $html): array {
    $doc = efdParse($html);
    $got = [];
    foreach (WinpeStore::FIELDS as $key => $field) {
        $el = $doc->getElementById($field);
        $got[$key] = null === $el ? 'no field' : ($el->hasAttribute('accept') ? $el->getAttribute('accept') : null);
    }
    return $got;
};
$want = ['bcd' => null, 'sdi' => '.sdi', 'wim' => '.wim'];

efdRequest('winpe', '', []);
unset($GLOBALS['id']);
$GLOBALS['sub'] = 'add';
ob_start();
(new WeeWinpePage())->add();
$html = ob_get_clean();
$t->check('the create form filters boot.sdi and boot.wim, not the BCD store', $want === $accepts($html));

efdRequest('winpe', '', []);
$GLOBALS['id'] = $id;
ob_start();
(new WeeWinpePage())->edit();
$html = ob_get_clean();
$t->check('the edit page filters boot.sdi and boot.wim, not the BCD store', $want === $accepts($html));

// --- the marks that the script of the edit page uses (#3841) ------------------
foreach ($help as $key => $line) {
    $t->check(
        "the page draws the line of $key as the answer had it",
        1 === substr_count($html, 'id="winpe-help-' . $key . '"') && false !== strpos($html, $line)
    );
}
$t->check(
    'the edit page has one place for the upload progress',
    1 === substr_count($html, 'filedisp') && 1 === substr_count($html, '<div class="filedisp"></div>')
);

WinpeStore::useTransport(null);
$t->finish();
