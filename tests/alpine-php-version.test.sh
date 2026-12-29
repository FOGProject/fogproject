#!/bin/bash
#
# Guards the Alpine PHP package list and the PHP version choice in
# lib/alpine/config.sh.
#
#   tests/alpine-php-version.test.sh
#
# Three defects, each of which broke `installfog.sh -y` on Alpine 3.22:
#
#   1. The package list had no php8x-tokenizer. Alpine splits the extension
#      out, so Schema::sectionHashes() died with "Call to undefined function
#      FOG\Items\token_get_all()" and the schema deploy answered HTTP 500.
#      Debian (php8.x-common), RHEL/Fedora (php-common) and Arch (built in)
#      ship it with the base php packages, so only the Alpine list names it.
#      An upgrade reuses the FOG_packages its .fogsettings saved, so the
#      Alpine extras arm in lib/common/functions.sh names it too.
#   2. $php_apk was probed against whatever package index existed. The first
#      run had none and fell back to php83; the re-run had one, found php84,
#      and installed a mix of both, then failed on "php-fpm84" not existing.
#      Now the saved package list wins, then an installed php8x (the newest
#      with its fpm package), then the index, which is refreshed first. The
#      package names, php.ini path and fpm service name all derive from the
#      one $php_apk.
#   3. BusyBox has no `readlink -m`, which the installer and the uninstaller
#      call ("readlink: unrecognized option: m" at the CA step). The Alpine
#      list, and the extras arm for a saved list, now add GNU coreutils.
#
# Runs on an apk stub: no install, no network, no root.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
ALPINECFG="$REPO/lib/alpine/config.sh"
FUNCS="$REPO/lib/common/functions.sh"
for f in "$ALPINECFG" "$FUNCS"; do
    [[ -f $f ]] || { echo "ERROR: $f not found" >&2; exit 1; }
done

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT
PASS=0; FAIL=0
ok()    { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad()   { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
check() { [[ $1 == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }
has()   { [[ $1 == *"$2"* ]] && ok "$3" || bad "$3 (not found in '$1')"; }

# apk stub. $APK_INDEX is what the repositories offer, but only once
# `apk update` has run (the marker file). $APK_INSTALLED is what is installed.
# $APK_UPDATE_FAIL makes `apk update` exit non-zero.
mkdir -p "$WORK/bin"
cat > "$WORK/bin/apk" <<'STUB'
#!/bin/bash
case $1 in
    update)
        echo "$*" >> "$APK_STATE/calls"
        [[ -n $APK_UPDATE_FAIL ]] && { echo "ERROR: unable to select mirror" >&2; exit 1; }
        : > "$APK_STATE/updated" ;;
    search)
        [[ -f $APK_STATE/updated ]] || exit 0
        for p in $APK_INDEX; do [[ $p == "${*: -1}" ]] && echo "$p-1.0"; done ;;
    info)
        if [[ $2 == -e ]]; then
            for p in $APK_INSTALLED; do
                if [[ $p == "$3" ]]; then echo "$p"; exit 0; fi
            done
            exit 1
        fi ;;
esac
exit 0
STUB
chmod +x "$WORK/bin/apk"

# Source the config in a clean subshell and print the values it derives.
# $SAVED_LIST stands for the FOG_packages an upgrade reads from .fogsettings.
load() {
    (
        PATH="$WORK/bin:$PATH"
        export APK_STATE="$WORK/state"
        rm -rf "$APK_STATE"; mkdir -p "$APK_STATE"
        # A re-run finds the index already there, as on the box that failed.
        [[ -n $APK_HAVE_INDEX ]] && : > "$APK_STATE/updated"
        unset php_apk FOG_packages phpfpm phpini
        [[ -n $SAVED_LIST ]] && FOG_packages="$SAVED_LIST"
        # shellcheck disable=SC1090
        source "$ALPINECFG"
        echo "php_apk=$php_apk"
        echo "phpfpm=$phpfpm"
        echo "phpini=$phpini"
        echo "packages=$FOG_packages"
        echo "updatecalls=$(wc -l < "$APK_STATE/calls" 2>/dev/null)"
    ) 2>&1
}

val() { sed -n "s/^$2=//p" <<<"$1"; }
versions() {
    # Every php8x version named by a package in the list, one per line.
    tr ' ' '\n' <<<"$(val "$1" packages)" | sed -n 's/^php\(8[0-9]\)\(-.*\)\{0,1\}$/\1/p' | sort -u
}

# ---------------------------------------------------------------------------
# A fresh run, with the index only visible after `apk update`, picks the
# newest php in the index and uses it for everything.
out=$(APK_INDEX="php83 php84" APK_INSTALLED="" load)
has "$(val "$out" packages)" " php84-tokenizer" "1. the Alpine list names php8x-tokenizer"
check "$(val "$out" php_apk)" "84" "2. a fresh run refreshes the index first and picks php84"
check "$(versions "$out")" "84" "3. every package in the list is php84, no other version"
check "$(val "$out" phpfpm)" "php-fpm84" "4. the fpm service name follows the same version"
check "$(val "$out" phpini)" "/etc/php84/php.ini" "5. the php.ini path follows the same version"

# A re-run on a box that already has php83 stays on php83 even though the
# index now offers php84. The refresh still runs.
out=$(APK_HAVE_INDEX=1 APK_INDEX="php83 php84" APK_INSTALLED="php83 php83-fpm" load)
check "$(val "$out" php_apk)" "83" "6. an installed php83 is kept when the index offers php84"
check "$(versions "$out")" "83" "7. a re-run lists only php83 packages"
check "$(val "$out" phpfpm)" "php-fpm83" "8. a re-run names the php-fpm83 service"
has "$(val "$out" packages)" " php83-tokenizer" "9. a re-run installs php83-tokenizer"
check "$(val "$out" updatecalls)" "1" "10. apk update runs even when an installed php is then found"

# The half-broken mix: php84 is newest but has no fpm, php83 is complete.
# The complete set wins.
out=$(APK_HAVE_INDEX=1 APK_INDEX="php83 php84" APK_INSTALLED="php83 php83-fpm php84" load)
check "$(val "$out" php_apk)" "83" "11. a mix picks the newest version that has its fpm package"
check "$(val "$out" phpfpm)" "php-fpm83" "12. ...and names that version's fpm service"
# With fpm for both, the newest wins; with fpm for neither, the newest installed wins.
out=$(APK_HAVE_INDEX=1 APK_INDEX="php83 php84" APK_INSTALLED="php83 php83-fpm php84 php84-fpm" load)
check "$(val "$out" php_apk)" "84" "13. both complete: the newest wins"
# The index offers a newer php85, so only the installed probe can give 84.
out=$(APK_HAVE_INDEX=1 APK_INDEX="php83 php84 php85" APK_INSTALLED="php83 php84" load)
check "$(val "$out" php_apk)" "84" "14. no fpm anywhere: the newest installed wins"

# The saved package list wins over the installed probe and the index probe.
saved="php83 bash bc php83-fpm php83-session php83-pecl-ssh2"
out=$(SAVED_LIST="$saved" APK_HAVE_INDEX=1 APK_INDEX="php83 php84" APK_INSTALLED="php84 php84-fpm" load)
check "$(val "$out" php_apk)" "83" "15. the saved list's php83 beats an installed php84"
check "$(val "$out" phpfpm)" "php-fpm83" "16. ...and the fpm service follows the saved list"
# The extras a later step appends (php84-pecl-ssh2) must not count as the saved version.
out=$(SAVED_LIST="php83 bash php83-fpm php84-pecl-ssh2 php84-zip" APK_HAVE_INDEX=1 APK_INDEX="php83 php84" APK_INSTALLED="" load)
check "$(val "$out" php_apk)" "83" "17. a stray php84 extra in the saved list does not outvote its php83"

# Nothing installed and nothing in the index: the php83 fallback stays.
out=$(APK_INDEX="" APK_INSTALLED="" load)
check "$(val "$out" php_apk)" "83" "18. no index and nothing installed falls back to php83"

# A failed refresh is reported, not hidden.
out=$(APK_UPDATE_FAIL=1 APK_INDEX="php84" APK_INSTALLED="" load)
has "$out" "WARNING: apk update failed" "19. a failed apk update prints a warning"
has "$out" "unable to select mirror" "20. ...and apk's own error reaches the output"
out=$(APK_INDEX="php84" APK_INSTALLED="" load)
[[ $out != *WARNING* ]] && ok "21. a good apk update prints no warning" || bad "21. a good apk update prints no warning"

# A caller-supplied php_apk is not overridden.
out=$(
    PATH="$WORK/bin:$PATH"; export APK_STATE="$WORK/state3" APK_INDEX="php84" APK_INSTALLED="php83"
    mkdir -p "$APK_STATE"; unset FOG_packages phpfpm phpini; php_apk=85
    source "$ALPINECFG"; echo "php_apk=$php_apk"
)
check "$(val "$out" php_apk)" "85" "22. a preset php_apk is left alone"

# An upgrade reuses the saved FOG_packages, so the extras arm in
# lib/common/functions.sh must name tokenizer as well.
has "$(cat "$FUNCS")" 'FOG_packages="${FOG_packages} php${php_apk}-tokenizer"' \
    "23. the Alpine extras arm adds php8x-tokenizer for a saved list"

# The installer and uninstaller call `readlink -m`, which BusyBox lacks.
# GNU coreutils provides it, on a fresh list and on a saved one.
out=$(APK_INDEX="php84" APK_INSTALLED="" load)
has "$(val "$out" packages)" " coreutils " "24. the Alpine list names coreutils for readlink -m"
has "$(cat "$FUNCS")" '|| FOG_packages="${FOG_packages} coreutils"' \
    "25. the Alpine extras arm adds coreutils for a saved list"

# fog-pool-read calls findmnt, which BusyBox lacks (#3995).
has "$(val "$out" packages) " " findmnt " "26. a fresh list names findmnt"
out=$(SAVED_LIST="php84 php84-fpm curl" APK_INDEX="php84" APK_INSTALLED="php84" load)
has "$(val "$out" packages) " " findmnt " "27. so does a saved list"

echo
echo "alpine-php-version: $PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
