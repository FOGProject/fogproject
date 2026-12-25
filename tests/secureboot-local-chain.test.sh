#!/bin/bash
#
# Pins the secureboot-local/ chain for the CA rebuild (#2441).
#
#   tests/secureboot-local-chain.test.sh
#
# With --install-mode embed-ca (BOOT_rebuild_ipxe_with_my_ca=yes) upstream's
# secureboot/ loader cannot trust this server's Web CA, so DHCP used to hand out
# the FOG-signed TFTP-root loader. A machine whose firmware db cannot take FOG's
# certificate had no chain at all, because MokList is read by shim only.
# _stageLocalSbChain() now stages Microsoft's unmodified shim in front of FOG's
# signed loader in secureboot-local/, and _uefiBootFile() names it. Pinned:
#
#   * _uefiBootFile picks secureboot/, secureboot-local/ or the TFTP root from
#     the staged chains and the rebuild, and installfog.sh writes the DHCP
#     config after staging, so it never names a directory that is not there.
#   * _correctPrintedSbLocalRows reprints the external-DHCP 067 rows when they
#     differ from what was staged, in either direction and for either arch.
#   * _stageLocalSbChain copies the right files byte for byte, never writes
#     under secureboot/, removes the directory when the rebuild is off, declines
#     with a warning when the loader is not signed, and never copies onto a
#     hard-linked autoexec.ipxe (cp -f would write through the link).
#   * _signLocalIpxe leaves secureboot-local/ alone, so the shims keep only
#     Microsoft's signature on a later run.
#
# Each function is extracted from lib/common/functions.sh by awk and run in a
# subshell with stub sbverify, sbsign and helpers on PATH. No install, no
# network, no root.
#
# Exit status 0 = pass, 1 = fail. FUNCS may be overridden to test a modified
# copy of functions.sh (the red-proof runs do).

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
FUNCS="${FUNCS:-$(cd "$HERE/.." && pwd)/lib/common/functions.sh}"

[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }

FAIL=0
ok() { echo "  ok    $1"; }
bad() { echo "  FAIL  $1"; FAIL=1; }

WORK="$(mktemp -d)" || { echo "ERROR: no temp dir" >&2; exit 1; }
trap 'rm -rf "$WORK"' EXIT

# One file holding every function under test.
LIB="$WORK/lib.sh"
: > "$LIB"
for fn in _sbChainStaged _sbChainReachesBoot _sbLocalChainCommon _sbLocalChainExpected \
          _correctPrintedSbLocalRows _biosBootFile _printExternalDhcpBootFiles \
          _uefiBootStem _uefiBootFile _stageLocalSbChain _signLocalIpxe; do
    src=$(awk -v fn="$fn" '$0 ~ "^" fn "\\(\\) \\{" { on = 1 } on { print } on && /^}/ { exit }' "$FUNCS")
    if [[ -z $src ]]; then
        bad "$fn not found in $FUNCS"
        continue
    fi
    printf '%s\n' "$src" >> "$LIB"
done

# Stub tools. sbverify passes when the file carries the FOGSIG marker, or
# unconditionally when SBV_RC is set. sbsign appends the marker.
BIN="$WORK/bin"
mkdir -p "$BIN"
cat > "$BIN/sbverify" <<'EOF'
#!/bin/bash
[[ -n $SBV_RC ]] && exit "$SBV_RC"
f="${@: -1}"
grep -q FOGSIG "$f"
EOF
cat > "$BIN/sbsign" <<'EOF'
#!/bin/bash
out="" in="${@: -1}"
while [[ $# -gt 0 ]]; do
    [[ $1 == --output ]] && out="$2"
    shift
done
{ cat "$in"; echo FOGSIG; } > "$out"
EOF
chmod +x "$BIN/sbverify" "$BIN/sbsign"

# Installer state the functions read. Every case starts from this.
PRELUDE='
error_log=/dev/null
SVC_user=$(id -un)
fogprogramdir="$CASE/prog"
dots() { printf "%s " "$1"; }
setSELinuxContext() { :; }
_secureBootCertPem() { echo "$CASE/cert.pem"; }
_secureBootAnchorPem() { echo "$CASE/cert.pem"; }
_restampIpxeManifest() { :; }
BOOT_url_proto=http
PKI_web_cert_publicly_trusted=no
BOOT_rebuild_ipxe_with_my_ca=no
PKI_sb_codesign_key=/k
PKI_sb_codesign_cert=/c
unset BOOT_uefi_bootfile
'

# mkcase NAME : a fixture TFTP tree under $WORK/NAME, staging in tftpsrc and the
# served root in tftp. Every file has distinct content.
mkcase() {
    local c="$WORK/$1"
    mkdir -p "$c/tftpsrc/secureboot/arm64-efi" "$c/tftp/secureboot/arm64-efi" \
        "$c/tftp/arm64-efi" "$c/tftp/i386-efi" "$c/prog"
    : > "$c/cert.pem"
    local f
    for f in secureboot/snponly-shimx64.efi secureboot/ipxe-shimx64.efi \
             secureboot/mmx64.efi secureboot/snponly.efi \
             secureboot/arm64-efi/snponly-shimaa64.efi \
             secureboot/arm64-efi/ipxe-shimaa64.efi \
             secureboot/arm64-efi/mmaa64.efi; do
        echo "MS $f" > "$c/tftp/$f"
    done
    echo "MS secureboot/snponly-shimx64.efi" > "$c/tftpsrc/secureboot/snponly-shimx64.efi"
    for f in snponly.efi ipxe.efi arm64-efi/snponly.efi arm64-efi/ipxe.efi; do
        printf 'FOG %s\nFOGSIG\n' "$f" > "$c/tftp/$f"
    done
    echo "boot script" > "$c/tftp/autoexec.ipxe"
    ln -f "$c/tftp/autoexec.ipxe" "$c/tftp/i386-efi/autoexec.ipxe"
    ln -f "$c/tftp/autoexec.ipxe" "$c/tftp/secureboot/autoexec.ipxe"
    echo "$c"
}

# run CASEDIR 'shell lines' : runs the lines after the prelude and the
# functions, in a subshell, with the stub tools first on PATH.
run() {
    local c="$1"; shift
    (
        export CASE="$c" PATH="$BIN:$PATH"
        tftpdirsrc="$c/tftpsrc"; tftpdirdst="$c/tftp"
        eval "$PRELUDE"
        source "$LIB"
        eval "$1"
    ) 2>&1
}

hashtree() { (cd "$1" && find . -type f -print0 | sort -z | xargs -0 sha256sum); }

# --- _uefiBootFile ----------------------------------------------------------
c=$(mkcase boot)
check_boot() {
    local name="$1" want64="$2" wantarm="$3" setup="$4" got64 gotarm
    got64=$(run "$c" "$setup; _uefiBootFile x64")
    gotarm=$(run "$c" "$setup; _uefiBootFile arm64")
    if [[ $got64 == "$want64" && $gotarm == "$wantarm" ]]; then
        ok "$name"
    else
        bad "$name: x64 '$got64' (want '$want64'), arm64 '$gotarm' (want '$wantarm')"
    fi
}
check_boot "(a) http netboot, chain staged -> secureboot/" \
    secureboot/snponly-shimx64.efi secureboot/arm64-efi/snponly-shimaa64.efi \
    'BOOT_url_proto=http'
check_boot "(c) https private, rebuild off -> TFTP root" \
    snponly.efi arm64-efi/snponly.efi \
    'BOOT_url_proto=https'
# DHCP names secureboot-local/ only when the directory is really staged: the
# installer writes DHCP after staging, and Network Settings reads the same file.
check_boot "(d) rebuild on, nothing staged -> TFTP root" \
    snponly.efi arm64-efi/snponly.efi \
    'BOOT_url_proto=https; BOOT_rebuild_ipxe_with_my_ca=yes'
mkdir -p "$c/tftp/secureboot-local"; : > "$c/tftp/secureboot-local/snponly-shimx64.efi"
# x86-64 staged without arm64 (no rebuilt arm64 loader): arm64 keeps the TFTP
# root, never a shim that is not there.
check_boot "(l) x86-64 staged, arm64 not -> arm64 from the TFTP root" \
    secureboot-local/snponly-shimx64.efi arm64-efi/snponly.efi \
    'BOOT_url_proto=https; BOOT_rebuild_ipxe_with_my_ca=yes'
mkdir -p "$c/tftp/secureboot-local/arm64-efi"; : > "$c/tftp/secureboot-local/arm64-efi/snponly-shimaa64.efi"
check_boot "(b) rebuild on, staged -> secureboot-local/" \
    secureboot-local/snponly-shimx64.efi secureboot-local/arm64-efi/snponly-shimaa64.efi \
    'BOOT_url_proto=https; BOOT_rebuild_ipxe_with_my_ca=yes'
check_boot "(m) BOOT_uefi_bootfile=ipxe, no ipxe shim staged -> TFTP root" \
    ipxe.efi arm64-efi/ipxe.efi \
    'BOOT_url_proto=https; BOOT_rebuild_ipxe_with_my_ca=yes; BOOT_uefi_bootfile=ipxe'
: > "$c/tftp/secureboot-local/ipxe-shimx64.efi"; : > "$c/tftp/secureboot-local/arm64-efi/ipxe-shimaa64.efi"
check_boot "(e) BOOT_uefi_bootfile=ipxe -> the ipxe stems" \
    secureboot-local/ipxe-shimx64.efi secureboot-local/arm64-efi/ipxe-shimaa64.efi \
    'BOOT_url_proto=https; BOOT_rebuild_ipxe_with_my_ca=yes; BOOT_uefi_bootfile=ipxe'
check_boot "(j) staged directory present but rebuild off -> TFTP root" \
    snponly.efi arm64-efi/snponly.efi \
    'BOOT_url_proto=https'
check_boot "(k) storage node never names secureboot-local/" \
    snponly.efi arm64-efi/snponly.efi \
    'BOOT_url_proto=https; BOOT_rebuild_ipxe_with_my_ca=yes; FOG_install_type=S'
rm -rf "$c/tftp/secureboot-local"
check_boot "(f) public cert + rebuild keeps secureboot/" \
    secureboot/snponly-shimx64.efi secureboot/arm64-efi/snponly-shimaa64.efi \
    'BOOT_url_proto=https; PKI_web_cert_publicly_trusted=yes; BOOT_rebuild_ipxe_with_my_ca=yes'
got=$(run "$c" 'BOOT_url_proto=https; BOOT_rebuild_ipxe_with_my_ca=yes; _uefiBootFile i386')
[[ $got == i386-efi/snponly.efi ]] && ok "(g) i386 is unchanged" || bad "(g) i386 got '$got'"

# --- _stageLocalSbChain -----------------------------------------------------
STAGE='BOOT_rebuild_ipxe_with_my_ca=yes; _stageLocalSbChain'
c=$(mkcase stage)
before=$(hashtree "$c/tftp/secureboot")
auto_before=$(cat "$c/tftp/i386-efi/autoexec.ipxe")
out=$(run "$c" "$STAGE")
L="$c/tftp/secureboot-local"
same=1
for pair in \
    secureboot/snponly-shimx64.efi:snponly-shimx64.efi \
    secureboot/ipxe-shimx64.efi:ipxe-shimx64.efi \
    secureboot/mmx64.efi:mmx64.efi \
    snponly.efi:snponly.efi ipxe.efi:ipxe.efi \
    secureboot/arm64-efi/snponly-shimaa64.efi:arm64-efi/snponly-shimaa64.efi \
    secureboot/arm64-efi/ipxe-shimaa64.efi:arm64-efi/ipxe-shimaa64.efi \
    secureboot/arm64-efi/mmaa64.efi:arm64-efi/mmaa64.efi \
    arm64-efi/snponly.efi:arm64-efi/snponly.efi arm64-efi/ipxe.efi:arm64-efi/ipxe.efi; do
    src="$c/tftp/${pair%%:*}" dst="$L/${pair##*:}"
    cmp -s "$src" "$dst" || { same=0; echo "    differs or missing: ${pair##*:}"; }
done
[[ $same == 1 ]] && ok "staged files match their sources byte for byte" \
    || bad "staged files do not match their sources: $out"
[[ $(hashtree "$c/tftp/secureboot") == "$before" ]] \
    && ok "nothing under secureboot/ changed" || bad "secureboot/ was modified"
[[ $(cat "$L/autoexec.ipxe") == "boot script" && $L/autoexec.ipxe -ef $c/tftp/autoexec.ipxe \
    && $L/arm64-efi/autoexec.ipxe -ef $c/tftp/autoexec.ipxe ]] \
    && ok "autoexec.ipxe in both directories is a link to the root script" \
    || bad "autoexec.ipxe is not linked to the root script"
[[ $(cat "$c/tftp/i386-efi/autoexec.ipxe") == "$auto_before" ]] \
    && ok "the hard-linked autoexec.ipxe elsewhere is unchanged" \
    || bad "a hard-linked autoexec.ipxe was modified"
[[ ! -e $c/tftp/secureboot-local.new ]] && ok "no secureboot-local.new left behind" \
    || bad "secureboot-local.new left behind"

# A second run over an existing directory must not touch the root script's
# content (rm -rf of the old directory only unlinks its name).
echo "edited delay" > "$c/tftp/autoexec.ipxe"
run "$c" "$STAGE" >/dev/null
[[ $(cat "$c/tftp/i386-efi/autoexec.ipxe") == "edited delay" && \
   $(cat "$L/autoexec.ipxe") == "edited delay" ]] \
    && ok "re-run follows the root script and leaves the other links intact" \
    || bad "re-run broke the autoexec.ipxe links"

# Rebuild off removes an existing directory.
out=$(run "$c" 'BOOT_rebuild_ipxe_with_my_ca=no; _stageLocalSbChain')
[[ ! -d $L && -z $out ]] && ok "rebuild off removes secureboot-local/ quietly" \
    || bad "rebuild off left secureboot-local/ or printed: $out"

# sbverify failing: not staged, warning, and a stale directory is removed.
c=$(mkcase noverify)
mkdir -p "$c/tftp/secureboot-local"; echo stale > "$c/tftp/secureboot-local/old.efi"
out=$(run "$c" "SBV_RC=1; export SBV_RC; $STAGE")
if [[ ! -d $c/tftp/secureboot-local && $out == *"not staged"*"not signed by this server"* ]]; then
    ok "sbverify failure: not staged, one warning, stale directory removed"
else
    bad "sbverify failure: dir present or no warning: $out"
fi

# Every staged loader must verify, not only snponly.efi: an unsigned arm64
# loader behind the arm64 shim would be refused by shim at boot.
c=$(mkcase arm64unsigned)
printf 'FOG arm64-efi/snponly.efi\n' > "$c/tftp/arm64-efi/snponly.efi"
out=$(run "$c" "$STAGE")
[[ ! -d $c/tftp/secureboot-local && $out == *"arm64-efi/snponly.efi is not signed"* ]] \
    && ok "an unsigned arm64 loader declines staging and is named" \
    || bad "unsigned arm64 loader: $out"

# A copy failure removes the previous run's directory, so DHCP stops naming a
# chain from before this run (configureDHCP runs after this and names the
# TFTP-root loaders instead).
# The failure is forced with a cp stub, not chmod 000: root reads a 000 file.
c=$(mkcase cpfail)
mkdir -p "$c/tftp/secureboot-local"; echo "old run" > "$c/tftp/secureboot-local/snponly-shimx64.efi"
out=$(run "$c" 'cp() { [[ $* == *mmx64.efi* ]] && return 1; command cp "$@"; }; '"$STAGE")
[[ ! -e $c/tftp/secureboot-local && ! -e $c/tftp/secureboot-local.new && $out == *"Failed"* ]] \
    && ok "copy failure: stale secureboot-local/ removed, Failed printed" \
    || bad "copy failure: $out"

# No upstream shim: not staged, warning names it.
c=$(mkcase noshim)
rm -f "$c/tftp/secureboot/snponly-shimx64.efi"
out=$(run "$c" "$STAGE")
[[ ! -d $c/tftp/secureboot-local && $out == *"not staged"*"secureboot/"* ]] \
    && ok "no upstream shim: not staged, warning printed" || bad "no upstream shim: $out"

# --- the installer's order ------------------------------------------------
# bin/installfog.sh writes the DHCP config after _stageLocalSbChain, so DHCP
# names secureboot-local/ only when it is really there. The test runs the
# installer's own server-path block: every line from the second
# downloadipxesecureboot (the [Nn] branch) to _correctPrintedSbLocalRows,
# copied out of bin/installfog.sh as it is. Moving configureDHCP back above
# _stageLocalSbChain there makes the staged cases below go red.
INST="${INST:-$(cd "$HERE/.." && pwd)/bin/installfog.sh}"
BLOCK=$(awk '
    /^ *downloadipxesecureboot$/ { n++ }
    n == 2 { print }
    n == 2 && /^ *_correctPrintedSbLocalRows$/ { exit }' "$INST")
# Stop here if the block is not found: an unterminated BLOCK would run the rest
# of the installer, unstubbed, on this machine.
if [[ $BLOCK != *downloadipxesecureboot* || $BLOCK != *_correctPrintedSbLocalRows* ]]; then
    echo "  FAIL  could not find the server-path block in $INST"
    echo "FAILED"
    exit 1
fi
# Real: _stageLocalSbChain (output dropped), _uefiBootFile,
# _correctPrintedSbLocalRows. Stubbed: the steps outside this test, and
# configureDHCP/configureDHCP6, which record the boot file they would write
# (only when FOG runs DHCP, as the real ones do). A first install gets its
# signing keys inside configureTFTPandPXE, before staging, so they are set here.
FLOW='
BOOT_url_proto=https; BOOT_rebuild_ipxe_with_my_ca=yes
downloadipxesecureboot() { :; }; configureTFTPandPXE() { :; }
restorePreservedCustomizations() { :; }; _resignRefind() { :; }
_finishWebBackup() { :; }
_resignCustomKernels() { :; }; _signLocalIpxe() { :; }
eval "_realStage() $(declare -f _stageLocalSbChain | tail -n +2)"
_stageLocalSbChain() { _realStage >/dev/null; }
configureDHCP() { [[ ${DHCP_enabled} == yes ]] && echo "DHCP-WROTE $(_uefiBootFile x64)"; }
configureDHCP6() { [[ ${DHCP_enabled} == yes ]] && echo "DHCP6-WROTE $(_uefiBootFile arm64)"; }
if [[ ${DHCP_enabled} != yes ]]; then
    # NOTOOLS=yes: a fresh box, where the rows print before installPackages
    # installs sbsigntool, so _sbLocalChainCommon is false at that moment.
    if [[ ${NOTOOLS} == yes ]]; then
        eval "_realCommon() $(declare -f _sbLocalChainCommon | tail -n +2)"
        _sbLocalChainCommon() { return 1; }
    fi
    _printExternalDhcpBootFiles >/dev/null
    [[ ${NOTOOLS} == yes ]] && _sbLocalChainCommon() { _realCommon; }
fi
'"$BLOCK"'
echo "AFTER $(_uefiBootFile x64)"'
c=$(mkcase flow-staged)
out=$(run "$c" "DHCP_enabled=yes; $FLOW")
[[ $out == *"DHCP-WROTE secureboot-local/snponly-shimx64.efi"* \
   && $out == *"DHCP6-WROTE secureboot-local/arm64-efi/snponly-shimaa64.efi"* ]] \
    && ok "FOG DHCP, staged: DHCP and DHCPv6 name secureboot-local/" \
    || bad "FOG DHCP, staged: $out"
c=$(mkcase flow-declined)
out=$(run "$c" "SBV_RC=1; export SBV_RC; DHCP_enabled=yes; $FLOW")
[[ $out == *"DHCP-WROTE snponly.efi"* && $out == *"DHCP6-WROTE arm64-efi/snponly.efi"* \
   && $out != *"rows above"* ]] \
    && ok "FOG DHCP, staging declined: DHCP names the TFTP-root loaders, no row correction" \
    || bad "FOG DHCP, declined: $out"
c=$(mkcase flow-ext-declined)
out=$(run "$c" "SBV_RC=1; export SBV_RC; DHCP_enabled=no; FOG_install_type=N; $FLOW")
[[ $out == *"no longer match"* && $out == *"64-bit UEFI     snponly.efi"* \
   && $out == *"ARM64 UEFI      arm64-efi/snponly.efi"* && $out != *"UEFI     secureboot-local"* ]] \
    && ok "external DHCP, staging declined: corrected 067 rows printed" \
    || bad "external DHCP, declined: $out"
c=$(mkcase flow-ext-staged)
out=$(run "$c" "DHCP_enabled=no; FOG_install_type=N; $FLOW")
[[ $out != *"rows above"* && $out == *"AFTER secureboot-local/snponly-shimx64.efi"* ]] \
    && ok "external DHCP, staged: the printed rows stand, no correction" \
    || bad "external DHCP, staged: $out"
# Fresh box: the rows printed snponly.efi (no sbsigntool yet), then staging
# succeeded. The correction runs in this direction too.
c=$(mkcase flow-ext-fresh)
out=$(run "$c" "NOTOOLS=yes; DHCP_enabled=no; FOG_install_type=N; $FLOW")
[[ $out == *"no longer match"* && $out == *"64-bit UEFI     secureboot-local/snponly-shimx64.efi"* \
   && $out == *"ARM64 UEFI      secureboot-local/arm64-efi/snponly-shimaa64.efi"* ]] \
    && ok "external DHCP, fresh box, staged: corrected rows name secureboot-local/" \
    || bad "external DHCP, fresh box: $out"
# The rows print twice in an install (summary, then promptInstallMode). If the
# second answer makes the signed chain reachable, the first record must not
# survive into a false correction.
c=$(mkcase flow-reprint)
out=$(run "$c" '
BOOT_url_proto=https; BOOT_rebuild_ipxe_with_my_ca=yes; DHCP_enabled=no; FOG_install_type=N
_printExternalDhcpBootFiles >/dev/null
PKI_web_cert_publicly_trusted=yes
_printExternalDhcpBootFiles >/dev/null
_correctPrintedSbLocalRows
echo "DONE"')
[[ $out == *DONE* && $out != *"no longer match"* ]] \
    && ok "rows printed twice, second for secureboot/: no false correction" \
    || bad "rows printed twice: $out"
# A shim is staged only beside its own loader: no ipxe.efi, no ipxe shim.
c=$(mkcase noipxe)
rm -f "$c/tftp/ipxe.efi" "$c/tftp/arm64-efi/ipxe.efi"
run "$c" "$STAGE" >/dev/null
L=$c/tftp/secureboot-local
[[ -f $L/snponly-shimx64.efi && ! -e $L/ipxe-shimx64.efi \
   && -f $L/arm64-efi/snponly-shimaa64.efi && ! -e $L/arm64-efi/ipxe-shimaa64.efi ]] \
    && ok "no rebuilt ipxe.efi: the ipxe shims are not staged" \
    || bad "no rebuilt ipxe.efi: $(ls -R "$L" 2>&1 | tr '\n' ' ')"
# No rebuilt arm64 loader: x86-64 is staged alone, DHCPv6 and the corrected
# rows keep arm64 on the TFTP root.
c=$(mkcase flow-noarm64)
rm -f "$c/tftp/arm64-efi/snponly.efi" "$c/tftp/arm64-efi/ipxe.efi"
out=$(run "$c" "DHCP_enabled=yes; $FLOW")
[[ $out == *"DHCP-WROTE secureboot-local/snponly-shimx64.efi"* \
   && $out == *"DHCP6-WROTE arm64-efi/snponly.efi"* && ! -e $c/tftp/secureboot-local/arm64-efi ]] \
    && ok "no rebuilt arm64 loader: x86-64 staged alone, arm64 from the TFTP root" \
    || bad "no rebuilt arm64 loader: $out"
out=$(run "$c" "DHCP_enabled=no; FOG_install_type=N; $FLOW")
[[ $out == *"no longer match"* && $out == *"ARM64 UEFI      arm64-efi/snponly.efi"* ]] \
    && ok "no rebuilt arm64 loader, external DHCP: the arm64 row is corrected" \
    || bad "no rebuilt arm64 loader, external: $out"
# HTTP netboot with the rebuild on: secureboot/ stays the answer whatever
# staging does, and nothing claims otherwise.
for rc in "" 1; do
    c=$(mkcase "flow-http-${rc:-ok}")
    out=$(run "$c" "SBV_RC=$rc; export SBV_RC; DHCP_enabled=yes; ${FLOW/BOOT_url_proto=https/BOOT_url_proto=http}")
    [[ -n $rc ]] && what=declines || what=succeeds
    [[ $out == *"DHCP-WROTE secureboot/snponly-shimx64.efi"* && $out != *"secureboot-local"* ]] \
        && ok "http netboot, rebuild on, staging ${what}: DHCP keeps secureboot/" \
        || bad "http netboot, rebuild on (SBV_RC=$rc): $out"
done

# --- _printExternalDhcpBootFiles --------------------------------------------
rows() { run "$c" "$1; _printExternalDhcpBootFiles" | grep -E '64-bit UEFI|ARM64 UEFI' | tr -s ' '; }
c=$(mkcase rows)
got=$(rows 'BOOT_url_proto=https; BOOT_rebuild_ipxe_with_my_ca=yes; FOG_install_type=N')
[[ $got == *"64-bit UEFI secureboot-local/snponly-shimx64.efi"* \
   && $got == *"ARM64 UEFI secureboot-local/arm64-efi/snponly-shimaa64.efi"* ]] \
    && ok "rows: embed-ca server names secureboot-local/ (no signing key needed)" \
    || bad "rows: embed-ca server: $got"
got=$(rows 'BOOT_url_proto=https; BOOT_rebuild_ipxe_with_my_ca=yes; FOG_install_type=N; PKI_sb_codesign_key=; PKI_sb_codesign_cert=')
[[ $got == *"64-bit UEFI secureboot-local/snponly-shimx64.efi"* ]] \
    && ok "rows: first install (no keys yet) still names secureboot-local/" \
    || bad "rows: first install: $got"
got=$(rows 'BOOT_url_proto=https; BOOT_rebuild_ipxe_with_my_ca=yes; FOG_install_type=S')
[[ $got == *"64-bit UEFI snponly.efi"* && $got == *"ARM64 UEFI arm64-efi/snponly.efi"* ]] \
    && ok "rows: storage node names the TFTP-root loaders" || bad "rows: node: $got"
got=$(rows 'BOOT_url_proto=https; FOG_install_type=N')
[[ $got == *"64-bit UEFI snponly.efi"* ]] \
    && ok "rows: rebuild off, private https -> TFTP root" || bad "rows: rebuild off: $got"
got=$(rows 'BOOT_url_proto=https; BOOT_rebuild_ipxe_with_my_ca=yes; FOG_install_type=N; BOOT_uefi_bootfile=ipxe')
[[ $got == *"64-bit UEFI secureboot-local/ipxe-shimx64.efi"* \
   && $got == *"ARM64 UEFI secureboot-local/arm64-efi/ipxe-shimaa64.efi"* ]] \
    && ok "rows: ipxe stem" || bad "rows: ipxe stem: $got"
got=$(rows 'BOOT_url_proto=http; BOOT_rebuild_ipxe_with_my_ca=yes; FOG_install_type=N')
[[ $got == *"64-bit UEFI secureboot/snponly-shimx64.efi"* ]] \
    && ok "rows: http netboot keeps secureboot/" || bad "rows: http: $got"

# --- _signLocalIpxe leaves secureboot-local/ alone --------------------------
c=$(mkcase sign)
mkdir -p "$c/tftp/secureboot-local"
echo "MS shim only" > "$c/tftp/secureboot-local/snponly-shimx64.efi"
echo "unsigned root loader" > "$c/tftp/newroot.efi"
out=$(run "$c" '_signLocalIpxe')
if grep -q FOGSIG "$c/tftp/newroot.efi" && \
   [[ $(cat "$c/tftp/secureboot-local/snponly-shimx64.efi") == "MS shim only" ]]; then
    ok "_signLocalIpxe signs the root sweep but not secureboot-local/"
else
    bad "_signLocalIpxe signed secureboot-local/ (or signed nothing): $out"
fi

echo
[[ $FAIL == 0 ]] && echo "PASS" || echo "FAILED"
exit $FAIL
