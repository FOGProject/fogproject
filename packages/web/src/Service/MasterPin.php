<?php
/**
 * A master writes the pin of its own web key to its storage node records.
 *
 * PHP version 7.4+
 *
 * @category MasterPin
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Service;

use FOG\Base\FOGBase;
use FOG\Boot\FosTlsPin;
use FOG\Net\ContentToken;

/**
 * A master writes the pin of its own web key to its storage node records
 * (ADR 0046, step 2).
 *
 * A node that pulls an image over HTTPS checks the master's certificate
 * against the master record's tlsPin. A master on the main server never calls
 * service/nodecert.php, so nothing else writes that pin. The trust chain: a
 * node already trusts the database it reads with the storage account, and the
 * master writes its own key's pin there.
 *
 * The replicator calls refresh() at the start of each cycle with the master
 * records it serves. A record gets the live pin only when all hold:
 *
 *  - its ip is an IP literal, not a host name (a name can resolve differently
 *    on the master and on a node) and not a loopback address;
 *  - the address is on this machine;
 *  - the live pin of the key served at that address has the shape of a pin;
 *  - the pin differs from the stored one.
 *
 * @category MasterPin
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class MasterPin extends FOGBase
{
    /**
     * Writes the live pin to each master record that qualifies.
     *
     * @param array $nodes the master records (id, name, ip, webroot, tlsPin)
     * @param array $io    seams: isLocal, livePin, write (returns bool), log
     *
     * @return int how many records were written
     */
    public static function refresh(array $nodes, array $io = []): int
    {
        $io += self::defaultIo();
        $written = 0;
        foreach ($nodes as $node) {
            $ip = trim((string)($node->ip ?? ''));
            if (!filter_var($ip, FILTER_VALIDATE_IP)
                || FosTlsPin::isLoopback($ip)
                || !$io['isLocal']($ip)
            ) {
                continue;
            }
            $pin = (string)$io['livePin'](
                ContentToken::urlFor($ip, (string)($node->webroot ?? ''))
            );
            if (!FosTlsPin::isPin($pin)) {
                continue;
            }
            $old = (string)($node->tlsPin ?? '');
            if ($pin === $old) {
                continue;
            }
            $name = addcslashes((string)($node->name ?? ''), "\0..\37\177");
            if (!$io['write']((int)$node->id, $pin)) {
                // A node whose report the main server refused or did not
                // get. The next cycle derives the pin again.
                $io['log'](sprintf(_('Pin of %s not updated'), $name));
                continue;
            }
            $written++;
            if ('' !== $old) {
                $io['log'](sprintf(_('Pin of %s updated'), $name));
            }
        }
        return $written;
    }
    /**
     * The default seams: this machine's addresses, the served key, a
     * narrow UPDATE of the pin column and the replicator log. The write
     * seam returns true when the pin was stored. On the main server it
     * updates the column; on a storage node it posts the pin to the main
     * server, which may refuse it or be out of reach.
     *
     * @return array
     */
    public static function defaultIo(): array
    {
        return [
            'isLocal' => function (string $ip): bool {
                return FosTlsPin::isLocalAddress($ip);
            },
            'livePin' => function (string $url): string {
                return FosTlsPin::localPin($url);
            },
            // One column, not a StorageNode save(): the record's other
            // fields are the admin's. A storage node has no right to write
            // the table (#2987, ADR 0061), so it reports the pin to the main
            // server, which checks that the record is one of its own.
            'write' => function (int $id, string $pin): bool {
                if (FOGService::onStorageNodeInstall()) {
                    return (new ApiArchiveWrites([$id]))->pin($id, $pin);
                }
                return self::$DB->link()->prepare(
                    'UPDATE `nfsGroupMembers` SET `ngmTlsPin` = ? WHERE `ngmID` = ?'
                )->execute([$pin, $id]);
            },
            'log' => function (string $line): void {
                FOGService::outall(' * ' . $line);
            },
        ];
    }
}
