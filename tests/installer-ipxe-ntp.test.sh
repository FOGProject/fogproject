#!/bin/bash
#
# Guards --ipxe-ntp, the fallback NTP server for default.ipxe (#3179).
#
#   tests/installer-ipxe-ntp.test.sh
#
# default.ipxe runs "isset ${ntp} && ntp ${ntp} ||" so iPXE sets its clock from
# DHCP option 42. A ProxyDHCP site cannot send option 42, so --ipxe-ntp adds
# "|| ntp <server> ||" to that line. The value is written into an iPXE script,
# so what this suite pins is the injection guard:
#
#   * the parser refuses anything that is not an IPv4 address or a host name,
#   * configureDefaultiPXEfile refuses it again when a stale or hand-edited
#     .fogsettings value fails the same check, and writes no fallback,
#   * with no value, default.ipxe is byte-identical to the file without the
#     option.
#
# It also drives the installer's question for that value: when it is asked, what
# it accepts, when it offers DHCP option 42, and that it ends at EOF.
#
# The parser arm and the apply lines are read out of bin/installfog.sh, and the
# question out of lib/common/newinput.sh, so the test cannot drift from them. No
# network, no root, no install.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"
INSTALLER="$REPO/bin/installfog.sh"

[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }
[[ -f $INSTALLER ]] || { echo "ERROR: $INSTALLER not found" >&2; exit 1; }

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT

PASS=0
FAIL=0
ok()    { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad()   { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()    { [[ "$1" == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }
has()   { [[ $1 == *"$2"* ]] && ok "$3" || bad "$3 (not found: '$2')"; }
hasnt() { [[ $1 != *"$2"* ]] && ok "$3" || bad "$3 (unexpectedly present: '$2')"; }

error_log="$WORK/error.log"
: > "$error_log"
# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1

# errorStat exits the whole script on a non-zero status, which in a test run
# would look like a pass rather than a failure.
dots() { :; }
errorStat() { :; }
ip() { :; }

tftpdirdst="$WORK/tftp"
mkdir -p "$tftpdirdst"
WEB_root="/fog/"
BOOT_url_proto="http"
sBOOT_url_proto="http"
netboothost=""
NET_hostname=""
PKI_san_ip_addresses=""
NET_fog_server_ip="10.0.0.1"
DHCP6_range_start=""; DHCP6_range_end=""

# Write default.ipxe with $BOOT_ipxe_ntp_server as set by the caller; print the file.
render() {
    configureDefaultiPXEfile >/dev/null 2>"$WORK/stderr"
    cat "$tftpdirdst/default.ipxe" 2>/dev/null
}
ntpline() { printf '%s\n' "$1" | awk '/^isset \$\{ntp\}/'; }

echo "== default.ipxe: no value, no change =="

unset BOOT_ipxe_ntp_server
base="$(render)"
BOOT_ipxe_ntp_server=""
empty="$(render)"
is "$empty" "$base" "an empty value gives the same file as no value at all"
is "$(ntpline "$empty")" 'isset ${ntp} && ntp ${ntp} ||' "an empty value keeps the line exactly as it was"
is "$(sed -n '/^:bootme$/{n;p}' <<<"$empty")" 'isset ${ntp} && ntp ${ntp} ||' "the ntp line still follows :bootme"

echo "== default.ipxe: a valid value adds the fallback =="

BOOT_ipxe_ntp_server="192.168.1.1"
out="$(render)"
is "$(ntpline "$out")" 'isset ${ntp} && ntp ${ntp} || ntp 192.168.1.1 ||' "an IPv4 address is the fallback"
is "$(diff <(printf '%s\n' "$base") <(printf '%s\n' "$out") | grep -c '^[<>]')" "2" "only the ntp line differs from the file without a value"
BOOT_ipxe_ntp_server="pool.ntp.org"
out="$(render)"
is "$(ntpline "$out")" 'isset ${ntp} && ntp ${ntp} || ntp pool.ntp.org ||' "a host name is the fallback"
BOOT_ipxe_ntp_server="ntp"
is "$(ntpline "$(render)")" 'isset ${ntp} && ntp ${ntp} || ntp ntp ||' "a single-label host name is the fallback"

echo "== the validator =="

long63="$(printf 'a%.0s' $(seq 1 63))"
name253="$long63.$long63.$long63.$(printf 'a%.0s' $(seq 1 61))"
name254="$name253"a
[[ ${#name253} -eq 253 && ${#name254} -eq 254 ]] || { echo "ERROR: test names are the wrong length" >&2; exit 1; }
nl=$'\n'
for v in 192.168.1.1 10.0.0.1 pool.ntp.org ntp.example.com a-b.example ntp1 "$name253"; do
    _validIpxeNtpServer "$v" && ok "accepted: ${v:0:40}" || bad "should be accepted: ${v:0:40}"
done
for v in "" "a b" '$(id)' '${x}' 'x;y' '-bad.example' 'bad-.example' 'a..b' 'a.b.' "it's" 'a"b' 'a{b}' '999.1.1.1' '010.0.0.1' '10.0.0.01' '1.2.3' '1.2.3.4.5' "a${nl}b" "$name254"; do
    _validIpxeNtpServer "$v" && bad "should be refused: ${v:0:40}" || ok "refused: $(printf '%q' "${v:0:40}")"
done

_validIpxeNtpServer "Pool.NTP.org" && bad "should be refused: uppercase host name" || ok "refused: an uppercase host name"

echo "== non-ASCII values =="

# [a-zA-Z] ranges match letters like a-umlaut under a UTF-8 locale, so the
# caller's locale is set here. The checks must refuse these whatever it is.
LOC=C
if locale -a 2>/dev/null | grep -qix 'en_US.utf-\?8'; then LOC=en_US.UTF-8
elif locale -a 2>/dev/null | grep -qix 'C.utf-\?8'; then LOC=C.UTF-8; fi
echo "  locale for the non-ASCII cases: $LOC"
for v in 'äbc' 'ß' 'é.org' 'ｐool'; do
    ( export LC_ALL="$LOC"; _validIpxeNtpServer "$v" ) && bad "_validIpxeNtpServer should refuse: $v" || ok "_validIpxeNtpServer refuses: $v"
    r="$( export LC_ALL="$LOC"; validhostname "$v" )"
    is "$r" "1" "validhostname refuses: $v"
done

echo "== default.ipxe: a bad .fogsettings value writes no fallback =="

for v in 'a b' '$(id)' '${x}' 'x;y' '-bad.example' "$name254"; do
    BOOT_ipxe_ntp_server="$v"
    out="$(render)"
    is "$(ntpline "$out")" 'isset ${ntp} && ntp ${ntp} ||' "a stale value '${v:0:30}' writes the no-fallback line"
    is "$out" "$base" "a stale value '${v:0:30}' leaves the whole file unchanged"
    has "$(cat "$WORK/stderr")" "BOOT_ipxe_ntp_server is not an IPv4 address or a host name" "a stale value '${v:0:30}' warns"
done
BOOT_ipxe_ntp_server="x;touch $WORK/injected"
render >/dev/null
[[ -e $WORK/injected ]] && bad "the value was evaluated" || ok "the value is never evaluated"

echo "== the parser =="

longopts="$(grep -E '^longopts=' "$INSTALLER" | head -1)"
[[ -n $longopts ]] || { echo "ERROR: could not read the installer's long options" >&2; exit 1; }
eval "$longopts"
parsed=$(getopt -o "" -l "$longopts" -n test -- --ipxe-ntp pool.ntp.org 2>&1)
is "$parsed" " --ipxe-ntp 'pool.ntp.org' --" "getopt accepts --ipxe-ntp with a value"
arm=$(sed -n '/^        --ipxe-ntp)$/,/^            ;;$/p' "$INSTALLER")
[[ -n $arm ]] || { echo "ERROR: could not extract the --ipxe-ntp arm" >&2; exit 1; }
# Run the real arm in a subshell. usage is stubbed. Prints "s=<variable>|rc=<exit>".
parse() {
    (
        usage() { :; }
        sBOOT_ipxe_ntp_server=""
        set -- --ipxe-ntp "$1" x
        eval "case \$1 in
$arm
esac"
        echo "s=${sBOOT_ipxe_ntp_server}"
    ) 2>&1
    echo "rc=$?"
}
is "$(parse 192.168.1.1 | tr '\n' '|')" "s=192.168.1.1|rc=0|" "an IPv4 address is collected"
is "$(parse pool.ntp.org | tr '\n' '|')" "s=pool.ntp.org|rc=0|" "a host name is collected"
is "$(parse "" | tr '\n' '|')" "s=no|rc=0|" "an empty value is collected as the clear marker"
is "$(parse no | tr '\n' '|')" "s=no|rc=0|" "the value no is collected as the clear marker"
has "$(parse Pool.NTP.org | tr '\n' '|')" "rc=3" "an uppercase host name is refused by the parser"
for v in 'a b' '$(id)' '${x}' 'x;y' '-bad.example' "$name254"; do
    r="$(parse "$v" | tr '\n' '|')"
    has "$r" "requires an IPv4 address or a host name" "'${v:0:30}' is refused with a message"
    has "$r" "rc=3" "'${v:0:30}' exits 3"
done
usagetext="$(sed -n '/^usage()/,/^}/p' "$INSTALLER")"
has "$usagetext" "--ipxe-ntp" "usage names --ipxe-ntp"

echo "== persistence =="

# The line that turns the flag into the persisted key, read from the installer.
apply=$(grep -E '^(\[\[ -n \$\{sBOOT_ipxe_ntp_server\}|\[\[ \$\{sBOOT_ipxe_ntp_server\} == no)' "$INSTALLER")
is "$(printf '%s\n' "$apply" | wc -l)" "2" "the installer has the two apply lines"
sBOOT_ipxe_ntp_server="pool.ntp.org"; BOOT_ipxe_ntp_server="10.9.9.9"
eval "$apply"
is "$BOOT_ipxe_ntp_server" "pool.ntp.org" "the flag given on a run replaces the saved value"
sBOOT_ipxe_ntp_server=""; BOOT_ipxe_ntp_server="10.9.9.9"
eval "$apply"
is "$BOOT_ipxe_ntp_server" "10.9.9.9" "no flag keeps the saved value"
sBOOT_ipxe_ntp_server="no"; BOOT_ipxe_ntp_server="10.9.9.9"
eval "$apply"
is "$BOOT_ipxe_ntp_server" "" "an explicit empty value clears the saved value"

# The real writer, then a fresh run that reads the file the way installfog.sh
# does. fogprogramdir is a scratch directory.
fogprogramdir="$WORK/opt/fog"
mkdir -p "$fogprogramdir"
version="1.6.0-test"
(
    sBOOT_ipxe_ntp_server="pool.ntp.org"; BOOT_ipxe_ntp_server=""
    eval "$apply"
    writeUpdateFile
) >/dev/null 2>&1
FS="$fogprogramdir/.fogsettings"
has "$(cat "$FS" 2>/dev/null)" "BOOT_ipxe_ntp_server='pool.ntp.org'" "writeUpdateFile persists the key"
out=$(
    unset BOOT_ipxe_ntp_server
    # shellcheck source=/dev/null
    . "$FS" >/dev/null 2>&1
    sBOOT_ipxe_ntp_server=""
    eval "$apply"
    echo "$BOOT_ipxe_ntp_server"
)
is "$out" "pool.ntp.org" "a plain re-run keeps the saved value"
(
    unset BOOT_ipxe_ntp_server
    # shellcheck source=/dev/null
    . "$FS" >/dev/null 2>&1
    sBOOT_ipxe_ntp_server="no"
    eval "$apply"
    writeUpdateFile
) >/dev/null 2>&1
has "$(cat "$FS" 2>/dev/null)" "BOOT_ipxe_ntp_server=''" "clearing on a later run writes the empty value"

echo "== the installer question =="

NEWINPUT="$REPO/lib/common/newinput.sh"
BLOCK="$WORK/question.sh"
sed -n '/^# ipxe-ntp-question: begin$/,/^# ipxe-ntp-question: end$/p' "$NEWINPUT" > "$BLOCK"
[[ -s $BLOCK ]] && ok "newinput.sh has the question block" || bad "newinput.sh has no question block"
q1="Configure a fallback NTP server for iPXE? [y/N]"
q2="Also send it to DHCP clients as option 42? [y/N]"

# Run the real block in a child shell under a time limit, so a loop that spins
# fails here instead of hanging the suite. stdin is the caller's. The caller
# passes the starting variables as assignments. Prints the block's output, then
# one "state|<key>|<DHCP_ntp_servers>" line; <key> is "unset" or "=value".
ask() {
    env -u BOOT_ipxe_ntp_server autoaccept="" DHCP_enabled="" DHCP_proxy="" DHCP_ntp_servers="" "$@" \
        timeout 5 bash -c '
            cd "$3" || exit 1
            error_log=$3/error.log
            . "$1" >/dev/null 2>&1
            . "$2"
            k=unset
            [[ -n ${BOOT_ipxe_ntp_server+x} ]] && k="=$BOOT_ipxe_ntp_server"
            printf "\nstate|%s|%s\n" "$k" "$DHCP_ntp_servers"
        ' _ "$FUNCS" "$BLOCK" "$WORK" 2>&1
    echo "rc=$?"
}
state() { printf '%s\n' "$1" | awk '/^state\|/'; }

out="$(printf 'y\n192.168.1.1\n' | ask)"
is "$(state "$out")" "state|=192.168.1.1|" "DHCP off: an address sets the key only"
has "$out" "$q1" "an unset key is asked about"
hasnt "$out" "$q2" "DHCP off: option 42 is not offered"

out="$(printf 'y\npool.ntp.org\ny\n' | ask DHCP_enabled=yes)"
is "$(state "$out")" "state|=pool.ntp.org|" "a host name sets the key only"
hasnt "$out" "$q2" "a host name is not offered as option 42"

out="$(printf 'y\n192.168.1.1\ny\n' | ask DHCP_enabled=yes)"
is "$(state "$out")" "state|=192.168.1.1|192.168.1.1" "option 42 yes sets both"
has "$out" "$q2" "FOG DHCP and an address: option 42 is offered"
for a in n ""; do
    out="$(printf 'y\n192.168.1.1\n%s\n' "$a" | ask DHCP_enabled=yes)"
    is "$(state "$out")" "state|=192.168.1.1|" "option 42 answer '$a' sets the key only"
    has "$out" "$q2" "option 42 was offered before answer '$a'"
done

out="$(printf 'y\n192.168.1.1\ny\n' | ask DHCP_enabled=yes DHCP_proxy=yes)"
is "$(state "$out")" "state|=192.168.1.1|" "proxyDHCP: the key only"
hasnt "$out" "$q2" "proxyDHCP: option 42 is not offered"
out="$(printf 'y\n192.168.1.1\ny\n' | ask DHCP_enabled=yes DHCP_ntp_servers=10.0.0.3)"
is "$(state "$out")" "state|=192.168.1.1|10.0.0.3" "a set NTP list is not changed"
hasnt "$out" "$q2" "a set NTP list: option 42 is not offered"

for a in n ""; do
    out="$(printf '%s\n' "$a" | ask DHCP_enabled=yes)"
    is "$(state "$out")" "state|=|" "answer '$a' saves an empty value"
    has "$out" "$q1" "the question was asked before answer '$a'"
done
out="$(printf 'maybe\nn\n' | ask)"
is "$(state "$out")" "state|=|" "another answer is asked again"
has "$out" "Invalid input, please try again." "another answer is called invalid"

for v in 10.9.9.9 ""; do
    out="$(printf 'y\n192.168.1.1\n' | ask BOOT_ipxe_ntp_server="$v")"
    is "$(state "$out")" "state|=$v|" "a set key '$v' is kept"
    hasnt "$out" "$q1" "a set key '$v' asks nothing"
done
out="$(printf 'y\n192.168.1.1\n' | ask autoaccept=yes)"
is "$(state "$out")" "state|unset|" "autoaccept leaves the key unset"
hasnt "$out" "$q1" "autoaccept asks nothing"

# Relative file names: the answer is lowercased, and the block runs in $WORK.
out="$(printf '%s\n' y '999.1.1.1' 'x;touch injected1' '$(touch injected2)' 'POOL.ntp.org' | ask)"
is "$(state "$out")" "state|=pool.ntp.org|" "a good answer after three bad ones is lowercased and kept"
is "$(printf '%s\n' "$out" | grep -o 'is not an IPv4 address or a host name' | wc -l)" "3" "three bad answers are refused"
[[ -e $WORK/injected1 || -e $WORK/injected2 ]] && bad "an answer was evaluated" || ok "no answer is evaluated"

for a in n no NO; do
    out="$(printf 'y\n%s\n' "$a" | ask DHCP_enabled=yes)"
    is "$(state "$out")" "state|=|" "'$a' at the address prompt means no server"
done

out="$(ask </dev/null)"
is "$(state "$out")" "state|=|" "EOF at the first question saves an empty value"
has "$out" "rc=0" "EOF at the first question ends"
has "$out" "$q1" "the question was asked before EOF"
out="$(printf 'y\n' | ask)"
is "$(state "$out")" "state|=|" "EOF at the address saves an empty value"
has "$out" "rc=0" "EOF at the address ends"

# The empty answer survives writeUpdateFile, so the next run does not ask.
fogprogramdir="$WORK/opt2/fog"
mkdir -p "$fogprogramdir"
FS="$fogprogramdir/.fogsettings"
out=$(
    unset BOOT_ipxe_ntp_server
    autoaccept=""; DHCP_enabled=""; DHCP_proxy=""; DHCP_ntp_servers=""
    # shellcheck source=/dev/null
    . "$BLOCK" <<<"n"
    writeUpdateFile >/dev/null 2>&1
)
has "$out" "$q1" "the first run asks"
out=$(
    unset BOOT_ipxe_ntp_server
    # shellcheck source=/dev/null
    . "$FS" >/dev/null 2>&1
    autoaccept=""; DHCP_enabled=""; DHCP_proxy=""; DHCP_ntp_servers=""
    echo "key=${BOOT_ipxe_ntp_server+set}:${BOOT_ipxe_ntp_server}"
    # shellcheck source=/dev/null
    . "$BLOCK" <<<"y"
)
is "$out" "key=set:" "after a re-source the key is set and empty, and nothing is asked"

# A -y run answers nothing, so it must not use up the question. The first pass
# writes a new file, the second updates that file in place.
fogprogramdir="$WORK/opt3/fog"
mkdir -p "$fogprogramdir"
FS="$fogprogramdir/.fogsettings"
for pass in "a new file" "an update in place"; do
    (
        unset BOOT_ipxe_ntp_server
        # shellcheck source=/dev/null
        [[ -f $FS ]] && . "$FS"
        autoaccept="yes"
        # shellcheck source=/dev/null
        . "$BLOCK"
        writeUpdateFile
    ) >/dev/null 2>&1
    has "$(cat "$FS" 2>/dev/null)" "BOOT_dhcp_delay_seconds=" "-y, $pass: the settings file is written"
    hasnt "$(cat "$FS" 2>/dev/null)" "BOOT_ipxe_ntp_server=" "-y, $pass: no answer is saved"
done
out=$(
    unset BOOT_ipxe_ntp_server
    # shellcheck source=/dev/null
    . "$FS" >/dev/null 2>&1
    autoaccept=""; DHCP_enabled=""; DHCP_proxy=""; DHCP_ntp_servers=""
    # shellcheck source=/dev/null
    . "$BLOCK" <<<"n"
    writeUpdateFile >/dev/null 2>&1
)
has "$out" "$q1" "an interactive run after -y runs still asks"
is "$(grep -c "^BOOT_ipxe_ntp_server=''" "$FS")" "1" "its answer is added to the existing file once"

echo
echo "installer-ipxe-ntp: $PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]] && echo PASS || { echo FAIL; exit 1; }
