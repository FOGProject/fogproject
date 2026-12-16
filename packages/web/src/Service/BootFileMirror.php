<?php
/**
 * A storage node's copy of the FOS kernel and init files its master verifies.
 *
 * PHP version 7.4+
 *
 * @category BootFileMirror
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Service;

use FOG\Base\FOGBase;
use FOG\Boot\FosTlsPin;
use FOG\Items\StorageNode;
use FOG\Net\ContentToken;
use FOG\Net\SiteBootFiles;
use FOG\Router\Route;

/**
 * Pulls the FOS kernel and init files that the main server wants this node to
 * serve (#2892, phase 2, decisions D11 and D12).
 *
 * The node only reads bootFileNodes: the main server writes a row per node
 * and file it wants served, and bootFile holds the SHA-256 of its own copy.
 * For each such file whose local SHA-256 differs, the node downloads it over
 * HTTPS from the main server into a private temporary file (mode 0600, in the
 * system temporary directory) and checks the SHA-256 against
 * bootFile.bfChecksum there. The download pins the main server's key (the
 * tlsPin on the storage node row at its address, as the boot menu's fogpin=
 * does) and follows no redirect. With no valid pin the pass idles and
 * downloads nothing. Only a file that matches is installed into the boot
 * directory over SFTP, as the node's own storage account: the service runs as
 * the web user, and the installer leaves the boot directory owned by the
 * storage account, the same account the Kernel Update uses. The upload goes
 * to a temporary name in that directory, gets mode 0644, and is renamed into
 * place. The installed file is hashed again. A mismatch puts the previous
 * file back when one was set aside, or removes the wrong file, so the final
 * name never keeps bytes that failed the check. A client never reads a
 * partial file, and only the main server's own (already signed) bytes ever
 * reach a client.
 *
 * It never deletes a boot file it did not just install and never signs one.
 * It touches only a plain name whose bootFile role is kernel or init. A
 * symlink at the destination (dangling or not) is replaced by the SFTP
 * rename, never written through.
 *
 * @category BootFileMirror
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class BootFileMirror extends FOGBase
{
    /**
     * The roles a node may mirror.
     *
     * @var string[]
     */
    const ROLES = ['kernel', 'init'];
    /**
     * A request slower than this many bytes per second for LOW_SPEED_TIME
     * seconds is aborted.
     *
     * @var int
     */
    const LOW_SPEED_LIMIT = 1024;
    /**
     * See LOW_SPEED_LIMIT.
     *
     * @var int
     */
    const LOW_SPEED_TIME = 60;
    /**
     * The code of the exception that says an SFTP put into the boot directory
     * failed: most often the storage account cannot write there, but a full
     * disk or a dropped session gives the same code. The first one idles the
     * pass, so the node logs one line, not one per file; the next pass retries.
     *
     * @var int
     */
    const E_DENIED = 13;

    /**
     * The seams a pass uses, each with its production default.
     *
     * @return array
     */
    private static function _io(): array
    {
        return [
            // The enabled node records of this machine. Ids and fields only:
            // a full node item opens an ssh connection (#1806).
            'localNodes' => function (): array {
                self::getIPAddress();
                $ids = (array)Route::getIds('storagenode', ['isEnabled' => 1]);
                if (!empty(self::$DB->error)) {
                    throw new \RuntimeException(_('A database read failed'));
                }
                $nodes = [];
                foreach ($ids as $id) {
                    $ips = (array)Route::getIds('storagenode', ['id' => $id], 'ip');
                    $nodeIP = (string)array_shift($ips);
                    if (!in_array(self::resolveHostname($nodeIP), self::$ips)) {
                        continue;
                    }
                    // The node's own storage account, as the Kernel Update and
                    // the snapin upload use it. The router withholds the
                    // password, so the item is read here. This machine is the
                    // node, so loading it opens no connection (#1806).
                    $node = new StorageNode((int)$id);
                    $nodes[] = [
                        'id' => (int)$id,
                        'ip' => (string)$node->get('ip'),
                        'user' => (string)$node->get('user'),
                        'pass' => (string)$node->get('pass'),
                        'port' => (int)$node->sshPort(),
                    ];
                }
                return $nodes;
            },
            // The files the main server wants these nodes to serve, each with
            // the SHA-256 and role of the main server's own copy.
            'wanted' => function (array $nodeIDs): array {
                $marks = [];
                $params = [];
                foreach (array_values($nodeIDs) as $i => $id) {
                    $marks[] = ':n' . $i;
                    $params[':n' . $i] = (int)$id;
                }
                $rows = self::$DB->query(
                    'SELECT DISTINCT `bfnName` AS name, `bfChecksum` AS sha, '
                    . '`bfRole` AS role, `bfSize` AS size FROM `bootFileNodes` '
                    . 'INNER JOIN `bootFile` ON `bfName` = `bfnName` '
                    . 'WHERE `bfnNodeID` IN (' . implode(',', $marks) . ')',
                    [],
                    $params
                )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
                if (!is_array($rows) || !empty(self::$DB->error)) {
                    throw new \RuntimeException(_('A database read failed'));
                }
                return $rows;
            },
            'dir' => function (): string {
                return BASEPATH . '/service/ipxe';
            },
            'baseUrl' => function (): string {
                // The master answers plain HTTP with a redirect to HTTPS, and
                // no redirect is followed, so the URL is HTTPS from the start.
                return ContentToken::serviceUrl(
                    'https',
                    trim((string)self::getSetting('FOG_WEB_HOST')),
                    (string)self::getSetting('FOG_WEB_ROOT'),
                    'service/ipxe/'
                );
            },
            // The pin of the main server's key, or ''. See masterPin().
            'pin' => function (): string {
                return self::masterPin((string)self::getSetting('FOG_WEB_HOST'));
            },
            // Downloads a URL into a file. Throws on any failure.
            'fetch' => function (string $url, string $to, string $pin = '', int $size = 0): void {
                self::_fetch($url, $to, $pin, $size);
            },
            // A session object of this pass alone, never the shared one: a
            // cached failed sftp handle on the shared instance would poison
            // every later pass (StorageNodeManagement clones it the same way).
            'newSsh' => function (): object {
                return clone self::$FOGSSH;
            },
            // Opens the SFTP session to this node as its storage account and
            // returns it. Throws when it cannot connect. A session that
            // connected but cannot open SFTP is closed here, because the
            // caller closes only a session this returned.
            'open' => function (array $node, callable $newSsh): object {
                $ssh = $newSsh();
                $ssh->username = $node['user'];
                $ssh->password = $node['pass'];
                $ssh->host = $node['ip'];
                // The node's own ssh port, not only FOG_SSH_PORT.
                if (!$ssh->connect('', $node['port'])) {
                    throw new \RuntimeException(_('Unable to connect to ssh'));
                }
                try {
                    $ssh->sftp();
                } catch (\Throwable $e) {
                    $ssh->disconnect();
                    throw $e;
                }
                return $ssh;
            },
            // Puts a verified local file at $dest in the boot directory over
            // the open session. Throws on any failure; the old file then
            // stays. $verify says whether the installed bytes are right.
            'install' => function (
                string $local,
                string $dest,
                $ssh = null,
                ?callable $verify = null
            ): void {
                self::installFile($ssh, $local, $dest, $verify ?? function (): bool {
                    return true;
                });
            },
            'close' => function ($ssh = null): void {
                if (is_object($ssh)) {
                    $ssh->disconnect();
                }
            },
        ];
    }

    /**
     * The pin of the main server's key, or '' when none can be trusted.
     *
     * The node's management/other/ca.cert.pem is the node's own root, not the
     * main server's, so a CA check against the main server cannot succeed.
     * The pin is the tlsPin stored on the enabled storage node row(s) at the
     * main server's address, the one the boot menu hands FOS as fogpin=
     * (FosTlsPin::kernelWeb(), #2906). For an address of this machine that is
     * this machine's own key; otherwise a pin comes only for an IP literal
     * whose rows hold exactly one valid pin. A hostname gets none, so the
     * pass idles: no DNS answer on the node decides whom it trusts.
     *
     * @param string $host the FOG_WEB_HOST value
     * @param array  $io   seams of FosTlsPin::kernelWeb()
     *
     * @return string the base64 SHA-256 pin, or ''
     */
    public static function masterPin(string $host, array $io = []): string
    {
        $host = trim($host);
        if ('' === $host) {
            return '';
        }
        $web = 'https://' . (false !== strpos($host, ':') && '[' !== $host[0] ? "[$host]" : $host) . '/';
        $got = FosTlsPin::kernelWeb($web, $io);
        $pin = 0 === strpos($got[1], ' fogpin=') ? substr($got[1], 8) : '';
        return 0 === strpos($got[0], 'https://') && FosTlsPin::isPin($pin) ? $pin : '';
    }

    /**
     * The curl options of one download. Public so a test pins them.
     *
     * HTTPS only, the main server's key pinned (the pin is the check, as in
     * the node pulls: ImagePullNodeSource, RemotePull), no redirect followed,
     * and a size limit when the size is known. The bytes are also checked
     * against the SHA-256 from the database, so the transport is a second
     * line, never the only one.
     *
     * @param string $pin  the base64 SHA-256 pin of the main server's key
     * @param int    $size the expected size in bytes, 0 when unknown
     *
     * @return array curl options, without the output file
     */
    public static function curlOptions(string $pin, int $size = 0): array
    {
        $opts = [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_PINNEDPUBLICKEY => 'sha256//' . trim($pin),
            // The pin is the check (ADR 0046): the main server's certificate
            // is signed by the installer's CA, which this node does not hold.
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_CONNECTTIMEOUT => 30,
            CURLOPT_LOW_SPEED_LIMIT => self::LOW_SPEED_LIMIT,
            CURLOPT_LOW_SPEED_TIME => self::LOW_SPEED_TIME,
        ];
        if ($size > 0) {
            $opts[CURLOPT_MAXFILESIZE] = $size + 1;
        }
        return $opts;
    }

    /**
     * Downloads a URL to a file: 200 only, no redirect, stall limits.
     *
     * @param string $url  the URL
     * @param string $to   the file to write
     * @param string $pin  the main server's key pin
     * @param int    $size the expected size in bytes, 0 when unknown
     *
     * @throws \RuntimeException on any failure
     *
     * @return void
     */
    private static function _fetch(string $url, string $to, string $pin, int $size): void
    {
        $fh = @fopen($to, 'wb');
        if (false === $fh) {
            throw new \RuntimeException(sprintf('%s: %s', _('Cannot write'), $to));
        }
        $ch = curl_init($url);
        if (false === $ch) {
            fclose($fh);
            throw new \RuntimeException(_('curl_init failed'));
        }
        curl_setopt_array($ch, self::curlOptions($pin, $size) + [CURLOPT_FILE => $fh]);
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = 0 !== curl_errno($ch) ? curl_error($ch) : '';
        curl_close($ch);
        fclose($fh);
        if ('' !== $err || 200 !== $code) {
            throw new \RuntimeException(
                sprintf('%s: %s', $url, '' !== $err ? $err : 'HTTP ' . $code)
            );
        }
    }

    /**
     * Installs a verified file over the open SFTP session.
     *
     * The upload goes to a temporary name beside the destination, so a client
     * never reads a partial file. The rename replaces the destination (a
     * symlink there is replaced, not written through). When the server's
     * rename will not replace a file, the old one moves aside, the new one
     * moves in, and the old one goes only after the installed bytes pass
     * $verify. When they fail it, the old one moves back, or the wrong file
     * is removed when there was none to move aside: the final name never
     * keeps bytes that failed the check. The check for a name that is there
     * uses lstat, so a dangling symlink counts and is moved aside too.
     *
     * @param object   $ssh    the open session
     * @param string   $local  the verified local file
     * @param string   $dest   the final path on the node
     * @param callable $verify returns whether the installed file is right
     *
     * @throws \RuntimeException on any failure; E_DENIED when the file cannot
     *                           be created in the directory at all
     *
     * @return void
     */
    public static function installFile(object $ssh, string $local, string $dest, callable $verify): void
    {
        $tmp = dirname($dest) . '/.bf-' . bin2hex(random_bytes(8));
        $fail = new \RuntimeException(sprintf('%s: %s', _('Cannot write'), $dest));
        try {
            try {
                $ssh->put($local, $tmp);
            } catch (\Throwable $e) {
                // No file can be created here: the directory is not writable
                // by the storage account (or the disk is full). Every other
                // file would fail the same way.
                throw new \RuntimeException(
                    sprintf('%s: %s (%s)', _('Cannot write'), $dest, $e->getMessage()),
                    self::E_DENIED
                );
            }
            if (!$ssh->sftp_chmod($tmp, 0644)) {
                throw $fail;
            }
            $aside = null;
            if (!$ssh->sftp_rename($tmp, $dest)) {
                // The server's rename will not replace a name that is there.
                if (false !== @$ssh->sftp_lstat($dest)) {
                    $aside = $dest . '.fogold-' . bin2hex(random_bytes(6));
                    if (!$ssh->sftp_rename($dest, $aside)) {
                        throw $fail;
                    }
                }
                if (!$ssh->sftp_rename($tmp, $dest)) {
                    if (null !== $aside) {
                        $ssh->sftp_rename($aside, $dest);
                    }
                    throw $fail;
                }
            }
            if (!$verify()) {
                // Put the previous file back, or remove the wrong one.
                $ssh->unlinkFile($dest);
                if (null !== $aside) {
                    $ssh->sftp_rename($aside, $dest);
                }
                throw new \RuntimeException(
                    sprintf(
                        '%s: %s',
                        _('The installed file does not match the main server\'s SHA-256'),
                        basename($dest)
                    )
                );
            }
            if (null !== $aside) {
                $ssh->unlinkFile($aside);
            }
        } catch (\Throwable $e) {
            // Whatever failed, no half-written temporary name stays behind.
            $ssh->unlinkFile($tmp);
            throw $e instanceof \RuntimeException
                ? $e
                : new \RuntimeException($e->getMessage());
        }
    }

    /**
     * One mirror pass.
     *
     * A failed read of the node records or of the wanted list does nothing.
     * A failed file is logged and the pass goes on with the next file.
     *
     * @param callable $say the log writer
     * @param array    $io  seams that replace the defaults: localNodes,
     *                      wanted, dir, baseUrl, fetch, newSsh, open, install,
     *                      close
     *
     * @return array idle (reason or ''), files, downloaded, failed
     */
    public static function mirror(callable $say, array $io = []): array
    {
        $io += self::_io();
        $counts = ['idle' => '', 'files' => 0, 'downloaded' => 0, 'failed' => 0];
        try {
            $nodes = (array)$io['localNodes']();
            if ([] === $nodes) {
                return $counts;
            }
            $rows = (array)$io['wanted'](array_column($nodes, 'id'));
        } catch (\Throwable $e) {
            $counts['failed']++;
            $say(sprintf('%s: %s', _('The boot file pass could not read its data'), $e->getMessage()));
            return $counts;
        }
        if ([] === $rows) {
            return $counts;
        }
        $dir = rtrim((string)$io['dir'](), '/');
        if (!is_dir($dir)) {
            $counts['idle'] = sprintf('%s: %s', _('The boot file directory is missing'), $dir);
            return $counts;
        }
        $base = (string)$io['baseUrl']();
        // 'opened' is set once the session is open; 'ssh' is what open returned.
        // 'pin' is the main server's key pin, read once before the first
        // download (null until then).
        $sess = ['opened' => false, 'ssh' => null, 'pin' => null];
        try {
            return self::_pass($say, $io, $nodes[0], $rows, $dir, $base, $counts, $sess);
        } finally {
            if ($sess['opened']) {
                try {
                    $io['close']($sess['ssh']);
                } catch (\Throwable $e) {
                    unset($e);
                }
            }
        }
    }

    /**
     * The per-file loop of a pass. The SFTP session opens before the first
     * download that is needed; one that cannot open idles the pass.
     *
     * @param callable $say    the log writer
     * @param array    $io     the seams
     * @param array    $node   the node whose storage account installs
     * @param array    $rows   the wanted files
     * @param string   $dir    the boot directory
     * @param string   $base   the base URL
     * @param array    $counts the counters
     * @param array    $sess   opened (bool), ssh (what open returned), pin
     *
     * @return array the counters
     */
    private static function _pass(
        callable $say,
        array $io,
        array $node,
        array $rows,
        string $dir,
        string $base,
        array $counts,
        array &$sess
    ): array {
        foreach ($rows as $row) {
            $name = $row['name'] ?? null;
            $sha = strtolower((string)($row['sha'] ?? ''));
            // A name that is not one plain segment, a role other than kernel
            // or init (a signed loader, rEFInd, anything else), or a hash that
            // is not a SHA-256 is never touched.
            if (!SiteBootFiles::validName($name)
                || !in_array((string)($row['role'] ?? ''), self::ROLES, true)
                || 1 !== preg_match('/^[0-9a-f]{64}$/', $sha)
            ) {
                continue;
            }
            $counts['files']++;
            $dest = $dir . '/' . $name;
            // hash_file() reads through a symlink. A link whose target
            // already holds the right bytes is left alone.
            if (is_file($dest)
                && hash_equals($sha, (string)hash_file('sha256', $dest))
            ) {
                continue;
            }
            $tmp = '';
            try {
                // Not in the boot directory: this process cannot write there.
                // tempnam() makes the file 0600, private to this process.
                $tmp = (string)tempnam(sys_get_temp_dir(), '.bf');
                if ('' === $tmp || !is_file($tmp)) {
                    throw new \RuntimeException(
                        sprintf('%s: %s', _('Cannot write'), sys_get_temp_dir())
                    );
                }
                if (!$sess['opened']) {
                    try {
                        $sess['ssh'] = $io['open']($node, $io['newSsh']);
                    } catch (\Throwable $e) {
                        // Logged once by the caller, as an idle reason.
                        $counts['idle'] = sprintf(
                            '%s: %s',
                            _('The boot file pass cannot reach this node over SSH'),
                            $e->getMessage()
                        );
                        $counts['files']--;
                        return $counts;
                    }
                    $sess['opened'] = true;
                }
                if (null === $sess['pin']) {
                    $sess['pin'] = (string)$io['pin']();
                    if (!FosTlsPin::isPin($sess['pin'])) {
                        // No download without the main server's key pin.
                        $counts['idle'] = _('The boot file pass has no pin for the main server');
                        $counts['files']--;
                        return $counts;
                    }
                }
                $io['fetch'](
                    $base . rawurlencode($name),
                    $tmp,
                    $sess['pin'],
                    max(0, (int)($row['size'] ?? 0))
                );
                if (!hash_equals($sha, (string)hash_file('sha256', $tmp))) {
                    throw new \RuntimeException(
                        sprintf('%s: %s', _('The download does not match the main server\'s SHA-256'), $name)
                    );
                }
                // The installed file is world-readable: the check reads back
                // what a client will read. The install puts the previous file
                // back, or removes the wrong one, when the check fails.
                $verify = function () use ($sha, $dest): bool {
                    return hash_equals($sha, (string)@hash_file('sha256', $dest));
                };
                $io['install']($tmp, $dest, $sess['ssh'], $verify);
                // A seam that skipped the check still cannot count a wrong file.
                if (!$verify()) {
                    throw new \RuntimeException(
                        sprintf('%s: %s', _('The installed file does not match the main server\'s SHA-256'), $name)
                    );
                }
                $counts['downloaded']++;
                $say(sprintf('%s %s', _('Boot file mirrored'), $name));
            } catch (\Throwable $e) {
                if (self::E_DENIED === $e->getCode()) {
                    // The storage account cannot write here: every file would
                    // fail the same way, so idle with one line.
                    $counts['idle'] = sprintf(
                        '%s: %s',
                        _('The boot file pass cannot write to the boot directory as the storage account'),
                        $e->getMessage()
                    );
                    $counts['files']--;
                    return $counts;
                }
                $counts['failed']++;
                $say(sprintf('%s: %s', $name, $e->getMessage()));
            } finally {
                if ('' !== $tmp) {
                    @unlink($tmp);
                }
            }
        }
        return $counts;
    }
}
