<?php
/**
 * The image stores as a person sees them: a name, and the folders that lead to
 * each one (#4248).
 *
 * PHP version 7.4+
 *
 * @category ImageStores
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Router\HTTPResponseCodes;

/**
 * The rules to list and to name the image stores, for the page and for the API
 * (ADR 0076). StoreAttachments makes the records.
 *
 * Each method checks who asks. A user sees only the folders of the storage nodes
 * that they can see. A store with no such folder is the same as one that is not
 * there. Nothing here tells that another folder uses the store: not its count,
 * not the ID in the folder, and not when FOG found the store.
 *
 * A refusal is a \RuntimeException with code 400 or 404. A missing permission is
 * the exception of Authorization::assertPermission(), code 403.
 *
 * @category ImageStores
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class ImageStores extends FOGBase
{
    /**
     * How many characters of a name fit in istName.
     *
     * @var int
     */
    const NAME_LENGTH = 250;

    /**
     * The stores that the user can see, in the order of their names.
     *
     * @return array<int, array{id: int, name: string, named: bool, folders: array<int, array{nodeID: int, nodeName: string, nodeEnabled: bool, path: string}>}>
     */
    public static function listing(): array
    {
        Authorization::assertPermission('storagenode.view');
        $stores = self::_stores();
        usort($stores, static function (array $a, array $b): int {
            return strnatcasecmp($a['name'], $b['name']) ?: $a['id'] <=> $b['id'];
        });
        return $stores;
    }

    /**
     * One store.
     *
     * @param int $id The store.
     *
     * @throws \RuntimeException code 404
     *
     * @return array<string, mixed> As a row of listing().
     */
    public static function one(int $id): array
    {
        Authorization::assertPermission('storagenode.view');
        $store = self::_stores($id)[$id] ?? null;
        if (null === $store) {
            throw self::_notFound();
        }
        return $store;
    }

    /**
     * Gives a store a name. An empty text brings the automatic name back.
     *
     * The text is checked before the store is looked for, so a 400 never tells
     * whether a store is there.
     *
     * @param int    $id   The store.
     * @param string $name The name.
     *
     * @throws \RuntimeException code 400 or 404
     *
     * @return array<string, mixed> As a row of listing().
     */
    public static function rename(int $id, string $name): array
    {
        Authorization::assertPermission('storagenode.view');
        Authorization::assertPermission('storagenode.edit');
        $name = self::_text($name);
        return self::$DB->retryTransaction(static function () use ($id, $name): array {
            // First, so that the folders below are the ones of now: the
            // transaction takes its view of the database at its first plain read.
            $record = self::_rows('SELECT `istName` FROM `imageStores` WHERE `istID` = ? FOR UPDATE', $id);
            $store = self::_stores($id)[$id] ?? null;
            if ([] === $record || null === $store) {
                throw self::_notFound();
            }
            // A client can read a store and send it back. The automatic name can
            // hold a node that another user cannot see, so it is not stored. An
            // automatic name from before a change of the folders is stored.
            $new = $name === trim(self::automaticName($store)) ? '' : $name;
            $old = (string)$record[0]['istName'];
            if ($new !== $old) {
                self::$DB->link()->prepare('UPDATE `imageStores` SET `istName` = ? WHERE `istID` = ?')->execute([$new, $id]);
                self::_audit($store, $old, $new);
            }
            return self::_named($store, $new);
        });
    }

    /**
     * The name of a store that no person named: its first folder that the user
     * can see.
     *
     * @param array $store A row of listing().
     *
     * @return string
     */
    public static function automaticName(array $store): string
    {
        return $store['folders'][0]['nodeName'] . ': ' . $store['folders'][0]['path'];
    }

    /**
     * The stores with a folder of a node that the user can see.
     *
     * @param int|null $id One store only.
     *
     * @return array<int, array<string, mixed>> Rows of listing() by ID.
     */
    private static function _stores(?int $id = null): array
    {
        $names = [];
        $folders = [];
        $seen = [];
        $rows = self::_rows(
            'SELECT `istID`, `istName`, `ngmID`, `ngmMemberName`, `ngmIsEnabled`, `ispPath` FROM `imageStorePlaces`'
            . ' JOIN `imageStores` ON `istID` = `ispAttachedStoreID` JOIN `nfsGroupMembers` ON `ngmID` = `ispNodeID`'
            . (null === $id ? '' : ' WHERE `istID` = ?')
            . ' ORDER BY `ngmMemberName`, `ispPath`, `ispID`',
            ...(null === $id ? [] : [$id])
        );
        foreach ($rows as $row) {
            $nodeID = (int)$row['ngmID'];
            // objectInScope() allows an ID below 1.
            $seen[$nodeID] = $seen[$nodeID] ?? ($nodeID > 0 && Authorization::objectInScope('storagenode', $nodeID));
            if ($seen[$nodeID]) {
                $names[(int)$row['istID']] = (string)$row['istName'];
                $folders[(int)$row['istID']][] = [
                    'nodeID' => $nodeID,
                    'nodeName' => (string)$row['ngmMemberName'],
                    'nodeEnabled' => '1' === (string)$row['ngmIsEnabled'],
                    'path' => (string)$row['ispPath']
                ];
            }
        }
        $stores = [];
        foreach ($folders as $storeID => $list) {
            $stores[$storeID] = self::_named(['id' => $storeID, 'name' => '', 'named' => false, 'folders' => $list], $names[$storeID]);
        }
        return $stores;
    }

    /** A row with the name that a person set, or the automatic one for ''. */
    private static function _named(array $store, string $name): array
    {
        return array_merge($store, [
            'name' => '' === $name ? self::automaticName($store) : $name,
            'named' => '' !== $name
        ]);
    }

    /**
     * The text of a name, without the spaces around it.
     *
     * @param string $name What the caller sent.
     *
     * @throws \RuntimeException code 400
     *
     * @return string
     */
    private static function _text(string $name): string
    {
        $text = trim($name);
        $refusal = '';
        if (!mb_check_encoding($name, 'UTF-8')) {
            $refusal = _('The name is not valid UTF-8 text.');
        } elseif (mb_strlen($text, 'UTF-8') > self::NAME_LENGTH) {
            $refusal = sprintf(_('The name can have at most %d characters.'), self::NAME_LENGTH);
        } elseif (1 === preg_match('/[\x00-\x1F\x7F]/', $text)) {
            $refusal = _('The name must be one line of text, with no control characters.');
        } elseif (1 === preg_match('/[\x{10000}-\x{10FFFF}]/u', $text)) {
            // The table is utf8mb3.
            $refusal = _('The name has a character that FOG cannot store, such as an emoji.');
        }
        if ('' !== $refusal) {
            throw new \RuntimeException($refusal, HTTPResponseCodes::HTTP_BAD_REQUEST);
        }
        return $text;
    }

    /** A store that the user cannot see and one that is not there read the same. */
    private static function _notFound(): \RuntimeException
    {
        return new \RuntimeException(_('This image store was not found.'), HTTPResponseCodes::HTTP_NOT_FOUND);
    }

    /**
     * Writes the audit row of a new name. The subject is a storage node, so that
     * the site rules of the audit log apply. With no row the exception rolls the
     * change back.
     *
     * @param array  $store A row of listing().
     * @param string $old   The name that a person set before, '' for none.
     * @param string $new   The name that the person set now, '' for none.
     *
     * @throws \RuntimeException
     *
     * @return void
     */
    private static function _audit(array $store, string $old, string $new): void
    {
        $audit = Audit::recordAside(
            [
                'type' => Audit::IMAGESTORE_RENAMED,
                'subjectType' => 'storagenode',
                'subjectID' => $store['folders'][0]['nodeID'],
                'subjectLabel' => $store['folders'][0]['nodeName'],
                'permission' => 'storagenode.edit',
                'outcome' => Audit::ALLOWED,
                'renderable' => 1,
                'text' => sprintf('image store %d: name "%s" -> "%s"', $store['id'], $old, $new)
            ]
        );
        if (!$audit) {
            throw new \RuntimeException(_('The audit log could not be written. Nothing was changed.'));
        }
    }

    /**
     * The rows of a statement.
     *
     * @param string $sql       the statement
     * @param int    ...$values its values
     *
     * @return array[]
     */
    private static function _rows(string $sql, int ...$values): array
    {
        $statement = self::$DB->link()->prepare($sql);
        $statement->execute($values);
        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }
}
