#!/bin/bash
#
# Guards that service/secureboot/ gets MokManager on a FRESH install.
#
#   tests/mokmanager-publish.test.sh
#
# The "Enroll Secure Boot Key" PXE item chains mmx64.efi from the web kit.
# The copy used to live in _publishSecureBootKit, which runs from
# configureHttpd -- BEFORE downloadipxesecureboot and configureTFTPandPXE stage
# the Secure Boot set into $tftpdirdst. An upgrade copied the previous install's
# file; a fresh install copied nothing, the request fell through to the API,
# and iPXE reported "Permission denied" (HTTP 401). Forum 18277.
#
# What this pins:
#   1. installfog.sh calls _publishMokManager AFTER configureTFTPandPXE.
#   2. _publishSecureBootKit no longer copies MokManager (so nothing can put
#      the copy back on the wrong side of the TFTP staging).
#   3. _publishMokManager copies both architectures into a published kit.
#   4. It writes nothing when the kit was not published (no MOK.der).
#   5. It also publishes the Secure Boot shims (ipxe-shim*.efi and
#      snponly-shim*.efi, both architectures) byte-identical, mode 0644, so
#      the dbx Update task can fetch them (#2489). None without MOK.der, and
#      no error when the TFTP tree does not hold them.
#
# Needs bash only. No network, no root, no install.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"
INSTALLER="$REPO/bin/installfog.sh"

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }

error_log="$WORK/error.log"
: > "$error_log"
# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1
apacheuser="$(id -un)"

# 1. Order in the full-install path: the call must come after the TFTP staging.
tftpline=$(grep -n '^ *configureTFTPandPXE$' "$INSTALLER" | tail -n 1 | cut -d: -f1)
mmline=$(grep -n '^ *_publishMokManager$' "$INSTALLER" | head -n 1 | cut -d: -f1)
if [[ -n $tftpline && -n $mmline && $mmline -gt $tftpline ]]; then
    ok "installfog.sh calls _publishMokManager after configureTFTPandPXE"
else
    bad "installfog.sh calls _publishMokManager after configureTFTPandPXE (tftp=$tftpline mm=$mmline)"
fi

# 2. The early function must not copy MokManager any more.
if declare -f _publishSecureBootKit | grep -q 'mmx64\.efi\|mmaa64\.efi'; then
    bad "_publishSecureBootKit does not copy MokManager"
else
    ok "_publishSecureBootKit does not copy MokManager"
fi

# 3. A published kit receives both architectures from the TFTP tree.
webdirdest="$WORK/web"
tftpdirdst="$WORK/tftp"
mkdir -p "$webdirdest/service/secureboot" "$tftpdirdst/secureboot/arm64-efi"
echo mok > "$webdirdest/service/secureboot/MOK.der"
echo x64 > "$tftpdirdst/secureboot/mmx64.efi"
echo aa64 > "$tftpdirdst/secureboot/arm64-efi/mmaa64.efi"
_publishMokManager
if [[ $(cat "$webdirdest/service/secureboot/mmx64.efi" 2>/dev/null) == x64 ]]; then
    ok "mmx64.efi is published into the kit"
else
    bad "mmx64.efi is published into the kit"
fi
if [[ $(cat "$webdirdest/service/secureboot/arm64-efi/mmaa64.efi" 2>/dev/null) == aa64 ]]; then
    ok "arm64-efi/mmaa64.efi is published into the kit"
else
    bad "arm64-efi/mmaa64.efi is published into the kit"
fi

# 4. No MOK.der means enrollment was declined: write nothing.
webdirdest="$WORK/web-nokit"
mkdir -p "$webdirdest/service"
_publishMokManager
if [[ -e $webdirdest/service/secureboot ]]; then
    bad "no kit directory is created when MOK.der was not published"
else
    ok "no kit directory is created when MOK.der was not published"
fi

# 5. The shims FOG serves for Secure Boot PXE boot (#2489). Binary content,
#    so a byte comparison proves the copy is the TFTP file and nothing else.
shims=(ipxe-shimx64.efi snponly-shimx64.efi arm64-efi/ipxe-shimaa64.efi arm64-efi/snponly-shimaa64.efi)
webdirdest="$WORK/web-shim"
tftpdirdst="$WORK/tftp-shim"
mkdir -p "$webdirdest/service/secureboot" "$tftpdirdst/secureboot/arm64-efi"
echo mok > "$webdirdest/service/secureboot/MOK.der"
for f in "${shims[@]}"; do
    head -c 4096 /dev/urandom > "$tftpdirdst/secureboot/$f"
    # Not 0644 at the source, so only the function's own chmod makes the
    # published copy 0644: cp keeps the source mode.
    chmod 0600 "$tftpdirdst/secureboot/$f"
done
_publishMokManager
for f in "${shims[@]}"; do
    dst="$webdirdest/service/secureboot/$f"
    if cmp -s "$tftpdirdst/secureboot/$f" "$dst" \
        && [[ $(stat -c %a "$dst" 2>/dev/null) == 644 ]]; then
        ok "$f is published byte-identical, mode 0644"
    else
        bad "$f is published byte-identical, mode 0644"
    fi
done

# 5b. No MOK.der: the shims are not published either.
webdirdest="$WORK/web-shim-nokit"
mkdir -p "$webdirdest/service/secureboot"
_publishMokManager
found=''
for f in "${shims[@]}"; do
    [[ -e $webdirdest/service/secureboot/$f ]] && found="$found $f"
done
if [[ -z $found ]]; then
    ok "no shim is published when MOK.der was not published"
else
    bad "no shim is published when MOK.der was not published (found:$found)"
fi

# 5c. A kit with MOK.der, and a TFTP tree that holds no shim: no copy, no
#     error, and no empty arm64-efi directory.
webdirdest="$WORK/web-shim-nosrc"
tftpdirdst="$WORK/tftp-empty"
mkdir -p "$webdirdest/service/secureboot" "$tftpdirdst/secureboot"
echo mok > "$webdirdest/service/secureboot/MOK.der"
: > "$error_log"
_publishMokManager
status=$?
found=''
for f in "${shims[@]}"; do
    [[ -e $webdirdest/service/secureboot/$f ]] && found="$found $f"
done
if [[ $status -eq 0 && -z $found && ! -s $error_log \
    && ! -e $webdirdest/service/secureboot/arm64-efi ]]; then
    ok "an absent shim is skipped with no error"
else
    bad "an absent shim is skipped with no error (status=$status found:$found log=$(cat "$error_log"))"
fi

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
