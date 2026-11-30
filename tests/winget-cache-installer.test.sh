#!/bin/bash
#
# Guards the installer half of the WinGet installer cache
# (FOGProject/fogproject#2236).
#
#   tests/winget-cache-installer.test.sh
#
# Two things have to be true on every install, and neither shows up as an error
# at install time if it is dropped:
#
#   1. $fogprogramdir/softwarecache exists, owned by the web user, 0755 on the
#      directory only (never -R: cached installers must survive a re-run), and
#      labeled httpd_sys_rw_content_t. The web server serves it read-only and
#      the daemon writes into it, so a missing directory is a 404 at the one
#      moment winget needs the file, and a missing label is a silent write
#      failure on an enforcing host (GH-964).
#   2. Every distro family installs the two PHP extensions the cache reads
#      Microsoft's index with: pdo_sqlite (the index is a SQLite file) and zip
#      (the index ships inside a ZIP package). Without them the cache fails at
#      run time, long after the install said OK.
#
# What this does not check: that the package NAMES exist in each distro's
# repositories. Those are verified by hand against the distro, not here.
#
# Static: reads lib/common/functions.sh and lib/*/config.sh. No install, no
# network, no root.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"

[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }

# has <file> <fixed-string> <label>
has() {
    if grep -qF -- "$2" "$1"; then ok "$3"; else bad "$3"; fi
}

echo "softwarecache directory:"
has "$FUNCS" 'mkdir -p $fogprogramdir/softwarecache >>$error_log 2>&1' \
    "the directory is created with mkdir -p"
has "$FUNCS" 'chown ${apacheuser}:${apacheuser} $fogprogramdir/softwarecache >>$error_log 2>&1' \
    "it is owned by the web user"
has "$FUNCS" 'chmod 0755 $fogprogramdir/softwarecache >>$error_log 2>&1' \
    "it is 0755"
has "$FUNCS" 'setSELinuxContext "$fogprogramdir/softwarecache" httpd_sys_rw_content_t' \
    "it carries the httpd_sys_rw_content_t label"
echo "softwarecache-work directory (never served):"
has "$FUNCS" 'mkdir -p $fogprogramdir/softwarecache-work >>$error_log 2>&1' \
    "the work directory is created with mkdir -p"
has "$FUNCS" 'chown ${apacheuser}:${apacheuser} $fogprogramdir/softwarecache-work >>$error_log 2>&1' \
    "it is owned by the web user"
has "$FUNCS" 'chmod 0755 $fogprogramdir/softwarecache-work >>$error_log 2>&1' \
    "it is 0755"
has "$FUNCS" 'setSELinuxContext "$fogprogramdir/softwarecache-work" httpd_sys_rw_content_t' \
    "it carries the httpd_sys_rw_content_t label"
# An unverified download must never be reachable over HTTP.
if grep -E 'echo .*(alias|Alias|Directory).*softwarecache-work' "$FUNCS" >/dev/null; then
    bad "a vhost line serves softwarecache-work -- unverified files would be reachable over HTTP"
else
    ok "no vhost line serves softwarecache-work"
fi
# Recursive ownership would re-root files the daemon still has open.
if grep -E 'ch(own|mod) +-R.*softwarecache' "$FUNCS" >/dev/null; then
    bad "the directory is changed recursively -- cached installers would be re-owned on every run"
else
    ok "ownership and mode are set on the directory only, never -R"
fi

echo "PHP extensions, per distro family:"
# redhat: three FOG_packages lines (Mageia, RHEL 8+/Fedora, RHEL 7) and every
# one of them needs both names. php-pdo carries pdo_sqlite on Fedora and RHEL;
# Mageia splits it out as php-pdo_sqlite.
rh="$REPO/lib/redhat/config.sh"
n=$(grep -c 'FOG_packages="' "$rh")
sq=$(grep -E 'FOG_packages="' "$rh" | grep -cE ' (php-pdo_sqlite|php-pdo) ')
zp=$(grep -E 'FOG_packages="' "$rh" | grep -cE ' (php-pecl-zip|php-zip) ')
[[ $n -eq 3 && $sq -eq 3 ]] && ok "redhat: all 3 package lists carry pdo_sqlite (php-pdo / php-pdo_sqlite)" \
    || bad "redhat: $sq of $n package lists carry pdo_sqlite"
[[ $n -eq 3 && $zp -eq 3 ]] && ok "redhat: all 3 package lists carry zip (php-pecl-zip / php-zip)" \
    || bad "redhat: $zp of $n package lists carry zip"

has "$REPO/lib/ubuntu/config.sh" ' php-sqlite3 ' "ubuntu/debian: php-sqlite3 (pdo_sqlite) is in the package list"
has "$REPO/lib/ubuntu/config.sh" ' php-zip ' "ubuntu/debian: php-zip is in the package list"

has "$REPO/lib/arch/config.sh" ' php-sqlite ' "arch: php-sqlite (pdo_sqlite) is in the package list"
has "$FUNCS" "sed -i 's/;extension=pdo_sqlite/extension=pdo_sqlite/g' \$phpini" "arch: php.ini enables pdo_sqlite"
has "$FUNCS" "sed -i 's/;extension=zip/extension=zip/g' \$phpini" "arch: php.ini enables zip"

alp="$REPO/lib/alpine/config.sh"
if grep -E 'for _apkmod in' -A3 "$alp" | grep -qE '(^| )pdo_sqlite( |;)'; then
    ok "alpine: pdo_sqlite is in the module list"
else
    bad "alpine: pdo_sqlite is not in the module list"
fi
if grep -E 'for _apkmod in' -A3 "$alp" | grep -qE '(^| )zip( |;)'; then
    ok "alpine: zip is in the module list"
else
    bad "alpine: zip is not in the module list"
fi

echo "PHP extensions, added on every run (the upgrade path):"
# An upgrade reuses the FOG_packages its .fogsettings recorded, so the lists in
# lib/*/config.sh never reach an existing server. installPackages() and
# listPackages() therefore add the names themselves, as they do for php-bcmath.
# Counted, because the same line has to be in both functions where both have an
# arm for the family.
count() {  # count <expected> <fixed-string> <label>
    local got
    got=$(grep -cF -- "$2" "$FUNCS")
    [[ $got == "$1" ]] && ok "$3" || bad "$3 (expected $1, found $got)"
}
count 2 'FOG_packages="${FOG_packages} php-pdo php-pecl-zip"' \
    "redhat: installPackages and listPackages both add php-pdo and php-pecl-zip"
count 2 '*mageia*) FOG_packages="${FOG_packages} php-pdo_sqlite php-zip" ;;' \
    "mageia: installPackages and listPackages both add php-pdo_sqlite and php-zip"
count 2 'FOG_packages="${FOG_packages} php-sqlite3 php-zip"' \
    "debian family: installPackages and listPackages both add php-sqlite3 and php-zip"
count 1 'FOG_packages="${FOG_packages} php${php_apk}-pdo_sqlite php${php_apk}-zip"' \
    "alpine: installPackages adds the versioned pdo_sqlite and zip"
count 1 'FOG_packages="${FOG_packages} php-sqlite"' \
    "arch: installPackages adds php-sqlite"

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]] || exit 1
exit 0
