#!/bin/bash
#
# Guards how the installer addresses and verifies its own web tier.
#
#   tests/selfcall-verification.test.sh
#
# Two calls in this installer are made BY the FOG server TO the FOG server:
# checkWebTier()'s liveness probe and updateDB()'s schema POST. (backupDB()
# fetched its dump this way too, until GH-2529 made it run mysqldump; case O
# pins that.) They used to pass -k. GH-1169 made them verify, which is right --
# the schema POST carries X-Fog-Install-Token, and -k handed that to whatever
# answered -- but it verified a chain fetched from an address rather than a name.
#
# That combination is unsatisfiable on any server whose certificate came from a
# public CA, because no public CA will issue for an IP address. Measured on a
# live Let's Encrypt install: five DNS SANs, no IP SAN, so dialling the address
# failed the hostname check even before the anchor was considered. The install
# aborted at checkWebTier and took updateDB and _publishLocalBootFiles with it.
#
# So the name comes from the certificate that is actually being SERVED, and the
# anchor is left alone when that certificate was issued outside FOG. Both are
# pinned here, along with the split that keeps GH-1169's fix intact: the
# liveness probe may retry insecurely to prove the site is up, and the
# token-carrying schema POST may never do that.
#
# Needs openssl. Runs entirely on generated fixtures -- no install, no network,
# no root.
#
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"

[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }

command -v openssl >/dev/null 2>&1 || {
    echo "SKIP: openssl is not installed"
    exit 0
}

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT

PASS=0
FAIL=0
ok()    { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad()   { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
check() { [[ $1 == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }

# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1

# --- fixtures ----------------------------------------------------------------
# Two self-signed leaves with different CNs, so "read the served one" and "read
# FOG's own one" are distinguishable answers rather than the same string twice.
mkleaf() {
    openssl req -x509 -newkey rsa:2048 -nodes -days 1 \
        -subj "/CN=$1/O=FOG Project" \
        -keyout "$WORK/$2.key" -out "$WORK/$2.pem" >/dev/null 2>&1
}
mkleaf "served.example.org" served
mkleaf "fogown.example.org" fogown

# GH-1120 replaced the $acmeLeaf key with a derived test: a canonical vhost
# cert path that resolves OUTSIDE the web PKI zone dir means the leaf is managed
# elsewhere. _externallyManagedLeaf reads $fogprogramdir through _pkiZoneDir, so
# the sandbox needs both the dir and a leaf inside it to exercise either answer.
fogprogramdir="$WORK/fogprog"
# The tree lives at /etc/fog/pki on a real install. Point it inside the
# scratch $fogprogramdir instead, or every case below would reach for the
# host's own /etc/fog -- and _migratePkiTree would try to CREATE it.
PKI_root_dir="$fogprogramdir/pki"
mkdir -p "$fogprogramdir/pki/web/leaf"
cp "$WORK/fogown.pem" "$fogprogramdir/pki/web/leaf/.webLeaf.pem"

reset_env() {
    etcconf=""; PKI_web_vhost_cert=""; sslfullchain=""
    NET_hostname=""; NET_fog_server_ip=""
    PKI_web_cert_publicly_trusted=""; WEB_url_proto="https"
    selfCacertOpts=(); trustAnchorPem=""
    # Not decoration: _resolveSelfCacert redirects to $error_log, and an unset
    # one is an ambiguous redirect that fails the whole command, so the
    # function returns empty opts and every anchoring assertion passes for the
    # wrong reason.
    error_log="$WORK/error.log"
}

echo "== _servedCertName: which certificate is asked =="

# A. The vhost wins over FOG's own copy. This is the case that matters: on an
#    externally-managed install ${PKI_web_vhost_cert} still names FOG's leaf while the web
#    server serves somebody else's.
reset_env
etcconf="$WORK/apache.conf"
printf '<VirtualHost *:443>\n    SSLCertificateFile %s\n    SSLCertificateKeyFile %s\n</VirtualHost>\n' \
    "$WORK/served.pem" "$WORK/served.key" > "$etcconf"
PKI_web_vhost_cert="$WORK/fogown.pem"
check "$(_servedCertName)" "served.example.org" "A: reads the CN of the cert the vhost names, not FOG's own"

# B. nginx spells it differently and must parse the same way.
reset_env
etcconf="$WORK/nginx.conf"
printf 'server {\n    ssl_certificate %s;\n    ssl_certificate_key %s;\n}\n' \
    "$WORK/served.pem" "$WORK/served.key" > "$etcconf"
PKI_web_vhost_cert="$WORK/fogown.pem"
check "$(_servedCertName)" "served.example.org" "B: parses nginx ssl_certificate"

# C. ssl_certificate_key must NOT be mistaken for the leaf. It is a key file, so
#    openssl x509 yields nothing and the answer would silently fall through to
#    the next candidate -- passing for the wrong reason unless pinned.
reset_env
etcconf="$WORK/keyonly.conf"
printf 'server {\n    ssl_certificate_key %s;\n}\n' "$WORK/served.key" > "$etcconf"
PKI_web_vhost_cert="$WORK/fogown.pem"
check "$(_servedCertName)" "fogown.example.org" "C: ssl_certificate_key is not read as the leaf"

# C2. The vhost names a file that EXISTS but is not a certificate. The first
#     existing candidate wins outright, so the answer falls through to
#     ${NET_hostname} rather than to FOG's own leaf -- deliberately. Reporting a CN
#     read off a certificate the browser is NOT being served is worse than
#     reporting none: every URL printed from it looks authoritative and warns
#     anyway. Pinned because the loop this replaced did the opposite silently.
reset_env
etcconf="$WORK/junkleaf.conf"
printf 'not a certificate\n' > "$WORK/junk.pem"
printf 'server {\n    ssl_certificate %s;\n}\n' "$WORK/junk.pem" > "$etcconf"
PKI_web_vhost_cert="$WORK/fogown.pem"
NET_hostname="fog.example.org"
check "$(_servedCertName)" "fog.example.org" "C2: an unparseable served leaf does not fall back to FOG's own"

# D. No vhost to consult -- fall back to FOG's own leaf.
reset_env
PKI_web_vhost_cert="$WORK/fogown.pem"
check "$(_servedCertName)" "fogown.example.org" "D: falls back to \${PKI_web_vhost_cert}"

# E. No readable certificate anywhere -- fall back to \${NET_hostname}, which is what
#    _createWebLeaf would have set that CN from anyway.
reset_env
PKI_web_vhost_cert="$WORK/does-not-exist.pem"
NET_hostname="fog.example.org"
check "$(_servedCertName)" "fog.example.org" "E: falls back to \${NET_hostname}"

# F. Nothing at all -- the address, last.
reset_env
NET_fog_server_ip="10.0.0.5"
check "$(_servedCertName)" "10.0.0.5" "F: falls back to \${NET_fog_server_ip} last"

# W. A wildcard leaf (GH-1800). Its commonName is '*.example.org', which is not
#    a host: it became the vhost ServerName (apache refused the config) and the
#    self-call URLs (the DB dump fetch failed). The answer is a name the
#    wildcard covers, built from --hostname, and never the literal pattern.
openssl req -x509 -newkey rsa:2048 -nodes -days 1 \
    -subj "/CN=*.example.org/O=FOG Project" \
    -addext "subjectAltName=DNS:*.example.org,DNS:example.org" \
    -keyout "$WORK/wild.key" -out "$WORK/wild.pem" >/dev/null 2>&1

reset_env
PKI_web_vhost_cert="$WORK/wild.pem"
NET_hostname="fog.example.org"
check "$(_servedCertName)" "fog.example.org" "W1: wildcard CN yields the --hostname it covers"

reset_env
PKI_web_vhost_cert="$WORK/wild.pem"
NET_hostname="fog"
check "$(_servedCertName)" "fog.example.org" "W2: a bare --hostname takes the wildcard's domain"

reset_env
PKI_web_vhost_cert="$WORK/wild.pem"
NET_hostname="fog.other.org"
check "$(_servedCertName)" "fog.other.org" "W3: an uncovered --hostname is still honored, not the pattern"

reset_env
PKI_web_vhost_cert="$WORK/wild.pem"
NET_fog_server_ip="10.0.0.5"
check "$(_servedCertName)" "10.0.0.5" "W4: wildcard CN and no hostname falls to the address"

echo "== _resolveSelfCacert: when FOG's root is the wrong anchor =="

printf 'not-a-real-anchor\n' > "$WORK/anchor.pem"
_resolveTrustAnchor() { trustAnchorPem="$WORK/anchor.pem"; return 0; }

# G. Plain HTTP verifies against the system store, unchanged.
reset_env; WEB_url_proto="http"
_resolveSelfCacert
check "${#selfCacertOpts[@]}" "0" "G: no --cacert on a plain HTTP install"
# G2. Except when the caller says https: the schema POST always uses https.
reset_env; WEB_url_proto="http"
_resolveSelfCacert https
check "${selfCacertOpts[0]}" "--cacert" "G2: https forces the anchor on a plain HTTP install"

# H/I. The regression this exists for. An ACME leaf chains to a PUBLIC root the
#      system store already holds, and --cacert REPLACES that store -- so naming
#      FOG's root removes the only trust that would have worked.
reset_env; PKI_web_vhost_cert="$WORK/served.pem"
_resolveSelfCacert
check "${#selfCacertOpts[@]}" "0" "H: no --cacert when the leaf is externally managed"

reset_env; PKI_web_cert_publicly_trusted="yes"
_resolveSelfCacert
check "${#selfCacertOpts[@]}" "0" "I: no --cacert when PKI_web_cert_publicly_trusted=yes"

# J. The ordinary FOG-issued install still pins to FOG's own anchor -- named
#    explicitly inside the zone dir, so this exercises the predicate's other
#    answer rather than only its "path unset" fallback.
reset_env; PKI_web_vhost_cert="$fogprogramdir/pki/web/leaf/.webLeaf.pem"
_resolveSelfCacert
check "${selfCacertOpts[0]}" "--cacert" "J: still anchors on a FOG-issued install"

echo "== the liveness/secret split (source-level) =="

# K. GH-1169's actual fix. The schema POST carries an install token that grants
#    a schema deploy on a server with no users yet; it must never fall back to
#    skipping verification, however convenient that would be.
schemaLine=$(grep -n 'X-Fog-Install-Token' "$FUNCS" | grep 'curl' | head -1)
if [[ -n $schemaLine && $schemaLine != *" -k "* && $schemaLine != *"-sk"* ]]; then
    ok "K: the token-carrying schema POST does not pass -k"
else
    bad "K: the schema POST appears to skip verification"
fi

# L. The probe's insecure retry is a diagnostic and must stay inside the TLS
#    branch -- a blanket retry would re-hide the empty-body case this check was
#    written for (forums topic 18204).
if awk '/^checkWebTier\(\) \{/,/^\}/' "$FUNCS" | grep 'advice == tls' >/dev/null \
   && awk '/advice == tls/,/^    fi/' "$FUNCS" | grep 'curl -q -sS -k' >/dev/null; then
    ok "L: checkWebTier's insecure retry is guarded to the TLS branch"
else
    bad "L: could not confirm the retry is TLS-only"
fi

# M. Every self-call addresses the name, not the address.
if ! awk '/^checkWebTier\(\) \{/,/^\}/' "$FUNCS" | grep 'probeUrl=.*\${NET_fog_server_ip}' >/dev/null; then
    ok "M: checkWebTier dials the resolved name, not \${NET_fog_server_ip}"
else
    bad "M: checkWebTier still dials \${NET_fog_server_ip}"
fi

# N. No self-addressed call may be sent to a proxy.
#
# A FOG server behind corporate egress filtering has http_proxy/https_proxy in
# root's environment, and curl honors them for every host that is not in
# no_proxy -- including the server's own name and its own LAN address. The
# request then goes to the proxy, which either cannot route back or refuses to
# CONNECT. Observed on backupDB() as
# `curl: (56) CONNECT tunnel failed, response 502`, i.e. the backup step failing
# for a reason with nothing to do with the database, and reported with a blank
# explanation because plain -s also suppresses curl's error text.
#
# Matched on the URL each call dials rather than on a list of function names, so
# a self-call added later is covered without editing this.
# Any curl invocation naming one of the addresses this server dials itself (or
# its master) by. The URL can sit a long way down the line, after a dozen -d
# flags, so this matches the whole line rather than a URL-shaped prefix.
selfcalls=$(grep -nE '\bcurl\b' "$FUNCS" \
    | grep -E '\$\{NET_fog_server_ip\}|\$\{DB_host\}|\$\{selfName\}|selfCacertOpts')
n=$(printf '%s\n' "$selfcalls" | grep -cvE '^$')
# GH-2529: the dump fetch and the maintenance/ posts are gone, so only the
# liveness probe and the schema POST are left to find.
[[ $n -ge 2 ]] && ok "N: found $n self-addressed curl calls to check" \
    || bad "N: only found $n self-addressed curl calls; the match is probably broken"
proxied=""
while IFS= read -r line; do
    [[ -z $line ]] && continue
    [[ $line == *"--noproxy"* ]] || proxied="$proxied ${line%%:*}"
done <<< "$selfcalls"
check "$proxied" "" "N: every self-addressed curl passes --noproxy"

# O. GH-2529: the dump is no longer fetched over HTTP at all. backupDB() runs
#    mysqldump itself and reports WHY it failed from its stderr, which goes to
#    a file read only on failure.
if awk '/^backupDB\(\) \{/,/^\}/' "$FUNCS" | grep -vE '^[[:space:]]*#' | grep -E 'curl|backup_db\.php' >/dev/null; then
    bad "O: backupDB still fetches a dump over HTTP"
elif awk '/^backupDB\(\) \{/,/^\}/' "$FUNCS" | grep '\$sqldump .*2>"\$dbdumperr"' >/dev/null; then
    ok "O: backupDB runs mysqldump and keeps its error text for the failure reason"
else
    bad "O: backupDB does not run mysqldump with its stderr kept"
fi

# P. A failed dump is named by its exit status before the file is judged.
if awk '/^backupDB\(\) \{/,/^\}/' "$FUNCS" | grep 'dbdumpstat -ne 0' >/dev/null; then
    ok "P: backupDB checks mysqldump's exit status"
else
    bad "P: backupDB does not check mysqldump's exit status"
fi

# Q. #2562: the self-calls dial the name (case M), but connect to the address
#    the web server listens on. nginx listens on ${NET_fog_server_ip}:443 only,
#    and Debian's /etc/hosts maps the server's FQDN to 127.0.1.1, so a probe
#    that let /etc/hosts pick the address got "connection refused".
#    The real checkWebTier runs against a curl stub that records its arguments.
(
    reset_env
    NET_fog_server_ip="10.0.0.5"
    WEB_url_proto="https"; WEB_root="/fog/"
    error_log="$WORK/q.err"
    _servedCertName() { echo "fog.example.org"; }
    _resolveSelfCacert() { selfCacertOpts=(); }
    dots() { :; }
    curl() {
        printf '%s\n' "$@" > "$WORK/q.args"
        local o="" a
        for a in "$@"; do [[ $o == -o ]] && echo "<html>ok</html>" > "$a"; o="$a"; done
        printf '200'
        return 0
    }
    checkWebTier >/dev/null 2>&1
)
check "$(head -n 1 "$WORK/q.args" 2>/dev/null)" "-q" "Q: -q is the probe's first argument, so no ~/.curlrc applies"
qargs=$(tr '\n' ' ' < "$WORK/q.args" 2>/dev/null)
[[ " $qargs " == *" --resolve fog.example.org:443:10.0.0.5 "* ]] \
    && ok "Q: checkWebTier connects fog.example.org:443 to NET_fog_server_ip" \
    || bad "Q: checkWebTier does not pin the name to NET_fog_server_ip on 443 (args: $qargs)"
[[ " $qargs " == *" --resolve fog.example.org:80:10.0.0.5 "* ]] \
    && ok "Q: ...and :80, which -L can follow to 443" \
    || bad "Q: checkWebTier does not pin the name to NET_fog_server_ip on 80 (args: $qargs)"
[[ " $qargs " == *" https://fog.example.org/fog/management/index.php?node=schema "* ]] \
    && ok "Q: the URL still names the server, so the certificate is checked by name" \
    || bad "Q: the probe URL no longer names the server (args: $qargs)"

# R. Every self-addressed curl passes the pinned address: the probe, its -k
#    retry, and the token-carrying schema POST.
rcalls=$(grep -nE '\bcurl\b' "$FUNCS" | grep -E '\$\{selfName\}|"\$probeUrl"')
rn=$(printf '%s\n' "$rcalls" | grep -cvE '^$')
[[ $rn -ge 3 ]] && ok "R: found $rn self-addressed curl calls to check" \
    || bad "R: only found $rn self-addressed curl calls; the match is probably broken"
unpinned=""
while IFS= read -r line; do
    [[ -z $line ]] && continue
    [[ $line == *'"${selfResolveOpts[@]}"'* ]] || unpinned="$unpinned ${line%%:*}"
done <<< "$rcalls"
check "$unpinned" "" "R: every self-addressed curl passes \"\${selfResolveOpts[@]}\""
for fn in checkWebTier updateDB; do
    awk "/^${fn}\\(\\) \\{/,/^\\}/" "$FUNCS" | grep '_resolveSelfAddress "\$selfName"' >/dev/null \
        && ok "R: $fn sets the pinned address for \$selfName" \
        || bad "R: $fn never calls _resolveSelfAddress \"\$selfName\""
done

# S. The helper's edges: an IPv6 address is bracketed, and a name that is
#    already the address (the _servedCertName fallback) needs no pin.
NET_fog_server_ip="2001:db8::5"; _resolveSelfAddress "fog.example.org"
check "${selfResolveOpts[*]}" "--resolve fog.example.org:80:[2001:db8::5] --resolve fog.example.org:443:[2001:db8::5]" \
    "S: an IPv6 address is bracketed"
NET_fog_server_ip="10.0.0.5"; _resolveSelfAddress "10.0.0.5"
check "${#selfResolveOpts[@]}" "0" "S: no pin when the name is the address"
NET_fog_server_ip=""; _resolveSelfAddress "fog.example.org"
check "${#selfResolveOpts[@]}" "0" "S: no pin when there is no address"

# T. The install token never follows a redirect. curl sends a -H header to
#    every host a redirect names, so -L on the schema POST handed
#    X-Fog-Install-Token to that host. The real updateDB runs against a curl
#    stub that answers 308: the call must not ask curl to follow it, and a
#    3xx must fail the deploy rather than pass as one.
mkdir -p "$WORK/t/web/commons"
: > "$WORK/t/web/commons/schema.php"
# WEB_url_proto=http is the http-only install. Its :80 vhost can answer 308,
# so the POST must go to https whatever WEB_url_proto says, anchored on FOG's
# CA. -q must be the first argument: curl reads ~/.curlrc otherwise, and a
# "location" line there turns redirects back on.
# run_t <WEB_url_proto> <novhost> <http code the stub answers>
run_t() {
    rm -f "$WORK/t.args" "$WORK/t.stat" "$WORK/t.cacert"
    (
        reset_env
        NET_fog_server_ip="10.0.0.5"
        WEB_url_proto="$1"; WEB_root="/fog/"
        webdirdest="$WORK/t/web"; servicelogs="$WORK/t/logs"
        STORAGE_image_share_path="/images"
        error_log="$WORK/t.err"
        dbupdate="yes"; installToken="test-token"; DB_external="yes"
        novhost="$2"; T_CODE="$3"
        _servedCertName() { echo "fog.example.org"; }
        _resolveSelfCacert() { echo "$1" > "$WORK/t.cacert"; selfCacertOpts=(); }
        dots() { :; }
        errorStat() { echo "$1" > "$WORK/t.stat"; }
        verifySchemaDeploy() { :; }
        printSchemaStepWarnings() { :; }
        curl() {
            printf '%s\n' "$@" > "$WORK/t.args"
            printf '%s' "$T_CODE"
            return 0
        }
        updateDB >/dev/null 2>&1
    )
}
# t_followed: every redirect-following flag the last token call passed.
t_followed() {
    local a out=""
    while IFS= read -r a; do
        [[ $a == --location || $a == --location-trusted || $a =~ ^-[A-Za-z]*L[A-Za-z]*$ ]] && out="$out $a"
    done < "$WORK/t.args"
    echo "$out"
}
run_t http "" 308
grep -x 'X-Fog-Install-Token: test-token' "$WORK/t.args" >/dev/null \
    && ok "T: the stub saw the token-carrying schema POST" \
    || bad "T: the schema POST never reached the curl stub"
check "$(t_followed)" "" "T: the token-carrying schema POST does not follow redirects"
check "$(head -n 1 "$WORK/t.args")" "-q" "T: -q is the first argument, so no ~/.curlrc applies"
grep -x 'https://fog.example.org/fog/management/index.php?node=schema' "$WORK/t.args" >/dev/null \
    && ok "T: on an http-only install the token still goes to https" \
    || bad "T: the token POST does not go to https://fog.example.org/fog/ ($(tr '\n' ' ' < "$WORK/t.args"))"
check "$(cat "$WORK/t.cacert" 2>/dev/null)" "https" "T: the token POST asks for FOG's anchor whatever WEB_url_proto says"
check "$(cat "$WORK/t.stat" 2>/dev/null)" "22" "T: a 308 answer fails the deploy"

# T2. The same http-only install, answered 200 over https: the deploy succeeds.
run_t http "" 200
grep -x 'https://fog.example.org/fog/management/index.php?node=schema' "$WORK/t.args" >/dev/null \
    && ok "T2: http-only, answered 200: the POST went to https" \
    || bad "T2: http-only, answered 200: the POST did not go to https ($(tr '\n' ' ' < "$WORK/t.args"))"
check "$(cat "$WORK/t.stat" 2>/dev/null)" "0" "T2: a 200 answer deploys"

# U. --no-vhost (-F) writes no vhost, so 443 may not answer. On an http-only
#    --no-vhost install the token POST keeps http, with the same guards: -q
#    first, no -L, and no FOG anchor forced for a URL that is not https.
run_t http "y" 200
grep -x 'http://fog.example.org/fog/management/index.php?node=schema' "$WORK/t.args" >/dev/null \
    && ok "U: http-only --no-vhost: the POST keeps http" \
    || bad "U: http-only --no-vhost: the POST does not go to http ($(tr '\n' ' ' < "$WORK/t.args"))"
check "$(head -n 1 "$WORK/t.args")" "-q" "U: -q is still the first argument"
check "$(t_followed)" "" "U: still no redirect is followed"
check "$(cat "$WORK/t.cacert" 2>/dev/null)" "http" "U: FOG's anchor is not forced for an http URL"
check "$(cat "$WORK/t.stat" 2>/dev/null)" "0" "U: a 200 answer deploys"

# W. Only http-only keeps http under --no-vhost. An https install with -F
#    still sends the token over https, anchored on FOG's CA.
run_t https "y" 200
grep -x 'https://fog.example.org/fog/management/index.php?node=schema' "$WORK/t.args" >/dev/null \
    && ok "W: https --no-vhost: the token still goes to https" \
    || bad "W: https --no-vhost: the token POST does not go to https ($(tr '\n' ' ' < "$WORK/t.args"))"
check "$(cat "$WORK/t.cacert" 2>/dev/null)" "https" "W: https --no-vhost: FOG's anchor is requested"

# V. checkWebTier forces FOG's anchor whenever the probe can end on https: the
#    URL is https, or the redirect is on and -L follows :80 to 443. On plain
#    http with no redirect it stays on the system store.
# run_v <WEB_url_proto> <WEB_https_redirect>: echoes what _resolveSelfCacert got
run_v() {
    rm -f "$WORK/v.cacert"
    (
        reset_env
        NET_fog_server_ip="10.0.0.5"
        WEB_url_proto="$1"; WEB_https_redirect="$2"; WEB_root="/fog/"
        error_log="$WORK/v.err"
        _servedCertName() { echo "fog.example.org"; }
        _resolveSelfCacert() { echo "$1" > "$WORK/v.cacert"; selfCacertOpts=(); }
        dots() { :; }
        curl() {
            local o="" a
            for a in "$@"; do [[ $o == -o ]] && echo "<html>ok</html>" > "$a"; o="$a"; done
            printf '200'
            return 0
        }
        checkWebTier >/dev/null 2>&1
    )
    cat "$WORK/v.cacert" 2>/dev/null
}
check "$(run_v http yes)" "https" "V: http-only with the redirect on: the probe anchors on FOG's CA"
check "$(run_v https no)" "https" "V: https URL: the probe anchors on FOG's CA"
check "$(run_v http no)" "http" "V: plain http, no redirect: no anchor is forced"

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]] || exit 1
exit 0
