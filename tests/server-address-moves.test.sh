#!/bin/bash
#
# Guards forum 18327: a server whose address or NIC changed since the last
# install follows it, on the box and in Storage Management.
#
#   tests/server-address-moves.test.sh
#
# An upgrade does not run input.sh, so the address and NIC came from
# .fogsettings and nothing checked them against the box. checkServerAddress()
# is that check. This runs the real function bodies out of functions.sh
# against a stubbed `ip` that serves a fixture address table, and asserts on
# the variables the rest of the installer reads.
#
# Section 2 runs updateStorageNodeAddress() against a stubbed
# _runMaintenanceScript (GH-2529: the move is a command-line run, not an HTTP
# post), like tests/node-registration-reports-truthfully.test.sh does for the
# other node calls. Section 3 runs moveAddressSettings() against a stubbed mysql.
#
# No root, no network beyond loopback, no FOG install.
#
# Exit status 0 = pass, 1 = fail.

cd "$(dirname "$0")/.." || exit 1
FUNCS="lib/common/functions.sh"
[[ -r $FUNCS ]] || { echo "cannot read $FUNCS -- run this from the repository"; exit 1; }

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }

# body <function-name> -- one shell function's text, comments stripped.
body() {
    awk -v fn="$1" '
        $0 ~ "^" fn "\\(\\) \\{" { inside = 1 }
        inside { print }
        inside && /^}/ { exit }
    ' "$FUNCS" | grep -vE '^[[:space:]]*#'
}

tmp=$(mktemp -d) || exit 1
trap 'kill %1 2>/dev/null; rm -rf "$tmp"' EXIT

{
    body dots
    body validip
    body _isIp4
    body mask2network
    body _dhcpSuggestRoute
    body _dhcpSuggestDns
    body askDhcpRouter
    body askDhcpDns
    body _offerDhcpRefresh
    body _dhcpFollowSubnet
    body _reportNodeStepFailure
    body _interfaceHolding
    body _globalAddresses
    body checkServerAddress
    body updateStorageNodeAddress
    body moveAddressSettings
} > "$tmp/under-test.sh"

# `ip` answers from $FIX, which holds `ip -4 -o addr show` lines. Only the
# three call shapes the functions under test use are served.
cat > "$tmp/stubs.sh" <<'STUBS'
ip() {
    local args="$*"
    case $args in
        "-4 link show dev "*)
            awk -v d="${args##* dev }" '$2 == d { found = 1 } END { exit !found }' "$FIX"
            ;;
        "-4 route show default dev "*)
            echo "default via $GW proto static metric 100"
            ;;
        *" dev "*)
            awk -v d="${args##* dev }" '$2 == d' "$FIX"
            ;;
        *)
            cat "$FIX"
            ;;
    esac
}
getAllNetworkInterfaces() { echo -n "$FIRSTIF"; }
getCidr() { echo 24; }
cidr2mask() { echo "${NEWMASK:-255.255.255.0}"; }
STUBS

# addr <ifname> <cidr> [scope] -- one fixture line in `ip -o` shape.
addr() {
    printf '2: %s    inet %s brd 0.0.0.0 scope %s %s\\       valid_lft forever preferred_lft forever\n' \
        "$1" "$2" "${3:-global}" "$1"
}

# run_check <stdin> <assignments> -- runs checkServerAddress in a subshell and
# prints the variables it can change, one per line, then the exit status.
run_check() {
    printf '%s\n' "$1" | bash -c "
        FIX='$tmp/fix'
        $2
        . '$tmp/stubs.sh'
        . '$tmp/under-test.sh'
        checkServerAddress >'$tmp/out' 2>&1
        rc=\$?
        echo \"ip=\$NET_fog_server_ip\"
        echo \"if=\$NET_interface\"
        echo \"was=\$serverIpWas\"
        echo \"ifwas=\$serverIfWas\"
        echo \"san=\$PKI_san_ip_addresses\"
        echo \"start=\$DHCP_range_start\"
        echo \"end=\$DHCP_range_end\"
        echo \"router=\$DHCP_router\"
        echo \"dns=\$DHCP_dns_server_ip\"
        echo \"rc=\$rc\"
    " 2>&1
}

# expect <label> <output> <line>... -- every line must appear in the output.
expect() {
    local label=$1 out=$2 want missing=""
    shift 2
    for want in "$@"; do
        printf '%s\n' "$out" | grep -qxF -- "$want" || missing="$missing [$want]"
    done
    if [[ -z $missing ]]; then
        ok "$label"
    else
        bad "$label -- missing$missing; got: $(printf '%s' "$out" | tr '\n' '|')"
    fi
}

echo "1. checkServerAddress"

addr eth0 10.0.0.5/24 > "$tmp/fix"
out=$(run_check "" "NET_fog_server_ip=10.0.0.5; NET_interface=eth0; PKI_san_ip_addresses=10.0.0.5")
expect "the recorded address on the recorded NIC changes nothing" "$out" \
    "ip=10.0.0.5" "if=eth0" "was=" "rc=0"

addr ens18 10.0.0.5/24 > "$tmp/fix"
out=$(run_check "" "NET_fog_server_ip=10.0.0.5; NET_interface=eth0; PKI_san_ip_addresses=10.0.0.5")
expect "a renamed NIC is followed, and the address stays" "$out" \
    "ip=10.0.0.5" "if=ens18" "was=10.0.0.5" "ifwas=eth0" "san=10.0.0.5"

# The link-local address is listed first and with global scope, which is the
# GH-1747 shape: only the 169.254 filter keeps it from becoming the primary.
{ addr eth0 169.254.7.7/16; addr eth0 10.0.0.9/24; addr eth0 10.0.0.10/24; } > "$tmp/fix"
out=$(run_check "" "autoaccept=yes; NET_fog_server_ip=10.0.0.5; NET_interface=eth0; PKI_san_ip_addresses=10.0.0.5")
expect "with -y, a gone address moves to the NIC's primary usable one" "$out" \
    "ip=10.0.0.9" "if=eth0" "was=10.0.0.5" "san=10.0.0.9 10.0.0.10"

out=$(run_check "n" "NET_fog_server_ip=10.0.0.5; NET_interface=eth0; PKI_san_ip_addresses=10.0.0.5")
expect "answering no keeps the recorded address" "$out" \
    "ip=10.0.0.5" "if=eth0" "was=" "san=10.0.0.5"

out=$(run_check "y" "NET_fog_server_ip=10.0.0.5; NET_interface=eth0; PKI_san_ip_addresses=10.0.0.5")
expect "answering yes moves to the new address" "$out" \
    "ip=10.0.0.9" "was=10.0.0.5"

addr ens18 10.0.0.9/24 > "$tmp/fix"
out=$(run_check "" "autoaccept=yes; FIRSTIF='ens18 ens19'; NET_fog_server_ip=10.0.0.5; NET_interface=eth0; PKI_san_ip_addresses=10.0.0.5")
expect "with the NIC gone too, the fresh-install pick supplies the address" "$out" \
    "ip=10.0.0.9" "if=ens18" "was=10.0.0.5" "ifwas=eth0"

{ addr eth0 10.0.0.5/24; addr eth1 10.0.1.77/24; } > "$tmp/fix"
out=$(run_check "" "sNET_fog_server_ip=10.0.1.77; NET_fog_server_ip=10.0.0.5; NET_interface=eth0; PKI_san_ip_addresses=10.0.0.5")
expect "--server-ip wins over an address that is still on the box" "$out" \
    "ip=10.0.1.77" "if=eth1" "was=10.0.0.5" "san=10.0.1.77"

# Saved DHCP settings for 10.0.0.0/24, as an upgrade reads them.
DHCP="DHCP_enabled=yes; NET_subnet_mask=255.255.255.0; DHCP_range_start=10.0.0.10; DHCP_range_end=10.0.0.254; DHCP_router=10.0.0.1; DHCP_dns_server_ip=8.8.8.8; GW=10.0.1.1"

addr eth0 10.0.0.9/24 > "$tmp/fix"
out=$(run_check "" "autoaccept=yes; $DHCP; NET_fog_server_ip=10.0.0.5; NET_interface=eth0")
expect "a move inside the subnet keeps the saved DHCP settings" "$out" \
    "ip=10.0.0.9" "start=10.0.0.10" "end=10.0.0.254" "router=10.0.0.1" "dns=8.8.8.8"

addr eth0 10.0.1.9/24 > "$tmp/fix"
out=$(run_check "" "autoaccept=yes; $DHCP; NET_fog_server_ip=10.0.0.5; NET_interface=eth0")
expect "-y alone keeps the saved DHCP settings on a new subnet" "$out" \
    "ip=10.0.1.9" "start=10.0.0.10" "end=10.0.0.254" "router=10.0.0.1" "dns=8.8.8.8"
# "will be changed", not "ARE changed": the record moves later in the run, and
# that POST can still fail.
if grep -qF "DHCP is NOT changed" "$tmp/out" && grep -qF -- "--update-dhcp-subnet" "$tmp/out" \
        && grep -qF "will be changed" "$tmp/out" && ! grep -qF "ARE changed" "$tmp/out"; then
    ok "-y alone says DHCP is not changed and names the flag that changes it"
else
    bad "-y alone kept DHCP without saying so -- got: $(tr '\n' '|' < "$tmp/out")"
fi

out=$(run_check "" "autoaccept=yes; sDHCP_update_subnet=1; $DHCP; NET_fog_server_ip=10.0.0.5; NET_interface=eth0")
expect "-y with --update-dhcp-subnet clears the pool and takes the new gateway" "$out" \
    "ip=10.0.1.9" "start=" "end=" "router=10.0.1.1" "dns=8.8.8.8"

out=$(run_check $'y\ny\n\ny\n' "sDHCP_update_subnet=1; $DHCP; NET_fog_server_ip=10.0.0.5; NET_interface=eth0")
expect "--update-dhcp-subnet without -y skips the yes/no question" "$out" \
    "ip=10.0.1.9" "start=" "router=10.0.1.1" "dns=8.8.8.8"

out=$(run_check "" "autoaccept=yes; sDHCP_update_subnet=1; $DHCP; DHCP_router='#   No router address added'; NET_fog_server_ip=10.0.0.5; NET_interface=eth0")
expect "a router the administrator declined stays declined" "$out" \
    "start=" "router=#   No router address added"

# No default route on the new NIC: under -y the router question used to loop
# on "Invalid router IP Address!" forever. timeout turns a hang into a FAIL.
# The resolv.conf the fallback reads has only an IPv6 nameserver, so the DNS
# question has nothing usable either.
echo "nameserver fe80::1" > "$tmp/resolv.conf"
out=$(timeout 10 bash -c "$(declare -f run_check); tmp='$tmp'; run_check '' \"autoaccept=yes; sDHCP_update_subnet=1; $DHCP; GW=; DHCP_dns_server_ip=; resolvconf='$tmp/resolv.conf'; resolvedconf='$tmp/none'; nmconnections='$tmp/none'; NET_fog_server_ip=10.0.0.5; NET_interface=eth0\"")
expect "under -y, nothing usable means no router and no DNS, not a hang" "$out" \
    "ip=10.0.1.9" "router=#   No router address added" "dns=#   No dns added"

# --update-dhcp-subnet on the run AFTER a move that kept DHCP: the address is
# no longer moved, so only _dhcpFollowSubnet can see the stale pool.
run_follow() {
    printf '' | bash -c "
        FIX='$tmp/fix'
        $1
        . '$tmp/stubs.sh'
        . '$tmp/under-test.sh'
        checkServerAddress >'$tmp/out' 2>&1
        _dhcpFollowSubnet >>'$tmp/out' 2>&1
        echo \"start=\$DHCP_range_start\"
        echo \"router=\$DHCP_router\"
    " 2>&1
}
out=$(run_follow "autoaccept=yes; sDHCP_update_subnet=1; $DHCP; NET_fog_server_ip=10.0.1.9; NET_interface=eth0")
expect "a later run with --update-dhcp-subnet fixes a pool left on the old subnet" "$out" \
    "start=" "router=10.0.1.1"
out=$(run_follow "autoaccept=yes; $DHCP; NET_fog_server_ip=10.0.1.9; NET_interface=eth0")
expect "a later run without the flag leaves DHCP alone" "$out" \
    "start=10.0.0.10" "router=10.0.0.1"
out=$(run_follow "autoaccept=yes; sDHCP_update_subnet=1; $DHCP; DHCP_range_start=10.0.1.10; DHCP_router=10.0.1.1; NET_fog_server_ip=10.0.1.9; NET_interface=eth0")
expect "a later run with the flag leaves a pool already on this subnet alone" "$out" \
    "start=10.0.1.10" "router=10.0.1.1"

out=$(run_check $'y\nn' "$DHCP; NET_fog_server_ip=10.0.0.5; NET_interface=eth0")
expect "answering no to the DHCP question keeps the saved settings" "$out" \
    "ip=10.0.1.9" "start=10.0.0.10" "router=10.0.0.1" "dns=8.8.8.8"

# Yes to the address, yes to DHCP, then the router and DNS questions: yes and
# a typed router, yes and the suggested DNS.
out=$(run_check $'y\ny\ny\n10.0.1.254\ny\n' "$DHCP; NET_fog_server_ip=10.0.0.5; NET_interface=eth0")
expect "answering yes asks the router and DNS questions again" "$out" \
    "ip=10.0.1.9" "start=" "router=10.0.1.254" "dns=8.8.8.8"

# Same network address, wider mask: only the mask comparison catches it.
addr eth0 10.0.0.9/16 > "$tmp/fix"
out=$(run_check "" "autoaccept=yes; sDHCP_update_subnet=1; $DHCP; NEWMASK=255.255.0.0; NET_fog_server_ip=10.0.0.5; NET_interface=eth0")
expect "a changed mask counts as a new subnet" "$out" \
    "ip=10.0.0.9" "start=" "router=10.0.1.1"

addr eth0 10.0.1.9/24 > "$tmp/fix"
out=$(run_check "" "autoaccept=yes; sDHCP_update_subnet=1; $DHCP; DHCP_enabled=no; NET_fog_server_ip=10.0.0.5; NET_interface=eth0")
expect "a server that does not run DHCP is not asked" "$out" \
    "ip=10.0.1.9" "start=10.0.0.10" "router=10.0.0.1"

# The function exits rather than returns here, so check the shell's status.
printf '' | bash -c "FIX='$tmp/fix'; sNET_fog_server_ip=10.0.9.9; . '$tmp/stubs.sh'; . '$tmp/under-test.sh'; checkServerAddress" >/dev/null 2>&1
if [[ $? -eq 9 ]]; then
    ok "--server-ip that is not on the box exits 9"
else
    bad "--server-ip that is not on the box did not exit 9"
fi

echo
echo "2. updateStorageNodeAddress"

# GH-2529: the call is `php create_update_node.php nodeIp ...` run as the web
# user (_runMaintenanceScript), not an HTTP post. This stub stands in for it:
# it records its arguments, and answers by the mode file the way the script
# does -- a reason on stdout and exit 1 for a refusal, exit 1 with nothing for
# a bare failure.
{
    cat <<'STUB'
_runMaintenanceScript() {
    if [[ $1 == check_node_exists.php ]]; then
        echo "$*" >> "$POSTS.asked"
        case $(cat "$MODE") in
            nonode) return 0 ;;
            nolookup) echo "failed: FOG stopped while starting"; return 1 ;;
            *) printf exists; return 0 ;;
        esac
    fi
    printf '%s\n' "$*" >> "$POSTS"
    case $(cat "$MODE") in
        conflict)
            echo "refused: another storage node is already registered at 10.0.0.9"
            return 1
            ;;
        forbidden)
            echo "refused: 10.0.0.9 is not an address this machine holds"
            return 1
            ;;
        error)
            return 1
            ;;
        *)
            return 0
            ;;
    esac
}
STUB
} > "$tmp/maint-stub.sh"
run_move() {
    echo "$1" > "$tmp/mode"
    : > "$tmp/posts"
    : > "$tmp/posts.asked"
    MODE="$tmp/mode" POSTS="$tmp/posts" bash -c "
        NET_fog_server_ip=10.0.0.9
        NET_interface=ens18
        webdirdest=/var/www/fog/
        error_log=/dev/null
        serverIpWas='$2'
        . '$tmp/maint-stub.sh'
        . '$tmp/under-test.sh'
        updateStorageNodeAddress
    " 2>&1
}

out=$(run_move ok "")
if [[ -z $out && ! -s $tmp/posts ]]; then
    ok "no move recorded means no request"
else
    bad "updateStorageNodeAddress posted without a move -- got: $out"
fi

out=$(run_move ok 10.0.0.5)
if [[ $out == *Done* && $out != *Failed* ]] \
        && grep -q "nodeIp" "$tmp/posts" \
        && grep -qF -- "--oldip=10.0.0.5 --ip=10.0.0.9 --interface=ens18" "$tmp/posts"; then
    ok "exit 0 reports Done, and the call names the old address, the new one and the NIC"
else
    bad "the good path did not report Done or did not name the old address -- got: $(printf '%s' "$out" | tr '\n' '|')"
fi

# #3353: no node at the old address (a first install) means nothing to move.
out=$(run_move nonode 10.0.0.5)
if [[ -z $out && ! -s $tmp/posts ]] \
        && grep -qxF -- "check_node_exists.php --ip=10.0.0.5" "$tmp/posts.asked"; then
    ok "no node at the old address means no move and no message"
else
    bad "a move ran with no node at the old address -- got: $(printf '%s' "$out" | tr '\n' '|')"
fi
out=$(run_move nolookup 10.0.0.5)
if [[ -s $tmp/posts ]]; then
    ok "a lookup that failed does not hide the move"
else
    bad "a failed lookup skipped the move -- got: $(printf '%s' "$out" | tr '\n' '|')"
fi

# The real lookup script, on stand-ins for the boot and the two classes it
# uses. A query that failed must not look like "no node there".
mkdir -p "$tmp/web/maintenance" "$tmp/web/commons"
cp "$(dirname "$FUNCS")/../../packages/web/maintenance/check_node_exists.php" "$tmp/web/maintenance/"
cat > "$tmp/web/commons/base.inc.php" <<'PHP'
<?php
namespace FOG\Db {
    class DatabaseManager
    {
        public static function getDB()
        {
            return (object) ['error' => (string) getenv('LOOKUP_ERROR')];
        }
    }
}
namespace FOG\Managers {
    class StorageNodeManager
    {
        public function exists($val, $id, $field)
        {
            return $val === '10.0.0.5' && '' === (string) getenv('LOOKUP_ERROR');
        }
    }
}
PHP
lookup() { LOOKUP_ERROR=$2 php "$tmp/web/maintenance/check_node_exists.php" --ip="$1"; }
out=$(lookup 10.0.0.5 ""); rc=$?
[[ $rc -eq 0 && $out == exists ]] && ok "the lookup finds a node" || bad "the lookup missed a node -- got: $rc $out"
out=$(lookup 10.0.0.6 ""); rc=$?
[[ $rc -eq 0 && -z $out ]] && ok "the lookup answers nothing for no node" || bad "the lookup for no node -- got: $rc $out"
out=$(lookup 10.0.0.5 "server has gone away"); rc=$?
[[ $rc -eq 1 && $out == failed:* ]] && ok "a query that failed exits 1" || bad "a query that failed looked like no node -- got: $rc $out"

out=$(run_move conflict 10.0.0.5)
if [[ $out == *Failed* && $out == *'already registered at 10.0.0.9'* ]]; then
    ok "a refusal reports Failed and shows the script's reason"
else
    bad "a refusal was not reported with its reason -- got: $(printf '%s' "$out" | tr '\n' '|')"
fi

out=$(run_move forbidden 10.0.0.5)
if [[ $out == *Failed* && $out == *'not an address this machine holds'* ]]; then
    ok "a refusal for an address the machine does not hold shows its reason"
else
    bad "the not-held refusal was not reported with its reason -- got: $(printf '%s' "$out" | tr '\n' '|')"
fi

out=$(run_move error 10.0.0.5)
if [[ $out == *Failed* && $out == *'exited 1'* ]]; then
    ok "a failure with no reason is reported as a failed run, with its exit status"
else
    bad "a failure with no reason was not reported -- got: $(printf '%s' "$out" | tr '\n' '|')"
fi

# The next run sees no move and never runs this again, so advice to
# re-run would retry nothing.
advice=""
for mode in conflict forbidden error; do
    out=$(run_move "$mode" 10.0.0.5)
    [[ $out == *'re-run this installer'* || $out != *'does not retry'* ]] && advice="$advice $mode"
done
if [[ -z $advice ]]; then
    ok "every failure names the by-hand fix, never a re-run"
else
    bad "these failures advise a re-run that cannot retry the move:$advice"
fi

echo
echo "3. moveAddressSettings"

run_settings() {
    : > "$tmp/sql"
    bash -c "
        sqlclient=mysql
        mysql() { printf '%s\n' \"\$*\" >> '$tmp/sql'; }
        errorStat() { :; }
        error_log=/dev/null
        NET_fog_server_ip='$2'
        serverIpWas='$1'
        . '$tmp/under-test.sh'
        moveAddressSettings
    " >/dev/null 2>&1
}

run_settings 10.0.0.5 10.0.0.9
# FOG_WEB_HOST too: under plain-HTTP netboot nothing else rewrites it, and
# every boot URL after boot.php is built from it.
if grep -qF "SET settingValue='10.0.0.9' WHERE settingKey IN ('FOG_TFTP_HOST','FOG_WEB_HOST') AND settingValue='10.0.0.5'" "$tmp/sql"; then
    ok "FOG_TFTP_HOST and FOG_WEB_HOST move only where they still hold the old address"
else
    bad "the address statement does not cover both rows, conditioned on the old address -- got: $(cat "$tmp/sql")"
fi

run_settings 10.0.0.5 10.0.0.5
if [[ ! -s $tmp/sql ]]; then
    ok "a NIC-only move does not touch FOG_TFTP_HOST"
else
    bad "a NIC-only move wrote FOG_TFTP_HOST"
fi

run_settings "10.0.0.5' OR '1'='1" 10.0.0.9
if [[ ! -s $tmp/sql ]]; then
    ok "an old value that is not an address never reaches the statement"
else
    bad "a non-address old value reached the statement"
fi

echo
echo "3b. a storage node re-requests a certificate that names its old address"

# A CA, and a node leaf it signed for 10.0.0.5: one that still verifies.
pki="$tmp/pki/web"
mkdir -p "$pki/ca" "$pki/leaf"
openssl req -x509 -newkey rsa:2048 -nodes -keyout "$tmp/ca.key" -out "$pki/ca/.nodeChain.pem" \
    -subj "/CN=test web CA" -days 200 >/dev/null 2>&1
openssl req -newkey rsa:2048 -nodes -keyout "$pki/leaf/node.key" -out "$tmp/node.csr" \
    -subj "/CN=node" >/dev/null 2>&1
printf 'subjectAltName=IP:10.0.0.5\n' > "$tmp/san.ext"
openssl x509 -req -in "$tmp/node.csr" -CA "$pki/ca/.nodeChain.pem" -CAkey "$tmp/ca.key" \
    -CAcreateserial -out "$pki/leaf/node.pem" -days 100 -extfile "$tmp/san.ext" >/dev/null 2>&1
{ body _installNodeWebCert; } > "$tmp/nodecert.sh"

# run_nodecert <node address> -- prints "requested" if it asked the master.
run_nodecert() {
    bash -c "
        error_log=/dev/null
        FOG_install_type=S
        NET_fog_server_ip='$1'
        PKI_web_vhost_key='$pki/leaf/node.key'
        PKI_web_vhost_cert='$pki/leaf/node.pem'
        dots() { :; }
        _pkiZoneDir() { echo '$pki'; }
        _requestNodeCert() { echo requested; return 1; }
        . '$tmp/nodecert.sh'
        _installNodeWebCert
    " 2>&1
}
if [[ $(run_nodecert 10.0.0.5) != *requested* ]]; then
    ok "a certificate that verifies and names this address is kept"
else
    bad "a certificate that already names this address was requested again"
fi
if [[ $(run_nodecert 10.0.0.9) == *requested* ]]; then
    ok "a certificate that names the old address is requested again"
else
    bad "a node that moved kept a certificate naming its old address"
fi
# openssl prints "IP  does match" for an empty address.
if [[ $(run_nodecert '') == *requested* ]]; then
    ok "an empty address is not taken as covered"
else
    bad "an empty address kept the certificate"
fi
if [[ $(run_nodecert 10.0.0.9) == *'issued earlier'* ]]; then
    ok "a refused re-request says the old master certificate is kept, not a self-signed one"
else
    bad "a refused re-request did not say which certificate is kept"
fi
# Only the address mismatch earns that message. Without a master-issued chain,
# or with no address, the node keeps the message it always had.
if [[ $(run_nodecert '') != *'issued earlier'* ]]; then
    ok "an empty address does not claim the certificate names the wrong address"
else
    bad "an empty address printed the address-mismatch message"
fi
mv "$pki/ca/.nodeChain.pem" "$tmp/chain.bak"
out=$(run_nodecert 10.0.0.9)
mv "$tmp/chain.bak" "$pki/ca/.nodeChain.pem"
if [[ $out == *requested* && $out == *self-signed* && $out != *'issued earlier'* ]]; then
    ok "a node with no master-issued certificate keeps the self-signed message"
else
    bad "a node with no master-issued certificate got the wrong message -- got: $(printf '%s' "$out" | tr '\n' '|')"
fi

echo
echo "4. installfog.sh calls them in the order they depend on"

# The calls only, in file order, comments stripped. The node record has to
# carry the new address before anything that finds the node by its address.
# The address settings move before configureTFTPandPXE, whose
# _resolveNetbootHost caches FOG_WEB_HOST for the rest of the run.
calls=$(grep -vE '^[[:space:]]*#' bin/installfog.sh \
    | grep -oE '^[[:space:]]*(normalizeIpAddress|checkServerAddress|_dhcpFollowSubnet|updateStorageNodeAddress|updateDB|moveAddressSettings|configureTFTPandPXE|registerStorageNode|updateStorageNodeCredentials|_installNodeWebCert)[[:space:]]*$' \
    | awk '{print $1}' | tr '\n' ' ')
for want in \
    "normalizeIpAddress checkServerAddress _dhcpFollowSubnet" \
    "updateStorageNodeAddress registerStorageNode updateStorageNodeCredentials _installNodeWebCert" \
    "updateStorageNodeAddress updateStorageNodeCredentials" \
    "updateDB moveAddressSettings configureTFTPandPXE"; do
    if [[ " $calls" == *" $want "* ]]; then
        ok "in order: $want"
    else
        bad "out of order or missing: $want -- calls are: $calls"
    fi
done

echo
printf '%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]]
