<?php
/**
 * An in-memory WinpeTransport for the WinPE tests (#2914).
 *
 * It stands in for the SFTP session at its boundary. It keeps files and
 * folders in arrays, refuses a rename onto an existing file (as OpenSSH
 * does), and can be told to fail one operation on a path.
 *
 * Included, never run: run-all.sh globs tests/*.test.php at the top level
 * only, so a helper in tests/lib/ is invisible to it.
 */

require_once __DIR__ . '/fog-test-harness.php';

/**
 * The fake session.
 */
final class WinpeFakeTransport implements \FOG\Util\WinpeTransport
{
    /** @var array path => bytes */
    private $files = [];
    /** @var array path => mode */
    private $modeOf = [];
    /** @var string[] */
    private $folders = [];
    /** @var string[] every remote path an operation was given */
    private $touched = [];
    /** @var array [op, needle, position] */
    private $failures = [];
    /** @var bool */
    public $closed = false;
    /** @var callable|null called with (from, to) before each rename */
    public $onRename = null;

    /**
     * Makes one operation fail.
     *
     * @param string $op       put, rename, chmod, unlink, mkdir or removeTree
     * @param string $needle   the failure applies when a path contains this
     * @param string $position 'any' path argument, or 'from' (the first)
     *
     * @return void
     */
    public function failOn(string $op, string $needle, string $position = 'any'): void
    {
        $this->failures[] = [$op, $needle, $position];
    }

    /**
     * Whether a configured failure applies to a call.
     *
     * @param string   $op   the operation
     * @param string[] $args the remote paths of the call
     *
     * @return bool
     */
    private function fails(string $op, array $args): bool
    {
        foreach ($this->failures as [$fop, $needle, $pos]) {
            if ($fop !== $op) {
                continue;
            }
            $look = 'from' === $pos ? [$args[0]] : $args;
            foreach ($look as $a) {
                if (false !== strpos($a, $needle)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Notes the paths of a call.
     *
     * @param string ...$paths the remote paths
     *
     * @return void
     */
    private function note(string ...$paths): void
    {
        foreach ($paths as $p) {
            $this->touched[] = $p;
        }
    }

    public function exists(string $path): bool
    {
        return isset($this->files[$path]) || in_array($path, $this->folders, true);
    }

    public function mkdir(string $path): bool
    {
        $this->note($path);
        if ($this->fails('mkdir', [$path])) {
            return false;
        }
        $this->folders[] = $path;
        return true;
    }

    public function put(string $local, string $remote): void
    {
        $this->note($remote);
        if ($this->fails('put', [$remote])) {
            // A real put can leave a partial file behind before it throws.
            $this->files[$remote] = 'partial';
            throw new \Exception('fake put failed');
        }
        $this->files[$remote] = (string)file_get_contents($local);
        $this->modeOf[$remote] = 0600;
    }

    public function chmod(string $path, int $mode): bool
    {
        $this->note($path);
        if ($this->fails('chmod', [$path]) || !isset($this->files[$path])) {
            return false;
        }
        $this->modeOf[$path] = $mode;
        return true;
    }

    public function rename(string $from, string $to): bool
    {
        $this->note($from, $to);
        if (null !== $this->onRename) {
            ($this->onRename)($from, $to);
        }
        if ($this->fails('rename', [$from, $to])
            || !isset($this->files[$from])
            || isset($this->files[$to])
        ) {
            return false;
        }
        $this->files[$to] = $this->files[$from];
        $this->modeOf[$to] = $this->modeOf[$from] ?? 0600;
        unset($this->files[$from], $this->modeOf[$from]);
        return true;
    }

    public function unlink(string $path): bool
    {
        $this->note($path);
        if ($this->fails('unlink', [$path]) || !isset($this->files[$path])) {
            return false;
        }
        unset($this->files[$path], $this->modeOf[$path]);
        return true;
    }

    public function removeTree(string $path): bool
    {
        $this->note($path);
        if ($this->fails('removeTree', [$path])) {
            return false;
        }
        foreach (array_keys($this->files) as $f) {
            if (0 === strpos($f, $path . '/')) {
                unset($this->files[$f], $this->modeOf[$f]);
            }
        }
        $this->folders = array_values(array_diff($this->folders, [$path]));
        return true;
    }

    public function close(): void
    {
        $this->closed = true;
    }

    /** @return string[] every remote path any operation was given */
    public function touchedPaths(): array
    {
        return array_values(array_unique($this->touched));
    }

    /** @return string[] the sorted file paths */
    public function files(): array
    {
        $f = array_keys($this->files);
        sort($f);
        return $f;
    }

    /** @return string[] the folders */
    public function dirs(): array
    {
        return $this->folders;
    }

    /** @return array the sorted path => bytes map */
    public function snapshot(): array
    {
        $s = $this->files;
        ksort($s);
        return $s;
    }

    /** @return int[] the modes of the files */
    public function modes(): array
    {
        return array_values($this->modeOf);
    }

    public function has(string $path): bool
    {
        return isset($this->files[$path]);
    }

    public function content(string $path): ?string
    {
        return $this->files[$path] ?? null;
    }
}
