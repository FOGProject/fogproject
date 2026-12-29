#!/bin/bash
#
# Guards the local DNS records the installer reads (FOGProject/fogproject#2267, DNS Records).
#
#   tests/fogdnsrecords.test.sh
#
# FOGNetworkServices writes $fogprogramdir/.fogdnsrecords. loadDnsRecords()
# reads it as data, the way loadReservations() reads .fogreservations, and the
# dnsmasq generator writes one line of the root-run config for each row. This is
# the last gate before that config, so these break the server if they break:
#
#   * A bad line must be skipped, and the warning must name the line number and
#     never the content: the file is data, and a name is not trusted.
#   * No space, comma, slash, equals sign, quote, backtick, dollar sign or line
#     break may reach a name or an address that survives the loader.
#   * No file, or no valid line, must leave all three arrays empty.
#   * A repeated name, and an alias that is also a host name, are skipped.
#
# The generator's own checks (the server's names and addresses, the local
# domain) and the config it writes are in tests/dhcp-dnsmasq.test.sh.
#
# No install, no network, no root.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="${FOG_TEST_FUNCS:-$REPO/lib/common/functions.sh}"

[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }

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

fogprogramdir="$WORK/fogdir"
mkdir -p "$fogprogramdir"

rf="$WORK/records.txt"
writerec() { printf '%s\n' "$@" > "$rf"; }
load() { loadDnsRecords "$rf" > "$WORK/load.out" 2>&1; LOADOUT=$(<"$WORK/load.out"); }
counts() { echo "${#FOG_DNS_HOST[@]}${#FOG_DNS_CNAME[@]}${#FOG_DNS_FWD[@]}"; }

echo "== loadDnsRecords: a good file =="
writerec "# FOG DNS records. Written by FOGNetworkServices. Do not edit." "" \
    "host pc1.lab.test 192.0.2.50 fd00::50" "host pc2.lab.test 192.0.2.51 -" "host pc3.lab.test - fd00::53" \
    "cname files.lab.test pc1.lab.test" "forward corp.example 198.51.100.53" "forward v6.example fd00::53"
load
is "$LOADOUT" "" "a good file is read without a word"
is "$(counts)" "312" "three host rows, one cname and two forwarders"
is "${FOG_DNS_HOST[0]}" "pc1.lab.test 192.0.2.50 fd00::50" "a host row is: name ipv4 ipv6"
is "${FOG_DNS_HOST[1]}" "pc2.lab.test 192.0.2.51 -" "the address - is kept as -"
is "${FOG_DNS_HOST[2]}" "pc3.lab.test - fd00::53" "...for either address"
is "${FOG_DNS_CNAME[0]}" "files.lab.test pc1.lab.test" "a cname row is: alias target"
is "${FOG_DNS_FWD[0]}" "corp.example 198.51.100.53" "a forward row is: domain ip"
is "${FOG_DNS_FWD[1]}" "v6.example fd00::53" "an IPv6 server is accepted"
writerec "# only a comment" "   " ""
load
is "$(counts)" "000" "the next load starts from empty arrays"
is "$LOADOUT" "" "comments and blank lines are silent"
FOG_DNS_HOST=(stale); FOG_DNS_CNAME=(stale); FOG_DNS_FWD=(stale)
rm -f "$WORK/nofile"
loadDnsRecords "$WORK/nofile" > "$WORK/load.out" 2>&1
is "$(counts)" "000" "a missing file empties all three arrays"
is "$(<"$WORK/load.out")" "" "...and says nothing"
is "$(loadDnsRecords "$WORK/nofile"; echo "rc=$?")" "rc=0" "...and returns 0"
mkdir -p "$fogprogramdir"
printf '%s\n' "host d.lab.test 192.0.2.60 -" > "$fogprogramdir/.fogdnsrecords"
loadDnsRecords > "$WORK/load.out" 2>&1
is "${FOG_DNS_HOST[0]:-}" "d.lab.test 192.0.2.60 -" "with no argument the file is \$fogprogramdir/.fogdnsrecords"

echo "== loadDnsRecords: every rule =="
badline() {   # badline <description> <line>
    writerec "host good.lab.test 192.0.2.60 -" "$2"
    load
    is "$(counts)" "100" "refused: $1"
    has "$LOADOUT" "line 2 is not a valid DNS record; skipped" "...with the line number: $1"
}
badline "an unknown type"              "mx pc.lab.test 192.0.2.61 -"
badline "no type"                      "pc.lab.test 192.0.2.61 -"
badline "an upper case type"           "HOST pc.lab.test 192.0.2.61 -"
badline "an upper case name"           "host PC.lab.test 192.0.2.61 -"
badline "a name with an underscore"    "host pc_1.lab.test 192.0.2.61 -"
badline "a name with a trailing dot"   "host pc.lab.test. 192.0.2.61 -"
badline "a name with a leading dot"    "host .pc.lab.test 192.0.2.61 -"
badline "a name with a double dot"     "host pc..lab.test 192.0.2.61 -"
badline "a name with a leading hyphen" "host -pc.lab.test 192.0.2.61 -"
badline "a name with a trailing hyphen" "host pc-.lab.test 192.0.2.61 -"
badline "a name with a comma"          "host a,b.lab.test 192.0.2.61 -"
badline "a name with a slash"          "host a/b.lab.test 192.0.2.61 -"
badline "a name with an equals sign"   "host a=b.lab.test 192.0.2.61 -"
badline "a name with a star"           "host *.lab.test 192.0.2.61 -"
badline "a name with a quote"          "host a'b.lab.test 192.0.2.61 -"
badline "a name with a double quote"   'host a"b.lab.test 192.0.2.61 -'
badline "a name with a backtick"       'host a`b`.lab.test 192.0.2.61 -'
badline "a name with a dollar sign"    'host a$b.lab.test 192.0.2.61 -'
badline "a name with a command"        'host $(id).lab.test 192.0.2.61 -'
badline "a name with a backslash"      'host a\b.lab.test 192.0.2.61 -'
badline "a name with a semicolon"      'host a;b.lab.test 192.0.2.61 -'
badline "a name with a carriage return" $'host pc.lab.test\r 192.0.2.61 -'
badline "a name with a tab"            $'host pc\t.lab.test 192.0.2.61 -'
badline "a 64 character label"         "host $(printf 'a%.0s' $(seq 1 64)).lab.test 192.0.2.61 -"
badline "a name of 254 characters"     "host $(printf 'a%.0s' $(seq 1 63)).$(printf 'b%.0s' $(seq 1 63)).$(printf 'c%.0s' $(seq 1 63)).$(printf 'd%.0s' $(seq 1 62)) 192.0.2.61 -"
badline "a name that is an address"    "host 192.0.2.1 192.0.2.61 -"
badline "a name that ends in digits"   "host pc.123 192.0.2.61 -"
badline "an IPv4 address of 999"       "host pc.lab.test 192.0.2.999 -"
badline "an IPv4 address with a leading zero" "host pc.lab.test 192.0.02.61 -"
badline "an IPv4 address with 3 parts" "host pc.lab.test 192.0.2 -"
badline "two IPv4 addresses with a comma" "host pc.lab.test 192.0.2.61,192.0.2.62 -"
badline "an IPv4 address with a prefix" "host pc.lab.test 192.0.2.61/24 -"
badline "an upper case IPv6 address"   "host pc.lab.test - FD00::50"
badline "an IPv6 address that is not one" "host pc.lab.test - fd00::gg"
badline "an IPv6 address with a zone"  "host pc.lab.test - fd00::1%eth0"
badline "an IPv6 address in brackets"  "host pc.lab.test - [fd00::1]"
badline "an IPv4 address in the IPv6 field" "host pc.lab.test - 192.0.2.61"
badline "an IPv6 address in the IPv4 field" "host pc.lab.test fd00::1 -"
badline "a host with no address"       "host pc.lab.test - -"
badline "a host with one field short"  "host pc.lab.test 192.0.2.61"
badline "a host with a field too many" "host pc.lab.test 192.0.2.61 - extra"
badline "a cname with a host's third field" "cname a.lab.test good.lab.test -"
badline "a cname to itself"            "cname a.lab.test a.lab.test"
badline "a cname target with a comma"  "cname a.lab.test good.lab.test,evil.lab.test"
badline "a cname target that is an address" "cname a.lab.test 192.0.2.60"
badline "a cname with an upper case target" "cname a.lab.test GOOD.lab.test"
badline "a forward with a name for a server" "forward corp.example dns.example"
badline "a forward with two servers"   "forward corp.example 198.51.100.53,198.51.100.54"
badline "a forward with a server and a prefix" "forward corp.example 198.51.100.53/32"
badline "a forward with a third field" "forward corp.example 198.51.100.53 extra"
badline "a forward with an upper case IPv6 server" "forward corp.example FD00::53"
badline "two spaces between fields"    "host  pc.lab.test 192.0.2.61 -"
badline "a trailing space"             "host pc.lab.test 192.0.2.61 - "
badline "a leading space"              " host pc.lab.test 192.0.2.61 -"
badline "a tab between fields"         $'host\tpc.lab.test 192.0.2.61 -'
# The edges that are allowed.
writerec "host a 192.0.2.60 -" "host $(printf 'a%.0s' $(seq 1 63)).$(printf 'b%.0s' $(seq 1 63)) 192.0.2.61 -" \
    "host 1pc.lab.test 192.0.2.62 -" "host x-y.lab.test - fd00::1" "forward corp 198.51.100.53" \
    "host z.lab.test 0.0.0.1 -" "host y.lab.test - ::1"
load
is "$(counts)" "601" "a one label name, a 127 character name, a leading digit, a hyphen, a one label domain, a short IPv6 address: accepted"
is "$LOADOUT" "" "...silently"
nameok=$(printf 'a%.0s' $(seq 1 63)).$(printf 'b%.0s' $(seq 1 63)).$(printf 'c%.0s' $(seq 1 63)).$(printf 'd%.0s' $(seq 1 61))
is "${#nameok}" "253" "(the longest name is 253 characters)"
writerec "host ${nameok} 192.0.2.60 -"
load
is "$(counts)" "100" "a name of exactly 253 characters is accepted"

echo "== loadDnsRecords: repeats, and an alias of a host =="
writerec "host a.lab.test 192.0.2.60 -" "host a.lab.test 192.0.2.61 -"
load
is "$(counts)" "100" "a host name that repeats an earlier one is skipped"
has "$LOADOUT" "line 2 repeats an earlier DNS record; skipped" "...with the line number"
writerec "host a.lab.test 192.0.2.60 -" "forward a.lab.test 198.51.100.53"
load
is "$(counts)" "101" "the same name as a host and a forward are two records"
writerec "forward corp.example 198.51.100.53" "forward corp.example 198.51.100.54"
load
is "$(counts)" "001" "a second forwarder for one domain is skipped"
writerec "cname x.lab.test a.lab.test" "cname x.lab.test b.lab.test"
load
is "$(counts)" "010" "a second cname with one alias is skipped"
writerec "host a.lab.test 192.0.2.60 -" "cname a.lab.test b.lab.test"
load
is "$(counts)" "100" "an alias that is also a host name is skipped"
has "$LOADOUT" "line 2 is an alias of a host name; skipped" "...with the line number"
writerec "cname a.lab.test b.lab.test" "host a.lab.test 192.0.2.60 -"
load
is "$(counts)" "100" "...whichever comes first in the file"
has "$LOADOUT" "line 1 is an alias of a host name; skipped" "...with the line number of the alias"

echo "== loadDnsRecords: the warning never carries the content =="
writerec "host SECRETMARK.lab.test 192.0.2.61 -" 'host x.lab.test 192.0.2.62 $(touch '"$WORK"'/pwned)'
load
hasnt "$LOADOUT" "SECRETMARK" "the warning does not repeat the name"
hasnt "$LOADOUT" "touch" "...or the address"
has "$LOADOUT" "line 1 is not a valid DNS record; skipped" "line 1 is named"
has "$LOADOUT" "line 2 is not a valid DNS record; skipped" "line 2 is named"
[[ -e $WORK/pwned ]] && bad "a command in the file ran" || ok "no command in the file ran"

echo "== loadDnsRecords: a line break does not join two lines =="
# One hostile record with a line break: the file holds two lines, and the
# second one starts a directive of dnsmasq. Neither may reach an array whole.
printf 'host pc.lab.test 192.0.2.61 -\nhost-record=evil.lab.test,10.9.9.9\n' > "$rf"
load
is "$(counts)" "100" "a line break in a value leaves the first line and skips the second"
is "${FOG_DNS_HOST[0]}" "pc.lab.test 192.0.2.61 -" "...and the first line is a good record by itself"
has "$LOADOUT" "line 2 is not a valid DNS record; skipped" "...the directive is skipped"
printf 'cname a.lab.test b.lab.test\nserver=/evil.example/10.9.9.9\n' > "$rf"
load
is "$(counts)" "010" "a line break after a cname: the directive is skipped"
printf 'host pc.lab.test 192.0.2.61 -\n\nhost-record=evil.lab.test,10.9.9.9' > "$rf"
load
is "$(counts)" "100" "the same with no line break at the end of the file"
all="${FOG_DNS_HOST[*]}${FOG_DNS_CNAME[*]}${FOG_DNS_FWD[*]}"
hasnt "$all" "evil" "no byte of the hostile directive is in an array"
hasnt "$all" "10.9.9.9" "...or its address"
# A name or an address with an embedded comma or newline, in every field.
for inj in "a,b" "a=b" "a/b" "a b" "a;b"; do
    for line in "host ${inj}.lab.test 192.0.2.61 -" "host pc.lab.test ${inj} -" "host pc.lab.test - ${inj}" \
        "cname ${inj}.lab.test pc.lab.test" "cname a.lab.test ${inj}" "forward ${inj}.example 198.51.100.53" "forward corp.example ${inj}"; do
        writerec "$line"
        load
        is "$(counts)" "000" "refused: $line"
    done
done

echo "== loadDnsRecords: the most rows =="
{ for i in $(seq 1 4097); do echo "host h${i}.lab.test 10.0.$((i / 256)).$((i % 256)) -"; done; } > "$rf"
load
is "$(counts)" "409600" "at most 4096 records are read"
has "$LOADOUT" "more than 4096 DNS records; the rest are skipped" "...and the file says so"

echo "== the name rule =="
for ok in a pc1 pc-1 a.b 1.b.c aa.bb.cc; do
    _dnsRecNameValid "$ok" && ok "name accepted: $ok" || bad "name refused: $ok"
done
for no in "" . a. .a a..b -a a- A _ "a b" "a,b" 123 a.1 192.168.1.1; do
    _dnsRecNameValid "$no" && bad "name accepted: '$no'" || ok "name refused: '$no'"
done

echo
echo "fogdnsrecords: $PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
