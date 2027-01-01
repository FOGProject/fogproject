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
 * How it matches:
 *  - The rules are one list, in the order the user gave them. The matcher
 *    tries them from the top and stops at the first match (#3829). It ranks
 *    no mode and no manufacturer over another.
 *  - A rule that names a manufacturer applies only to a machine of that
 *    manufacturer: the normalized sysman string must equal the normalized
 *    name of the manufacturer, or one of its aliases. A rule that names none
 *    (NULL, "any manufacturer") applies to every machine.
 *  - A rule has one or more conditions, and it matches when every one of
 *    them does (#3828). Their number gives a rule no priority.
 *  - A condition names one source (see SOURCES), one mode (exact, prefix,
 *    suffix or contains) and one literal pattern. The comparison is a plain
 *    string comparison. A `%`, an `_` or a `*` in a pattern is a literal
 *    character. There is no LIKE and no regular expression.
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
    const SOURCES = [
        'sysproduct', 'sysversion', 'mbproductname', 'sysserial', 'caseasset'
    ];
    /**
     * The sources that name a kind of machine. With these and the manufacturer
     * blank the read is empty (isEmptyRead()), whatever the serial number and
     * the asset tag say. match() can still find a model by those two, but
     * HardwareModelAssignment::forHost() never takes a model off a host, or
     * swaps it, on an empty read.
     *
     * @var string[]
     */
    const MODEL_SOURCES = ['sysproduct', 'sysversion', 'mbproductname'];
    /**
     * The match modes a rule may name.
     *
     * @var string[]
     */
    const MODES = ['exact', 'prefix', 'suffix', 'contains'];
    /**
     * The most conditions one rule may have.
     *
     * @var int
     */
    const MAX_CONDITIONS = 5;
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
     * Why one condition of a rule is refused, or null when it is usable.
     *
     * Here, not in HardwareModelRule, so a test needs no database.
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
            return _(
                'The source must be sysproduct, sysversion, mbproductname, '
                . 'sysserial or caseasset.'
            );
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
                'A pattern for Starts with (prefix), Ends with (suffix) or '
                . 'Contains needs at least 4 characters.'
            );
        }
        return null;
    }

    /**
     * Reads a list of conditions: the ones of a rule after the first, as
     * hardwareModelRules.hwrConditions holds them or as a client sends them.
     *
     * The caller must tell null from []: a rule whose list cannot be read has
     * conditions that nobody knows, so it is not a rule with one condition.
     *
     * @param mixed $value null for none, JSON text, or the list itself
     *
     * @return array|null each source, mode and pattern; [] for none; null
     *                    when it is not such a list
     */
    public static function conditionList($value): ?array
    {
        if (null === $value) {
            return [];
        }
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        if (!is_array($value)
            || !$value
            || array_keys($value) !== range(0, count($value) - 1)
        ) {
            return null;
        }
        $list = [];
        foreach ($value as $sent) {
            // The body of a REST request has objects.
            $sent = $sent instanceof \stdClass ? get_object_vars($sent) : $sent;
            if (!is_array($sent) || 3 !== count($sent)) {
                return null;
            }
            $condition = [];
            foreach (['source', 'mode', 'pattern'] as $key) {
                if (!is_string($sent[$key] ?? null)) {
                    return null;
                }
                $condition[$key] = $sent[$key];
            }
            $list[] = $condition;
        }
        return $list;
    }

    /**
     * Puts the conditions of one rule in the one order that FOG stores: by
     * SOURCES, then the mode, then the pattern. So "A and B" and "B and A"
     * are one rule.
     *
     * @param array $conditions each source, mode and pattern (normalized)
     *
     * @return array
     */
    public static function sortConditions(array $conditions): array
    {
        $places = array_flip(self::SOURCES);
        usort($conditions, static function (array $a, array $b) use ($places): int {
            // strcmp(), because <=> compares "10" and "1e1" as numbers.
            return $places[$a['source']] <=> $places[$b['source']]
                ?: strcmp($a['mode'], $b['mode'])
                ?: strcmp($a['pattern'], $b['pattern']);
        });
        return $conditions;
    }

    /**
     * Why the conditions of a rule are refused, or null when they are usable.
     *
     * @param array $conditions all of them, each source, mode and pattern
     *                          (normalized)
     *
     * @return string|null
     */
    public static function conditionsRefusal(array $conditions): ?string
    {
        if (count($conditions) > self::MAX_CONDITIONS) {
            return _('A rule can have at most 5 conditions.');
        }
        foreach ($conditions as $i => $condition) {
            $refusal = self::ruleRefusal(
                $condition['source'],
                $condition['mode'],
                $condition['pattern']
            );
            if (null !== $refusal) {
                return $refusal;
            }
            // The pattern column is utf8mb3, so it holds no character above
            // U+FFFF. A condition in the list would hold one, and then the sort
            // would decide what is refused. Text that is no UTF-8 fails too.
            if (1 !== preg_match('/^[\x{0}-\x{FFFF}]*$/Du', $condition['pattern'])) {
                return _('The pattern has a character that FOG cannot store.');
            }
            if (in_array($condition, array_slice($conditions, 0, $i), true)) {
                return _('A rule cannot have the same condition twice.');
            }
        }
        return null;
    }

    /**
     * Whether every condition of a rule matches.
     *
     * @param array $rule   one rule of the catalog, see match()
     * @param array $values the normalized source values, by source
     *
     * @return bool
     */
    private static function _allHit(array $rule, array $values): bool
    {
        $hits = static function (array $condition) use ($values): bool {
            return self::_hit(
                (string)($condition['mode'] ?? ''),
                self::normalize((string)($condition['pattern'] ?? '')),
                $values[(string)($condition['source'] ?? '')] ?? ''
            );
        };
        // The first one decides for most rules, so the list is read after it.
        if (!$hits($rule)) {
            return false;
        }
        $others = self::conditionList($rule['conditions'] ?? null);
        if (null === $others) {
            return false;
        }
        foreach ($others as $condition) {
            if (!$hits($condition)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether one condition matches one normalized source value.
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
     * Whether the manufacturer and every MODEL_SOURCES string are blank.
     *
     * @param string $sysman  the sysman string
     * @param array  $sources the other strings, keyed by source name
     *
     * @return bool
     */
    public static function isEmptyRead(string $sysman, array $sources): bool
    {
        if ('' !== self::normalize($sysman)) {
            return false;
        }
        foreach (self::MODEL_SOURCES as $source) {
            if ('' !== self::normalize((string)($sources[$source] ?? ''))) {
                return false;
            }
        }
        return true;
    }

    /**
     * Finds the model of one machine.
     *
     * The catalog is `['manufacturers' => [id => ['name' => string,
     * 'aliases' => string[]]], 'rules' => [['model' => int, 'manufacturer' =>
     * int or null, 'source' => string, 'mode' => string, 'pattern' =>
     * string, 'conditions' => the others, see conditionList()]]]`. The rules
     * are in list order: the first that matches gives the model. A null
     * manufacturer is any manufacturer; a 0 is none. A rule whose
     * `conditions` cannot be read never matches. The names, aliases and
     * patterns are stored normalized, and normalize() is applied again here,
     * so a hand-built catalog needs no care.
     *
     * @param string $sysman  the sysman string
     * @param array  $sources the other strings, keyed by source name (see
     *                        SOURCES). A key that is missing is blank.
     * @param array  $catalog the catalog
     *
     * @return array modelID (int or null), reason (one of the reason
     *               constants)
     */
    public static function match(
        string $sysman,
        array $sources,
        array $catalog
    ): array {
        $values = [];
        foreach (self::SOURCES as $source) {
            $values[$source] = self::normalize((string)($sources[$source] ?? ''));
        }
        $manufacturerID = self::_manufacturerOf(
            self::normalize($sysman),
            (array)($catalog['manufacturers'] ?? [])
        );
        foreach ((array)($catalog['rules'] ?? []) as $rule) {
            $of = $rule['manufacturer'] ?? null;
            if (null !== $of && (int)$of !== $manufacturerID) {
                continue;
            }
            if (self::_allHit($rule, $values)) {
                return [
                    'modelID' => (int)$rule['model'],
                    'reason' => self::MATCHED
                ];
            }
        }
        if (self::isEmptyRead($sysman, $sources)) {
            $reason = self::BLANK;
        } elseif (null === $manufacturerID) {
            $reason = self::NO_MANUFACTURER;
        } else {
            $reason = self::NO_RULE;
        }
        return ['modelID' => null, 'reason' => $reason];
    }

    /**
     * The manufacturer that has this name or alias.
     *
     * @param string $man           the normalized sysman string
     * @param array  $manufacturers the manufacturers of the catalog
     *
     * @return int|null
     */
    private static function _manufacturerOf(
        string $man,
        array $manufacturers
    ): ?int {
        if ('' === $man) {
            return null;
        }
        foreach ($manufacturers as $id => $row) {
            $names = array_merge(
                [(string)($row['name'] ?? '')],
                array_map('strval', (array)($row['aliases'] ?? []))
            );
            foreach ($names as $name) {
                if (self::normalize($name) === $man) {
                    return (int)$id;
                }
            }
        }
        return null;
    }
}
