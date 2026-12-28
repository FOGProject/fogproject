#!/bin/bash
#
# lib/common/apply-network.sh: the root wrapper that FOGNetworkServices runs
# to turn .fognetwork into a DHCP configuration.
#
#   tests/apply-network.test.sh
#
# #2267 phase 3c. The script runs the installer's own configureDHCP() and
# configureDHCP6() outside the installer. What is pinned:
#
#   - it takes no argument: it drops its own, so the sourced functions never
#     see them
#   - it reads fogprogramdir, .fogsettings and .fognetwork, and runs from a
#     directory beside lib/ (the ../ paths of the distro configs)
#   - it sets exitFail=1 before the generators run, so a failing errorStat
#     returns and does not end the process
#   - the exit status is non-zero when errorStat reported a failure, even
#     when configureDHCP() went on and returned 0 (it does: it prints more
#     lines after errorStat), and when either function returned non-zero
#   - it calls configureDHCP and configureDHCP6, both, in that order
#
# The functions file is the REAL lib/common/functions.sh, copied (FUNCS, as in
# tests/fognetwork-file.test.sh) into a temporary install tree under
# $fogprogramdir/lib/common, the place installUtilities puts it. The
# generators themselves would write /etc and restart services, so the copy
# gets stub definitions of configureDHCP, configureDHCP6, resolveDHCPEngine
# and doOSSpecificIncludes appended. migrateDeprecatedKeys,
# loadNetworkSettings, errorStat and the rest are the real ones.
# FOG_APPLY points the test at another copy of the script. To prove a check,
# set it to a copy with the defect put back and watch that check fail.
#
# No network, no root, no install, nothing outside the temporary tree.
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="${FOG_FUNCS:-$REPO/lib/common/functions.sh}"
APPLY="${FOG_APPLY:-$REPO/lib/common/apply-network.sh}"
CONFIG="$REPO/lib/common/config.sh"
[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }
[[ -f $APPLY ]] || { echo "ERROR: $APPLY not found" >&2; exit 1; }

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()  { [[ "$1" == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }

WORK=$(mktemp -d) || exit 1
trap 'rm -rf "$WORK"' EXIT
FOG="$WORK/fog"

# A fresh install tree. $1 is the behavior of configureDHCP, $2 of
# configureDHCP6: ok, status1, or errorstat (errorStat 1, then return 0 as
# configureDHCP does after a failed step). $3 is the behavior of
# doOSSpecificIncludes, which stands in for the distro config that sets
# tftpdirdst: ok (sets it to a tree that holds secureboot/), notftp (leaves it
# unset), tftpmissing (names a directory that is not there), or inclfail
# (returns 1).
makeTree() {
    rm -rf "$FOG"
    mkdir -p "$FOG/lib/common" "$FOG/utils" "$FOG/tftpboot/secureboot"
    : > "$FOG/tftpboot/secureboot/snponly-shimx64.efi"
    cp "$FUNCS" "$FOG/lib/common/functions.sh"
    cp "$CONFIG" "$FOG/lib/common/config.sh"
    cp "$APPLY" "$FOG/lib/common/apply-network.sh"
    chmod 755 "$FOG/lib/common/apply-network.sh"
    : > "$WORK/calls"
    cat >> "$FOG/lib/common/functions.sh" <<EOF

# ---- test stubs: the real generators write /etc and restart services ----
echo "\$#" > "$WORK/sourced-argc"
doOSSpecificIncludes() {
    echo "doOSSpecificIncludes" >> "$WORK/calls"
    case "$3" in
        inclfail) return 1 ;;
        notftp) ;;
        tftpmissing) tftpdirdst="$FOG/no-such-tftpboot" ;;
        *) tftpdirdst="$FOG/tftpboot" ;;
    esac
    return 0
}
resolveDHCPEngine() { echo "resolveDHCPEngine engine=\$DHCP_engine start=\$DHCP_range_start os=\$FOG_os_id" >> "$WORK/calls"; }
configureDHCP() {
    echo "configureDHCP exitFail=\$exitFail cwd=\$PWD tftpdirsrc=\$tftpdirsrc sbchain=\$(_sbChainStaged && echo yes || echo no)" >> "$WORK/calls"
    case "$1" in
        status1) return 1 ;;
        errorstat) errorStat 1; echo " * more lines after errorStat"; return 0 ;;
    esac
    return 0
}
configureDHCP6() {
    echo "configureDHCP6" >> "$WORK/calls"
    case "$2" in
        status1) return 1 ;;
        errorstat) errorStat 1; return 0 ;;
    esac
    return 0
}
EOF
    cat > "$FOG/.fogsettings" <<'EOF'
## test
FOG_os_id='1'
FOG_os_name='Ubuntu'
FOG_installed=1
NET_interface='eth0'
EOF
    cat > "$FOG/.fognetwork" <<'EOF'
## test
DHCP_enabled='yes'
DHCP_engine='dnsmasq'
DHCP_range_start='192.0.2.100'
EOF
}
# Runs the script as the daemon does: a clean environment, with the install
# directory in a variable (the daemon sets none; the script then reads
# /etc/fog/fog.conf, which a test must not depend on).
runApply() {
    OUT=$(env -i PATH=/usr/bin:/bin HOME="$WORK" fogprogramdir="$FOG" /bin/bash "$FOG/lib/common/apply-network.sh" "$@" 2>&1)
    RC=$?
}

echo "== the generators succeed =="
makeTree ok ok
runApply --bogus "two words" ';touch /tmp/x'
is "$RC" "0" "the exit status is 0"
grep -q '^Applied' <<<"$OUT" && ok "it prints that the configuration was applied" || bad "it does not print an Applied line: $OUT"
is "$(cat "$WORK/sourced-argc")" "0" "the sourced functions see no argument, though the script was given three"
is "$(sed -n 1p "$WORK/calls")" "doOSSpecificIncludes" "doOSSpecificIncludes runs first"
is "$(sed -n 2p "$WORK/calls")" "resolveDHCPEngine engine=dnsmasq start=192.0.2.100 os=1" "then resolveDHCPEngine, with the engine and pool read from .fognetwork and the OS from .fogsettings"
is "$(sed -n 3p "$WORK/calls")" "configureDHCP exitFail=1 cwd=$FOG/utils tftpdirsrc=$FOG/tftpboot sbchain=yes" "then configureDHCP, with exitFail=1, from a directory beside lib/, reading the live TFTP root for the Secure Boot chain"
is "$(sed -n 4p "$WORK/calls")" "configureDHCP6" "then configureDHCP6"
[[ -f $FOG/log/fognetwork-apply.log ]] && ok "the log file is in \$fogprogramdir/log" || bad "no log file in \$fogprogramdir/log"
[[ -x $APPLY ]] && ok "the script is executable" || bad "the script is not executable"

echo "== a failure errorStat reports is a failure, though the function returns 0 =="
makeTree errorstat ok
runApply
[[ $RC -ne 0 ]] && ok "configureDHCP: errorStat 1 then return 0 gives a non-zero exit" || bad "configureDHCP: errorStat reported a failure and the exit status is 0"
grep -q '^Failed!' <<<"$OUT" && ok "the installer's own failure line is in the output" || bad "no 'Failed!' line in the output"
grep -q '^Failed: the DHCP configuration was not applied' <<<"$OUT" && ok "and the script says it failed" || bad "no Failed line from the script"
grep -q '^configureDHCP6' "$WORK/calls" && ok "configureDHCP6 still runs after a configureDHCP failure" || bad "configureDHCP6 did not run"
makeTree ok errorstat
runApply
[[ $RC -ne 0 ]] && ok "configureDHCP6: errorStat 1 then return 0 gives a non-zero exit" || bad "configureDHCP6: errorStat reported a failure and the exit status is 0"

echo "== a non-zero return is a failure =="
makeTree status1 ok
runApply
[[ $RC -ne 0 ]] && ok "configureDHCP returns 1: non-zero exit" || bad "configureDHCP returned 1 and the exit status is 0"
makeTree ok status1
runApply
[[ $RC -ne 0 ]] && ok "configureDHCP6 returns 1: non-zero exit" || bad "configureDHCP6 returned 1 and the exit status is 0"

echo "== a missing piece is one clear failure =="
makeTree ok ok
rm -f "$FOG/.fogsettings"
runApply
[[ $RC -ne 0 ]] && grep -q 'fogsettings is missing' <<<"$OUT" && ok "no .fogsettings: it fails and says so" || bad "no .fogsettings: rc=$RC out=$OUT"
[[ ! -s $WORK/calls ]] && ok "and runs no generator" || bad "a generator ran without .fogsettings"
makeTree ok ok
rmdir "$FOG/utils"
runApply
[[ $RC -ne 0 ]] && grep -q 'utils is missing' <<<"$OUT" && ok "no utils directory: it fails and says so" || bad "no utils directory: rc=$RC out=$OUT"
makeTree ok ok
sed -i '/FOG_os_id/d' "$FOG/.fogsettings"
runApply
[[ $RC -ne 0 ]] && grep -q 'FOG_os_id is not set' <<<"$OUT" && ok "no FOG_os_id: it fails and says so" || bad "no FOG_os_id: rc=$RC out=$OUT"
makeTree ok ok inclfail
runApply
[[ $RC -ne 0 ]] && grep -q '^Failed: doOSSpecificIncludes failed' <<<"$OUT" && ok "doOSSpecificIncludes returns 1: it fails and says so" || bad "doOSSpecificIncludes returned 1: rc=$RC out=$OUT"
! grep -q '^resolveDHCPEngine\|^configureDHCP' "$WORK/calls" && ok "and runs no generator" || bad "a generator ran after doOSSpecificIncludes failed"
makeTree ok ok notftp
runApply
[[ $RC -ne 0 ]] && grep -q "^Failed: the TFTP directory '' is not a directory" <<<"$OUT" && ok "no tftpdirdst: it fails and says so" || bad "no tftpdirdst: rc=$RC out=$OUT"
! grep -q '^configureDHCP' "$WORK/calls" && ok "and runs no generator, so no config is written without the Secure Boot check" || bad "a generator ran with no tftpdirdst"
makeTree ok ok tftpmissing
runApply
[[ $RC -ne 0 ]] && grep -q "^Failed: the TFTP directory '$FOG/no-such-tftpboot' is not a directory" <<<"$OUT" && ok "a tftpdirdst that is not a directory: it fails and says so" || bad "tftpdirdst missing: rc=$RC out=$OUT"
makeTree ok ok
rm -rf "$FOG/tftpboot/secureboot"
runApply
is "$(sed -n 3p "$WORK/calls")" "configureDHCP exitFail=1 cwd=$FOG/utils tftpdirsrc=$FOG/tftpboot sbchain=no" "a live TFTP root with no secureboot/ is read as not staged (the file is the signal, not the path)"
makeTree ok ok
rm -rf "$FOG/log"; mkdir -p "$FOG/log/fognetwork-apply.log"
runApply
[[ $RC -ne 0 ]] && grep -q '^Failed: cannot write ' <<<"$OUT" && ! grep -q 'Is a directory' <<<"$OUT" && ok "a log that cannot be opened: one clear failure, with no raw shell error line" || bad "unwritable log: rc=$RC out=$OUT"

echo "== the source of the script =="
# Comments out, so a defect that moves a line into a comment shows.
code=$(sed 's/^[[:space:]]*#.*$//' "$APPLY")
lineof() { grep -n -- "$1" <<<"$code" | head -1 | cut -d: -f1; }
setline=$(lineof '^set --$')
srcline=$(lineof 'functions.sh')
exitline=$(lineof '^exitFail=1')
c4line=$(lineof '^configureDHCP ||')
c6line=$(lineof '^configureDHCP6 ||')
[[ -n $setline && -n $srcline && $setline -lt $srcline ]] && ok "'set --' comes before functions.sh is sourced" || bad "'set --' is not before the source of functions.sh"
[[ -n $exitline && -n $c4line && $exitline -lt $c4line ]] && ok "exitFail=1 is set before configureDHCP" || bad "exitFail=1 is not set before configureDHCP"
[[ -n $c4line && -n $c6line && $c4line -lt $c6line ]] && ok "configureDHCP is called, and configureDHCP6 after it" || bad "configureDHCP and configureDHCP6 are not both called in order"
[[ -z $(grep -E '\$[1-9]|\$\{[1-9]|shift' <<<"$code") ]] && ok "the script reads no positional parameter" || bad "the script reads a positional parameter"

# Root runs this script, so the copy under $fogprogramdir must be root's.
# installUtilities copies lib/ with cp -a, which keeps the checkout's owner;
# it must hand both trees to root and drop group/world write afterward.
iu=$(awk '/^installUtilities\(\) \{/,/^\}/' "$FUNCS")
# "trees" holds each folder it copied, without the code folder of the root
# services (#3929). tests/root-service-code.test.sh runs the function.
cpLine=$(grep -n 'trees+=("\$fogprogramdir/lib/' <<<"$iu" | cut -d: -f1)
chownLine=$(grep -n 'chown -R root:root "\${trees\[@\]}"' <<<"$iu" | cut -d: -f1)
gowLine=$(grep -n 'chmod -R go-w "\${trees\[@\]}"' <<<"$iu" | cut -d: -f1)
[[ -n $cpLine && -n $chownLine && $chownLine -gt $cpLine ]] && ok "installUtilities gives the copied lib/ and utils/ to root" || bad "installUtilities leaves the copied trees with the checkout's owner"
[[ -n $cpLine && -n $gowLine && $gowLine -gt $cpLine ]] && ok "installUtilities drops group and world write on them" || bad "installUtilities leaves them group- or world-writable"

echo
echo "apply-network: $PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
