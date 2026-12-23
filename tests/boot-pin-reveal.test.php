<?php
/**
 * Reveal PIN: an image boot PIN keeps an encrypted copy, and an administrator
 * who holds bootpin.reveal can read it again.
 *
 * #2213. The feature is a credential that can be read back, so each part of
 * it is a way to read one that should not be readable:
 *
 *  1. The store, over a fake database: issue() writes a ciphertext that is
 *     not the PIN and decrypts back to it; no key, a bad key and a session
 *     PIN write NULL; revoke() clears the copy; reveal() refuses a revoked,
 *     an expired, a session, a missing and an undecryptable row, and audits
 *     a success as bootpin.revealed without the PIN in it.
 *  2. The wiring: the sub and the registry carry bootpin.reveal, the handler
 *     checks CSRF, the permission and the site scope before it reveals, and
 *     the page shows the button only with the permission and a copy.
 *  3. The schema: step 483 adds bpSecret and the manifest agrees.
 *
 * The installer's key helper is tested by tests/boot-pin-key.test.sh.
 *
 * Usage: php tests/boot-pin-reveal.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Items\BootPin;

// Before boot, so init.php's own default does not take the name: the key
// file lives in a directory this test owns.
$keyRoot = sys_get_temp_dir() . '/fog-bootpin-reveal-' . getmypid();
define('FOG_PKI_DIR', $keyRoot);
$keyDir = $keyRoot . '/secrets';
$keyFile = $keyDir . '/bootpin.key';
mkdir($keyDir, 0700, true);
register_shutdown_function(function () use ($keyFile, $keyDir, $keyRoot) {
    @unlink($keyFile);
    @rmdir($keyDir);
    @rmdir($keyRoot);
});

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('boot-pin-reveal');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

/**
 * The bootPins table and the audit rows, in memory.
 */
class RevealWorld
{
    /** @var array bpID => row */
    public $pins = [];
    /** @var array audit rows written, as their bound values */
    public $audit = [];
    /** @var int */
    public $nextID = 1;

    /**
     * Sets one property, so an analyzer does not narrow it to a literal.
     *
     * @param string $name  the property
     * @param mixed  $value its new value
     *
     * @return void
     */
    public function setField($name, $value)
    {
        $this->$name = $value;
    }
}
$world = new RevealWorld();
$db->responder = function ($sql, $params) use ($world) {
    $p = (array)$params;
    if (false !== strpos($sql, 'INSERT INTO `auditLog`')) {
        $world->audit[] = $p;
        return [];
    }
    if (0 === strpos($sql, 'DELETE FROM')) {
        return [];
    }
    if (false !== strpos($sql, 'SELECT COUNT(*) AS `cnt` FROM `bootPins`')) {
        return ['cnt' => 0];
    }
    if (0 === strpos($sql, 'INSERT INTO `bootPins`')) {
        $id = $world->nextID++;
        $world->pins[$id] = [
            'bpID' => $id,
            'bpHash' => $p[':hash'],
            'bpScope' => $p[':scope'],
            'bpTargetID' => $p[':target'],
            'bpCreatedBy' => $p[':user'],
            'bpCreatedTime' => $p[':created'],
            'bpExpires' => $p[':expires'],
            'bpRevoked' => 0,
            'bpSecret' => $p[':secret']
        ];
        $GLOBALS['db']->nextInsertId = $id;
        return [];
    }
    if (0 === strpos($sql, 'SELECT `bpScope`,`bpTargetID`,`bpRevoked`')) {
        return $world->pins[$p[':id']] ?? [];
    }
    if (0 === strpos($sql, 'UPDATE `bootPins` SET `bpRevoked` = 1')) {
        if (isset($world->pins[$p[':id']])) {
            $world->pins[$p[':id']]['bpRevoked'] = 1;
            // The copy goes only if the statement says so: the fake reads it
            // out of the SQL and does not assume it.
            if (false !== strpos($sql, '`bpSecret` = NULL')) {
                $world->pins[$p[':id']]['bpSecret'] = null;
            }
        }
        return [];
    }
    if (0 === strpos($sql, 'SELECT `bpHash`,`bpScope`,`bpTargetID`,`bpExpires`')) {
        return $world->pins[$p[':id']] ?? [];
    }
    return null;
};

/**
 * A datetime at a fixed base plus some seconds.
 *
 * @param int $plus seconds after the base
 *
 * @return string
 */
function at($plus)
{
    return date('Y-m-d H:i:s', strtotime('2026-11-30 12:00:00 UTC') + $plus);
}

/**
 * The audit rows of one type.
 *
 * @param RevealWorld $world the world
 * @param string      $type  the audit type
 *
 * @return array
 */
function auditOf($world, $type)
{
    return array_values(
        array_filter(
            $world->audit,
            function ($r) use ($type) {
                return in_array($type, $r, true);
            }
        )
    );
}

/**
 * Does any bound value of any audit row contain this text?
 *
 * @param RevealWorld $world the world
 * @param string      $text  the text
 *
 * @return bool
 */
function auditHolds($world, $text)
{
    foreach ($world->audit as $row) {
        foreach ($row as $v) {
            if (false !== strpos((string)$v, $text)) {
                return true;
            }
        }
    }
    return false;
}

FogTestHarness::setStatic('FOGBase', '_settingsCache', [
    'FOG_BOOT_PIN_MAX_MINUTES' => ['value' => '', 'ts' => time()],
    'FOG_BOOT_PIN_LENGTH' => ['value' => '8', 'ts' => time()],
    'FOG_BOOT_PIN_MINUTES' => ['value' => '60', 'ts' => time()]
]);
FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);

$hexKey = bin2hex(random_bytes(32));
$otherKey = bin2hex(random_bytes(32));

// ---------------------------------------------------------------------------
// 1a. No key file: the PIN works, and keeps no copy.
// ---------------------------------------------------------------------------
$t->check('with no key file revealKey() is null', null === BootPin::revealKey());
$nokey = BootPin::issue('image', 21, 3, at(0));
$t->check(
    'with no key an image PIN is issued, hash-only: bpSecret is NULL',
    is_array($nokey)
    && array_key_exists('bpSecret', $world->pins[$nokey['id']])
    && null === $world->pins[$nokey['id']]['bpSecret']
    && $world->pins[$nokey['id']]['bpHash'] === hash('sha256', $nokey['pin'])
);

// A key that is not 64 hex characters is not a key. aesencrypt() throws on one
// (#2830), so it must never reach it.
foreach (['', 'abc', str_repeat('g', 64), str_repeat('a', 63), str_repeat('a', 66)] as $bad) {
    file_put_contents($keyFile, $bad . "\n");
    $t->check(
        'a key file holding "' . substr($bad, 0, 8) . '..." (' . strlen($bad) . ' chars) is no key',
        null === BootPin::revealKey() && null === BootPin::sealPin('12345678')
    );
}

// ---------------------------------------------------------------------------
// 1b. A key: the copy is a ciphertext that decrypts back.
// ---------------------------------------------------------------------------
file_put_contents($keyFile, $hexKey . "\n");
$t->check('a 64 hex character key file is read', $hexKey === BootPin::revealKey());
$img = BootPin::issue('image', 21, 3, at(0));
$row = $world->pins[$img['id']] ?? [];
$secret = (string)($row['bpSecret'] ?? '');
$t->check(
    'an image PIN stores a copy that is not the PIN and is the IV|cipher shape',
    '' !== $secret
    && false === strpos($secret, $img['pin'])
    && 1 === preg_match('/^[0-9a-f]{32}\|(?:[0-9a-f]{32})+$/', $secret)
);
$t->check(
    'the stored hash is still the SHA-256 of the PIN',
    ($row['bpHash'] ?? '') === hash('sha256', $img['pin'])
);
$t->check(
    'the copy decrypts back to the PIN under the key, with the cipher the class names',
    $img['pin'] === FogTestHarness::callStatic(
        'FOGBase',
        'aesdecrypt',
        [$secret, hex2bin($hexKey), BootPin::REVEAL_CIPHER]
    )
);
$img2 = BootPin::issue('image', 21, 3, at(0));
$t->check(
    'two PINs never share a copy (a fresh IV each time)',
    ($world->pins[$img2['id']]['bpSecret'] ?? '') !== $secret
);
$t->check(
    'openPin() returns the PIN for its own hash',
    $img['pin'] === BootPin::openPin($secret, $row['bpHash'])
);
$t->check(
    'and null for another PIN\'s hash, so a copy cannot be shown for the wrong row',
    null === BootPin::openPin($secret, hash('sha256', 'x'))
);
$t->check(
    'and null for a copy that is not IV|cipher in hex, without reaching aesdecrypt()',
    null === BootPin::openPin('not-a-copy', $row['bpHash'])
    && null === BootPin::openPin(null, $row['bpHash'])
    && null === BootPin::openPin(str_repeat('a', 32) . '|abc', $row['bpHash'])
);
$sess = BootPin::issue('session', 7, 3, at(0));
$t->check(
    'a session PIN never gets a copy, key or not',
    array_key_exists('bpSecret', $world->pins[$sess['id']])
    && null === $world->pins[$sess['id']]['bpSecret']
);

// ---------------------------------------------------------------------------
// 1c. reveal().
// ---------------------------------------------------------------------------
$world->setField('audit', []);
$shown = BootPin::reveal($img['id'], at(60));
$t->check('reveal() returns the PIN of an active image PIN', $img['pin'] === $shown);
$rev = auditOf($world, 'bootpin.revealed');
$t->check(
    'and writes one bootpin.revealed row, for the image, as bootpin.reveal',
    1 === count($rev)
    && in_array('image', $rev[0], true)
    && in_array(21, $rev[0], true)
    && in_array('bootpin.reveal', $rev[0], true)
    && in_array('pin=' . $img['id'], $rev[0], true)
);
$t->check('and that row does not hold the PIN', !auditHolds($world, $img['pin']));
$t->check(
    'Audit::BOOTPIN_REVEALED is bootpin.revealed',
    'bootpin.revealed' === (new \ReflectionClassConstant(Audit::class, 'BOOTPIN_REVEALED'))->getValue()
);

/**
 * Does reveal() refuse, with a 404, and write no audit row?
 *
 * @param RevealWorld $world the world
 * @param int         $id    the PIN row
 * @param string|null $now   the clock
 *
 * @return bool
 */
function refused($world, $id, $now = null)
{
    $world->setField('audit', []);
    try {
        BootPin::reveal($id, $now);
    } catch (\Exception $e) {
        return 404 === $e->getCode() && 0 === count($world->audit);
    }
    return false;
}

$t->check('a row that does not exist is refused', refused($world, 9999, at(60)));
$t->check(
    'an expired PIN is refused, at the second it expires',
    refused($world, $img['id'], at(3600))
);
$t->check(
    'an expired PIN is refused after it expires',
    refused($world, $img['id'], at(7200))
);
$t->check(
    'and one second before it expires it is still shown',
    $img['pin'] === BootPin::reveal($img['id'], at(3599))
);
$t->check(
    'a session PIN row is refused even if a copy were somehow on it',
    (function () use ($world, $sess, $secret) {
        $world->pins[$sess['id']]['bpSecret'] = $secret;
        return refused($world, $sess['id'], at(60));
    })()
);
$world->pins[$sess['id']]['bpSecret'] = null;
$t->check(
    'a PIN with no copy is refused',
    refused($world, $nokey['id'], at(60))
);

// A key that was replaced after the PIN was issued: CBC with no padding
// returns garbage rather than failing, and garbage must not be shown.
file_put_contents($keyFile, $otherKey . "\n");
$t->check(
    'a replaced key cannot show the PIN: the hash does not match, nothing is audited',
    refused($world, $img['id'], at(60))
);
unlink($keyFile);
$t->check(
    'a missing key file cannot show a PIN',
    refused($world, $img['id'], at(60))
);
file_put_contents($keyFile, $hexKey . "\n");
$t->check(
    'and with the key back the same PIN is shown again',
    $img['pin'] === BootPin::reveal($img['id'], at(60))
);

// revoke() clears the copy, so a dead PIN can never be revealed.
$t->check('revoke() finds the PIN', true === BootPin::revoke($img['id']));
$t->check(
    'revoke() sets bpSecret to NULL',
    null === $world->pins[$img['id']]['bpSecret']
    && 1 === $world->pins[$img['id']]['bpRevoked']
);
$t->check(
    'a revoked PIN is refused',
    refused($world, $img['id'], at(60))
);
// The state check alone, with the copy put back: the revoked flag refuses.
$world->pins[$img['id']]['bpSecret'] = $secret;
$t->check(
    'and a revoked row is refused on its flag even if a copy were present',
    refused($world, $img['id'], at(60))
);

// ---------------------------------------------------------------------------
// 2. Wiring.
// ---------------------------------------------------------------------------
$web = dirname(__DIR__) . '/packages/web';
$src = function ($rel) use ($web) {
    return (string)file_get_contents($web . '/' . $rel);
};
$pinPage =$src('src/Pages/BootPinManagement.php');
$pinSrc = $src('src/Items/BootPin.php');
$mgrSrc = $src('src/Managers/BootPinManager.php');
$authSrc = $src('src/Auth/Authorization.php');
$pinJs = $src('management/js/fog/bootpins/fog.bootpins.list.js');

/**
 * The body of one method, from its signature to the closing brace at the
 * same indent.
 *
 * @param string $source the file
 * @param string $name   the method name
 *
 * @return string
 */
function methodBody($source, $name)
{
    if (!preg_match(
        '/function ' . preg_quote($name, '/') . '\([^)]*\)\s*\{(.*?)\n    \}\n/s',
        $source,
        $m
    )) {
        return '';
    }
    return $m[1];
}

foreach ([true, false] as $isPost) {
    $t->check(
        'Boot PINs sub bootpinreveal needs bootpin.reveal (post=' . (int)$isPost . ')',
        'bootpin.reveal' === Authorization::resolvePagePermission('bootpins', 'bootpinreveal', $isPost)
    );
}
$t->check(
    'the registry names bootpin.reveal, so a role can be given it',
    in_array('reveal', Authorization::coreRegistry()['bootpin'] ?? [], true)
);
$t->check(
    'no schema step grants bootpin.reveal: administrators hold it through *',
    0 === preg_match('/[\'"]bootpin\.(reveal|\*)/', $src('commons/schema.php'))
);

$post = methodBody($pinPage,'bootpinrevealPost');
$t->check('bootpinrevealPost() was found', '' !== $post);
// Each guard by its shape, not by a substring: a mention in a comment or an
// unused variable would satisfy a bare strpos().
$guard = function ($re) use ($post) {
    return 1 === preg_match($re, $post, $m, PREG_OFFSET_CAPTURE)
        ? $m[0][1]
        : false;
};
$pCsrf = $guard('/self::checkAuthAndCSRF\(\);/');
$pPerm = $guard(
    "/if \(Authorization::refuses\('bootpin\.reveal'\)\) \{\s*"
    . '\$this->_jsonExit\(\s*HTTPResponseCodes::HTTP_FORBIDDEN/'
);
$pSee = $guard(
    '/if \(\$id < 1 \|\| !\(new BootPinManager\(\)\)->canSee\(\$id\)\) '
    . '\{\s*throw/'
);
$pReveal = $guard('/\$pin = BootPin::reveal\(\$id\);/');
$t->check(
    'the handler checks CSRF, then the permission, then site scope, then reveals',
    false !== $pCsrf && false !== $pPerm && false !== $pSee && false !== $pReveal
    && $pCsrf < $pPerm && $pPerm < $pSee && $pSee < $pReveal
);
$t->check(
    'a missing permission answers 403 before any lookup',
    1 === preg_match(
        "/refuses\('bootpin\.reveal'\)\)\s*\{\s*\\\$this->_jsonExit\(\s*HTTPResponseCodes::HTTP_FORBIDDEN/s",
        $post
    )
);
$t->check(
    'the id is the posted pinid, read with filter_input',
    false !== strpos($post, "filter_input(INPUT_POST, 'pinid', FILTER_VALIDATE_INT)")
);
$t->check(
    'bootpinreveal() is the base anchor and refuses a GET',
    false !== strpos(methodBody($pinPage,'bootpinreveal'), 'HTTP_METHOD_NOT_ALLOWED')
);

$reveal = methodBody($pinSrc, 'reveal');
$t->check(
    'reveal() reads the revoked flag, the expiry and the scope, and audits through BootPin::audit',
    false !== strpos($reveal, '`bpRevoked`')
    && false !== strpos($reveal, "'bpExpires'")
    && false !== strpos($reveal, 'self::SCOPE_IMAGE === ')
    && 1 === substr_count($reveal, 'self::audit(')
    && false !== strpos($reveal, 'Audit::BOOTPIN_REVEALED')
);
$t->check(
    'the revoke statement clears bpSecret',
    false !== strpos(methodBody($pinSrc, 'revoke'), '`bpSecret` = NULL')
);
$t->check(
    'redemption never reads bpSecret',
    false === strpos($src('src/Boot/IpxeBootMenu.php'), 'bpSecret')
);
$t->check(
    'the ciphertext is selected by reveal() alone: the list reads only IS NOT NULL',
    1 === preg_match_all('/bpSecret/', $mgrSrc)
    && false !== strpos($mgrSrc, '(`p`.`bpSecret` IS NOT NULL) AS `bpHasSecret`')
    && false !== strpos($reveal, '`bpSecret` FROM `bootPins`')
);

$list = methodBody($pinPage,'bootpinlistPost');
$t->check(
    'the list offers the button only to a holder, on an active image PIN with a copy',
    false !== strpos($list, "Authorization::can('bootpin.reveal')")
    && 1 === preg_match(
        "/\\\$canReveal = \\\$mayReveal\s*&& \\\$isImage\s*&& 'active' === \\\$pin\['state'\]\s*&& \\\$pin\['hasSecret'\];/",
        $list
    )
    && 1 === preg_match("/'canReveal' => \\\$canReveal,/", $list)
    && 1 === preg_match("/\? _\('Not recoverable'\)\s*: ''/", $list)
);

// The text under a new image PIN depends on the server having a key. The
// helper is tested on both branches, and the modal must feed it the key test.
$noteOn = \FOG\Pages\ImageManagement::pinResultNote(true);
$noteOff = \FOG\Pages\ImageManagement::pinResultNote(false);
$t->check(
    'with a key the modal says an administrator can show the PIN again, and not "only time"',
    false !== strpos($noteOn, 'Reveal PIN permission')
    && false !== strpos($noteOn, 'Boot PINs')
    && false === strpos($noteOn, 'only time')
);
$t->check(
    'with no key the modal keeps "This is the only time it is shown."',
    'This is the only time it is shown.' === $noteOff
);
$t->check(
    'the modal asks BootPin::revealKey(), and no fixed "only time" sentence is left in it',
    false !== strpos(
        $src('src/Pages/ImageManagement.php'),
        'self::pinResultNote(null !== BootPin::revealKey())'
    )
    && 1 === substr_count($src('src/Pages/ImageManagement.php'), "_('This is the only time it is shown.')")
);
$t->check(
    'the OpenAPI image PIN text no longer says the PIN is returned "exactly once"',
    1 === substr_count($src('src/Router/OpenAPI.php'), 'Returns the PIN exactly once')
    && false !== strpos($src('src/Router/OpenAPI.php'), 'the only time the API returns')
);
$t->check(
    'the Reveal PIN button acts only on a selected row with canReveal, and no handler is inline',
    false !== strpos($pinJs, '!row.canReveal')
    && false !== strpos($pinJs, 'sub=bootpinreveal')
    && 0 === preg_match('/onclick\s*=/', $pinJs)
);
$page = methodBody($pinPage,'index');
$t->check(
    'the reveal modal is drawn only for a holder of bootpin.reveal',
    1 === preg_match(
        "/if \(Authorization::can\('bootpin\.reveal'\)\) \{\s*\\\$modals \.= self::makeModal\(\s*'bootpinRevealModal'/",
        $page
    )
);
$t->check(
    'the Reveal PIN button is below the rows and gated on bootpin.reveal, and the modal clears the PIN when it closes',
    1 === preg_match(
        "/if \(Authorization::can\('bootpin\.reveal'\)\) \{\s*\\\$buttons \.= self::makeButton\(\s*'bootpinReveal'/",
        $page
    )
    && false === strpos($pinJs, 'btn-sm')
    && 1 === preg_match("/hidden\.bs\.modal.*?bootpinRevealValue'\)\.val\(''\)/s", $pinJs)
);

// ---------------------------------------------------------------------------
// 3. The schema.
// ---------------------------------------------------------------------------
$schema = $src('commons/schema.php');
$step483 = '';
// Read step 483 to the next marker or the end: a later step may follow it.
if (preg_match('/\/\/ 483\n(\$this->schema\[\] = \[.*?)(?:\n\/\/ 484\n|\z)/s', $schema, $m)) {
    $step483 = $m[1];
}
$t->check('step 483 was found', '' !== $step483);
$flat = preg_replace('/"\s*\.\s*"/', '', $step483);
$t->check(
    'step 483 adds bpSecret to bootPins as text DEFAULT NULL',
    false !== strpos($flat, 'ALTER TABLE `bootPins` ADD COLUMN `bpSecret` text DEFAULT NULL')
);
$t->check(
    'and touches no other table',
    1 === preg_match_all('/ALTER TABLE/', $flat)
    && 0 === preg_match('/CREATE TABLE|INSERT (IGNORE )?INTO|UPDATE `|DELETE FROM/', $flat)
);
$manifest = include $web . '/commons/schema-expected.php';
$bp = $manifest['tables']['bootPins'] ?? [];
$t->check(
    'the manifest has bpSecret in create and in columns',
    false !== strpos((string)($bp['create'] ?? ''), '`bpSecret` text DEFAULT NULL')
    && 'text DEFAULT NULL' === ($bp['columns']['bpSecret'] ?? '')
);

$t->finish();
