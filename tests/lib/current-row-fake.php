<?php
/**
 * The currentRow() of a fake ImageVerificationManager (#2429).
 *
 * serveImage() reads the row before it writes a result over it, for the
 * audit rows. The fakes of the image verify tests keep one row in
 * `$this->row`; this gives each the same answer in one place. It also answers
 * the two questions about a repair mark, as for a copy with no mark.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

/**
 * For a fake that keeps its row in the property `row`.
 */
trait CurrentRowFake
{
    /**
     * What the real currentRow() answers, from the fake's row.
     *
     * @param int $imageID The image.
     * @param int $nodeID  The storage node.
     *
     * @return array
     */
    public function currentRow($imageID, $nodeID)
    {
        return [
            'state' => $this->row['state'],
            'generation' => $this->row['generation'] ?? 0,
            'requested' => (int)($this->row['requested'] ?? 0),
            'lastSuccessGeneration' => (int)($this->row['lastSuccessGeneration'] ?? 0),
            'repairAt' => $this->row['repairAt'] ?? null,
            'repairAttempts' => $this->row['repairAttempts'] ?? 0,
            'readAt' => $this->row['readAt'] ?? null
        ];
    }

    /**
     * No mark on the copy: serveImage() asks for every Verified result
     * (#4321). A fake that tests the marks defines its own.
     *
     * @param int    $imageID The image.
     * @param int    $nodeID  The storage node.
     * @param string $time    The start of the pass.
     *
     * @return bool
     */
    public function repairedAfter($imageID, $nodeID, $time)
    {
        return false;
    }

    /**
     * No repair window, as repairedAfter() above.
     *
     * @param int $imageID The image.
     * @param int $nodeID  The storage node.
     * @param int $seconds The length of a window.
     *
     * @return bool
     */
    public function repairWindowOpen($imageID, $nodeID, $seconds)
    {
        return false;
    }
}
