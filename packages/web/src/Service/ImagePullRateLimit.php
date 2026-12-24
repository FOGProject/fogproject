<?php

namespace FOG\Service;

/**
 * One receive budget for the image data of a remote server in a pull pass.
 *
 * Curl limits sustained traffic within each request. The deadline below also
 * charges bytes from short requests that finish before curl applies its limit.
 */
class ImagePullRateLimit
{
    /** @var float */
    private $bytesPerSecond;
    /** @var float|null */
    private $deadline;
    /** @var callable */
    private $clock;
    /** @var callable */
    private $sleep;

    /**
     * @param int           $kbps  Positive limit in storage-node Kbps.
     * @param callable|null $clock Monotonic time in seconds.
     * @param callable|null $sleep Sleeps for a number of microseconds.
     */
    public function __construct(int $kbps, ?callable $clock = null, ?callable $sleep = null)
    {
        $this->bytesPerSecond = $kbps * 128.0;
        $this->clock = $clock ?? static function (): float {
            return hrtime(true) / 1000000000;
        };
        $this->sleep = $sleep ?? 'usleep';
    }

    /**
     * Keep curl's stall detection active below the configured receive rate.
     * A small read buffer at low rates bounds waiting inside the write callback.
     *
     * @return array<int,int>
     */
    public function curlOptions(): array
    {
        return [
            CURLOPT_MAX_RECV_SPEED_LARGE => (int)min($this->bytesPerSecond, PHP_INT_MAX),
            CURLOPT_LOW_SPEED_LIMIT => (int)min(ImagePull::LOW_SPEED_LIMIT, $this->bytesPerSecond / 2),
            CURLOPT_BUFFERSIZE => (int)max(1024, min(16384, $this->bytesPerSecond)),
        ];
    }

    /**
     * Charge a successful response body before giving it to the pull worker.
     * Credit from elapsed time is bounded to 125 ms, including between files.
     *
     * @param int $bytes Body bytes received.
     *
     * @return void
     */
    public function receive(int $bytes): void
    {
        $now = ($this->clock)();
        $this->deadline = max($this->deadline ?? $now, $now - 0.125) + $bytes / $this->bytesPerSecond;
        while (($remaining = $this->deadline - ($this->clock)()) > 0) {
            ($this->sleep)((int)min(1000000, ceil($remaining * 1000000)));
        }
    }
}
