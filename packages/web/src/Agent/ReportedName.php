<?php
/**
 * The machine name the fog-agent reports, applied to the FOG host.
 *
 * PHP version 7.4+
 *
 * @category ReportedName
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Agent;

use FOG\Audit\Audit;
use FOG\Base\FOGBase;
use FOG\Items\Host;
use FOG\Managers\HostManager;

/**
 * The machine name the fog-agent reports, applied to the FOG host.
 *
 * Names flow from FOG to the machine (State::desired(), the `hostname`
 * capability). After a re-image, something else (Intune, Entra) can name the
 * machine, and the host keeps its old FOG name. When the admin turns on
 * FOG_AGENT_NAME_FROM_CLIENT, the name the agent reports at each poll renames
 * the host. A host whose Hostname Changer module is on keeps its FOG name, so
 * the two directions never loop.
 *
 * The rename writes only the name column through HostManager::update(), never
 * Host::save(): a save rewrites the MAC association and this runs on every
 * poll (the Seat::record() reason). decide() holds the whole decision and
 * touches no state, so a test can drive it without a database.
 *
 * @category ReportedName
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ReportedName extends FOGBase
{
    /**
     * The global setting that turns the feature on.
     */
    const SETTING = 'FOG_AGENT_NAME_FROM_CLIENT';

    /**
     * The audit type of every row this class writes.
     */
    const AUDIT_TYPE = 'agent.rename';

    /**
     * The name as the host stores it: trimmed, and cut at the first dot,
     * because a Linux machine may report a fully qualified name.
     *
     * @param mixed $raw the reported value
     *
     * @return string
     */
    public static function normalize($raw)
    {
        if (!is_string($raw)) {
            return '';
        }
        $parts = explode('.', trim($raw), 2);
        return trim($parts[0]);
    }

    /**
     * Whether a reported name may become the host's name: a DNS label
     * (letters, digits, inner hyphens) of at most 15 characters, the
     * NetBIOS bound. Windows and Linux machines report names of this
     * shape. Host::isHostnameSafe() also allows characters such as ! ' { }
     * that an admin may type, but a name the machine itself sets never
     * holds them, so an agent may not write them. Every name this accepts
     * also passes isHostnameSafe().
     *
     * @param string $name the normalized name
     *
     * @return bool
     */
    public static function isMachineName($name)
    {
        return is_string($name)
            && 1 === preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,13}[A-Za-z0-9])?\z/', $name);
    }

    /**
     * What a poll's reported name should do. No state is read or written.
     *
     * Returns ['do' => 'none'], ['do' => 'rename', 'name' => NAME],
     * ['do' => 'refuse', 'name' => NAME, 'reason' => TEXT], or
     * ['do' => 'unreadable', 'name' => NAME] when the taken check could not
     * read (no rename and no audit row: the caller logs it). The setting, the
     * string, the normalized name and the case-only test run first. The
     * callables are asked after them, in the order of the parameters, so a
     * poll whose name has not changed costs no query.
     *
     * @param bool     $enabled         the setting is 1
     * @param mixed    $reported        the `hostname` of the poll body
     * @param string   $current         the host's name now
     * @param callable $isDirectorySeat fn(): bool, the calling seat owns the name
     * @param callable $hasHostnameCap  fn(): bool, Hostname Changer is on
     * @param callable $adIsOn          fn(): bool, FOG manages the AD join
     * @param callable $isSafe          fn(string $name): bool
     * @param callable $isTaken         fn(string $name): ?bool, another host
     *                                  has it; null when unreadable
     *
     * @return array
     */
    public static function decide(
        $enabled,
        $reported,
        $current,
        callable $isDirectorySeat,
        callable $hasHostnameCap,
        callable $adIsOn,
        callable $isSafe,
        callable $isTaken
    ) {
        $none = ['do' => 'none'];
        if (!$enabled || !is_string($reported) || '' === trim($reported)) {
            return $none;
        }
        $name = self::normalize($reported);
        if ('' === $name) {
            return $none;
        }
        // A change of case only is not a rename.
        if (0 === strcasecmp($name, (string)$current)) {
            return $none;
        }
        if (!$isDirectorySeat()) {
            return $none;
        }
        // Hostname Changer on means FOG owns the name.
        if ($hasHostnameCap()) {
            return $none;
        }
        // AD join on in FOG: the directory code reads the host name, so FOG
        // keeps it.
        if ($adIsOn()) {
            return [
                'do' => 'refuse',
                'name' => $name,
                'reason' => 'the host has AD join on in FOG'
            ];
        }
        if (!$isSafe($name)) {
            return [
                'do' => 'refuse',
                'name' => $name,
                'reason' => 'not a valid host name'
            ];
        }
        $taken = $isTaken($name);
        // Unreadable counts as taken: no rename. Not a refusal either, since
        // nothing is known about the name.
        if (!is_bool($taken)) {
            return ['do' => 'unreadable', 'name' => $name];
        }
        if ($taken) {
            return [
                'do' => 'refuse',
                'name' => $name,
                'reason' => 'another host has that name'
            ];
        }
        return ['do' => 'rename', 'name' => $name];
    }

    /**
     * Renames the host to the name the agent reported, when the rules in
     * decide() allow it. A failure is logged and never reaches the poll.
     *
     * @param Host  $Host the principal
     * @param array $body the poll body
     *
     * @return void
     */
    public static function apply(Host $Host, array $body)
    {
        try {
            $enabled = 1 === (int)self::getSetting(self::SETTING);
            $hostID = (int)$Host->get('id');
            $current = (string)$Host->get('name');
            $decision = self::decide(
                $enabled,
                $body['hostname'] ?? null,
                $current,
                static function () use ($Host) {
                    return Seat::isDirectorySeat($Host);
                },
                static function () use ($Host) {
                    return in_array('hostname', State::capabilities($Host), true);
                },
                static function () use ($Host) {
                    return (bool)$Host->get('useAD');
                },
                static function ($name) {
                    return self::isMachineName($name);
                },
                static function ($name) use ($hostID) {
                    return self::_isTaken($name, $hostID);
                }
            );
            if ('unreadable' === $decision['do']) {
                self::logFault(
                    'agent reported name not checked for host ' . $hostID
                    . ': the host name lookup failed'
                );
                return;
            }
            if ('refuse' === $decision['do']) {
                self::_auditRefused($hostID, $current, $decision);
                return;
            }
            if ('rename' !== $decision['do']) {
                return;
            }
            $name = $decision['name'];
            if (!(new HostManager())->update(['id' => $hostID], '', ['name' => $name])) {
                self::logFault('agent reported name not stored for host ' . $hostID);
                return;
            }
            $Host->set('name', $name);
            self::_audit(
                $hostID,
                $name,
                self::_clean(sprintf('Renamed by the agent: %s -> %s', $current, $name))
            );
        } catch (\Throwable $e) {
            self::logFault('agent reported name failed: ' . $e->getMessage());
        }
    }

    /**
     * Whether another host has the name. Fails closed: null when the query
     * errors or the result cannot be read, and decide() then skips the rename.
     * (HostManager::exists() returns false on a database error, which would
     * read as "not taken".)
     *
     * @param string $name   the name
     * @param int    $hostID this host, left out of the count
     *
     * @return bool|null
     */
    private static function _isTaken($name, $hostID)
    {
        $res = self::$DB->query(
            'SELECT COUNT(*) AS `n` FROM `hosts`'
            . ' WHERE `hostName` = :n AND `hostID` <> :h',
            [],
            ['n' => (string)$name, 'h' => (int)$hostID]
        );
        if (false !== $res->error) {
            return null;
        }
        $rows = $res->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (!is_array($rows) || !isset($rows[0]['n'])) {
            return null;
        }
        return (int)$rows[0]['n'] > 0;
    }

    /**
     * Writes the audit row for a refusal, once per distinct text. The agent
     * repeats the same name on every poll, so a row on each would flood the
     * log. The row is skipped when the host's latest agent.rename row already
     * says the same thing.
     *
     * @param int    $hostID   the host
     * @param string $current  the host's name now
     * @param array  $decision the 'refuse' answer of decide()
     *
     * @return void
     */
    private static function _auditRefused($hostID, $current, array $decision)
    {
        $text = self::_clean(
            sprintf(
                'Agent reported %s; not renamed: %s',
                $decision['name'],
                $decision['reason']
            )
        );
        $res = self::$DB->query(
            'SELECT `alText` FROM `auditLog` WHERE `alType` = :t'
            . " AND `alSubjectType` = 'host' AND `alSubjectID` = :h"
            . ' ORDER BY `alID` DESC LIMIT 1',
            [],
            ['t' => self::AUDIT_TYPE, 'h' => $hostID]
        );
        if (false !== $res->error) {
            throw new \RuntimeException('agent rename audit read failed');
        }
        $rows = $res->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (is_array($rows) && count($rows) && (string)$rows[0]['alText'] === $text) {
            return;
        }
        self::_audit($hostID, $current, $text);
    }

    /**
     * Makes agent-sent text safe for a one-line audit field.
     *
     * @param string $text the text
     *
     * @return string
     */
    private static function _clean($text)
    {
        $text = (string)preg_replace('/[\x00-\x1f\x7f]/', ' ', $text);
        return substr($text, 0, Audit::MAX_DETAIL);
    }

    /**
     * One agent.rename audit row. The source is the one an authenticated
     * agent request carries (Principal::AUTH_SOURCE), as DirectoryJoin does.
     *
     * @param int    $hostID the host
     * @param string $label  the host's name for the row
     * @param string $text   what happened
     *
     * @return void
     */
    private static function _audit($hostID, $label, $text)
    {
        Audit::record(
            [
                'type' => self::AUDIT_TYPE,
                'subjectType' => 'host',
                'subjectID' => (int)$hostID,
                'subjectLabel' => (string)$label,
                'renderable' => 1,
                'text' => $text,
                'authSource' => Principal::AUTH_SOURCE
            ]
        );
    }
}
