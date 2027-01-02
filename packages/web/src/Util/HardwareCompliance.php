<?php
/**
 * Hardware compliance profiles and report data.
 *
 * PHP version 7.4+
 */

namespace FOG\Util;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Items\Group;
use FOG\Router\V2Name;
use FOG\Service\NodeWrites;

/**
 * Native policy storage and scope-filtered report inputs.
 */
final class HardwareCompliance extends FOGBase
{
    const HOST_BATCH = 250;
    const HOST_COLUMNS = 'h.hostID, h.hostName, h.hostHardwareModelID,'
        . ' h.hostSbState, h.hostSbStateTime, h.hostReplacedTime';
    const TARGETS = [
        'group' => ['groups', 'groupID', 'groupName', 'hardwareComplianceGroups'],
        'hardwaremodel' => ['hardwareModels', 'hwmID', 'hwmName', 'hardwareComplianceModels']
    ];

    public static function canEdit(): bool
    {
        return !NodeWrites::active() && Authorization::can('hardwaremodel.edit')
            && null === Authorization::scopedObjectIDs('host')
            && null === Authorization::scopedObjectIDs('group')
            && null === Authorization::scopedObjectIDs('hardwaremodel');
    }

    public static function canAssign(string $type): bool
    {
        return !NodeWrites::active() && isset(self::TARGETS[$type])
            && Authorization::can($type . '.edit')
            && ('group' === $type || self::canEdit());
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function rows(string $sql, array $params = []): array
    {
        $result = self::$DB->query($sql, [], self::bind($params));
        if (false !== $result->error) {
            throw new \RuntimeException(_('Hardware compliance data could not be read.'), 503);
        }
        $rows = $result->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        return is_array($rows) ? $rows : [];
    }

    /**
     * PDODB passes positional keys directly to PDO::bindValue().
     */
    private static function bind(array $values): array
    {
        return $values ? array_combine(range(1, count($values)), $values) : [];
    }

    private static function write(string $sql, array $values): void
    {
        self::$DB->query($sql, [], self::bind($values));
    }

    private static function scope(string $type, string $column): string
    {
        return Authorization::scopedObjectWhere($type, $column) ?? '1=1';
    }

    public static function targets(string $type): array
    {
        if (!isset(self::TARGETS[$type]) || !Authorization::can($type . '.view')) {
            return [];
        }
        [$table, $id, $name] = self::TARGETS[$type];
        return self::rows(
            "SELECT `$id` AS id, `$name` AS name FROM `$table` WHERE "
            . self::scope($type, "`$id`") . ' ORDER BY name, id'
        );
    }

    private static function requireTarget(string $type, int $id): void
    {
        [$table, $column] = self::TARGETS[$type];
        if (!Authorization::can($type . '.view')
            || !self::rows(
                "SELECT `$column` FROM `$table` WHERE `$column` = ? AND "
                . self::scope($type, "`$column`"),
                [$id]
            )
        ) {
            throw new \RuntimeException(_('A referenced object does not exist.'), 404);
        }
    }

    public static function profiles(): array
    {
        $visibility = [];
        foreach (self::TARGETS as $type => [$table, $id, , $link]) {
            if (Authorization::can($type . '.view')) {
                $visibility[] = "EXISTS (SELECT 1 FROM `$link` m JOIN `$table` t ON t.`$id` = m.hcaTargetID"
                    . ' WHERE m.hcaProfileID = p.hcpID AND ' . self::scope($type, "t.`$id`") . ')';
            }
        }
        $where = self::canEdit() ? '1=1' : implode(' OR ', $visibility ?: ['1=0']);
        return self::rows(
            'SELECT p.hcpID AS id, p.hcpName AS name, p.hcpRevision AS revision, r.hcrRules AS rules'
            . ' FROM hardwareComplianceProfiles p JOIN hardwareComplianceRevisions r'
            . ' ON r.hcrProfileID = p.hcpID AND r.hcrRevision = p.hcpRevision'
            . " WHERE $where ORDER BY p.hcpName, p.hcpID"
        );
    }

    public static function profileRules(array $profile): array
    {
        $document = json_decode((string)$profile['rules'], true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($document) || 1 !== ($document['schemaVersion'] ?? null)) {
            throw new \RuntimeException(_('This hardware compliance rule format is unsupported.'), 503);
        }
        return HardwareComplianceRules::validate($document['alternatives'] ?? null);
    }

    public static function save(int $id, int $revision, string $name, array $alternatives): int
    {
        if (!self::canEdit()) {
            throw new \RuntimeException(_('You cannot edit hardware compliance profiles.'), 403);
        }
        $name = HardwareComplianceRules::name($name);
        $rules = HardwareComplianceRules::validate($alternatives);
        return self::$DB->transaction(static function () use ($id, $revision, $name, $rules): int {
            self::lockPolicies();
            if (self::rows('SELECT hcpID FROM hardwareComplianceProfiles WHERE hcpName = ? AND hcpID <> ?', [$name, $id])) {
                throw new \RuntimeException(_('A profile with this name already exists.'), 409);
            }
            if ($id) {
                $existing = self::rows('SELECT hcpRevision FROM hardwareComplianceProfiles WHERE hcpID = ?', [$id]);
                if ($revision < 1 || !$existing || (int)$existing[0]['hcpRevision'] !== $revision) {
                    throw new \RuntimeException(_('This profile has changed. Open it again before saving.'), 409);
                }
                self::write(
                    'UPDATE hardwareComplianceProfiles SET hcpName = ?, hcpRevision = ? WHERE hcpID = ?',
                    [$name, $revision + 1, $id]
                );
            } else {
                self::write(
                    'INSERT INTO hardwareComplianceProfiles (hcpName, hcpRevision) VALUES (?, 1)',
                    [$name]
                );
                $id = (int)self::$DB->insertId();
                $revision = 0;
            }
            self::write(
                'INSERT INTO hardwareComplianceRevisions (hcrProfileID, hcrRevision, hcrRules, hcrCreated)'
                . ' VALUES (?, ?, ?, ?)',
                [$id, $revision + 1, json_encode(['schemaVersion' => 1, 'alternatives' => $rules], JSON_THROW_ON_ERROR),
                    self::storageNow()]
            );
            if ($revision > 0) {
                self::checkPolicies($id);
            }
            self::audit($id, $name, sprintf(_('Published hardware compliance revision %d'), $revision + 1));
            return $id;
        });
    }

    /**
     * Serialize profile publishes and association writes before checking the
     * resulting policy. Native membership changes are rechecked on report.
     */
    private static function lockPolicies(): void
    {
        self::rows('SELECT hcpID FROM hardwareComplianceProfiles ORDER BY hcpID FOR UPDATE');
    }

    public static function retire(int $id, int $revision): void
    {
        if (!self::canEdit()) {
            throw new \RuntimeException(_('You cannot edit hardware compliance profiles.'), 403);
        }
        self::$DB->transaction(static function () use ($id, $revision): void {
            self::lockPolicies();
            $current = self::rows('SELECT hcpName, hcpRevision FROM hardwareComplianceProfiles WHERE hcpID = ?', [$id]);
            if ($revision < 1 || !$current || (int)$current[0]['hcpRevision'] !== $revision) {
                throw new \RuntimeException(_('This profile has changed. Open it again before removing it.'), 409);
            }
            $name = (string)$current[0]['hcpName'];
            foreach (self::TARGETS as $type => [, , , $link]) {
                foreach (self::rows("SELECT hcaTargetID FROM `$link` WHERE hcaProfileID = ?", [$id]) as $target) {
                    self::audit($id, $name, sprintf(_('Detached from %1$s %2$d'), $type, $target['hcaTargetID']));
                }
                self::write("DELETE FROM `$link` WHERE hcaProfileID = ?", [$id]);
            }
            // Revision zero has no published rules. Keep the profile identity and its revisions for audit.
            self::write('UPDATE hardwareComplianceProfiles SET hcpRevision = 0 WHERE hcpID = ?', [$id]);
            self::audit($id, $name, _('Removed hardware compliance profile'));
        });
    }

    public static function attachments(int $profile): array
    {
        $result = [];
        foreach (self::TARGETS as $type => [$table, $id, $name, $link]) {
            if (!Authorization::can($type . '.view')) {
                continue;
            }
            foreach (self::rows(
                "SELECT t.`$id` AS id, t.`$name` AS name FROM `$link` m"
                . " JOIN `$table` t ON t.`$id` = m.hcaTargetID WHERE m.hcaProfileID = ? AND "
                . self::scope($type, "t.`$id`") . ' ORDER BY name, id',
                [$profile]
            ) as $row) {
                $result[] = $row + ['type' => $type];
            }
        }
        return $result;
    }

    public static function assign(int $profile, string $type, int $target, bool $attach): void
    {
        if (!self::canAssign($type)) {
            throw new \RuntimeException(_('You cannot change this hardware compliance assignment.'), 403);
        }
        self::$DB->transaction(static function () use ($profile, $type, $target, $attach): void {
            self::lockPolicies();
            self::requireTarget($type, $target);
            $visible = array_column(self::profiles(), 'name', 'id');
            if (!isset($visible[$profile])) {
                throw new \RuntimeException(_('A referenced object does not exist.'), 404);
            }
            if ('group' === $type) {
                (new Group($target))->assertNoMembersOutsideScope(
                    _('You cannot assign a profile to a group with hosts outside your scope.')
                );
            }
            $table = self::TARGETS[$type][3];
            $exists = self::rows("SELECT hcaTargetID FROM `$table` WHERE hcaTargetID = ? AND hcaProfileID = ?", [$target, $profile]);
            if ($attach === (bool)$exists) {
                return;
            }
            if ($attach) {
                self::write("INSERT INTO `$table` (hcaTargetID, hcaProfileID) VALUES (?, ?)", [$target, $profile]);
                self::checkPolicies($profile);
            } else {
                self::write("DELETE FROM `$table` WHERE hcaTargetID = ? AND hcaProfileID = ?", [$target, $profile]);
            }
            self::audit(
                $profile,
                (string)$visible[$profile],
                sprintf($attach ? _('Attached to %1$s %2$d') : _('Detached from %1$s %2$d'), $type, $target)
            );
        });
    }

    private static function audit(int $id, string $name, string $description): void
    {
        Audit::record([
            'type' => 'hardwarecompliance.change',
            'subjectType' => 'hardwarecompliance',
            'subjectID' => $id,
            'subjectLabel' => $name,
            'text' => $description
        ]);
    }

    private static function hostWhere(array $filters): array
    {
        $where = [self::scope('host', 'h.hostID'), 'h.hostMaintenanceOnly = 0', 'h.hostPending = 0'];
        $params = [];
        if ($filters['group']) {
            self::requireTarget('group', $filters['group']);
            $where[] = 'EXISTS (SELECT 1 FROM groupMembers m WHERE m.gmHostID = h.hostID AND m.gmGroupID = ?)';
            $params[] = $filters['group'];
        }
        if ($filters['model']) {
            self::requireTarget('hardwaremodel', $filters['model']);
            $where[] = 'h.hostHardwareModelID = ?';
            $params[] = $filters['model'];
        }
        if ('' !== $filters['host']) {
            $where[] = 'LOCATE(?, h.hostName) > 0';
            $params[] = $filters['host'];
        }
        return [implode(' AND ', $where), $params];
    }

    private static function contexts(array $hosts): array
    {
        if (!$hosts) {
            return [];
        }
        $ids = implode(',', array_map('intval', array_column($hosts, 'hostID')));
        $assignments = [];
        if (Authorization::can('group.view')) {
            $assignments = self::rows(
                "SELECT m.gmHostID AS host, l.hcaProfileID AS profile, g.groupName AS origin, 'group' AS kind"
                . ' FROM groupMembers m JOIN `groups` g ON g.groupID = m.gmGroupID'
                . ' JOIN hardwareComplianceGroups l ON l.hcaTargetID = g.groupID'
                . " WHERE m.gmHostID IN ($ids) AND " . self::scope('group', 'g.groupID')
            );
        }
        if (Authorization::can('hardwaremodel.view')) {
            $assignments = array_merge($assignments, self::rows(
                "SELECT h.hostID AS host, l.hcaProfileID AS profile, t.hwmName AS origin, 'model' AS kind"
                . ' FROM hosts h JOIN hardwareModels t ON t.hwmID = h.hostHardwareModelID'
                . ' JOIN hardwareComplianceModels l ON l.hcaTargetID = t.hwmID'
                . " WHERE h.hostID IN ($ids) AND " . self::scope('hardwaremodel', 't.hwmID')
            ));
        }
        if (!$assignments) {
            return [];
        }
        // The assignment queries already selected targets visible to this user.
        $profileIDs = implode(',', array_unique(array_map('intval', array_column($assignments, 'profile'))));
        $profiles = array_column(self::rows(
            'SELECT p.hcpID AS id, p.hcpName AS name, p.hcpRevision AS revision, r.hcrRules AS rules'
            . ' FROM hardwareComplianceProfiles p JOIN hardwareComplianceRevisions r'
            . ' ON r.hcrProfileID = p.hcpID AND r.hcrRevision = p.hcpRevision'
            . " WHERE p.hcpID IN ($profileIDs)"
        ), null, 'id');
        $rules = [];
        $contexts = [];
        foreach ($assignments as $assignment) {
            $host = (int)$assignment['host'];
            $profile = (int)$assignment['profile'];
            if (!isset($contexts[$host][$profile])) {
                $saved = $profiles[$profile];
                $contexts[$host][$profile] = [
                    'name' => (string)$saved['name'],
                    'revision' => (int)$saved['revision'],
                    'alternatives' => $rules[$profile] ?? ($rules[$profile] = self::profileRules($saved)),
                    'origins' => []
                ];
            }
            $contexts[$host][$profile]['origins'][] = ('group' === $assignment['kind'] ? _('Group') : _('Hardware Model'))
                . ' / ' . $assignment['origin'];
        }
        foreach ($contexts as &$context) {
            ksort($context, SORT_NUMERIC);
        }
        unset($context);
        return $contexts;
    }

    private static function checkPolicies(int $profile): void
    {
        $scoped = self::scope('host', 'h.hostID');
        $where = $scoped
            . ' AND (EXISTS (SELECT 1 FROM hardwareComplianceModels l WHERE l.hcaProfileID = ?'
            . ' AND l.hcaTargetID = h.hostHardwareModelID)'
            . ' OR EXISTS (SELECT 1 FROM groupMembers m JOIN hardwareComplianceGroups l'
            . ' ON l.hcaTargetID = m.gmGroupID WHERE l.hcaProfileID = ? AND m.gmHostID = h.hostID))';
        foreach (self::hostBatches($where, [$profile, $profile]) as $hosts) {
            $seen = [];
            foreach (self::contexts($hosts) as $context) {
                $key = implode(',', array_keys($context));
                if (!isset($seen[$key])) {
                    $issue = HardwareComplianceRules::policyIssue($context);
                    if ('' !== $issue) {
                        throw new \RuntimeException(
                            self::reason($issue) . ' ' . implode(', ', self::contextLabels($context)),
                            409
                        );
                    }
                    $seen[$key] = true;
                }
            }
        }
    }

    private static function hostBatches(string $where, array $params): \Generator
    {
        $query = 'SELECT ' . self::HOST_COLUMNS . ' FROM hosts h WHERE ' . $where;
        $order = ' ORDER BY h.hostName, h.hostID LIMIT ' . self::HOST_BATCH;
        $hosts = self::rows($query . $order, $params);
        while ($hosts) {
            yield $hosts;
            $last = end($hosts);
            if (count($hosts) < self::HOST_BATCH) {
                break;
            }
            $hosts = self::rows(
                $query . ' AND (h.hostName > ? OR (h.hostName = ? AND h.hostID > ?))' . $order,
                array_merge($params, [$last['hostName'], $last['hostName'], (int)$last['hostID']])
            );
        }
    }

    private static function contextLabels(array $context): array
    {
        return array_map(static function (array $profile): string {
            return $profile['name'] . ' (' . implode(', ', array_unique($profile['origins'])) . ')';
        }, array_values($context));
    }

    public static function report(array $filters): array
    {
        $result = [];
        self::eachReportedHost($filters, static function (array $host) use (&$result): void {
            $result[] = $host;
        });
        return $result;
    }

    public static function eachReportedHost(array $filters, callable $consume): void
    {
        self::$DB->transaction(static function () use ($filters, $consume): void {
            [$where, $params] = self::hostWhere($filters);
            $now = self::niceDate()->getTimestamp();
            foreach (self::hostBatches($where, $params) as $hosts) {
                self::reportBatch($hosts, $filters, $now, $consume);
            }
        });
    }

    private static function reportBatch(array $hosts, array $filters, int $now, callable $consume): void
    {
        $contexts = self::contexts($hosts);
        $evidence = self::evidence($hosts, $filters['age'], $now);
        $issues = [];
        foreach ($hosts as $host) {
            $id = (int)$host['hostID'];
            $context = $contexts[$id] ?? [];
            if ($filters['profile'] && !isset($context[$filters['profile']])) {
                continue;
            }
            $key = implode(',', array_keys($context));
            $issues[$key] = $issues[$key] ?? HardwareComplianceRules::policyIssue($context);
            $evaluated = HardwareComplianceRules::evaluate($context, $evidence[$id], $issues[$key]);
            if ('' !== $filters['state'] && $evaluated['state'] !== $filters['state']) {
                continue;
            }
            if ('' !== $filters['metric'] || '' !== $filters['reason']) {
                $evaluated['rows'] = array_values(array_filter(
                    $evaluated['rows'],
                    static function (array $row) use ($filters): bool {
                        return ('' === $filters['metric'] || $filters['metric'] === $row['metric'])
                            && ('' === $filters['reason'] || $filters['reason'] === $row['reason']);
                    }
                ));
                if (!$evaluated['rows'] && ('' !== $filters['metric'] || $evaluated['reason'] !== $filters['reason'])) {
                    continue;
                }
            }
            $consume($evaluated + ['host' => (string)$host['hostName'], 'profiles' => self::contextLabels($context)]);
        }
    }

    public static function referenceHosts(int $group): array
    {
        if (!self::canEdit() || !Authorization::can('host.view')) {
            throw new \RuntimeException(_('You cannot create hardware compliance profiles.'), 403);
        }
        $filters = ['group' => $group, 'model' => 0, 'host' => ''];
        [$where, $params] = self::hostWhere($filters);
        return self::rows(
            'SELECT h.hostID, h.hostName FROM hosts h WHERE ' . $where
            . ' ORDER BY h.hostName, h.hostID',
            $params
        );
    }

    public static function reference(int $group, int $host, int $age): array
    {
        if (!self::canEdit() || !Authorization::can('host.view')) {
            throw new \RuntimeException(_('You cannot create hardware compliance profiles.'), 403);
        }
        if ($group < 1) {
            throw new \InvalidArgumentException(_('Select a reference group first.'));
        }
        return self::$DB->transaction(static function () use ($group, $host, $age): array {
            [$where, $params] = self::hostWhere(['group' => $group, 'model' => 0, 'host' => '']);
            $hosts = self::rows(
                'SELECT ' . self::HOST_COLUMNS . ' FROM hosts h WHERE ' . $where . ' AND h.hostID = ?',
                array_merge($params, [$host])
            );
            if (!$hosts) {
                throw new \RuntimeException(_('A referenced object does not exist.'), 404);
            }
            $rules = [];
            foreach (self::evidence($hosts, $age)[$host] as $metric => $fact) {
                if ('' === $fact['reason']) {
                    $rules[] = [
                        'metric' => $metric,
                        'op' => 'link' === $metric ? 'min' : 'eq',
                        'values' => [$fact['value']]
                    ];
                }
            }
            return $rules;
        });
    }

    public static function reason(string $code): string
    {
        return self::reasons()[$code] ?? '';
    }

    public static function reasons(): array
    {
        return [
            'value_mismatch' => _('The reported value differs from the requirement.'),
            'missing_observation' => _('No measurement was reported.'),
            'stale_observation' => _('The measurement is older than the selected observation age.'),
            'invalid_observation' => _('The measurement is invalid or unreadable.'),
            'unknown_source' => _('The value is not part of a verified native observation.'),
            'legacy_boot' => _('The last boot used legacy BIOS. UEFI Secure Boot could not be measured.'),
            'policy_conflict' => _('The assigned profiles have no compatible combination.'),
            'policy_check_incomplete' => _('The assigned profiles exceed the compatibility check limit.'),
            'no_profile' => _('No visible profile applies.')
        ];
    }

    /**
     * Read each native source with its own observation time. No inventory
     * field takes its age from another observation or from the row creation.
     */
    private static function evidence(array $hosts, int $age, ?int $now = null): array
    {
        if (!$hosts) {
            return [];
        }
        $ids = implode(',', array_map('intval', array_column($hosts, 'hostID')));
        $inventory = array_column(self::rows(
            "SELECT iHostID, iSysman, iSysproduct, iCpuversion, iHdmodel, iBiosversion, iMem,"
            . ' iObservedAt, iObserverServerID, iObservation,'
            . " COALESCE((SELECT peiServerID FROM peerExportIdentity WHERE peiSlot = 1), '') AS localSource"
            . " FROM inventory WHERE iHostID IN ($ids)"
        ), null, 'iHostID');
        $links = array_column(self::rows(
            'SELECT r.hirHostID, r.hirLinkMbps, r.hirRecordedAt FROM hosts h'
            . ' JOIN hostImagingRates r ON r.hirID = (SELECT l.hirID FROM hostImagingRates l'
            . ' WHERE l.hirHostID = h.hostID AND l.hirLinkMbps > 0'
            . ' ORDER BY l.hirRecordedAt DESC, l.hirID DESC LIMIT 1)'
            . " WHERE h.hostID IN ($ids)"
        ), null, 'hirHostID');
        $now = $now ?? self::niceDate()->getTimestamp();
        $cutoff = $now - $age * 86400;
        $result = [];
        foreach ($hosts as $host) {
            $id = (int)$host['hostID'];
            $row = $inventory[$id] ?? [];
            $observation = json_decode((string)($row['iObservation'] ?? ''), true);
            $seen = (string)($row['iObservedAt'] ?? '');
            $local = ($row['iObserverServerID'] ?? null) === ($row['localSource'] ?? '');
            $replaced = (string)($host['hostReplacedTime'] ?? '');
            $facts = [];
            foreach (HardwareComplianceRules::TEXT_FIELDS as $metric => $field) {
                $raw = $row['i' . ucfirst($field)] ?? '';
                $same = $local && self::sameObservation($observation, $field, $raw);
                $facts[$metric] = self::fact($metric, $raw, $seen, $now, $cutoff, $same);
            }
            $raw = (string)($row['iMem'] ?? '');
            $same = $local && self::sameObservation($observation, 'mem', $raw);
            $memory = self::memoryMeasurements($raw);
            foreach ($memory as $metric => $bytes) {
                $facts[$metric] = self::fact($metric, $bytes, $seen, $now, $cutoff, $same);
            }
            $facts['secure_boot'] = self::fact(
                'secure_boot',
                (string)($host['hostSbState'] ?? ''),
                (string)($host['hostSbStateTime'] ?? ''),
                $now,
                $cutoff
            );
            $link = $links[$id] ?? [];
            $linkTime = (string)($link['hirRecordedAt'] ?? '');
            $facts['link'] = self::fact(
                'link',
                $link['hirLinkMbps'] ?? '',
                $linkTime,
                $now,
                $cutoff,
                '' === $replaced || $linkTime > $replaced
            );
            $result[$id] = $facts;
        }
        return $result;
    }

    /**
     * @return array{fos_ram: ?int, agent_ram: ?int}
     */
    public static function memoryMeasurements(string $raw): array
    {
        $memory = ['fos_ram' => null, 'agent_ram' => null];
        $raw = trim($raw);
        if (1 === preg_match('/^MemTotal:\s+([1-9][0-9]{0,11})\s+kB$/D', $raw, $match)) {
            $memory['fos_ram'] = (int)$match[1] * 1024;
        } elseif (1 === preg_match('/^[1-9][0-9]{0,8}$/D', $raw)) {
            $memory['agent_ram'] = (int)$raw * 1048576;
        }
        return $memory;
    }

    /**
     * @param mixed $observation Decoded native observation.
     * @param mixed $raw Value in the current inventory row.
     */
    private static function sameObservation($observation, string $field, $raw): bool
    {
        return is_array($observation)
            && is_string($observation[V2Name::field($field)] ?? null)
            && $raw === $observation[V2Name::field($field)];
    }

    /**
     * @param mixed $raw Native source value.
     * @return array{value: int|string|null, time: string, reason: string}
     */
    public static function fact(string $metric, $raw, string $date, int $now, int $cutoff, bool $verified = true): array
    {
        $value = HardwareComplianceRules::normalize($metric, $raw);
        $reason = '';
        $time = null;
        if (1 === preg_match('/^[1-9][0-9]{3}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $date)) {
            try {
                $parsed = self::niceDate($date);
                if ($parsed->format('Y-m-d H:i:s') === $date) {
                    $time = $parsed->getTimestamp();
                }
            } catch (\Exception $error) {
                $time = null;
            }
        }
        if (null === $raw || '' === $raw) {
            $reason = 'missing_observation';
        } elseif (!$verified) {
            $reason = 'unknown_source';
        } elseif (null === $value || null === $time || $time > $now) {
            $reason = 'invalid_observation';
        } elseif ($time < $cutoff) {
            $reason = 'stale_observation';
        }
        return ['value' => $value, 'time' => null === $time ? '' : $date, 'reason' => $reason];
    }
}
