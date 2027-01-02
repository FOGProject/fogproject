<?php
/**
 * Typed hardware compliance rules.
 *
 * PHP version 7.4+
 */

namespace FOG\Util;

use FOG\Base\SmbiosIdentity;
use FOG\Boot\SecureBootState;

/**
 * Typed Phase 1 rules and policy evaluation. No task or inventory writes.
 */
final class HardwareComplianceRules
{
    const STATES = ['Compliant', 'Non-compliant', 'Unknown', 'Not applicable'];
    const DEFAULT_MAX_AGE = 30;
    const TEXT_FIELDS = [
        'manufacturer' => 'sysman',
        'product' => 'sysproduct',
        'cpu' => 'cpuversion',
        'disk' => 'hdmodel',
        'bios' => 'biosversion'
    ];
    const LIMITS = [
        'fos_ram' => 9999999999999999,
        'agent_ram' => 9999999999999999,
        'link' => 4294967295
    ];

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            'manufacturer' => _('System manufacturer'),
            'product' => _('System product'),
            'cpu' => _('Processor model'),
            'disk' => _('Reported inventory drive model'),
            'bios' => _('BIOS version'),
            'fos_ram' => _('FOS usable RAM (bytes)'),
            'agent_ram' => _('Agent-reported RAM (bytes)'),
            'secure_boot' => _('Secure Boot observation'),
            'link' => _('Historical imaging link speed (Mbps)')
        ];
    }

    public static function operators(string $metric): array
    {
        if ('link' === $metric) {
            return ['min'];
        }
        return isset(self::LIMITS[$metric]) ? ['eq', 'in', 'min', 'max'] : ['eq', 'in'];
    }

    /**
     * @param mixed $value A rule operand or native observation.
     * @return int|string|null
     */
    public static function normalize(string $metric, $value)
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $text = trim((string)$value);
        if (isset(self::LIMITS[$metric])) {
            $number = filter_var(
                $text,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1, 'max_range' => self::LIMITS[$metric]]]
            );
            return false === $number ? null : $number;
        }
        if ('secure_boot' === $metric) {
            return in_array($text, [
                SecureBootState::ENFORCING, SecureBootState::DISABLED,
                SecureBootState::SETUP, SecureBootState::NONEFI
            ], true) ? $text : null;
        }
        if ('' === $text || strlen($text) > 1000
            || 1 !== preg_match('/^[^\p{C}]+$/u', $text)
            || in_array(strtolower($text), array_map('strtolower', SmbiosIdentity::PLACEHOLDERS), true)
        ) {
            return null;
        }
        return $text;
    }

    /**
     * @param mixed $alternatives Submitted named alternatives.
     * @return array Canonical alternatives.
     */
    public static function validate($alternatives): array
    {
        if (!is_array($alternatives) || !$alternatives || count($alternatives) > 8) {
            throw new \InvalidArgumentException(_('A profile needs one to eight alternatives.'));
        }
        $result = [];
        foreach ($alternatives as $alternative) {
            if (!is_array($alternative) || !is_string($alternative['name'] ?? null)
                || !is_array($alternative['rules'] ?? null)
                || !$alternative['rules'] || count($alternative['rules']) > 16
            ) {
                throw new \InvalidArgumentException(_('Each alternative needs a name and one to sixteen rules.'));
            }
            $name = self::name($alternative['name']);
            $rules = [];
            foreach ($alternative['rules'] as $rule) {
                if (!is_array($rule) || !is_string($rule['metric'] ?? null)
                    || !array_key_exists($rule['metric'], self::labels())
                    || !in_array($rule['op'] ?? null, self::operators($rule['metric']), true)
                    || !is_array($rule['values'] ?? null) || !$rule['values']
                    || count($rule['values']) > ('in' === $rule['op'] ? 32 : 1)
                ) {
                    throw new \InvalidArgumentException(_('A rule has an invalid field, operator or value count.'));
                }
                $values = [];
                foreach ($rule['values'] as $value) {
                    $value = self::normalize($rule['metric'], $value);
                    if (null === $value) {
                        throw new \InvalidArgumentException(_('A rule value is invalid for its field.'));
                    }
                    $values[] = $value;
                }
                $rules[] = [
                    'metric' => $rule['metric'],
                    'op' => $rule['op'],
                    'values' => array_values(array_unique($values, SORT_REGULAR))
                ];
            }
            if (null === self::intersect([], $rules)) {
                throw new \InvalidArgumentException(_('An alternative contains contradictory rules.'));
            }
            $result[] = ['name' => $name, 'rules' => $rules];
        }
        return $result;
    }

    public static function name(string $name): string
    {
        $name = trim($name);
        if ('' === $name || strlen($name) > 180 || 1 !== preg_match('/^[^\p{C}\x{10000}-\x{10FFFF}]+$/u', $name)) {
            throw new \InvalidArgumentException(_('Enter a name of at most 180 bytes.'));
        }
        return $name;
    }

    /**
     * Intersect the interval and finite set of each individual metric.
     * A witness is possible if each resulting domain is nonempty.
     */
    private static function intersect(array $domains, array $rules): ?array
    {
        foreach ($rules as $rule) {
            $metric = $rule['metric'];
            [$min, $max, $set] = $domains[$metric] ?? [1, self::LIMITS[$metric] ?? PHP_INT_MAX, null];
            switch ($rule['op']) {
            case 'min':
                $min = max($min, $rule['values'][0]);
                break;
            case 'max':
                $max = min($max, $rule['values'][0]);
                break;
            default:
                $set = null === $set ? $rule['values'] : array_values(array_intersect($set, $rule['values']));
                break;
            }
            if (null !== $set && isset(self::LIMITS[$metric])) {
                $set = array_values(array_filter($set, static function ($value) use ($min, $max): bool {
                    return $value >= $min && $value <= $max;
                }));
            }
            if ($min > $max || [] === $set) {
                return null;
            }
            $domains[$metric] = [$min, $max, $set];
        }
        return $domains;
    }

    /**
     * @return string Empty for a compatible policy, otherwise a diagnostic.
     */
    public static function policyIssue(array $profiles): string
    {
        if (count($profiles) > 64) {
            return 'policy_check_incomplete';
        }
        $budget = 4096;
        $compatible = self::hasCombination(array_values($profiles), 0, [], $budget);
        if ($compatible) {
            return '';
        }
        return $budget < 0 ? 'policy_check_incomplete' : 'policy_conflict';
    }

    private static function hasCombination(array $profiles, int $index, array $domains, int &$budget): bool
    {
        if (!isset($profiles[$index])) {
            return true;
        }
        foreach ($profiles[$index]['alternatives'] as $alternative) {
            if (--$budget < 0) {
                return false;
            }
            $next = self::intersect($domains, $alternative['rules']);
            if (null !== $next && self::hasCombination($profiles, $index + 1, $next, $budget)) {
                return true;
            }
            if ($budget < 0) {
                return false;
            }
        }
        return false;
    }

    /**
     * @return array{state: string, reason: string, rows: array}
     */
    public static function evaluate(array $profiles, array $facts, string $issue): array
    {
        if (!$profiles) {
            return ['state' => 'Not applicable', 'reason' => 'no_profile', 'rows' => []];
        }
        if ('policy_check_incomplete' === $issue) {
            return ['state' => 'Unknown', 'reason' => $issue, 'rows' => []];
        }
        $results = [];
        $rows = [];
        foreach ($profiles as $profile) {
            $alternatives = [];
            foreach ($profile['alternatives'] as $alternative) {
                $rules = [];
                foreach ($alternative['rules'] as $rule) {
                    $fact = $facts[$rule['metric']] ?? ['reason' => 'missing_observation', 'value' => null, 'time' => ''];
                    $value = $fact['value'];
                    $state = 'Unknown';
                    $reason = '' === $issue ? $fact['reason'] : $issue;
                    if ('' === $reason && 'secure_boot' === $rule['metric']
                        && SecureBootState::NONEFI === $value
                        && in_array(SecureBootState::ENFORCING, $rule['values'], true)
                        && !in_array($value, $rule['values'], true)
                    ) {
                        $reason = 'legacy_boot';
                    }
                    if ('' === $reason) {
                        $matches = self::matches($rule, $value);
                        $state = $matches ? 'Compliant' : 'Non-compliant';
                        $reason = $matches ? '' : 'value_mismatch';
                    }
                    $rules[] = $rule + [
                        'profile' => $profile['name'],
                        'revision' => $profile['revision'],
                        'origins' => $profile['origins'],
                        'alternative' => $alternative['name'],
                        'state' => $state,
                        'reason' => $reason,
                        'observed' => $value,
                        'time' => $fact['time']
                    ];
                }
                $alternatives[] = ['state' => self::combine(array_column($rules, 'state'), false), 'rows' => $rules];
            }
            $result = self::combine(array_column($alternatives, 'state'), true);
            $results[] = $result;
            foreach ($alternatives as $alternative) {
                if ('Compliant' === $result && 'Compliant' !== $alternative['state']) {
                    continue;
                }
                $rows = array_merge($rows, $alternative['rows']);
            }
        }
        return [
            'state' => '' === $issue ? self::combine($results, false) : 'Unknown',
            'reason' => $issue,
            'rows' => $rows
        ];
    }

    /**
     * @param int|string|null $value A normalized observation.
     */
    private static function matches(array $rule, $value): bool
    {
        if ('min' === $rule['op']) {
            return $value >= $rule['values'][0];
        }
        if ('max' === $rule['op']) {
            return $value <= $rule['values'][0];
        }
        return in_array($value, $rule['values'], true);
    }

    private static function combine(array $states, bool $any): string
    {
        $decisive = $any ? 'Compliant' : 'Non-compliant';
        if (in_array($decisive, $states, true)) {
            return $decisive;
        }
        if (in_array('Unknown', $states, true)) {
            return 'Unknown';
        }
        return $any ? 'Non-compliant' : 'Compliant';
    }
}
