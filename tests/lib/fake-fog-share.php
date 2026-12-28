<?php
/**
 * A stand-in for the installed bin/fog-share, for the tests of the share
 * worker (#3818). It keeps one share for each line of list.json, writes each
 * call to a file, and can fail, hang or do nothing.
 *
 * Included, never run: run-all.sh globs tests/*.test.php at the top level
 * only, so a helper in tests/lib/ is invisible to it.
 */

/**
 * The folder of one fake script.
 */
final class FakeFogShare
{
    /** @var string the folder */
    public $dir;
    /** @var string the script */
    public $script;

    /**
     * Makes the folder and the script.
     */
    public function __construct()
    {
        $this->dir = (string)tempnam(sys_get_temp_dir(), 'fog-fakeshare-');
        unlink($this->dir);
        mkdir($this->dir, 0700);
        $this->script = $this->dir . '/fog-share';
        $dir = $this->dir;
        $creator = getmypid();
        register_shutdown_function(static function () use ($dir, $creator) {
            if (getmypid() !== $creator) {
                return;
            }
            foreach ((array)glob($dir . '/*') as $file) {
                @unlink((string)$file);
            }
            @rmdir($dir);
        });
        file_put_contents(
            $this->script,
            <<<'BASH'
#!/bin/bash
# The modes are files beside this script: <command>-hang, <command>-deaf (hangs
# and ignores TERM), <command>-flood (prints on both outputs without end), <command>-fail,
# <command>-noop, list-orphan, on-slow (works until the file goes, and then
# turns the share on). "on" and "off" hold share.lock, as the real script holds
# /run/fog-share.lock. No child gets the lock, so a killed script frees it.
d=${0%/*}
printf '%s\n' "$*" >> "$d/calls"
env | sort > "$d/env"
if [[ $1 != list ]]; then
    exec 9>"$d/share.lock"
    flock -w 30 9 || { echo "Another fog-share.sh is running." >&2; exit 1; }
fi
[[ ! -e $d/$1-deaf ]] || trap '' TERM
if [[ -e $d/$1-hang || -e $d/$1-deaf || -e $d/$1-flood ]]; then
    [[ $1 != on ]] || sed -i "/\"name\":\"$2\"/s/\"state\":\"[^\"]*\"/\"state\":\"on\"/" "$d/list.json"
    [[ ! -e $d/$1-flood ]] || { yes no >&2 9>&- & exec yes no; }
    for ((i = 0; i < 300; i++)); do sleep 0.1 9>&-; done
fi
for ((i = 0; i < 600; i++)); do
    [[ -e $d/$1-slow ]] || break
    sleep 0.05 9>&-
done
if [[ $1 == list ]]; then
    [[ ! -e $d/list-orphan ]] || { sleep 5 >/dev/null 2>&1 & }
    cat "$d/list.json"
    [[ ! -e $d/list-fail ]] || { echo "WARNING: a definition is damaged" >&2; exit 1; }
    exit 0
fi
if [[ -e $d/$1-fail ]]; then
    echo "Error: /srv/private/salaries.txt is in the way" >&2
    exit 1
fi
[[ -e $d/$1-noop ]] || sed -i "/\"name\":\"$2\"/s/\"state\":\"[^\"]*\"/\"state\":\"$1\"/" "$d/list.json"
echo "Turned $1 $2"
BASH
        );
        chmod($this->script, 0755);
        $this->shares([]);
    }

    /**
     * Writes the list that the script prints, one share a line.
     *
     * @param array[] $shares the shares
     *
     * @return void
     */
    public function shares(array $shares): void
    {
        file_put_contents(
            $this->dir . '/list.json',
            "[\n" . implode(",\n", array_map(static function (array $share): string {
                return (string)json_encode($share, JSON_UNESCAPED_SLASHES);
            }, $shares)) . "\n]\n"
        );
    }

    /**
     * Sets the modes, and forgets the calls.
     *
     * @param string[] $modes such as on-fail
     *
     * @return void
     */
    public function reset(array $modes = []): void
    {
        foreach ((array)glob($this->dir . '/*-*') as $file) {
            if ($file !== $this->script) {
                unlink((string)$file);
            }
        }
        foreach ($modes as $mode) {
            touch($this->dir . '/' . $mode);
        }
        @unlink($this->dir . '/calls');
    }

    /**
     * The calls since reset().
     *
     * @return string[]
     */
    public function calls(): array
    {
        return is_file($this->dir . '/calls')
            ? (array)file($this->dir . '/calls', FILE_IGNORE_NEW_LINES)
            : [];
    }

    /**
     * One share, as "fog-share list --json" prints it.
     *
     * @param string $name the name
     * @param string $rev  one hex digit that fills the rev
     * @param array  $more fields that differ
     *
     * @return array
     */
    public static function share(string $name, string $rev = 'a', array $more = []): array
    {
        return $more + [
            'name' => $name,
            'kind' => 'smb',
            'path' => '/srv/' . $name,
            'who' => ['users' => ['jane', '@staff', 'CORP\Domain Users'], 'guest' => false, 'networks' => ['10.0.5.0/24']],
            'access' => 'read-only',
            'marked' => true,
            'state' => 'off',
            'rev' => self::rev($rev),
        ];
    }

    /**
     * A rev made of one hex digit.
     *
     * @param string $digit the digit
     *
     * @return string
     */
    public static function rev(string $digit): string
    {
        return (string)preg_replace('/x/', $digit, 'xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx');
    }
}
