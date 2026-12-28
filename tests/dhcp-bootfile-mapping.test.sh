#!/bin/bash
#
# Guards the architecture -> DHCP boot file mapping, and that ISC and Kea agree.
#
#   tests/dhcp-bootfile-mapping.test.sh
#
# FOG hands each client architecture a different PXE boot file, and 64-bit UEFI
# and arm64 now get the signed shim chain by default -- secureboot/*-shim*.efi --
# rather than the unsigned binaries. That is deliberate and not a Secure Boot
# opt-in: shim is an ordinary UEFI application carrying a Microsoft signature, so
# it boots the same whether the firmware is enforcing or not. The signed chain is
# a superset, so every 64-bit UEFI client gets it. See _uefiBootFile().
#
# Two things are easy to break here and neither shows up until a client fails to
# boot, long after the install that caused it:
#
#   1. The fallback. downloadipxesecureboot() is deliberately non-fatal, so an
#      install whose fetch failed has no secureboot/ tree at all. If the config
#      still named the shim, TFTP would answer "file not found" and EVERY UEFI
#      client on the network would stop booting -- over a feature the site may
#      not even use. _sbChainStaged() is what prevents that, and it reads the
#      STAGING tree because configureDHCP runs before the copy loop fills the
#      TFTP root.
#
#   2. The ISC/Kea agreement. The two generators are separate bodies of code --
#      a heredoc piped through sed for Kea, a run of echo lines for ISC -- and
#      the only thing keeping them in step was a comment asking future editors
#      to keep them in sync. A site switching DHCP engines would otherwise get
#      silently different boot files.
#
# Also pinned: what must NOT move. There is no Microsoft-signed 32-bit shim and
# no signed 32-bit iPXE, so i386-efi clients cannot use this chain at all; BIOS
# has no Secure Boot to speak of; and Apple BSDP serves Intel Macs over a
# protocol none of this enters.
#
# No install, no network, no root.
#
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"

[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()  { [[ "$1" == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }

error_log="$WORK/error.log"
: > "$error_log"
# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1

BOOT_dhcp_delay_seconds=0

# Two staging trees: one with the signed chain present, one without. Only the
# x86-64 shim is created -- that is exactly the file _sbChainStaged() looks for,
# so this also pins that it is not testing for something else.
mkdir -p "$WORK/staged/secureboot"
: > "$WORK/staged/secureboot/snponly-shimx64.efi"
mkdir -p "$WORK/bare"

# Replay the ISC class block from configureDHCP() rather than copying the
# expected filenames into this test. Sourcing functions.sh does not run it -- it
# is inline in a case branch -- so the lines are extracted and evaluated with
# $dhcptouse pointed at a file. Reading the real lines is the point: a test that
# restated them would pass while the generator drifted.
isc_classes() {
    local out="$WORK/dhcpd.conf"
    : > "$out"
    local block
    block=$(sed -n '/echo "class \\"iPXE\\" {"/,/^            diffconfig/p' "$FUNCS" \
        | sed '/^            diffconfig/d')
    [[ -n $block ]] || { echo "ERROR: could not extract the ISC class block" >&2; exit 1; }
    local dhcptouse="$out"
    eval "$block"
    cat "$out"
}

# The filename ISC gives one class, by class name.
isc_file_for() {
    isc_classes | awk -v want="class \"$1\" {" '
        $0 == want { found = 1; next }
        found && /filename/ { gsub(/^ *filename "|"; *$/, ""); print; exit }
    '
}

# The boot-file-name Kea gives one client-class, by class name.
kea_file_for() {
    _keaBaseClasses | awk -v want="\"name\": \"$1\"" '
        index($0, want) { found = 1; next }
        found && /boot-file-name/ {
            sub(/^.*"boot-file-name": "/, ""); sub(/".*$/, ""); print; exit
        }
    '
}

echo "With the signed chain staged"
tftpdirsrc="$WORK/staged"

is "$(_sbChainStaged && echo yes || echo no)" "yes" "_sbChainStaged sees the staged shim"
is "$(_uefiBootFile x64)"   "secureboot/snponly-shimx64.efi"            "x86-64 UEFI gets the shim"
is "$(_uefiBootFile arm64)" "secureboot/arm64-efi/snponly-shimaa64.efi" "arm64 UEFI gets the arm64 shim"

# Arch 7, 8 and 9 all mean "64-bit UEFI" to some firmware vendor, so all three
# have to land on the same file or the disagreement becomes a boot failure.
for c in UEFI-64-1 UEFI-64-2 UEFI-64-3; do
    is "$(isc_file_for $c)" "secureboot/snponly-shimx64.efi" "ISC $c -> shim"
done
is "$(isc_file_for UEFI-ARM64)" "secureboot/arm64-efi/snponly-shimaa64.efi" "ISC UEFI-ARM64 -> arm64 shim"
# Arch 00007 with a UNDI suffix -- a 64-bit UEFI client like any other, and it
# used to be matched separately and left behind by changes like this one.
is "$(isc_file_for SURFACE-PRO-4)" "secureboot/snponly-shimx64.efi" "ISC SURFACE-PRO-4 -> shim"

echo
echo "With the signed chain missing (a failed or skipped download)"
tftpdirsrc="$WORK/bare"

is "$(_sbChainStaged && echo yes || echo no)" "no" "_sbChainStaged reports it missing"
is "$(_uefiBootFile x64)"   "snponly.efi"           "x86-64 UEFI falls back to the unsigned binary"
is "$(_uefiBootFile arm64)" "arm64-efi/snponly.efi" "arm64 UEFI falls back to the unsigned binary"

for c in UEFI-64-1 UEFI-64-2 UEFI-64-3; do
    is "$(isc_file_for $c)" "snponly.efi" "ISC $c falls back"
done
is "$(isc_file_for UEFI-ARM64)"    "arm64-efi/snponly.efi" "ISC UEFI-ARM64 falls back"
is "$(isc_file_for SURFACE-PRO-4)" "snponly.efi"           "ISC SURFACE-PRO-4 falls back"

echo
echo "What must not move"
for tree in staged bare; do
    tftpdirsrc="$WORK/$tree"
    is "$(isc_file_for UEFI-32-1)" "i386-efi/snponly.efi" "ISC UEFI-32-1 stays unsigned ($tree)"
    is "$(isc_file_for UEFI-32-2)" "i386-efi/snponly.efi" "ISC UEFI-32-2 stays unsigned ($tree)"
    is "$(kea_file_for FOG-UEFI-32-1)" "i386-efi/snponly.efi" "Kea FOG-UEFI-32-1 stays unsigned ($tree)"
    is "$(kea_file_for FOG-Apple-Intel-Netboot)" "" "Kea Apple BSDP is not in the base classes ($tree)"
    is "$(_biosBootFile)" "undionly.kkpxe" "BIOS is untouched ($tree)"
done

# --boot-delay drives a second BIOS binary through _biosBootFile, and both
# indirections now run through the same sed pipeline in _keaBaseClasses. Pin
# that adding the UEFI one did not break the BIOS one.
tftpdirsrc="$WORK/staged"
BOOT_dhcp_delay_seconds=10
is "$(kea_file_for FOG-Legacy-BIOS)" "10secdelay/undionly.kkpxe" "Kea BIOS still follows --boot-delay"
is "$(kea_file_for FOG-UEFI-64-1)" "secureboot/snponly-shimx64.efi" "Kea 64-bit UEFI unaffected by --boot-delay"
BOOT_dhcp_delay_seconds=0

echo
echo "With --uefi-bootfile ipxe"
# configureDHCP rewrites the whole config every run, so this persisted setting
# is the only way off snponly that survives an upgrade. Every UEFI architecture
# has to follow it, through both generators, and the fallback must still apply.
BOOT_uefi_bootfile=ipxe
tftpdirsrc="$WORK/staged"
is "$(_uefiBootFile x64)"   "secureboot/ipxe-shimx64.efi"            "x86-64 UEFI gets the ipxe shim"
is "$(_uefiBootFile arm64)" "secureboot/arm64-efi/ipxe-shimaa64.efi" "arm64 UEFI gets the arm64 ipxe shim"
is "$(_uefiBootFile i386)"  "i386-efi/ipxe.efi"                      "32-bit UEFI gets ipxe, never a shim"
for c in UEFI-64-1 UEFI-64-2 UEFI-64-3 SURFACE-PRO-4; do
    is "$(isc_file_for $c)" "secureboot/ipxe-shimx64.efi" "ISC $c -> ipxe shim"
done
is "$(isc_file_for UEFI-32-1)"     "i386-efi/ipxe.efi"           "ISC UEFI-32-1 -> ipxe"
is "$(kea_file_for FOG-UEFI-64-1)" "secureboot/ipxe-shimx64.efi" "Kea FOG-UEFI-64-1 -> ipxe shim"
is "$(kea_file_for FOG-UEFI-32-2)" "i386-efi/ipxe.efi"           "Kea FOG-UEFI-32-2 -> ipxe"
is "$(_biosBootFile)" "undionly.kkpxe" "BIOS ignores --uefi-bootfile"
tftpdirsrc="$WORK/bare"
is "$(_uefiBootFile x64)"   "ipxe.efi"           "x86-64 UEFI falls back to the unsigned ipxe"
is "$(_uefiBootFile arm64)" "arm64-efi/ipxe.efi" "arm64 UEFI falls back to the unsigned ipxe"
# A hand-edited .fogsettings is sourced, not validated by the flag parser. A bad
# value must boot the default, not name a file TFTP cannot serve.
BOOT_uefi_bootfile=bogus
is "$(_uefiBootFile x64)" "snponly.efi" "an unknown value means snponly"
BOOT_uefi_bootfile=""

echo
echo "With HTTPS netboot (GH-2064)"
# The shim chain runs upstream's signed iPXE, which carries no TRUST=. Under
# HTTPS netboot it validates only a publicly issued certificate. With a private
# CA (BOOT_rebuild_ipxe_with_my_ca) it fails at boot.php with ipxe.org/0216eb8f,
# so the config must name FOG's own rebuilt loaders, which carry the CA.
tftpdirsrc="$WORK/staged"
BOOT_url_proto=https
PKI_web_cert_publicly_trusted=no
is "$(_uefiBootFile x64)"   "snponly.efi"           "private CA: x86-64 UEFI gets FOG's own build"
is "$(_uefiBootFile arm64)" "arm64-efi/snponly.efi" "private CA: arm64 UEFI gets FOG's own build"
for c in UEFI-64-1 UEFI-64-2 UEFI-64-3 SURFACE-PRO-4; do
    is "$(isc_file_for $c)" "snponly.efi" "private CA: ISC $c -> FOG's own build"
done
is "$(isc_file_for UEFI-ARM64)"      "arm64-efi/snponly.efi" "private CA: ISC UEFI-ARM64 -> FOG's own build"
is "$(kea_file_for FOG-UEFI-64-1)"   "snponly.efi"           "private CA: Kea FOG-UEFI-64-1 -> FOG's own build"
is "$(kea_file_for FOG-UEFI-ARM64)"  "arm64-efi/snponly.efi" "private CA: Kea FOG-UEFI-ARM64 -> FOG's own build"
# The installer's external-DHCP advice must give the same answer as the config.
rows=$(_printExternalDhcpBootFiles)
is "$(grep -c 'shim' <<<"$rows")" "0" "private CA: the 067 rows name no shim"
is "$(grep -c '64-bit UEFI     snponly.efi$' <<<"$rows")" "1" "private CA: the 067 row names FOG's own build"
# The commented alternatives in both generated configs must not suggest a shim
# either: alternative 1 used to name secureboot/ipxe-shimx64.efi, which fails
# the same way, and alternative 2 described the config that is now active.
is "$(isc_classes | grep '^#' | grep -c 'shim')" "0" "private CA: ISC alternatives name no shim"
is "$(isc_classes | grep -c '^#    filename "ipxe.efi";$')" "1" "private CA: ISC alternative 1 is FOG's ipxe.efi"
is "$(_keaBootFileFallbackComment | grep -c 'shim')" "0" "private CA: Kea alternatives name no shim"
is "$(_keaBootFileFallbackComment | grep -c '"boot-file-name": "ipxe.efi"')" "1" "private CA: Kea alternative 1 is FOG's ipxe.efi"
is "$(isc_classes | grep -c 'FogBuild')" "0" "private CA: ISC drops the alternative that is now active"
is "$(_keaBootFileFallbackComment | grep -c 'FogBuild')" "0" "private CA: Kea drops the alternative that is now active"
# FOG-managed DHCP prints no 067 rows, so the netboot report has to say it.
BOOT_rebuild_ipxe_with_my_ca=yes
is "$(_reportNetbootProto 2>/dev/null | grep -c "UEFI clients get FOG's own iPXE builds")" "1" "private CA: the netboot report says the shim was dropped"
# A forced https with no rebuild: FOG's builds carry no CA, so the note would
# be false. The WARNING block covers that case instead.
unset BOOT_rebuild_ipxe_with_my_ca
is "$(_reportNetbootProto 2>/dev/null | grep -c "UEFI clients get FOG's own iPXE builds")" "0" "forced https, no rebuild: no claim that FOG's builds carry the CA"
BOOT_uefi_bootfile=ipxe
is "$(_uefiBootFile x64)" "ipxe.efi" "private CA: --uefi-bootfile ipxe still applies"
BOOT_uefi_bootfile=""
# A public certificate validates through iPXE's crosscert path, so the signed
# chain still works and stays the default.
PKI_web_cert_publicly_trusted=yes
is "$(_uefiBootFile x64)"        "secureboot/snponly-shimx64.efi" "public cert: x86-64 UEFI keeps the shim"
is "$(isc_file_for UEFI-64-1)"   "secureboot/snponly-shimx64.efi" "public cert: ISC UEFI-64-1 keeps the shim"
is "$(kea_file_for FOG-UEFI-64-1)" "secureboot/snponly-shimx64.efi" "public cert: Kea FOG-UEFI-64-1 keeps the shim"
is "$(_printExternalDhcpBootFiles | grep -c '64-bit UEFI     secureboot/snponly-shimx64.efi$')" "1" "public cert: the 067 row keeps the shim"
is "$(isc_classes | grep -c '^#    filename "secureboot/ipxe-shimx64.efi";$')" "1" "public cert: ISC alternative 1 keeps the ipxe shim"
is "$(_keaBootFileFallbackComment | grep -c '"boot-file-name": "secureboot/ipxe-shimx64.efi"')" "1" "public cert: Kea alternative 1 keeps the ipxe shim"
is "$(_reportNetbootProto 2>/dev/null | grep -c "UEFI clients get FOG's own iPXE builds")" "0" "public cert: the netboot report keeps quiet"
BOOT_url_proto=http
PKI_web_cert_publicly_trusted=no
is "$(_uefiBootFile x64)" "secureboot/snponly-shimx64.efi" "HTTP netboot: x86-64 UEFI keeps the shim"
unset BOOT_url_proto PKI_web_cert_publicly_trusted

echo
echo "ISC and Kea agree"
# The invariant _keaBaseClasses' own comment asks for, checked rather than asked.
for BOOT_uefi_bootfile in "" ipxe; do
for tree in staged bare; do
    tftpdirsrc="$WORK/$tree"
    while read -r isc kea; do
        is "$(kea_file_for "$kea")" "$(isc_file_for "$isc")" "$isc == $kea ($tree${BOOT_uefi_bootfile:+, $BOOT_uefi_bootfile})"
    done <<'PAIRS'
Legacy FOG-Legacy-BIOS
UEFI-32-2 FOG-UEFI-32-2
UEFI-32-1 FOG-UEFI-32-1
UEFI-64-1 FOG-UEFI-64-1
UEFI-64-2 FOG-UEFI-64-2
UEFI-64-3 FOG-UEFI-64-3
UEFI-ARM64 FOG-UEFI-ARM64
SURFACE-PRO-4 FOG-Surface-Pro-4
PAIRS
done
done

echo
echo "iPXE gets default.ipxe, firmware keeps its binary (#2174)"
# After a firmware PXEv6 boot iPXE autoboots the DHCPv4 file name. It sends
# option 60 PXEClient:Arch:... as well as user class iPXE, so without an
# exclusion on every arch class it is given a binary again and loops.
tftpdirsrc="$WORK/staged"
is "$(isc_file_for iPXE)" "default.ipxe" "ISC iPXE class -> default.ipxe"
is "$(kea_file_for ipxe)" "default.ipxe" "Kea ipxe class -> default.ipxe"
# Each UEFI arch class must carry the exclusion. 7 = UEFI-32-1/2, UEFI-64-1/2/3, ARM64, SURFACE-PRO-4.
is "$(isc_classes | grep -c '^ *match if substring.* and (not exists user-class or option user-class != "iPXE");')" "7" "ISC: every UEFI arch class excludes user class iPXE"
# The commented examples ship too. Uncommenting one must not hand iPXE a binary again.
is "$(isc_classes | grep '^#.*match if substring' | grep -vc 'and (not exists user-class or option user-class != "iPXE");')" "0" "ISC: every commented example class excludes user class iPXE"
[[ $(isc_classes | grep -c '^#.*match if substring') -ge 1 ]] && ok "ISC: the commented examples are found" || bad "ISC: the commented examples are found"
is "$(_keaBootFileFallbackComment | grep '"test"' | grep -vc "not member('ipxe') and")" "0" "Kea: every commented example class excludes the ipxe class"
[[ $(_keaBootFileFallbackComment | grep -c '"test"') -ge 1 ]] && ok "Kea: the commented examples are found" || bad "Kea: the commented examples are found"
is "$(_keaBaseClasses | grep -c '"test": "not member(.ipxe.) and substring(option\[60\]')" "8" "Kea: every arch class excludes the ipxe class"
# Kea needs the ipxe class defined before the classes that name it.
is "$(_keaBaseClasses | grep -m1 '"name"')" '            "name": "ipxe",' "Kea: the ipxe class comes first"
# DHCPv4 option 77 is the raw string iPXE, with no length prefix (v6 option 15 has one).
has_line() { grep -qF -- "$2" <<<"$1" && ok "$3" || bad "$3"; }
has_line "$(_keaBaseClasses)" "\"test\": \"substring(option[77].hex,0,4) == 'iPXE' and " "Kea: the ipxe class tests option 77 as a raw string"

echo
echo "Legacy BIOS iPXE gets the BIOS binary, not default.ipxe (#2565)"
# A stock BIOS iPXE ROM (QEMU, Fedora) has no params command, so default.ipxe
# fails there. FOG's BIOS binaries chain default.ipxe by name, so the BIOS
# binary cannot loop. The iPXE class leaves out arch 00000, and the Legacy class
# takes BIOS iPXE as well as BIOS firmware.
has_line "$(_keaBaseClasses)" "\"test\": \"substring(option[77].hex,0,4) == 'iPXE' and not (substring(option[60].hex,0,20) == 'PXEClient:Arch:00000')\"," "Kea: the ipxe class leaves out legacy BIOS"
has_line "$(_keaBaseClasses)" "\"test\": \"not member('ipxe') and substring(option[60].hex,0,20) == 'PXEClient:Arch:00000'\"," "Kea: FOG-Legacy-BIOS takes BIOS iPXE, which is not in the ipxe class"
is "$(kea_file_for FOG-Legacy-BIOS)" "$(_biosBootFile)" "Kea: FOG-Legacy-BIOS -> the BIOS boot file"
has_line "$(isc_classes)" '    match if exists user-class and option user-class = "iPXE" and (not exists vendor-class-identifier or substring(option vendor-class-identifier, 0, 20) != "PXEClient:Arch:00000");' "ISC: the iPXE class leaves out legacy BIOS"
has_line "$(isc_classes)" '    match if substring(option vendor-class-identifier, 0, 20) = "PXEClient:Arch:00000";' "ISC: the Legacy class does not exclude user class iPXE"
is "$(isc_file_for Legacy)" "$(_biosBootFile)" "ISC: Legacy -> the BIOS boot file"
# The classes must parse in dhcpd when it is installed.
if command -v dhcpd >/dev/null 2>&1; then
    { echo 'subnet 192.0.2.0 netmask 255.255.255.0 { range dynamic-bootp 192.0.2.10 192.0.2.20; }'; isc_classes; } > "$WORK/dhcpd-t.conf"
    dhcpd -t -cf "$WORK/dhcpd-t.conf" >/dev/null 2>&1
    is "$?" "0" "dhcpd -t accepts the generated classes"
else
    echo "  skip  dhcpd is not installed: no dhcpd -t"
fi

echo
echo "  passed: $PASS  failed: $FAIL"
[[ $FAIL -eq 0 ]] || exit 1
exit 0
