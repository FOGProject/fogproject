<?php

namespace FOG\Util;

use FOG\Base\FOGBase;
use FOG\Service\RemotePull;

/**
 * The display settings core allows a paired server to read and apply.
 */
class SharedSettings extends FOGBase
{
    public const MAX_BYTES = 65536;
    public const KEYS = [
        'FOG_OTHER_TAG_1_LABEL' => ['type' => 'string'],
        'FOG_OTHER_TAG_2_LABEL' => ['type' => 'string'],
        'FOG_WEB_BRAND_TEXT' => ['type' => 'string'],
        'FOG_TIME_FORMAT' => ['type' => 'enum'],
        'FOG_TABLE_SCROLL_MODE' => ['type' => 'enum', 'values' => ['infinite', 'paged']],
        'FOG_VIEW_DEFAULT_SCREEN' => ['type' => 'enum', 'values' => ['-1', '10', '25', '50', '100', '250', '500']],
        'FOG_DATA_RETURNED' => ['type' => 'int'],
        'FOG_USE_ANIMATION_EFFECTS' => ['type' => 'bool'],
    ];

    /**
     * Read installed allowlisted rows directly, preserving an empty value.
     * A locking read is used inside the apply transaction.
     */
    public static function installed(bool $lock = false): array
    {
        $keys = array_keys(self::KEYS);
        $rows = RemotePull::rows(
            'SELECT `settingID`, `settingKey`, `settingDesc`, `settingValue` FROM `globalSettings`'
            . ' WHERE `settingKey` IN (' . implode(',', array_fill(0, count($keys), '?')) . ')'
            . ' ORDER BY `settingKey`' . ($lock ? ' FOR UPDATE' : ''),
            $keys
        );
        $installed = [];
        foreach ($rows as $row) {
            $key = $row['settingKey'];
            // The database's case-insensitive lookup can match other spellings.
            if (isset(self::KEYS[$key])) {
                $installed[$key] = [
                    'id' => (int)$row['settingID'],
                    'description' => strip_tags($row['settingDesc']),
                    'value' => $row['settingValue'],
                ];
            }
        }
        return $installed;
    }

    /**
     * The read-only v1 document. Incompatible values remain visible to the
     * receiver's validator. Missing settings are omitted.
     */
    public static function export(string $version): array
    {
        $settings = [];
        foreach (self::installed() as $key => $row) {
            $settings[] = ['key' => $key, 'type' => self::KEYS[$key]['type'], 'value' => $row['value']];
        }
        return ['format' => 1, 'fogVersion' => $version, 'settings' => $settings];
    }

    /**
     * Decode the envelope before comparing any rows. Keep the list long
     * enough to detect duplicate keys, including keys unknown to this FOG.
     */
    public static function decode(string $body): array
    {
        $doc = json_decode($body, false, 8);
        if (!is_object($doc) || !is_int($doc->format ?? null)
            || !is_string($doc->fogVersion ?? null) || !is_array($doc->settings ?? null)
        ) {
            throw new \RuntimeException(_('The source sent an invalid settings response.'), 502);
        }
        if ($doc->format !== 1) {
            throw new \RuntimeException(_('The source uses an unsupported settings format.'), 409);
        }
        $settings = [];
        foreach ($doc->settings as $row) {
            if (!is_object($row) || !is_string($row->key ?? null)
                || !preg_match('/\A[^\p{Cc}]{1,255}\z/u', $row->key)
            ) {
                throw new \RuntimeException(_('The source sent an invalid settings row.'), 502);
            }
            if (isset($settings[$row->key])) {
                throw new \RuntimeException(_('The source sent duplicate settings keys.'), 502);
            }
            $settings[$row->key] = [
                'type' => $row->type ?? null,
                'value' => $row->value ?? null,
            ];
        }
        return $settings;
    }

    /**
     * Validate the wire string before using the model's trimmed text value.
     */
    public static function valid(string $key, $value): bool
    {
        if (!is_string($value)) {
            return false;
        }
        $rule = self::KEYS[$key] ?? [];
        switch ($rule['type'] ?? '') {
            case 'string':
                // globalSettings uses utf8mb3. Accept single-line BMP text
                // that the settings table can round-trip.
                return 1 === preg_match('/\A[^\p{Cc}\p{Zl}\p{Zp}\x{10000}-\x{10FFFF}]{0,255}\z/u', $value);
            case 'enum':
                if ($key === 'FOG_TIME_FORMAT') {
                    return $value === self::TIME_FORMAT_AUTO || isset(self::TIME_FORMATS[$value]);
                }
                return in_array($value, $rule['values'], true);
            case 'bool':
                return $value === '0' || $value === '1';
            case 'int':
                return 1 === preg_match('/\A(?:0|[1-9][0-9]*)\z/', $value);
            default:
                return false;
        }
    }

    /**
     * Classify each row using the destination's allowlist and installed schema.
     */
    public static function compare(array $local, array $remote): array
    {
        $rows = [];
        foreach (self::KEYS + $remote as $key => $unused) {
            $current = $local[$key] ?? null;
            $source = $remote[$key] ?? null;
            $value = null;
            if (!isset(self::KEYS[$key])) {
                $status = _('Unsupported: this setting is not shareable here.');
            } elseif ($source === null) {
                $status = _('Not on source');
            } elseif ($current === null) {
                $status = _('Unsupported: this setting is not installed here.');
            } elseif ($source['type'] !== self::KEYS[$key]['type']) {
                $status = _('Unsupported: setting type differs.');
            } elseif (!self::valid($key, $source['value'])) {
                $status = _('Unsupported: source value is invalid here.');
            } else {
                $value = trim($source['value']);
                $status = trim($current['value']) === $value ? _('Same') : _('Differs');
            }
            $rows[$key] = [
                'key' => (string)$key,
                'description' => $current['description'] ?? '',
                'local' => $current['value'] ?? null,
                'source' => $value,
                'status' => $status,
                'selectable' => $value !== null && trim($current['value']) !== $value,
            ];
        }
        return $rows;
    }

    /**
     * Plan the writes using the current source and the locked local rows.
     * A selected row that moved since the preview refuses the whole apply:
     * a changed value, a value that became invalid, or a changed type.
     * A value already invalid at the preview is never selectable.
     */
    public static function plan(array $selected, array $preview, array $local, array $remote): array
    {
        $changes = [];
        $results = [];
        $conflict = false;
        foreach ($selected as $key) {
            $current = $local[$key] ?? null;
            $source = $remote[$key] ?? null;
            if ($current === null || $current['id'] !== $preview[$key]['id']
                || hash('sha256', $current['value']) !== $preview[$key]['localHash']
            ) {
                $conflict = true;
                $results[$key] = _('Local value changed since comparison.');
            } elseif ($source === null) {
                $conflict = true;
                $results[$key] = _('Setting disappeared from the source since comparison.');
            } elseif (!is_string($source['value']) || hash('sha256', $source['value']) !== $preview[$key]['sourceHash']) {
                // A selected row was valid at the comparison, so any new
                // value, an invalid one included, means the source moved.
                $conflict = true;
                $results[$key] = _('Source value changed since comparison.');
            } elseif ($source['type'] !== self::KEYS[$key]['type'] || !self::valid($key, $source['value'])) {
                // A type change makes a compared row unsupported: the source
                // moved since the comparison, so refuse the whole apply.
                $conflict = true;
                $results[$key] = _('Skipped: source value is incompatible.');
            } else {
                $changes[$key] = ['id' => $current['id'], 'value' => trim($source['value'])];
            }
        }
        if ($conflict) {
            foreach ($changes as $key => $unused) {
                $results[$key] = _('Skipped: compare settings again before applying.');
            }
            $changes = [];
        }
        return ['changes' => $changes, 'results' => $results, 'conflict' => $conflict];
    }
}
