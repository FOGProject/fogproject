<?php

declare(strict_types=1);

namespace FOG\Util;

/**
 * Validates typed BIOS values from the native FOS profile observation.
 * Callers own authorization, target binding and evidence freshness.
 */
final class BiosProfileComparison
{
    private const MAX_SETTINGS = 512;
    private const MAX_VALUE_BYTES = 256;
    private const MAX_INTEGER = 999999999;
    private const PROVIDERS = ['thinklmi', 'hp-bioscfg', 'dell-wmi-sysman'];
    private const STABLE_TARGET = ['vendor', 'model', 'variant', 'provider'];
    private const TARGET_FIELDS = ['vendor', 'model', 'variant', 'firmware', 'provider'];

    /** @param array<string, mixed> $target */
    public static function targetIdentity(array $target): array
    {
        return array_intersect_key($target, array_flip(self::STABLE_TARGET));
    }

    /** Compare model variant and provider independently of the observed firmware. */
    public static function targetMatches(array $expected, array $observed): bool
    {
        foreach (self::STABLE_TARGET as $field) {
            if (!self::text($expected[$field] ?? null) || $expected[$field] !== ($observed[$field] ?? null)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Project a machine report to the catalog format. Keep observations from
     * different providers separate even when they use the same setting names.
     *
     * @param array<string, mixed> $report
     * @return array<string, array{target: array, settings: array}>
     */
    public static function observations(array $report): array
    {
        $byProvider = [];
        foreach (self::PROVIDERS as $provider) {
            $target = array_intersect_key($report, array_flip(self::TARGET_FIELDS));
            $target['provider'] = $provider;
            $settings = self::settings($target, $report);
            if ($settings === null) {
                return [];
            }
            if (!$settings) {
                continue;
            }
            $clean = [];
            foreach ($settings as $id => $setting) {
                $type = $setting['type'] ?? null;
                $label = $setting['label'] ?? null;
                $choices = $setting['choices'] ?? null;
                $row = [
                    'provider' => $provider,
                    'id' => $id,
                    'label' => self::text($label) ? $label : $id,
                    'type' => in_array($type, ['enumeration', 'integer', 'string'], true) ? $type : 'unsupported',
                    'access' => in_array($setting['access'] ?? null, ['read-only', 'reported-writable'], true)
                        ? $setting['access'] : 'unknown',
                    'choices' => [],
                    'current' => null,
                ];
                foreach (['min', 'max', 'step', 'minLength', 'maxLength'] as $limit) {
                    $value = $setting[$limit] ?? null;
                    $row[$limit] = self::integer($value) ? $value : null;
                }
                if ($type === 'enumeration' && is_array($choices) && $choices
                    && self::accepts(reset($choices), $setting)
                ) {
                    $row['choices'] = $choices;
                }
                $current = $setting['current'] ?? null;
                if ($type !== 'string' && self::accepts($current, $row)) {
                    $row['current'] = $current;
                }
                $clean[] = $row;
            }
            $byProvider[$provider] = ['target' => $target, 'settings' => $clean];
        }
        return $byProvider;
    }

    /**
     * Index one provider's fields for an exact hardware target.
     * Return null for an incompatible or structurally ambiguous observation.
     *
     * @param array<string, mixed> $target
     * @param array<string, mixed> $report
     * @return array<string, array<string, mixed>>|null
     */
    public static function settings(array $target, array $report): ?array
    {
        $provider = $target['provider'] ?? null;
        if (!in_array($provider, self::PROVIDERS, true) || ($report['schema'] ?? null) !== 1) {
            return null;
        }
        foreach (array_diff(self::TARGET_FIELDS, ['provider']) as $field) {
            $expected = $target[$field] ?? null;
            if (!self::text($expected) || $expected !== ($report[$field] ?? null)) {
                return null;
            }
        }
        $rows = $report['settings'] ?? null;
        if (!is_array($rows) || count($rows) > self::MAX_SETTINGS || $rows !== array_values($rows)) {
            return null;
        }
        $settings = [];
        foreach ($rows as $setting) {
            if (!is_array($setting) || !in_array($setting['provider'] ?? null, self::PROVIDERS, true)) {
                return null;
            }
            if ($setting['provider'] !== $provider) {
                continue;
            }
            $id = $setting['id'] ?? null;
            if (!self::text($id) || !is_string($id) || !preg_match('/\A[A-Za-z][A-Za-z0-9_. ()-]{0,127}\z/D', $id)) {
                return null;
            }
            if (isset($settings[$id])) {
                return null;
            }
            $label = $setting['label'] ?? null;
            if (self::privateField($id) || (is_string($label) && self::privateField($label))) {
                continue;
            }
            // Catalog callers can only see fields in the observation contract.
            $settings[$id] = array_intersect_key($setting, array_flip([
                'provider', 'id', 'label', 'type', 'current', 'choices',
                'access', 'min', 'max', 'step', 'minLength', 'maxLength',
            ]));
        }
        return $settings;
    }

    /**
     * Validate the typed value against the selected provider's constraints.
     * Metadata alone does not qualify a setting for firmware writes.
     *
     * @param mixed                $value
     * @param array<string, mixed> $setting
     */
    public static function accepts($value, array $setting): bool
    {
        switch ($setting['type'] ?? null) {
            case 'enumeration':
                $choices = $setting['choices'] ?? null;
                if (!is_array($choices) || !$choices || count($choices) > 64
                    || $choices !== array_values($choices) || !self::text($value)
                ) {
                    return false;
                }
                $seen = [];
                foreach ($choices as $choice) {
                    if (!is_string($choice) || !self::text($choice) || strpos($choice, ';') !== false
                        || in_array($choice, $seen, true)
                    ) {
                        return false;
                    }
                    $seen[] = $choice;
                }
                return in_array($value, $seen, true);
            case 'integer':
                $min = $setting['min'] ?? null;
                $max = $setting['max'] ?? null;
                $step = $setting['step'] ?? null;
                return self::integer($value) && self::integer($min) && self::integer($max)
                    && self::integer($step) && $step > 0 && $value >= $min && $value <= $max
                    && ($value - $min) % $step === 0;
            case 'string':
                $min = $setting['minLength'] ?? null;
                $max = $setting['maxLength'] ?? null;
                // Restrict the initial string representation to printable ASCII,
                // for which the byte count is also the character count.
                return is_string($value) && preg_match('/\A[ -~]*\z/D', $value) === 1
                    && is_int($min) && is_int($max) && $min >= 0 && $max <= self::MAX_VALUE_BYTES
                    && strlen($value) >= $min && strlen($value) <= $max;
            default:
                return false;
        }
    }

    /**
     * Compare managed values against a fresh report supplied by the caller.
     * Do not include live or desired values in the result.
     *
     * @param array<string, mixed>                 $target
     * @param array<string, array<string, mixed>>  $desired
     * @param array<string, mixed>                 $report
     * @return array<string, array{mode: string, status: string}>
     */
    public static function compare(array $target, array $desired, array $report): array
    {
        $settings = self::targetMatches($target, $report + ['provider' => $target['provider'] ?? null])
            ? self::settings(self::targetIdentity($target) + ['firmware' => $report['firmware'] ?? null], $report)
            : null;
        $result = [];
        foreach ($desired as $id => $entry) {
            $mode = array_key_exists('mode', $entry) ? $entry['mode'] : 'unmanaged';
            if (!in_array($mode, ['required', 'optional', 'unmanaged'], true)) {
                $mode = 'invalid';
            }
            $value = $entry['value'] ?? null;
            $setting = $settings[$id] ?? null;
            if ($mode === 'unmanaged') {
                $status = 'unmanaged';
            } elseif ($mode === 'invalid' || $settings === null) {
                $status = 'unknown';
            } elseif ($setting === null
                || (isset($entry['type']) && $entry['type'] !== ($setting['type'] ?? null))
                || !self::accepts($value, $setting)
            ) {
                $status = 'unsupported';
            } elseif (!self::accepts($setting['current'] ?? null, $setting)) {
                $status = 'unknown';
            } else {
                $status = $setting['current'] === $value ? 'match' : 'different';
            }
            $result[$id] = ['mode' => $mode, 'status' => $status];
        }
        return $result;
    }

    /** @param mixed $value */
    private static function integer($value): bool
    {
        return is_int($value) && $value >= -self::MAX_INTEGER && $value <= self::MAX_INTEGER;
    }

    /** @param mixed $value */
    private static function text($value): bool
    {
        return is_string($value) && $value !== '' && strlen($value) <= self::MAX_VALUE_BYTES
            && preg_match('/\A[^\p{C}]+\z/uD', $value) === 1;
    }

    private static function privateField(string $name): bool
    {
        return preg_match(
            '/password|credential|secret|serial[ _-]*(number|no\b|num\b)|uuid|universally unique'
            . '|asset|owner|(service|svc)[ _-]*tag|\bct[ _-]*(number|no\b)/i',
            $name
        ) === 1;
    }
}
