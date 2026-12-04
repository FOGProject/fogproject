#!/bin/bash
#
# Pins the iPXE build-tools handling for the CA rebuild (#2437).
#
#   tests/ipxe-build-tools-preflight.test.sh
#
# With --install-mode embed-ca (BOOT_rebuild_ipxe_with_my_ca=yes) the installer
# compiles iPXE in configureTFTPandPXE, which runs AFTER updateDB. On an Oracle
# Linux 9 upgrade the build failed ("could not find isolinux.bin", then
# "aarch64-linux-gnu-gcc: command not found") with the database already
# upgraded. Two things are pinned:
#
#   * installPackages and listPackages add the build packages when the rebuild
#     is on. They are not only in the distro lists, because an upgrade reuses
#     the FOG_packages its .fogsettings recorded.
#   * checkIpxeBuildTools runs in bin/installfog.sh before anything is changed,
#     and it names every missing tool.
#
# The behavior cases run checkIpxeBuildTools in a subshell whose PATH holds only
# stub executables, and whose isolinux.bin search list is a fixture directory.
# No install, no network, no root.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "$HERE/.." && pwd)"
FUNCS="$ROOT/lib/common/functions.sh"
INSTALLER="$ROOT/bin/installfog.sh"

[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }
[[ -f $INSTALLER ]] || { echo "ERROR: $INSTALLER not found" >&2; exit 1; }

FAIL=0
ok() { echo "  ok    $1"; }
bad() { echo "  FAIL  $1"; FAIL=1; }

# --- Static: the package lists ----------------------------------------------
# Prints the lines of function $1 indented by exactly four spaces.
body() {
    awk -v fn="$1" '$0 ~ "^" fn "\\(\\) \\{" { on = 1; next } on && /^}/ { exit } on && /^    [^ ]/' "$FUNCS"
}
for fn in installPackages listPackages; do
    if body "$fn" | grep -Eq '^    \[\[ .*== yes \]\] && FOG_packages="\$\{FOG_packages\} \$\(_ipxeBuildPackages\)"'; then
        ok "$fn adds the iPXE build packages under the rebuild guard"
    else
        bad "$fn does not add \$(_ipxeBuildPackages) under the rebuild guard"
    fi
done

# --- Static: the call order in the installer --------------------------------
lineOf() { grep -n "^ *$1\$" "$INSTALLER" | head -1 | cut -d: -f1; }
php=$(lineOf checkPhpRequirements)
chk=$(lineOf checkIpxeBuildTools)
if [[ -z $chk ]]; then
    bad "bin/installfog.sh never calls checkIpxeBuildTools"
else
    order=1
    [[ -n $php ]] && (( chk > php )) || order=0
    for step in configureUsers backupDB updateDB; do
        n=$(lineOf "$step")
        [[ -n $n ]] && (( chk < n )) || order=0
    done
    if [[ $order == 1 ]]; then
        ok "checkIpxeBuildTools runs after checkPhpRequirements and before configureUsers, backupDB, updateDB"
    else
        bad "checkIpxeBuildTools is not between checkPhpRequirements and configureUsers/backupDB/updateDB"
    fi
fi

# --- Behavior ----------------------------------------------------------------
WORK="$(mktemp -d)" || { echo "ERROR: no temp dir" >&2; exit 1; }
trap 'rm -rf "$WORK"' EXIT

# checkIpxeBuildTools and nothing else, so the case needs no installer state.
fn_src=$(awk '/^checkIpxeBuildTools\(\) \{/ { on = 1 } on { print } on && /^}/ { exit }' "$FUNCS")
[[ -n $fn_src ]] || { echo "ERROR: checkIpxeBuildTools not found in $FUNCS" >&2; exit 1; }

ALL_CMDS="make gcc perl aarch64-linux-gnu-gcc aarch64-linux-gnu-ld aarch64-linux-gnu-objcopy xorrisofs"

# mkcase NAME CMDS... : makes $WORK/NAME/bin with a stub per command, and
# $WORK/NAME/syslinux with isolinux.bin unless NAME ends in -noiso.
mkcase() {
    local name=$1 c
    shift
    mkdir -p "$WORK/$name/bin" "$WORK/$name/syslinux"
    for c in "$@"; do
        printf '#!/bin/sh\nexit 0\n' > "$WORK/$name/bin/$c"
        chmod +x "$WORK/$name/bin/$c"
    done
    [[ $name == *-noiso ]] || : > "$WORK/$name/syslinux/isolinux.bin"
    mkdir -p "$WORK/$name/include"
    [[ $name == *-nolzma ]] || : > "$WORK/$name/include/lzma.h"
}

# run NAME FLAG : prints the output, returns the function's exit status.
run() {
    local name=$1 flag=$2
    (
        PATH="$WORK/$name/bin"
        ipxe_syslinux_dirs="$WORK/$name/syslinux $WORK/$name/nowhere"
        ipxe_lzma_header="$WORK/$name/include/lzma.h"
        BOOT_rebuild_ipxe_with_my_ca="$flag"
        dots() { printf ' * %s ' "$1"; }
        eval "$fn_src"
        checkIpxeBuildTools
    ) 2>&1
}

expect() { # LABEL WANT(0|nz) OUTPUT RC [NEEDLE]
    local label=$1 want=$2 out=$3 rc=$4 needle=$5
    if [[ $want == 0 && $rc -ne 0 ]] || [[ $want == nz && $rc -eq 0 ]]; then
        bad "$label (exit $rc)"; echo "$out" | sed 's/^/          /'; return
    fi
    if [[ -n $needle ]] && ! grep -q -- "$needle" <<< "$out"; then
        bad "$label (output does not name $needle)"; echo "$out" | sed 's/^/          /'; return
    fi
    ok "$label"
}

# (a) flag off, nothing installed
mkcase a-off-noiso
out=$(run a-off-noiso no); rc=$?
expect "flag off, no tools: returns 0" 0 "$out" $rc

# (b) flag on, everything present
mkcase b-all $ALL_CMDS
out=$(run b-all yes); rc=$?
expect "flag on, all tools and isolinux.bin: returns 0" 0 "$out" $rc

# (c) no aarch64 cross gcc
mkcase c-nogcc ${ALL_CMDS/aarch64-linux-gnu-gcc/}
out=$(run c-nogcc yes); rc=$?
expect "flag on, no aarch64-linux-gnu-gcc: fails and names it" nz "$out" $rc "aarch64-linux-gnu-gcc"

# (d) no isolinux.bin
mkcase d-noiso $ALL_CMDS
rm -f "$WORK/d-noiso/syslinux/isolinux.bin"
out=$(run d-noiso yes); rc=$?
expect "flag on, no isolinux.bin: fails and names it" nz "$out" $rc "isolinux.bin"

# (e) none of genisoimage, mkisofs, xorrisofs
mkcase e-noiso-tool ${ALL_CMDS/xorrisofs/}
out=$(run e-noiso-tool yes); rc=$?
expect "flag on, no ISO writer: fails and names it" nz "$out" $rc "xorrisofs"

# (g) everything present but the LZMA header
mkcase g-nolzma $ALL_CMDS
out=$(run g-nolzma yes); rc=$?
expect "flag on, no lzma.h: fails and names it" nz "$out" $rc "lzma.h"

# (f) every missing item is listed, not only the first
mkcase f-none-noiso
out=$(run f-none-noiso yes); rc=$?
if [[ $rc -ne 0 ]] && grep -q "the command make" <<< "$out" && grep -q "aarch64-linux-gnu-gcc" <<< "$out" && grep -q "isolinux.bin" <<< "$out"; then
    ok "flag on, nothing installed: lists every missing item"
else
    bad "flag on, nothing installed: did not list every missing item"
    echo "$out" | sed 's/^/          /'
fi

# (h) -X: report and return 1, without exiting the installer
out=$(
    PATH="$WORK/f-none-noiso/bin"
    ipxe_syslinux_dirs="$WORK/f-none-noiso/syslinux"
    ipxe_lzma_header="$WORK/f-none-noiso/include/lzma.h"
    BOOT_rebuild_ipxe_with_my_ca=yes
    exitFail=1
    dots() { :; }
    eval "$fn_src"
    checkIpxeBuildTools >/dev/null 2>&1
    echo "returned $? and kept running"
)
if [[ $out == "returned 1 and kept running" ]]; then
    ok "-X: returns 1 and does not exit"
else
    bad "-X: expected 'returned 1 and kept running', got '$out'"
fi

# --- Behavior: listPackages' view of the rebuild flag -------------------------
# listPackages runs before installfog.sh applies --install-mode, so it works the
# flag out itself. Each case is a state the installer reaches, with the answer
# the installer reaches for it.
resolver_src=$(awk '/^(_ipxeRebuildBeforeModeApplied|_applyInstallMode)\(\) \{/ { on = 1 } on { print } on && /^}/ { on = 0 }' "$FUNCS")
resolve() { # RECORDED_FLAG RECORDED_MODE CLI_MODE CLI_FLAG
    (
        BOOT_rebuild_ipxe_with_my_ca=$1 FOG_install_mode=$2 sinstallMode=$3 sBOOT_rebuild_ipxe_with_my_ca=$4
        rebuildIpxeWithMyCA=""
        eval "$resolver_src"
        _ipxeRebuildBeforeModeApplied
    )
}
while IFS='|' read -r want flag mode climode cliflag label; do
    got=$(resolve "$flag" "$mode" "$climode" "$cliflag")
    if [[ $got == "$want" ]]; then
        ok "listPackages flag: $label -> $want"
    else
        bad "listPackages flag: $label -> got '$got', want '$want'"
    fi
done <<'CASES'
yes|||embed-ca||fresh install, --install-mode embed-ca
yes||||yes|fresh install, --rebuild-ipxe-with-my-ca
no|||embed-ca|no|--install-mode embed-ca with --no-rebuild-ipxe-with-my-ca
yes||embed-ca|||upgrade, recorded mode embed-ca
yes|yes||||upgrade, only the flag recorded
no|||||fresh install, no options
no|yes||standard||upgrade, --install-mode standard over a recorded yes
CASES

exit $FAIL
