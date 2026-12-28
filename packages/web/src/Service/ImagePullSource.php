<?php
/**
 * Where an image pull gets its bytes, and what it records.
 *
 * PHP version 7.4+
 *
 * @category ImagePullSource
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Service;

/**
 * The seam between ImagePull (the staged pull, one child, one image) and the
 * two places a pull comes from: the master node of the group (ADR 0046, step
 * 2, ImagePullNodeSource) and an independent FOG server (ADR 0055, slice 3b,
 * ImagePullRemoteSource). ImagePull::pullImage() asks the source for each
 * request and tells it each result. The source owns the credential, the
 * database rows it writes and the rule for when the pull may go on.
 *
 * @category ImagePullSource
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
interface ImagePullSource
{
    /**
     * One request to the source's content.php.
     *
     * @param string   $op     manifest, file or index.
     * @param string   $path   The file path; '' for the manifest.
     * @param callable $onBody fn(string $chunk, int $status): bool.
     * @param array    $extra  More curl options, such as CURLOPT_RANGE.
     *
     * @return array status, error, errno, headers
     */
    public function request(string $op, string $path, callable $onBody, array $extra = []): array;

    /**
     * Checks the manifest body against what the source promised.
     *
     * @param string $body The manifest body, as received.
     *
     * @return string|null why it is refused; null when it is right
     */
    public function checkManifest(string $body): ?string;

    /**
     * Whether the pull may go on.
     *
     * @return bool
     */
    public function eligible(): bool;

    /**
     * Whether a file that is in the image folder already stops the pull.
     *
     * @return bool true: the pull changes nothing and calls foundLocalFiles()
     */
    public function keepsLocalFiles(): bool;

    /**
     * Records that the pull stopped for files in the image folder.
     *
     * @return void
     */
    public function foundLocalFiles(): void;

    /**
     * Shows why the pull waits, where the source has a place for it. It
     * records no result: the next pass tries again.
     *
     * @param string $message Why, one line.
     *
     * @return void
     */
    public function waiting(string $message): void;

    /**
     * The edition that the pulled image.wim must hold (#3577). The child reads
     * the file before the move and refuses the pull without it.
     *
     * @return array|null ['index', 'appliedBytes' (0 for a FOG capture)];
     *                    null when this pull has no WIM file to check
     */
    public function wimEdition(): ?array;

    /**
     * Called when every file is staged and before the move phase.
     *
     * @param bool $changes True when the move changes the image folder: a
     *                      staged file to move or an extra file to delete.
     *
     * @return bool false: nothing may move, because the image is in use or
     *              changed on this server, or its folder has the files of
     *              another image
     */
    public function beforeMove(bool $changes): bool;

    /**
     * Records a pull that checked every file.
     *
     * @param int   $generation The manifest's generation.
     * @param array $files      path => ['size', 'sha256'] of the manifest.
     * @param array $stats      started, readAt, fetched, kept.
     *
     * @return string done, or stopped when the source is no longer eligible
     *                or the image changed on this server
     */
    public function done(int $generation, array $files, array $stats): string;

    /**
     * Records a pull that failed for good: the staged files go.
     *
     * @param string $message    Why, one line.
     * @param int    $generation The manifest's generation, or the image's.
     * @param int    $started    When the image started, Unix seconds.
     *
     * @return string failed, or stopped when the source is no longer eligible
     */
    public function failed(string $message, int $generation, int $started): string;

    /**
     * Records a pull the network cut: the staged files stay.
     *
     * @param string $message    Why, one line.
     * @param int    $generation The manifest's generation, or the image's.
     * @param int    $started    When the image started, Unix seconds.
     *
     * @return string cut, or stopped when the source is no longer eligible
     */
    public function cut(string $message, int $generation, int $started): string;

    /**
     * Whether a request the network cut shows as a pause. A remote server's
     * link shows a pause; the node pull keeps its Failed row text.
     *
     * @return bool
     */
    public function pausesOnCut(): bool;
}
