<?php
/**
 * Matches the SMBIOS strings of a machine to a hardware model (#2651).
 *
 * PHP version 7.4+
 *
 * @category HardwareModelMatcher
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

/**
 * Matches the SMBIOS strings of a machine to a hardware model (ADR 0056).
 *
 * The class holds no state and reads no database, so a test loads it by
 * itself. The caller hands it a catalog (see match()).
 *
 * The rules, in the order the matcher applies them:
 *  - The manufacturer comes first. The normalized sysman string must equal
 *    the normalized name of one manufacturer, or one of its aliases. Only the
 *    rules of that manufacturer apply.
 *  - A rule names one source (sysproduct, sysversion or mbproductname), one
 *    mode (exact, prefix, suffix or contains) and one literal pattern. The
 *    comparison is a plain string comparison. A `%`, an `_` or a `*` in a
 *    pattern is a literal character. There is no LIKE and no regular
 *    expression.
 *  - An exact match beats every wildcard match. Within the winning tier the
 *    matched rules must name one model. Two models are ambiguous, and an
 *    ambiguous machine gets no model. Two rules for the same model are not.
 *
 * @category HardwareModelMatcher
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class HardwareModelMatcher
{
    /**
     * The SMBIOS sources a rule may name, in the order the audit text lists
     * them.
     *
     * @var string[]
     */
    const SOURCES = ['sysproduct', 'sysversion', 'mbproductname'];
    /**
     * The match modes a rule may name.
     *
     * @var string[]
     */
    const MODES = ['exact', 'prefix', 'suffix', 'contains'];
    /**
     * The shortest pattern a wildcard rule may hold, after normalizing. A
     * shorter prefix, suffix or substring matches too many machines.
     *
     * @var int
     */
    const MIN_WILDCARD_LENGTH = 4;
    /**
     * The longest pattern, name or alias. It is the column width.
     *
     * @var int
     */
    const MAX_LENGTH = 250;
    /**
     * The reasons match() answers.
     *
     * @var string
     */
    const MATCHED = 'matched';
    const NO_MANUFACTURER = 'no-manufacturer';
    const NO_RULE = 'no-rule';
    const AMBIGUOUS = 'ambiguous';
    const BLANK = 'blank';

    /**
     * Normalizes a string for storing and for comparing.
     *
     * HTML entities are decoded, because the inventory endpoint HTML-escaped
     * what it stored in earlier versions (#4546). The ends are trimmed, each
     * run of white space becomes one space, and the ASCII letters become
     * upper case. A multibyte character stays as it is.
     *
     * @param string $value the raw string
     *
     * @return string
     */
    public static function normalize(string $value): string
    {
        $value = html_entity_decode(
            $value,
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        );
        // The /u form also folds the no-break space an entity decodes to. A
        // string that is not valid UTF-8 makes it fail, and the byte form
        // runs instead. The trim comes after the fold, so a no-break space
        // at an end is trimmed too.
        $folded = preg_replace('/\s+/u', ' ', $value);
        if (null === $folded) {
            $folded = (string)preg_replace('/\s+/', ' ', $value);
        }
        $folded = trim($folded);
        // strtr, not strtoupper(): PHP 7.4 reads the locale for strtoupper().
        return strtr(
            $folded,
            'abcdefghijklmnopqrstuvwxyz',
            'ABCDEFGHIJKLMNOPQRSTUVWXYZ'
        );
    }

    /**
     * The length of a string in characters.
     *
     * @param string $value the string
     *
     * @return int
     */
    private static function _length(string $value): int
    {
        if (function_exists('mb_strlen')) {
            return (int)mb_strlen($value, 'UTF-8');
        }
        return strlen($value);
    }

    /**
     * Cleans a list of ids: integers, no zero, no negative number.
     *
     * @param array $ids the raw ids
     *
     * @return int[]
     */
    public static function positiveIDs(array $ids): array
    {
        return array_values(
            array_filter(array_map('intval', $ids), function ($id) {
                return $id > 0;
            })
        );
    }

    /**
     * Why a name or alias is refused, or null when it is usable.
     *
     * One check for the model, the manufacturer and the alias. The length is
     * in characters, because the column holds characters (utf8mb3) and not
     * bytes. The caller passes its own sentences, so each class keeps its
     * own noun in the message.
     *
     * @param string $name     the name; it is trimmed here
     * @param string $emptyMsg the sentence for an empty name
     * @param string $longMsg  the sentence for a name over MAX_LENGTH
     *
     * @return string|null
     */
    public static function nameRefusal(
        string $name,
        string $emptyMsg,
        string $longMsg
    ): ?string {
        $name = trim($name);
        if ('' === $name) {
            return $emptyMsg;
        }
        if (self::_length($name) > self::MAX_LENGTH) {
            return $longMsg;
        }
        return null;
    }

    /**
     * Why a rule is refused, or null when it is usable.
     *
     * Used by HardwareModelRule::save(), here so a test needs no database.
     *
     * @param string $source  the source
     * @param string $mode    the mode
     * @param string $pattern the pattern, already normalized
     *
     * @return string|null
     */
    public static function ruleRefusal(
        string $source,
        string $mode,
        string $pattern
    ): ?string {
        if (!in_array($source, self::SOURCES, true)) {
            return _('The source must be sysproduct, sysversion or mbproductname.');
        }
        if (!in_array($mode, self::MODES, true)) {
            return _('The mode must be exact, prefix, suffix or contains.');
        }
        if ('' === $pattern) {
            return _('The pattern is empty.');
        }
        if (self::_length($pattern) > self::MAX_LENGTH) {
            return _('The pattern is longer than 250 characters.');
        }
        if ('exact' !== $mode
            && self::_length($pattern) < self::MIN_WILDCARD_LENGTH
        ) {
            return _(
                'A prefix, suffix or contains pattern needs at least 4 '
                . 'characters.'
            );
        }
        return null;
    }

    /**
     * Whether one rule matches one normalized source value.
     *
     * An empty value never matches, and an empty pattern never matches.
     *
     * @param string $mode    the mode
     * @param string $pattern the normalized pattern
     * @param string $value   the normalized source value
     *
     * @return bool
     */
    private static function _hit(
        string $mode,
        string $pattern,
        string $value
    ): bool {
        if ('' === $value || '' === $pattern) {
            return false;
        }
        $plen = strlen($pattern);
        switch ($mode) {
            case 'exact':
                return $value === $pattern;
            case 'prefix':
                return substr($value, 0, $plen) === $pattern;
            case 'suffix':
                return strlen($value) >= $plen
                    && substr($value, -$plen) === $pattern;
            case 'contains':
                return false !== strpos($value, $pattern);
        }
        return false;
    }

    /**
     * Finds the model of one machine.
     *
     * The catalog is `['manufacturers' => [id => ['name' => string,
     * 'aliases' => string[]]], 'rules' => [['model' => int, 'manufacturer' =>
     * int, 'source' => string, 'mode' => string, 'pattern' => string]]]`. The
     * names, aliases and patterns are stored normalized, and normalize() is
     * applied again here, so a hand-built catalog needs no care.
     *
     * @param string $sysman  the sysman string
     * @param array  $sources the other strings, keyed by source name:
     *                        sysproduct, sysversion and mbproductname. A key
     *                        that is missing is blank.
     * @param array  $catalog the catalog
     *
     * @return array modelID (int or null), reason (one of the reason
     *               constants), candidates (the distinct model ids that tied,
     *               sorted; empty unless the reason is ambiguous)
     */
    public static function match(
        string $sysman,
        array $sources,
        array $catalog
    ): array {
        $man = self::normalize($sysman);
        $values = [];
        $blank = '' === $man;
        foreach (self::SOURCES as $source) {
            $values[$source] = self::normalize((string)($sources[$source] ?? ''));
            if ('' !== $values[$source]) {
                $blank = false;
            }
        }
        if ($blank) {
            return self::_result(null, self::BLANK);
        }
        $manufacturerID = null;
        foreach ((array)($catalog['manufacturers'] ?? []) as $id => $row) {
            $names = array_merge(
                [(string)($row['name'] ?? '')],
                array_map('strval', (array)($row['aliases'] ?? []))
            );
            foreach ($names as $name) {
                $name = self::normalize($name);
                if ('' !== $name && $name === $man) {
                    $manufacturerID = (int)$id;
                    break 2;
                }
            }
        }
        if (null === $manufacturerID) {
            return self::_result(null, self::NO_MANUFACTURER);
        }
        $exact = [];
        $wild = [];
        foreach ((array)($catalog['rules'] ?? []) as $rule) {
            if ((int)($rule['manufacturer'] ?? 0) !== $manufacturerID) {
                continue;
            }
            $source = (string)($rule['source'] ?? '');
            $mode = (string)($rule['mode'] ?? '');
            if (!isset($values[$source])) {
                continue;
            }
            $pattern = self::normalize((string)($rule['pattern'] ?? ''));
            if (!self::_hit($mode, $pattern, $values[$source])) {
                continue;
            }
            if ('exact' === $mode) {
                $exact[(int)$rule['model']] = true;
            } else {
                $wild[(int)$rule['model']] = true;
            }
        }
        $tier = count($exact) ? $exact : $wild;
        if (!count($tier)) {
            return self::_result(null, self::NO_RULE);
        }
        $ids = array_keys($tier);
        sort($ids);
        if (count($ids) > 1) {
            return self::_result(null, self::AMBIGUOUS, $ids);
        }
        return self::_result($ids[0], self::MATCHED);
    }

    /**
     * Builds one answer.
     *
     * @param int|null $modelID    the model
     * @param string   $reason     the reason
     * @param int[]    $candidates the tied models
     *
     * @return array
     */
    private static function _result(
        ?int $modelID,
        string $reason,
        array $candidates = []
    ): array {
        return [
            'modelID' => $modelID,
            'reason' => $reason,
            'candidates' => $candidates,
        ];
    }
}
