<?php
/**
 * The key a storage node signs its reports with, and the master's store of it.
 *
 * PHP version 7.4+
 *
 * @category NodeIdentity
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

use FOG\Base\FOGBase;

/**
 * A storage node proves who it is with its own EC P-256 key (#2974, ADR 0059).
 *
 * The node writes the key once, root-only, under the PKI tree. The master
 * keeps the public half in `nodeIdentities`, a table the fogstorage database
 * user cannot write. A node signs each report with ECDSA over
 *
 *   nodereport LF POST LF <path> LF <time> LF <nonce> LF sha256hex(<body>)
 *
 * and the master accepts it only inside TIME_WINDOW seconds, once per nonce
 * (`nodeReportNonces`). The fingerprint is the SHA-256 of the DER public key,
 * in lowercase hex. It names the key in the X-FOG-Node-Key header.
 *
 * Enrollment: the first key for a node record is trusted (TOFU). A different
 * key for a record that holds one is stored as pending, and an admin approves
 * it on the storage node page. A pending key signs nothing.
 *
 * @category NodeIdentity
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NodeIdentity extends FOGBase
{
    /**
     * The seconds a signed time may differ from the master's clock, and how
     * long a nonce is kept.
     *
     * @var int
     */
    const TIME_WINDOW = 300;
    /**
     * The only curve a node key may use.
     *
     * @var string
     */
    const CURVE = 'prime256v1';
    /**
     * The key file of a node, under the PKI root: FOG_PKI_DIR carries the
     * installer's own PKI_root_dir (fogpaths.php), so a custom root is
     * followed. packages/pki/node-cert-request.sh writes the same path.
     *
     * @return string
     */
    public static function keyFile(): string
    {
        $root = defined('FOG_PKI_DIR') ? (string)FOG_PKI_DIR : '/etc/fog/pki';
        return rtrim($root, '/') . '/node/identity.key';
    }

    /**
     * The string a node signs.
     *
     * @param string $path  The URL path of the request.
     * @param int    $time  The unix time of the request.
     * @param string $nonce 64 hex characters.
     * @param string $body  The request body.
     *
     * @return string
     */
    public static function canonical($path, $time, $nonce, $body)
    {
        return "nodereport\nPOST\n" . $path . "\n" . (int)$time . "\n"
            . $nonce . "\n" . hash('sha256', (string)$body);
    }

    /**
     * Makes a key pair and writes the private key to a file, mode 0600. An
     * existing readable key is kept: the call changes nothing then.
     *
     * @param string|null $file The key file; null is keyFile().
     *
     * @return string|null The public key PEM, or null when it cannot be made.
     */
    public static function ensureKey($file = null)
    {
        $file = $file ?? self::keyFile();
        $pub = self::publicKeyOf($file);
        if (null !== $pub) {
            return $pub;
        }
        $key = openssl_pkey_new(
            ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => self::CURVE]
        );
        if (false === $key || !openssl_pkey_export($key, $pem)) {
            return null;
        }
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
            return null;
        }
        // The file is created 0600 before any byte goes in.
        $old = umask(0177);
        $tmp = $file . '.tmp' . getmypid();
        $ok = false !== file_put_contents($tmp, $pem);
        umask($old);
        if (!$ok || !@rename($tmp, $file)) {
            @unlink($tmp);
            return null;
        }
        @chmod($file, 0600);
        return self::publicKeyOf($file);
    }

    /**
     * The public key PEM of a private key file.
     *
     * @param string|null $file The key file; null is keyFile().
     *
     * @return string|null null when there is no readable EC key
     */
    public static function publicKeyOf($file = null)
    {
        $file = $file ?? self::keyFile();
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }
        $key = openssl_pkey_get_private((string)file_get_contents($file));
        if (false === $key) {
            return null;
        }
        $details = openssl_pkey_get_details($key);
        return is_array($details) && self::_isP256($details) ? (string)$details['key'] : null;
    }

    /**
     * Is a string 64 lowercase hex characters, the shape of a fingerprint?
     *
     * @param string $value The string.
     *
     * @return bool
     */
    public static function isFingerprint(string $value): bool
    {
        return 1 === preg_match('/^[0-9a-f]{64}$/', $value);
    }

    /**
     * Is a PEM public key an EC P-256 key?
     *
     * @param string $pem The key.
     *
     * @return bool
     */
    public static function isValidPublicKey($pem)
    {
        $key = @openssl_pkey_get_public((string)$pem);
        if (false === $key) {
            return false;
        }
        $details = openssl_pkey_get_details($key);
        return is_array($details) && self::_isP256($details);
    }

    /**
     * The fingerprint of a PEM public key: SHA-256 of its DER, lowercase hex.
     *
     * @param string $pem The key.
     *
     * @return string '' when it is not a P-256 key
     */
    public static function fingerprint($pem)
    {
        if (!self::isValidPublicKey($pem)) {
            return '';
        }
        $body = preg_replace('/-----[A-Z ]+-----|\s+/', '', (string)$pem);
        $der = base64_decode((string)$body, true);
        return false === $der ? '' : hash('sha256', $der);
    }

    /**
     * Signs a report.
     *
     * @param string $file  The key file.
     * @param string $path  The URL path.
     * @param int    $time  The unix time.
     * @param string $nonce 64 hex characters.
     * @param string $body  The body.
     *
     * @return string|null base64 signature, or null when it cannot sign
     */
    public static function sign($file, $path, $time, $nonce, $body)
    {
        if (!is_readable($file)) {
            return null;
        }
        $key = openssl_pkey_get_private((string)file_get_contents($file));
        if (false === $key
            || !openssl_sign(
                self::canonical($path, $time, $nonce, $body),
                $sig,
                $key,
                OPENSSL_ALGO_SHA256
            )
        ) {
            return null;
        }
        return base64_encode($sig);
    }

    /**
     * Checks a signature against a PEM public key.
     *
     * @param string $pem    The public key.
     * @param string $path   The URL path.
     * @param int    $time   The unix time.
     * @param string $nonce  64 hex characters.
     * @param string $body   The body.
     * @param string $b64sig The signature, base64.
     *
     * @return bool
     */
    public static function verify($pem, $path, $time, $nonce, $body, $b64sig)
    {
        $sig = base64_decode((string)$b64sig, true);
        $key = @openssl_pkey_get_public((string)$pem);
        if (false === $sig || '' === $sig || false === $key) {
            return false;
        }
        return 1 === openssl_verify(
            self::canonical($path, $time, $nonce, $body),
            $sig,
            $key,
            OPENSSL_ALGO_SHA256
        );
    }

    /**
     * Signs a text with the node key (a node's pull of an image, #2998). The
     * text starts with "content", never "nodereport", so a pull signature is
     * no report signature.
     *
     * @param string $file The key file.
     * @param string $text The text.
     *
     * @return string|null base64 signature, or null when it cannot sign
     */
    public static function signText($file, $text)
    {
        if (!is_readable($file)) {
            return null;
        }
        $key = openssl_pkey_get_private((string)file_get_contents($file));
        if (false === $key || !openssl_sign((string)$text, $sig, $key, OPENSSL_ALGO_SHA256)) {
            return null;
        }
        return base64_encode($sig);
    }

    /**
     * Checks a signature of signText() against a PEM public key.
     *
     * @param string $pem    The public key.
     * @param string $text   The text.
     * @param string $b64sig The signature, base64.
     *
     * @return bool
     */
    public static function verifyText($pem, $text, $b64sig)
    {
        $sig = base64_decode((string)$b64sig, true);
        $key = @openssl_pkey_get_public((string)$pem);
        if (false === $sig || '' === $sig || false === $key || !self::isValidPublicKey($pem)) {
            return false;
        }
        return 1 === openssl_verify((string)$text, $sig, $key, OPENSSL_ALGO_SHA256);
    }

    /**
     * A fresh nonce: 64 hex characters.
     *
     * @return string
     */
    public static function newNonce()
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * Stores a key for node records. The first key of a record is approved
     * at once. The same key again changes nothing. A different key is stored
     * as the record's pending key.
     *
     * @param int[]  $nodeIDs The node records at the caller's address.
     * @param string $pem     The public key.
     *
     * @return string 'approved' when every record holds this key as approved,
     *                'pending' when one record waits for an admin, '' when the
     *                key is not usable
     */
    public static function enroll(array $nodeIDs, $pem)
    {
        $fp = self::fingerprint($pem);
        if ('' === $fp || count($nodeIDs) < 1) {
            return '';
        }
        $pem = (string)$pem;
        $db = self::$DB->link();
        $state = 'approved';
        foreach (array_unique(array_map('intval', $nodeIDs)) as $id) {
            $st = $db->prepare(
                'SELECT `niFingerprint`, `niPendingFingerprint` FROM `nodeIdentities`'
                . ' WHERE `niNodeID` = ?'
            );
            $st->execute([$id]);
            $row = $st->fetch(\PDO::FETCH_ASSOC);
            // The link is unbuffered: drain the statement before the next query.
            $st->closeCursor();
            if (false === $row) {
                // INSERT IGNORE: two first requests race, and one wins. The
                // loser reads the winner's row on its next call.
                $db->prepare(
                    'INSERT IGNORE INTO `nodeIdentities`'
                    . ' (`niNodeID`, `niPublicKey`, `niFingerprint`, `niApprovedAt`)'
                    . ' VALUES (?, ?, ?, NOW())'
                )->execute([$id, $pem, $fp]);
                $st->execute([$id]);
                $row = $st->fetch(\PDO::FETCH_ASSOC);
                $st->closeCursor();
            }
            if (false === $row || $fp === (string)$row['niFingerprint']) {
                continue;
            }
            if ($fp !== (string)$row['niPendingFingerprint']) {
                $db->prepare(
                    'UPDATE `nodeIdentities` SET `niPendingKey` = ?,'
                    . ' `niPendingFingerprint` = ? WHERE `niNodeID` = ?'
                )->execute([$pem, $fp, $id]);
            }
            $state = 'pending';
        }
        return $state;
    }

    /**
     * Approves the pending key of a node record: it becomes the key. Only the
     * key the admin saw is approved: a different key that arrived since waits.
     * The SSH host keys go: the old node key signed them (NodeSshHostKeys). So
     * do the accepted and offered keys beside them
     * (SshKnownKeys::forgetForApproval()).
     *
     * It checks no permission. A caller that acts for a user asks for full
     * access when SshKnownKeys::lockReports() says that the node has reported
     * keys, in the same transaction (ADR 0059, D3).
     *
     * @param int    $nodeID      The node record.
     * @param string $fingerprint The fingerprint of the pending key.
     *
     * @return bool true when that pending key was approved
     */
    public static function approvePending($nodeID, $fingerprint)
    {
        SshKnownKeys::forgetForApproval((int)$nodeID, (string)$fingerprint);
        $st = self::$DB->link()->prepare(
            'UPDATE `nodeIdentities` SET `niPublicKey` = `niPendingKey`,'
            . ' `niFingerprint` = `niPendingFingerprint`, `niPendingKey` = NULL,'
            . ' `niPendingFingerprint` = NULL, `niApprovedAt` = NOW(), `niSshHostKeys` = NULL'
            . ' WHERE `niNodeID` = ? AND `niPendingKey` IS NOT NULL'
            . ' AND `niPendingFingerprint` = ?'
        );
        $st->execute([(int)$nodeID, (string)$fingerprint]);
        return $st->rowCount() > 0;
    }

    /**
     * The key state of a node record.
     *
     * @param int $nodeID The node record.
     *
     * @return array ['state' => 'pending' (a key waits for approval),
     *               'enrolled' or 'none', 'fingerprint' => the approved
     *               key's, 'pending' => the waiting key's, '' for none,
     *               'hasHostKeys' => the node reported its SSH host keys]
     */
    public static function stateOf($nodeID)
    {
        $st = self::$DB->link()->prepare(
            'SELECT `niFingerprint`, `niPendingFingerprint`, `niSshHostKeys` FROM `nodeIdentities`'
            . ' WHERE `niNodeID` = ?'
        );
        $st->execute([(int)$nodeID]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        $st->closeCursor();
        if (false === $row) {
            return ['state' => 'none', 'fingerprint' => '', 'pending' => '', 'hasHostKeys' => false];
        }
        return [
            'state' => null === $row['niPendingFingerprint'] ? 'enrolled' : 'pending',
            'fingerprint' => (string)$row['niFingerprint'],
            'pending' => (string)$row['niPendingFingerprint'],
            'hasHostKeys' => '' !== trim((string)$row['niSshHostKeys'])
        ];
    }

    /**
     * The approved key for a fingerprint, and the node records it is bound to.
     * A pending key is never found here.
     *
     * @param string $fingerprint 64 hex characters.
     *
     * @return array|null ['key' => PEM, 'nodeIDs' => int[]], or null
     */
    public static function lookup($fingerprint)
    {
        if (!self::isFingerprint((string)$fingerprint)) {
            return null;
        }
        $st = self::$DB->link()->prepare(
            'SELECT `niNodeID`, `niPublicKey` FROM `nodeIdentities`'
            . ' WHERE `niFingerprint` = ? ORDER BY `niNodeID`'
        );
        $st->execute([(string)$fingerprint]);
        $rows = $st->fetchAll(\PDO::FETCH_ASSOC);
        $st->closeCursor();
        if (count($rows) < 1) {
            return null;
        }
        return [
            'key' => (string)$rows[0]['niPublicKey'],
            'nodeIDs' => array_map('intval', array_column($rows, 'niNodeID'))
        ];
    }

    /**
     * The node records that are bound to the same approved key as one of
     * these. One key is one machine.
     *
     * @param int[] $nodeIDs The node records.
     *
     * @return int[] The lowest first; empty when none has a key
     */
    public static function sameKey(array $nodeIDs): array
    {
        if (count($nodeIDs) < 1) {
            return [];
        }
        $st = self::$DB->link()->prepare(
            'SELECT DISTINCT b.`niNodeID` FROM `nodeIdentities` a'
            . ' JOIN `nodeIdentities` b ON b.`niFingerprint` = a.`niFingerprint`'
            . ' WHERE a.`niNodeID` IN (' . implode(',', array_fill(0, count($nodeIDs), '?')) . ')'
            . ' ORDER BY b.`niNodeID`'
        );
        $st->execute(array_values($nodeIDs));
        $ids = array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN));
        $st->closeCursor();
        return $ids;
    }

    /**
     * Records a nonce. False when it was used already: a replay.
     *
     * Rows older than the window are removed first, by their signed time: a
     * nonce stays until the request it came with cannot pass the time check.
     *
     * @param string $nonce       64 hex characters.
     * @param string $fingerprint The key.
     * @param int    $time        The signed time.
     * @param int    $now         The master's time.
     *
     * @return bool true when the nonce is new
     */
    public static function useNonce($nonce, $fingerprint, $time, $now)
    {
        $db = self::$DB->link();
        $db->prepare('DELETE FROM `nodeReportNonces` WHERE `nrnTime` < ?')
            ->execute([max(0, (int)$now - self::TIME_WINDOW - 1)]);
        $st = $db->prepare(
            'INSERT IGNORE INTO `nodeReportNonces` (`nrnNonce`, `nrnFingerprint`, `nrnTime`)'
            . ' VALUES (?, ?, ?)'
        );
        $st->execute([(string)$nonce, (string)$fingerprint, max(0, (int)$time)]);
        return 1 === $st->rowCount();
    }

    /**
     * Proves a request signed with a node's report key: the shape of each
     * header, the time window, an approved key, the signature, and a nonce
     * not used before. The nonce is taken last, after the signature, so a
     * stranger cannot fill the table.
     *
     * @param string $fp    The X-FOG-Node-Key header.
     * @param string $time  The X-FOG-Node-Time header.
     * @param string $nonce The X-FOG-Node-Nonce header.
     * @param string $sig   The X-FOG-Node-Sig header.
     * @param string $path  The URL path of the request.
     * @param string $body  The raw body.
     * @param int    $now   The master's unix time.
     *
     * @return array|null lookup()'s ['key', 'nodeIDs'] for the key, or null
     *                    for any refusal
     */
    public static function authenticate($fp, $time, $nonce, $sig, $path, $body, $now)
    {
        if (!self::isFingerprint((string)$fp)
            || !self::isFingerprint((string)$nonce)
            || 1 !== preg_match('/^[0-9]{1,12}$/', (string)$time)
            || '' === (string)$sig
            || abs((int)$now - (int)$time) > self::TIME_WINDOW
        ) {
            return null;
        }
        // Only an approved key is found. A pending key signs nothing.
        $known = self::lookup($fp);
        if (null === $known
            || !self::verify($known['key'], $path, (int)$time, $nonce, $body, $sig)
            || !self::useNonce($nonce, $fp, (int)$time, (int)$now)
        ) {
            return null;
        }
        return $known;
    }

    /**
     * Is a details array from openssl that of an EC P-256 key?
     *
     * @param array $details The openssl_pkey_get_details() answer.
     *
     * @return bool
     */
    private static function _isP256(array $details)
    {
        return OPENSSL_KEYTYPE_EC === ($details['type'] ?? null)
            && self::CURVE === ($details['ec']['curve_name'] ?? '');
    }
}
