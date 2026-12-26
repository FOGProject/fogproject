<?php
/**
 * What FOG remembers for a user, as the Preferences dialog lists it.
 *
 * PHP version 7.4+
 *
 * @category SavedPrefs
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Base\FOGBase;
use FOG\Db\PDODB;
use FOG\Items\User;
use FOG\Managers\UserPrefManager;

/**
 * What FOG remembers for a user, as the Preferences dialog lists it (#3975).
 *
 * It only reads, and gives each preference a name. The browser deletes with
 * DELETE /system/userpref/{key}.
 *
 * @category SavedPrefs
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class SavedPrefs extends FOGBase
{
    /**
     * The preferences that have their own control in the dialog.
     *
     * @var array
     */
    const SETTINGS = [
        self::THEME_PREF,
        User::LANGUAGE_PREF,
        self::TIMEZONE_PREF,
        self::TIME_FORMAT_PREF
    ];
    /**
     * The options of the log viewer. The keys are those of
     * fog.logviewer.list.js.
     *
     * @var array
     */
    const LOG_VIEWER = ['logviewer.linesToShow', 'logviewer.reverseOrder'];
    /**
     * What the key of a search row adds to the key of its table.
     *
     * @var string
     */
    const SEARCH_ROW = '.searchrow';

    /**
     * What is saved for a user.
     *
     * "keys" holds every key, also the ones that no row shows, so that "Reset
     * all preferences" leaves nothing behind.
     *
     * @param int   $userID the user, from the session
     * @param array $pages  the menu titles: node => title
     * @param int   $now    the time now, Unix seconds
     *
     * @throws \Throwable when the preferences cannot be read
     *
     * @return array keys, groups and empty
     */
    public static function listed(int $userID, array $pages, int $now): array
    {
        $prefs = self::_read($userID);
        $keys = array_map('strval', array_keys($prefs));
        $groups = self::_groups($prefs, $pages, $now);

        return [
            'keys' => $keys,
            'groups' => $groups,
            'empty' => !$groups && !array_intersect(self::SETTINGS, $keys)
        ];
    }
    /**
     * Every preference of a user. A failed read throws: "nothing is saved" is
     * not the answer to it.
     *
     * @param int $userID the user
     *
     * @return array key => value
     */
    private static function _read(int $userID): array
    {
        $throwing = PDODB::$throwOnQueryError;
        PDODB::$throwOnQueryError = true;
        try {
            return (new UserPrefManager())->fetchAll($userID);
        } finally {
            PDODB::$throwOnQueryError = $throwing;
        }
    }
    /**
     * The rows of the dialog, in their groups. A group with no rows is left
     * out.
     *
     * @param array $prefs key => value
     * @param array $pages node => title
     * @param int   $now   the time now, Unix seconds
     *
     * @return array one array per group: id, title, button and rows. A row
     *               has name, note and keys.
     */
    private static function _groups(array $prefs, array $pages, int $now): array
    {
        $notices = $tables = $log = $other = [];
        $names = null;
        foreach ($prefs as $key => $value) {
            $key = (string)$key;
            if (in_array($key, self::SETTINGS, true)) {
                continue;
            }
            if (in_array($key, self::LOG_VIEWER, true)) {
                $log[] = $key;
                continue;
            }
            $hidden = self::_hiddenNotice($key, (string)$value);
            if (null !== $hidden) {
                if (null !== $hidden['until'] && $hidden['until'] <= $now) {
                    continue;
                }
                $names = $names ?? Notices::names(self::_hidesPluginNotice($prefs));
                $notices[] = [
                    'name' => $names[$hidden['key']] ?? $key,
                    'note' => self::_until($hidden['until']),
                    'keys' => [$key]
                ];
                continue;
            }
            $table = self::_table($key, $pages);
            if (null !== $table) {
                $id = $table['id'];
                unset($table['id']);
                $tables[$id] = $tables[$id] ?? $table + ['keys' => []];
                $tables[$id]['keys'][] = $key;
                continue;
            }
            $other[] = ['name' => $key, 'note' => '', 'keys' => [$key]];
        }
        usort(
            $tables,
            static function (array $a, array $b): int {
                return strnatcasecmp(
                    $a['name'] . ' ' . $a['note'],
                    $b['name'] . ' ' . $b['note']
                );
            }
        );
        $reset = _('Reset');
        $groups = [
            ['notices', _('Hidden notices'), _('Show again'), $notices],
            ['tables', _('Table layouts'), $reset, $tables],
            [
                'log',
                _('Log viewer'),
                $reset,
                $log ? [['name' => _('Lines and order'), 'note' => '', 'keys' => $log]] : []
            ],
            ['other', _('Other'), $reset, $other]
        ];
        $shown = [];
        foreach ($groups as list($id, $title, $button, $rows)) {
            if ($rows) {
                $shown[] = [
                    'id' => $id,
                    'title' => $title,
                    'button' => $button,
                    'rows' => $rows
                ];
            }
        }
        return $shown;
    }
    /**
     * The notice that a preference hides.
     *
     * @param string $key   the preference key
     * @param string $value the preference value
     *
     * @return array|null key and until (Unix seconds, null for permanently);
     *                    null when the preference hides no notice
     */
    private static function _hiddenNotice(string $key, string $value): ?array
    {
        if (0 !== strpos($key, Notices::PREF_PREFIX)) {
            return null;
        }
        $choice = json_decode($value, true);
        if (!is_array($choice) || !array_key_exists('until', $choice)) {
            return null;
        }
        $until = $choice['until'];
        if (null !== $until && !is_int($until)) {
            return null;
        }
        return [
            'key' => (string)substr($key, strlen(Notices::PREF_PREFIX)),
            'until' => $until
        ];
    }
    /**
     * Whether one of the preferences hides the notice of a plugin.
     *
     * @param array $prefs key => value
     *
     * @return bool
     */
    private static function _hidesPluginNotice(array $prefs): bool
    {
        foreach (array_keys($prefs) as $key) {
            if (0 === strpos((string)$key, Notices::PREF_PREFIX . 'plugin.')) {
                return true;
            }
        }
        return false;
    }
    /**
     * How long a notice stays hidden, in words.
     *
     * @param int|null $until Unix seconds, null for permanently
     *
     * @return string
     */
    private static function _until(?int $until): string
    {
        if (null === $until) {
            return _('permanently');
        }
        return sprintf(
            _('until %s'),
            self::formatTime('@' . $until, self::displayFormat('datetime-short'))
        );
    }
    /**
     * The table that a preference belongs to.
     *
     * The key is dt.<node>.<sub>.<table id>, from fogStateKey(). The search
     * row of a table adds SEARCH_ROW. A page opened without a sub is its list.
     *
     * @param string $key   the preference key
     * @param array  $pages node => title
     *
     * @return array|null id (the same for all keys of one table), name and
     *                    note; null when it is not the key of a table
     */
    private static function _table(string $key, array $pages): ?array
    {
        $base = $key;
        if (self::SEARCH_ROW === substr($key, -strlen(self::SEARCH_ROW))) {
            $base = (string)substr($key, 0, -strlen(self::SEARCH_ROW));
        }
        $parts = explode('.', $base, 4);
        if (4 !== count($parts) || 'dt' !== $parts[0] || '' === $parts[3]) {
            return null;
        }
        list(, $node, $sub, $table) = $parts;
        $isList = 'dataTable' === $table && in_array($sub, ['', 'list'], true);
        $id = $isList ? 'dt.' . $node . '.list.dataTable' : $base;
        if (!isset($pages[$node])) {
            return ['id' => $id, 'name' => $id, 'note' => ''];
        }
        return [
            'id' => $id,
            'name' => $pages[$node],
            'note' => $isList ? '' : ltrim($sub . ' / ' . $table, ' /')
        ];
    }
}
