<?php
/**
 * Explicit installed software removal through host software assignments.
 *
 * PHP version 7.4+
 *
 * @category Software
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Assign;

use FOG\Base\FOGBase;
use FOG\Items\Snapin;
use FOG\Items\Software;

/**
 * Keeps inventory observations and persistent package suggestions separate
 * from the host's desired state.
 */
class InstalledSoftwareRemoval extends FOGBase
{
    /**
     * The minimum released agent with the backend and its enforced OS boundary.
     * Chocolatey can bootstrap itself for an Absent entry, so it is excluded.
     */
    private const BACKENDS = [
        'winget' => ['windows', '0.1.29'],
        'flatpak' => ['linux', '0.1.22'],
        'snap' => ['linux', '0.1.22'],
        Software::BACKEND_SNAPIN => ['windows', '0.1.45']
    ];

    /**
     * Load one open observation of this host and the matching agent version.
     *
     * @param int  $hostID the host
     * @param int  $rowID  the observation
     * @param bool $lock   keep the observation and seat stable until commit
     *
     * @return array
     */
    public static function observation(int $hostID, int $rowID, bool $lock = false): array
    {
        $rows = self::_query(
            'SELECT `hsName` AS name, `hsSource` AS source, `hsOS` AS os, '
            . '`haVersion` AS agentVersion '
            . 'FROM `hostSoftware` LEFT JOIN `hostAgents` '
            . 'ON `haHostID` = `hsHostID` AND `haOS` = `hsOS` '
            . 'WHERE `hsHostID` = :host AND `hsID` = :row AND `hsRemovedAt` IS NULL'
            . ($lock ? ' FOR UPDATE' : ''),
            ['host' => $hostID, 'row' => $rowID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (empty($rows)) {
            throw new \DomainException(_('That installed software record is no longer available for this host.'), 404);
        }
        return $rows[0];
    }

    /**
     * Return a saved suggestion. Callers must still validate its eligibility.
     *
     * @param array $observation an open inventory row
     *
     * @return int
     */
    public static function suggestion(array $observation): int
    {
        $rows = self::_query(
            'SELECT `ismSoftwareID` FROM `installedSoftwareMappings` '
            . 'WHERE `ismSource` = :source AND `ismName` = :name',
            ['source' => $observation['source'], 'name' => $observation['name']]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        return (int)($rows[0]['ismSoftwareID'] ?? 0);
    }

    /**
     * Explain why a host-wide Absent entry cannot safely remove this observation.
     *
     * @param Software $entry       the selected catalog entry
     * @param array    $observation an open inventory row and its agent version
     *
     * @return string|null
     */
    public static function refusal(Software $entry, array $observation): ?string
    {
        if (!$entry->isValid() || !$entry->get('isEnabled')) {
            return _('This software package is unavailable or disabled.');
        }
        $backend = (string)$entry->get('backend') ?: Software::DEFAULT_BACKEND;
        if (Software::DEFAULT_BACKEND === $backend) {
            return _('Chocolatey removal requires an agent that skips bootstrap for Absent packages.');
        }
        $sourceOS = ['registry' => 'windows', 'dpkg' => 'linux', 'rpm' => 'linux'];
        $os = (string)$observation['os'];
        if ('' === trim((string)($observation['name'] ?? ''))
            || !isset($sourceOS[$observation['source']])
            || $sourceOS[$observation['source']] !== $os
        ) {
            return _('The inventory source and operating system do not identify a supported agent seat.');
        }
        if (!isset(self::BACKENDS[$backend]) || self::BACKENDS[$backend][0] !== $os) {
            return _('This software backend cannot remove packages on the reported operating system.');
        }
        if (Software::BACKEND_SNAPIN === $backend) {
            $type = (string)$entry->get('detectType');
            $value = trim((string)$entry->get('detectValue'));
            if (!in_array($type, ['registry', 'fileversion', 'msi'], true)) {
                return _('The uninstall snapin requires a detection rule that runs on Windows only.');
            }
            if ('' === $value
                || ('registry' === $type && !preg_match('~^(HKLM|HKEY_LOCAL_MACHINE)\\\\.+\\\\[^\\\\]*$~iD', $value))
                || ('msi' === $type && !preg_match('/^\{[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\}$/iD', $value))
            ) {
                return _('The software package has an invalid detection rule.');
            }
            $snapin = new Snapin((int)$entry->get('uninstallSnapin'));
            if (!$snapin->isValid() || !$snapin->get('isEnabled')) {
                return _('The software package needs an enabled uninstall snapin.');
            }
            if ($os !== (string)$snapin->get('os')) {
                return _('The uninstall snapin must be limited to the reported operating system.');
            }
        }
        $version = ltrim((string)$observation['agentVersion'], 'v');
        if (!preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D', $version)
            || version_compare($version, self::BACKENDS[$backend][1], '<')
        ) {
            return _('The reporting agent seat does not have a supported release for this backend.');
        }
        if ($entry->get('stopSnapins')) {
            return _('This software package can block snapin tasks on another agent seat.');
        }
        return null;
    }

    /**
     * Save the explicit host override and suggestion together.
     *
     * @param int $hostID     the host
     * @param int $rowID      the inventory row
     * @param int $softwareID the selected catalog entry
     *
     * @return void
     */
    public static function remove(int $hostID, int $rowID, int $softwareID): void
    {
        self::$DB->transaction(static function () use ($hostID, $rowID, $softwareID) {
            self::_query(
                'SELECT `hostID` FROM `hosts` WHERE `hostID` = :host FOR UPDATE',
                ['host' => $hostID]
            );
            $observation = self::observation($hostID, $rowID, true);
            self::_query(
                'SELECT `swID` FROM `software` WHERE `swID` = :software FOR UPDATE',
                ['software' => $softwareID]
            );
            $entry = new Software($softwareID);
            $refusal = self::refusal($entry, $observation);
            if (null !== $refusal) {
                throw new \DomainException($refusal, 422);
            }
            self::_query(
                'INSERT INTO `softwareAssoc` (`swaHostID`, `swaSoftwareID`, `swaState`) '
                . "VALUES (:host, :software, 'absent') ON DUPLICATE KEY UPDATE `swaState` = 'absent'",
                ['host' => $hostID, 'software' => $softwareID]
            );
            $resolved = array_column(Resolver::resolveSoftwareDetail([$hostID])[$hostID], 'effective', 'id');
            if ('absent' !== ($resolved[$softwareID] ?? null)) {
                throw new \DomainException(
                    _('Another software assignment takes precedence for this package. Edit the host Software assignments first.'),
                    409
                );
            }
            self::_query(
                'INSERT INTO `installedSoftwareMappings` (`ismSource`, `ismName`, `ismSoftwareID`) '
                . 'VALUES (:source, :name, :software) ON DUPLICATE KEY UPDATE `ismSoftwareID` = :replacement',
                [
                    'source' => $observation['source'],
                    'name' => $observation['name'],
                    'software' => $softwareID,
                    'replacement' => $softwareID
                ]
            );
        });
    }

    /**
     * Execute a bound statement and fail closed on database errors.
     *
     * @param string $sql the statement
     * @param array  $bind its named parameters
     *
     * @return \FOG\Db\PDODB
     */
    private static function _query(string $sql, array $bind)
    {
        $result = self::$DB->query($sql, [], $bind);
        if (false !== $result->error) {
            throw new \RuntimeException('Installed software removal query failed');
        }
        return $result;
    }
}
