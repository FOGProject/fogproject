<?php
/**
 * The database writes of the archive and the restore (#2964, #2974).
 *
 * PHP version 7.4+
 *
 * @category ArchiveWrites
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Service;

/**
 * Every write that the archive and restore work of ImageVerify makes.
 *
 * The main server writes the database (DbArchiveWrites). A storage node has
 * no right to write these rows, so it reports each result to the main server
 * (ApiArchiveWrites), which checks it and then calls DbArchiveWrites itself
 * (FOG\Net\NodeReportEndpoint). ImageVerify reads the rows as before.
 *
 * @category ArchiveWrites
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
interface ArchiveWrites
{
    /**
     * A pending generation is archived. The main server then trims the
     * image's older generations to its keep number.
     *
     * @param int $id      The imageArchive row.
     * @param int $bytes   The bytes stored.
     * @param int           $imageID The image of the row.
     * @param callable|null $onOk    Runs when the write took. The main server
     *                               runs it at once; a node, when the main
     *                               server answers ok for the operation.
     * @param int|null      $poolID  The pool of the row. The main server
     *                               refuses a node that reports another one.
     *
     * @return void
     */
    public function archived($id, $bytes, $imageID, ?callable $onOk = null, ?int $poolID = null);

    /**
     * A pending generation is broken.
     *
     * @param int      $id     The imageArchive row.
     * @param int|null $poolID The pool of the row (see archived()).
     *
     * @return void
     */
    public function broken($id, ?int $poolID = null);

    /**
     * An archived generation is broken: a restore found a bad chunk.
     *
     * @param int $imageID    The image.
     * @param int $generation The generation.
     *
     * @return void
     */
    public function brokenArchived($imageID, $generation, ?int $nodeID = null, ?int $poolID = null);

    /**
     * A deleted generation loses its manifest rows and its archive row.
     *
     * @param array         $row  ['id', 'imageID', 'generation', 'poolID'], as
     *                            ImageArchiveManager::rowsInState() gives it.
     * @param callable|null $onOk Runs when the write took (see archived()).
     *
     * @return void
     */
    public function drop(array $row, ?callable $onOk = null);

    /**
     * The store statistics of some nodes.
     *
     * @param int[] $nodeIDs The nodes.
     * @param array $stats   ['chunks', 'bytes', 'logical', 'at']
     *
     * @return void
     */
    public function stats(array $nodeIDs, array $stats, ?int $poolID = null);

    /**
     * Moves a restore between two states, only while it is in the first.
     *
     * @param int    $id      The restore.
     * @param string $from    The state it must be in.
     * @param string $to      The state to set.
     * @param string $message The message.
     *
     * @return bool true when the row moved
     *
     * @throws \RuntimeException when the new image has another placement
     */
    public function restoreMove($id, $from, $to, $message = '', ?int $nodeID = null, ?int $poolID = null);

    /**
     * Accept an allowed preparation result for a source on its serving node.
     *
     * @param int    $sourceID The deployment source.
     * @param int    $nodeID   The serving node.
     * @param string $state    Ready or failed.
     *
     * @return bool Whether the source changed.
     */
    public function deploymentPrepared(int $sourceID, int $nodeID, string $state, ?int $poolID = null): bool;

    /**
     * Fails an open restore.
     *
     * @param int    $id      The restore.
     * @param string $message Why.
     *
     * @return void
     */
    public function restoreFail($id, $message, ?int $nodeID = null, ?int $poolID = null);

    /**
     * The end of the Place: the new image's manifest rows, the image enabled
     * and the restore `done`, in one transaction.
     *
     * @param int    $id         The restore.
     * @param int    $newImageID The new image.
     * @param int    $generation The new image's generation.
     * @param array  $files      path => ['size', 'sha256']
     * @param string $checked    `manifest` or `ingest`.
     *
     * @return void
     *
     * @throws \Throwable when the result is not recorded
     */
    public function finishPlace(
        $id,
        $newImageID,
        $generation,
        array $files,
        $checked,
        ?int $nodeID = null,
        ?int $poolID = null
    );

    /**
     * Fails every open restore whose generation has no archive row. Only the
     * main server runs this; a node's call does nothing.
     *
     * @param string $message Why.
     *
     * @return void
     */
    public function failOrphans($message);

    /**
     * The manifest store that a verify pass reads and writes for one node:
     * hasGeneration(), forGeneration() and replace(). Reads come from the
     * database. A write of a first manifest is the writer's baseline.
     *
     * @param int $nodeID The node that verifies.
     *
     * @return object
     */
    public function manifests($nodeID);

    /**
     * Sends what was held back. The main server holds nothing.
     *
     * @return void
     */
    public function flush();
}
