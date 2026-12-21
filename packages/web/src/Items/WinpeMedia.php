<?php
/**
 * A set of WinPE boot media (#2914).
 *
 * PHP version 7.4+
 *
 * @category WinpeMedia
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Items;

use FOG\Base\FOGController;
use FOG\Router\HTTPResponseCodes;
use FOG\Util\WinpeStore;

/**
 * One set of three boot files: a BCD store, boot.sdi and boot.wim. The files
 * live on the storage host at <FOG_BASE_DIR>/winpe/<id>/ under fixed names
 * (WinpeStore). The row holds the SHA-256 and the size of each file.
 *
 * A row whose hashes are empty is incomplete. The upload writes the hashes
 * only after all files are in place, so an incomplete row is never usable.
 *
 * @category WinpeMedia
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class WinpeMedia extends FOGController
{
    /**
     * The media table.
     *
     * @var string
     */
    protected $databaseTable = 'winpeMedia';
    /**
     * The name of the stock WinPE submenu that holds the media entries.
     *
     * @var string
     */
    const MENU_NAME = 'fog.menu.winpe';
    /**
     * The table fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'wpmID',
        'name' => 'wpmName',
        'description' => 'wpmDescription',
        'bcdSHA256' => 'wpmBcdSHA256',
        'bcdSize' => 'wpmBcdSize',
        'sdiSHA256' => 'wpmSdiSHA256',
        'sdiSize' => 'wpmSdiSize',
        'wimSHA256' => 'wpmWimSHA256',
        'wimSize' => 'wpmWimSize',
        'createdTime' => 'wpmCreatedTime',
        'createdBy' => 'wpmCreatedBy',
        // 1 when an administrator flagged the media for WIM imaging (#3029).
        'wimImaging' => 'wpmWimImaging'
    ];
    /**
     * The hash and size keys are written on a new row only. After that only
     * writeFiles() writes them, through its own UPDATE, so a save() of a
     * name change from an object loaded earlier cannot put stale hashes
     * back over the hashes of a later upload.
     *
     * @var array
     */
    protected $databaseFieldsInsertOnly = [
        'bcdSHA256',
        'bcdSize',
        'sdiSHA256',
        'sdiSize',
        'wimSHA256',
        'wimSize'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'name'
    ];
    /**
     * Stores the media row.
     *
     * The name is trimmed and must not be empty or longer than the column.
     *
     * @throws \InvalidArgumentException with code 400
     *
     * @return bool|object
     */
    public function save()
    {
        $name = trim((string)$this->get('name'));
        if ('' === $name) {
            throw new \InvalidArgumentException(
                _('The name is empty.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        if (mb_strlen($name) > 250) {
            throw new \InvalidArgumentException(
                _('The name is longer than 250 characters.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        if ($name !== (string)$this->get('name')) {
            $this->set('name', $name);
        }
        $isInsert = (int)$this->get('id') < 1;
        $oldName = null;
        // The stored name is read before parent::save() overwrites it: the
        // rename below needs the old name to find the entry's old wording.
        if (!$isInsert) {
            try {
                $q = self::$DB->link()->prepare(
                    'SELECT `wpmName` FROM `winpeMedia` WHERE `wpmID` = ?'
                );
                $q->execute([(int)$this->get('id')]);
                $found = $q->fetchColumn();
                $q->closeCursor();
                $oldName = false === $found ? null : (string)$found;
            } catch (\Throwable $e) {
                self::error('WinPE media menu sync: ' . $e->getMessage());
            }
        }
        $saved = parent::save();
        if (!$saved) {
            return $saved;
        }
        // The menu sync never fails the save of the media (#3104).
        try {
            $id = (int)$this->get('id');
            if ($id >= 1) {
                if ($isInsert) {
                    $this->_addMenuEntry($id, $name);
                } elseif (null !== $oldName && $oldName !== $name) {
                    // The BINARY pxeDesc = old name guard keeps an
                    // administrator's own wording: only a description that
                    // still equals the old media name follows the rename.
                    $q = self::$DB->link()->prepare(
                        'UPDATE `pxeMenu` SET `pxeDesc` = ? '
                        . 'WHERE BINARY `pxeName` = ? AND `pxeWinpeID` = ? '
                        . 'AND BINARY `pxeDesc` = ?'
                    );
                    $q->execute([$name, self::menuEntryName($id), $id, $oldName]);
                    $q->closeCursor();
                }
            }
        } catch (\Throwable $e) {
            self::error('WinPE media menu sync: ' . $e->getMessage());
        }
        return $saved;
    }
    /**
     * The name of the boot menu entry that boots a media on its own.
     *
     * @param int $id The media id.
     *
     * @return string
     */
    public static function menuEntryName(int $id): string
    {
        return 'fog.winpe.' . $id;
    }
    /**
     * The advisory lock name for the find-or-create of the WinPE submenu.
     *
     * Server-wide like lockName(), so it carries the database: two FOG
     * databases on one MySQL server do not share it. MySQL limits a name to
     * 64 characters.
     *
     * @return string
     */
    private static function _menuLockName(): string
    {
        $db = (string)self::$DB->link()->query('SELECT DATABASE()')->fetchColumn();
        $name = 'fog_winpe_menu.' . $db;
        return strlen($name) > 64 ? 'fog_winpe_menu.' . md5($name) : $name;
    }
    /**
     * Finds the WinPE submenu, and makes it when none exists (#3104).
     *
     * Made in the Imaging submenu when exactly one exists, else at the top
     * level. A row of that name that is not a submenu, or more than one
     * row, is an administrator's: nothing is made.
     *
     * @return int The submenu id, or 0 when there is no usable submenu.
     */
    private function _winpeSubmenuID(): int
    {
        $link = self::$DB->link();
        $find = $link->prepare(
            'SELECT `pxeID`, `pxeSubmenu` FROM `pxeMenu` '
            . 'WHERE BINARY `pxeName` = ?'
        );
        $find->execute([self::MENU_NAME]);
        $there = $find->fetchAll(\PDO::FETCH_ASSOC);
        $find->closeCursor();
        if (count($there) > 1) {
            self::error(
                'WinPE media menu sync: entry not added, more than one row is named '
                . self::MENU_NAME
            );
            return 0;
        }
        if (1 === count($there)) {
            if (1 !== (int)$there[0]['pxeSubmenu']) {
                self::error(
                    'WinPE media menu sync: entry not added, the row named '
                    . self::MENU_NAME . ' is not a submenu'
                );
                return 0;
            }
            return (int)$there[0]['pxeID'];
        }
        $q = $link->prepare(
            'SELECT `pxeID` FROM `pxeMenu` WHERE BINARY `pxeName` = ? '
            . 'AND `pxeSubmenu` = 1'
        );
        // fog.menu.imaging is the stock Imaging submenu.
        $q->execute(['fog.menu.imaging']);
        $imaging = $q->fetchAll(\PDO::FETCH_COLUMN);
        $q->closeCursor();
        $parent = 1 === count($imaging) ? (int)$imaging[0] : null;
        $ins = $link->prepare(
            'INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, `pxeParams`, '
            . '`pxeRegOnly`, `pxeArgs`, `pxeDefault`, `pxeHotKeyEnable`, '
            . '`pxeKeySequence`, `pxeOrder`, `pxeParentID`, `pxeSubmenu`, '
            . '`pxeWinpeID`) VALUES (?, ?, ?, 2, NULL, 0, ?, ?, 50, ?, 1, NULL)'
        );
        $ins->execute([self::MENU_NAME, 'WinPE', '', '0', '', $parent]);
        $ins->closeCursor();
        return (int)$link->lastInsertId();
    }
    /**
     * Adds the boot menu entry of a new media (#3104).
     *
     * No entry is added when a menu row already boots the media or the
     * entry name is taken.
     *
     * @param int    $id   The media id.
     * @param string $name The media name.
     *
     * @return void
     */
    private function _addMenuEntry(int $id, string $name): void
    {
        $link = self::$DB->link();
        // One named lock around find-or-create, so two saves at once do not
        // each make a WinPE submenu.
        $lockName = self::_menuLockName();
        $l = $link->prepare('SELECT GET_LOCK(?, 10)');
        $l->execute([$lockName]);
        $got = $l->fetchColumn();
        $l->closeCursor();
        if ('1' !== (string)$got) {
            self::error(
                'WinPE media menu sync: entry not added, the menu lock is held elsewhere'
            );
            return;
        }
        try {
            $sub = $this->_winpeSubmenuID();
            if ($sub < 1) {
                return;
            }
            $q = $link->prepare(
                'SELECT 1 FROM `pxeMenu` WHERE `pxeWinpeID` = ? '
                . 'OR BINARY `pxeName` = ?'
            );
            $q->execute([$id, self::menuEntryName($id)]);
            $taken = false !== $q->fetchColumn();
            $q->closeCursor();
            if ($taken) {
                return;
            }
            $ins = $link->prepare(
                'INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, `pxeParams`, '
                . '`pxeRegOnly`, `pxeArgs`, `pxeDefault`, `pxeHotKeyEnable`, '
                . '`pxeKeySequence`, `pxeOrder`, `pxeParentID`, `pxeSubmenu`, '
                . '`pxeWinpeID`) VALUES (?, ?, ?, 2, NULL, 0, ?, ?, NULL, ?, 0, ?)'
            );
            $ins->execute([self::menuEntryName($id), $name, '', '0', '', $sub, $id]);
            $ins->closeCursor();
        } finally {
            $r = $link->prepare('SELECT RELEASE_LOCK(?)');
            $r->execute([$lockName]);
            $r->closeCursor();
        }
    }
    /**
     * Whether all three files are stored and recorded.
     *
     * A row is complete only when each file has a SHA-256 and a size. A
     * menu entry must never use a row that is not.
     *
     * @return bool
     */
    public function isComplete(): bool
    {
        $values = [];
        foreach (WinpeStore::KEYS as $key) {
            $values[$key] = [
                $this->get($key . 'SHA256'),
                $this->get($key . 'Size')
            ];
        }
        return self::valuesComplete($values);
    }
    /**
     * The one rule of "complete", for a model or for a row read in a list.
     *
     * @param array $values key (bcd, sdi, wim) => [sha256, size]
     *
     * @return bool
     */
    public static function valuesComplete(array $values): bool
    {
        foreach (WinpeStore::KEYS as $key) {
            if (!isset($values[$key])
                || 1 !== preg_match('/^[0-9a-f]{64}$/', (string)$values[$key][0])
                || (int)$values[$key][1] < 1
            ) {
                return false;
            }
        }
        return true;
    }
    /**
     * The media a WIM task boots, or null when none can (#3029).
     *
     * The lowest id among the media that are flagged for WIM imaging and
     * complete. A media swap empties the hashes first, so a media in the
     * middle of a swap is not complete and is skipped. wimboot is an x86
     * program and the shipped one is not a 32-bit UEFI program (#2969), so
     * an ARM client or a 32-bit UEFI client gets null, as the boot menu
     * hides a WinPE entry there. Null means the task is refused.
     *
     * @param bool $isArm Whether the client is ARM.
     * @param bool $efi32 Whether the client boots 32-bit UEFI.
     *
     * @return WinpeMedia|null
     */
    public static function forWimTask(bool $isArm, bool $efi32): ?WinpeMedia
    {
        if ($isArm || $efi32) {
            return null;
        }
        $q = self::$DB->link()->prepare(
            'SELECT `wpmID`, `wpmBcdSHA256`, `wpmBcdSize`, `wpmSdiSHA256`, '
            . '`wpmSdiSize`, `wpmWimSHA256`, `wpmWimSize` FROM `winpeMedia` '
            . 'WHERE `wpmWimImaging` = 1 ORDER BY `wpmID`'
        );
        $q->execute();
        $rows = $q->fetchAll(\PDO::FETCH_ASSOC);
        $q->closeCursor();
        foreach ($rows as $row) {
            $complete = self::valuesComplete(
                [
                    'bcd' => [$row['wpmBcdSHA256'], $row['wpmBcdSize']],
                    'sdi' => [$row['wpmSdiSHA256'], $row['wpmSdiSize']],
                    'wim' => [$row['wpmWimSHA256'], $row['wpmWimSize']]
                ]
            );
            if (!$complete || (int)$row['wpmID'] < 1) {
                continue;
            }
            // The model is loaded again and checked again: a delete or a
            // swap between the list read and this load leaves no complete
            // row, and the next flagged media is tried.
            $media = new WinpeMedia((int)$row['wpmID']);
            if ($media->isValid()
                && $media->isComplete()
                && 1 === (int)$media->get('wimImaging')
            ) {
                return $media;
            }
        }
        return null;
    }
    /**
     * Records the hashes and sizes of stored files.
     *
     * Call it only after WinpeStore::install() returned. Setting the values
     * does not save the row.
     *
     * @param array $described key => [sha256, size], from WinpeStore::describe
     *
     * @return static
     */
    public function recordFiles(array $described)
    {
        foreach (WinpeStore::KEYS as $key) {
            if (!isset($described[$key])) {
                continue;
            }
            $this->set($key . 'SHA256', (string)$described[$key][0]);
            $this->set($key . 'Size', (int)$described[$key][1]);
        }
        return $this;
    }
    /**
     * Seconds lockFiles() waits for another change to finish.
     *
     * @var int
     */
    public static $lockSeconds = 5;
    /**
     * Takes the MySQL advisory lock for this media's files.
     *
     * Every change to the folder (a store, a delete) holds it, so two
     * changes to one media never interleave. Without it, an edit that keeps
     * one old file could write back that file's hash after another edit had
     * replaced it, and the row would be complete over a file it did not
     * describe. The lock belongs to the connection, so MySQL frees it if the
     * request dies.
     *
     * @return string|null The lock name for unlockFiles(), or null when the
     *                     lock is held elsewhere or the database cannot lock.
     */
    public function lockFiles(): ?string
    {
        try {
            $name = $this->lockName();
            $q = self::$DB->link()->prepare('SELECT GET_LOCK(?, ?)');
            $q->execute([$name, (int)self::$lockSeconds]);
            $got = $q->fetchColumn();
            $q->closeCursor();
        } catch (\Throwable $e) {
            self::error('WinPE media lock: ' . $e->getMessage());
            return null;
        }
        return '1' === (string)$got ? $name : null;
    }
    /**
     * The advisory lock name for this media.
     *
     * GET_LOCK names are server-wide and ids restart in every database, so
     * the name carries the database: two FOG databases on one MySQL server
     * do not block each other. MySQL limits a name to 64 characters.
     *
     * @return string
     */
    public function lockName(): string
    {
        $db = (string)self::$DB->link()->query('SELECT DATABASE()')->fetchColumn();
        $name = 'fog_winpe_media.' . $db . '.' . (int)$this->get('id');
        return strlen($name) > 64 ? 'fog_winpe_media.' . md5($name) : $name;
    }
    /**
     * Whether this media's row is still in the table.
     *
     * Read under the lock: a delete that finished first leaves no row, and a
     * store must not then put files back with nothing to name them.
     *
     * @return bool
     */
    public function rowExists(): bool
    {
        $q = self::$DB->link()->prepare('SELECT 1 FROM `winpeMedia` WHERE `wpmID` = ?');
        $q->execute([(int)$this->get('id')]);
        $found = false !== $q->fetchColumn();
        $q->closeCursor();
        return $found;
    }
    /**
     * The names of the iPXE menu entries that boot this media.
     *
     * @return string[]
     */
    public function menuEntryNames(): array
    {
        $q = self::$DB->link()->prepare(
            'SELECT `pxeName` FROM `pxeMenu` WHERE `pxeWinpeID` = ? ORDER BY `pxeName`'
        );
        $q->execute([(int)$this->get('id')]);
        $names = $q->fetchAll(\PDO::FETCH_COLUMN);
        $q->closeCursor();
        return array_map('strval', $names);
    }
    /**
     * Frees what lockFiles() took.
     *
     * @param string|null $name What lockFiles() returned.
     *
     * @return void
     */
    public static function unlockFiles(?string $name)
    {
        if (null === $name) {
            return;
        }
        try {
            $q = self::$DB->link()->prepare('SELECT RELEASE_LOCK(?)');
            $q->execute([$name]);
            $q->closeCursor();
        } catch (\Throwable $e) {
            self::error('WinPE media unlock: ' . $e->getMessage());
        }
    }
    /**
     * Reads the six stored values from the database now.
     *
     * @return array key (bcd, sdi, wim) => [sha256, size]
     */
    public function storedFiles(): array
    {
        $q = self::$DB->link()->prepare(
            'SELECT `wpmBcdSHA256`, `wpmBcdSize`, `wpmSdiSHA256`, '
            . '`wpmSdiSize`, `wpmWimSHA256`, `wpmWimSize` '
            . 'FROM `winpeMedia` WHERE `wpmID` = ?'
        );
        $q->execute([(int)$this->get('id')]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);
        $q->closeCursor();
        $row = is_array($row) ? $row : [];
        return [
            'bcd' => [(string)($row['wpmBcdSHA256'] ?? ''), (int)($row['wpmBcdSize'] ?? 0)],
            'sdi' => [(string)($row['wpmSdiSHA256'] ?? ''), (int)($row['wpmSdiSize'] ?? 0)],
            'wim' => [(string)($row['wpmWimSHA256'] ?? ''), (int)($row['wpmWimSize'] ?? 0)]
        ];
    }
    /**
     * Empties every hash and size, which makes the row incomplete.
     *
     * @return static
     */
    public function clearFiles()
    {
        foreach (WinpeStore::KEYS as $key) {
            $this->set($key . 'SHA256', '');
            $this->set($key . 'Size', 0);
        }
        return $this;
    }
    /**
     * Writes the six hash and size values to the row.
     *
     * A direct UPDATE of those columns only, so it does not touch the name
     * or the description and does not run the edit baseline a second time.
     *
     * @return bool
     */
    public function writeFiles(): bool
    {
        $q = self::$DB->link()->prepare(
            'UPDATE `winpeMedia` SET `wpmBcdSHA256` = ?, `wpmBcdSize` = ?, '
            . '`wpmSdiSHA256` = ?, `wpmSdiSize` = ?, '
            . '`wpmWimSHA256` = ?, `wpmWimSize` = ? WHERE `wpmID` = ?'
        );
        $ok = $q->execute(
            [
                (string)$this->get('bcdSHA256'),
                (int)$this->get('bcdSize'),
                (string)$this->get('sdiSHA256'),
                (int)$this->get('sdiSize'),
                (string)$this->get('wimSHA256'),
                (int)$this->get('wimSize'),
                (int)$this->get('id')
            ]
        );
        $q->closeCursor();
        return (bool)$ok;
    }
    /**
     * Removes the media folder from the storage host, then the row.
     *
     * The folder goes first, over the SFTP session the upload uses. If the
     * folder cannot be removed, the row stays, so the files are never left
     * with no row to name them. A media that an iPXE menu entry uses is
     * refused first, with nothing touched (#2914).
     *
     * @param string $key the key to match on
     *
     * @throws \InvalidArgumentException When a menu entry uses this media.
     *
     * @return object|bool
     */
    public function destroy($key = 'id')
    {
        $id = (int)$this->get('id');
        if ($id >= 1) {
            $gone = false;
            $session = null;
            // A store in progress keeps the folder: the delete is refused.
            $lock = $this->lockFiles();
            if (null === $lock) {
                self::error('WinPE media delete: another change to media ' . $id . ' is in progress');
                return false;
            }
            try {
                // Checked under the lock and before anything is touched: a
                // media that a menu entry boots must not lose its files. The
                // foreign key (RESTRICT) refuses the row delete too, but
                // only after the folder was gone. An InvalidArgumentException
                // reaches the delete page as a 400 with this text.
                $own = self::menuEntryName($id);
                $users = array_values(
                    array_filter(
                        $this->menuEntryNames(),
                        function ($entry) use ($own) {
                            return $entry !== $own;
                        }
                    )
                );
                if (count($users) > 0) {
                    throw new \InvalidArgumentException(
                        sprintf(
                            _('This WinPE media is used by the iPXE menu entry %s. Change or delete that entry first.'),
                            implode(', ', $users)
                        ),
                        HTTPResponseCodes::HTTP_BAD_REQUEST
                    );
                }
                try {
                    $session = WinpeStore::transport();
                    $gone = WinpeStore::remove(
                        $session,
                        WinpeStore::baseDir(),
                        $id
                    );
                } catch (\Throwable $e) {
                    self::error('WinPE media delete: ' . $e->getMessage());
                }
                if (null !== $session) {
                    $session->close();
                }
                if (!$gone) {
                    return false;
                }
                // The files are gone. Empty the hashes before the row goes,
                // so a row whose delete fails is incomplete, never a boot
                // entry over files that are not there.
                $this->clearFiles()->writeFiles();
                // The media's own menu entry goes with it, by a hard delete:
                // a recycle bin copy would point at deleted media. The menu
                // password and scope rows of the entry go by their cascades.
                try {
                    $q = self::$DB->link()->prepare(
                        'DELETE FROM `pxeMenu` WHERE BINARY `pxeName` = ? '
                        . 'AND `pxeWinpeID` = ?'
                    );
                    $q->execute([$own, $id]);
                    $q->closeCursor();
                } catch (\Throwable $e) {
                    self::error('WinPE media delete: ' . $e->getMessage());
                    return false;
                }
                return parent::destroy($key);
            } finally {
                self::unlockFiles($lock);
            }
        }
        return parent::destroy($key);
    }
}
