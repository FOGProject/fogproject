<?php
/**
 * Seal the stored credentials (#3156).
 *
 * One statement: StoredSecret::sweepQuietly(). The sweep does two things, in
 * this order:
 *
 * 1. It widens each sealed column that is too narrow to TEXT, and drops each
 *    UNIQUE index that covers one (StoredSecret::widen()). The columns are
 *    the sealed fields of core's Host and StorageNode and of every installed
 *    plugin's items. A sealed value is "fogsec1:" and two hex strings, so it
 *    is longer than the plain value. Each column is read from
 *    information_schema first, so a second run changes nothing.
 * 2. It seals every plain stored secret.
 *
 * The sweep also ends every schema deploy and every plugin install, so a
 * plugin installed after this step is widened and sealed there. No plugin
 * changes its own schema for this.
 *
 * The statement returns true in every case: a missing or wrong stored.key
 * seals nothing and logs one line. A failed step would lock the UI. The
 * dashboard warns instead, and the next sweep seals the values once the key
 * is back.
 *
 * @category Schema
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
return [
    'id' => 'gh3156-seal-stored-secrets',
    'requires' => ['gh3169-hash-api-tokens'],
    'run' => function (): array {
        return [
            function () {
                \FOG\Util\StoredSecret::sweepQuietly(
                    \FOG\Db\DatabaseManager::getLink()
                );
                return true;
            },
        ];
    },
];
