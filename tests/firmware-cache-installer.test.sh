#!/bin/bash
#
# Guards the installer half of the LVFS firmware cache
# (FOGProject/fogproject#2465).
#
#   tests/firmware-cache-installer.test.sh
#
# service/firmware-cache.php writes the fwupd metadata and the firmware CABs
# into $fogprogramdir/firmware (FirmwareCache::storeDir()). Nothing reports a
# missing directory at install time: the first Firmware Update task then gets
# a 404 for every file, and a missing SELinux label is a silent write failure
# on an enforcing host (GH-964). So, on every install and every update:
#
#   - the directory exists, owned by the web user, mode 0750 on the
#     directory only (never -R, so a re-run keeps the cached files), and
#     labeled httpd_sys_rw_content_t;
#   - it is created in installFOGServices(), which bin/installfog.sh runs on
#     both of its paths. bin/updatefog.sh runs bin/installfog.sh, so an update
#     reaches the same lines;
#   - no vhost serves it: a CAB leaves only through the endpoint, which
#     checks its SHA-256 first.
#
# Static: reads lib/common/functions.sh and bin/installfog.sh. No install,
# no network, no root.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"
INSTALL="$REPO/bin/installfog.sh"

[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }
[[ -f $INSTALL ]] || { echo "ERROR: $INSTALL not found" >&2; exit 1; }

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }

# The body of installFOGServices(), from its first line to the closing brace
# at the start of a line.
body=$(awk '/^installFOGServices\(\) *\{/ {on=1} on {print} on && /^\}/ {exit}' "$FUNCS")
[[ -n $body ]] && ok "installFOGServices() is found" || bad "installFOGServices() is not found"

# in_body <fixed-string> <label>
in_body() {
    if grep -qxF -- "    $1" <<<"$body"; then ok "$2"; else bad "$2"; fi
}

echo "firmware cache directory, in installFOGServices():"
in_body 'mkdir -p $fogprogramdir/firmware >>$error_log 2>&1' \
    "the directory is created with mkdir -p"
in_body 'chown ${apacheuser}:${apacheuser} $fogprogramdir/firmware >>$error_log 2>&1' \
    "it is owned by the web user"
in_body 'chmod 0750 $fogprogramdir/firmware >>$error_log 2>&1' \
    "it is 0750"
in_body 'setSELinuxContext "$fogprogramdir/firmware" httpd_sys_rw_content_t' \
    "it carries the httpd_sys_rw_content_t label"

# The mode is set after the owner, and both after the mkdir.
order=$(grep -nE '^    (mkdir -p|chown \$\{apacheuser\}:\$\{apacheuser\}|chmod 0750) \$fogprogramdir/firmware ' <<<"$body" \
    | awk '{print $2}' | tr '\n' ' ')
[[ $order == "mkdir chown chmod " ]] && ok "mkdir, then chown, then chmod" \
    || bad "the order is: $order"

if grep -E 'ch(own|mod) +-R.*fogprogramdir/firmware' "$FUNCS" >/dev/null; then
    bad "the directory is changed recursively -- cached files would be re-owned on every run"
else
    ok "ownership and mode are set on the directory only, never -R"
fi
if grep -E 'echo .*(alias|Alias|Directory|location).*/firmware' "$FUNCS" >/dev/null; then
    bad "a vhost line serves the firmware cache -- files would skip the endpoint's SHA-256 check"
else
    ok "no vhost line serves the firmware cache"
fi

echo "reached on every install and update:"
calls=$(grep -cE '^ +installFOGServices *$' "$INSTALL")
[[ $calls -ge 2 ]] && ok "bin/installfog.sh runs installFOGServices on both paths ($calls calls)" \
    || bad "bin/installfog.sh runs installFOGServices $calls time(s), expected 2"

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]] || exit 1
exit 0
