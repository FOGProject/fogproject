#!/bin/bash
#
# Guards the installer's detection of a web certificate it does not own.
#
#   tests/external-cert-detection.test.sh
#
# acmeLeaf tells createSSLCA() to leave the web leaf alone. It has always had to
# be typed into .fogsettings by hand, and the cost of forgetting is not
# cosmetic: the leaf gets regenerated from the ORIGINAL CSR while the private
# key on disk is the ACME key, producing a cert/key mismatch that stops the web
# server. An unattended `-y` upgrade did that silently.
#
# So detection has to be right in BOTH directions, and both are pinned here.
# Missing a real external certificate breaks a working server. Falsely claiming
# one stops FOG managing a leaf it does issue, which quietly ends that server's
# renewals. That is why the presence of acme.sh or certbot is deliberately NOT
# proof -- plenty of servers run either for an unrelated domain.
#
# Needs openssl. Runs entirely on generated fixtures -- no install, no network,
# no root.
#
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"

[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }
command -v openssl >/dev/null 2>&1 || { echo "SKIP: openssl is not installed"; exit 0; }

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT
PASS=0; FAIL=0
ok()    { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad()   { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
check() { [[ $1 == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }

# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1

# --- fixture: a FOG CA, a leaf it signed, and an unrelated self-signed leaf ---
mkdir -p "$WORK/ssl" "$WORK/foreign"
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj "/CN=FOG Server CA" \
    -keyout "$WORK/ssl/ca.key" -out "$WORK/ssl/ca.pem" >/dev/null 2>&1
openssl req -newkey rsa:2048 -nodes -subj "/CN=fog.example.org" \
    -keyout "$WORK/ssl/leaf.key" -out "$WORK/ssl/leaf.csr" >/dev/null 2>&1
openssl x509 -req -in "$WORK/ssl/leaf.csr" -CA "$WORK/ssl/ca.pem" -CAkey "$WORK/ssl/ca.key" \
    -days 1 -out "$WORK/ssl/leaf.pem" >/dev/null 2>&1
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj "/CN=fog.example.org" \
    -keyout "$WORK/foreign/priv.key" -out "$WORK/foreign/fullchain.pem" >/dev/null 2>&1

reset_env() {
    etcconf=""; PKI_client_cert_dir="$WORK/ssl"; PKI_root_ca_cert="$WORK/ssl/ca.pem"; PKI_web_trust_chain=""
    PKI_web_vhost_cert="$WORK/ssl/leaf.pem"; PKI_web_vhost_key="$WORK/ssl/leaf.key"
    PKI_web_cert_publicly_trusted=""; PKI_web_ca_cert=""
    # Never the real /etc/fog/pki either: the detector looks there for the Web CA.
    PKI_root_dir="$WORK/no-pki"
    # Never the real /etc/fog/customizations/pki: signal 0 of the detector
    # reads this directory, so an unset value would have every case below
    # answer out of the host filesystem.
    PKI_custom_dir="$WORK/custom-pki"
    error_log="$WORK/error.log"
}

echo "== _detectExternalCertManagement: says yes only on real evidence =="

# A. The genuine FOG install. Detection MUST stay quiet -- a false positive here
#    stops FOG re-issuing its own leaf and silently ends its renewals.
reset_env
if _detectExternalCertManagement >/dev/null; then
    bad "A: fired on a FOG-issued leaf at FOG's own path"
else
    ok "A: stays quiet on a genuine FOG-issued leaf"
fi

# B. FOG pointed straight at an ACME client's tree.
reset_env
PKI_web_vhost_cert="/etc/letsencrypt/live/fog.example.org/fullchain.pem"
out=$(_detectExternalCertManagement) && ok "B: fires when \${PKI_web_vhost_cert} is under /etc/letsencrypt" \
    || bad "B: missed a path inside an ACME tree"
[[ $out == *"ACME client's tree"* ]] && ok "B2: names the ACME tree as the reason" \
    || bad "B2: reason did not name the ACME tree (got '$out')"

# C. The novhost=yes shape -- FOG never wrote the vhost, ${PKI_web_vhost_cert} still names
#    FOG's own unused leaf, and the web server serves somebody else's file.
reset_env
etcconf="$WORK/hand.conf"
printf '<VirtualHost *:443>\n    SSLCertificateFile %s\n    SSLCertificateKeyFile %s\n</VirtualHost>\n' \
    "$WORK/foreign/fullchain.pem" "$WORK/foreign/priv.key" > "$etcconf"
out=$(_detectExternalCertManagement) && ok "C: fires when the vhost serves a cert outside \${PKI_client_cert_dir}" \
    || bad "C: missed a vhost-served cert outside \${PKI_client_cert_dir}"
[[ $out == *"outside FOG's"* ]] && ok "C2: reason names the path and \${PKI_client_cert_dir}" \
    || bad "C2: reason did not name the path (got '$out')"

# D. A foreign leaf dropped AT FOG's own path. _createCommLeaf documents that as
#    supported, so it is a real configuration -- decided by verification, not by
#    matching "FOG" in the issuer name, since a CA can be renamed.
reset_env
cp "$WORK/foreign/fullchain.pem" "$WORK/ssl/leaf-foreign.pem"
PKI_web_vhost_cert="$WORK/ssl/leaf-foreign.pem"
out=$(_detectExternalCertManagement) && ok "D: fires on a leaf that does not chain to FOG's CA" \
    || bad "D: missed a foreign leaf sitting at FOG's own path"

# D3/D4: FOG's own leaf, issued by the Web CA intermediate, on an upgrade from
# 1.5. The detector runs before createWebIntermediateCA settles
# ${PKI_web_trust_chain}, which still holds the persisted root path -- so the
# intermediate is nowhere in the check unless the detector finds it itself.
# Reported from a live server: the leaf read as foreign and was adopted.
mkdir -p "$WORK/webca/pki/web/ca"
openssl req -newkey rsa:2048 -nodes -subj "/CN=FOG Web CA" \
    -keyout "$WORK/webca/int.key" -out "$WORK/webca/int.csr" >/dev/null 2>&1
printf 'basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\n' > "$WORK/webca/int.ext"
openssl x509 -req -in "$WORK/webca/int.csr" -CA "$WORK/ssl/ca.pem" -CAkey "$WORK/ssl/ca.key" \
    -extfile "$WORK/webca/int.ext" -days 1 -out "$WORK/webca/pki/web/ca/.fogWebCA.pem" >/dev/null 2>&1
openssl req -newkey rsa:2048 -nodes -subj "/CN=fog.example.org" \
    -keyout "$WORK/ssl/webleaf.key" -out "$WORK/webca/leaf.csr" >/dev/null 2>&1
openssl x509 -req -in "$WORK/webca/leaf.csr" -CA "$WORK/webca/pki/web/ca/.fogWebCA.pem" \
    -CAkey "$WORK/webca/int.key" -days 1 -out "$WORK/ssl/webleaf.pem" >/dev/null 2>&1

reset_env
PKI_web_vhost_cert="$WORK/ssl/webleaf.pem"; PKI_web_vhost_key="$WORK/ssl/webleaf.key"
PKI_web_trust_chain="$WORK/ssl/ca.pem"
PKI_web_ca_cert="$WORK/webca/pki/web/ca/.fogWebCA.pem"
if out=$(_detectExternalCertManagement); then
    bad "D3: fired on FOG's Web-CA-issued leaf with a stale chain setting ($out)"
else
    ok "D3: stays quiet on a Web-CA-issued leaf when \${PKI_web_trust_chain} is the root"
fi

reset_env
PKI_web_vhost_cert="$WORK/ssl/webleaf.pem"; PKI_web_vhost_key="$WORK/ssl/webleaf.key"
PKI_web_trust_chain="$WORK/ssl/ca.pem"
PKI_root_dir="$WORK/webca/pki"
if out=$(_detectExternalCertManagement); then
    bad "D4: fired when only the zone's .fogWebCA.pem names the intermediate ($out)"
else
    ok "D4: finds the Web CA in the zone when \${PKI_web_ca_cert} is unset"
fi

# N1-N3: a storage node's web leaf is issued by the MASTER's Web CA (#2592),
# which never chains to the node's own root. The master's Web CA and root sit
# in the zone's ca/.nodeChain.pem. Before #2925 every node re-install called
# that leaf "managed outside FOG" and relinked the canonical paths.
mkdir -p "$WORK/master" "$WORK/nodepki/web/ca"
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj "/CN=FOG Master CA" \
    -keyout "$WORK/master/root.key" -out "$WORK/master/root.pem" >/dev/null 2>&1
openssl req -newkey rsa:2048 -nodes -subj "/CN=FOG Web CA" \
    -keyout "$WORK/master/int.key" -out "$WORK/master/int.csr" >/dev/null 2>&1
openssl x509 -req -in "$WORK/master/int.csr" -CA "$WORK/master/root.pem" -CAkey "$WORK/master/root.key" \
    -extfile "$WORK/webca/int.ext" -days 1 -out "$WORK/master/int.pem" >/dev/null 2>&1
openssl req -newkey rsa:2048 -nodes -subj "/CN=node.example.org" \
    -keyout "$WORK/ssl/nodeleaf.key" -out "$WORK/master/leaf.csr" >/dev/null 2>&1
openssl x509 -req -in "$WORK/master/leaf.csr" -CA "$WORK/master/int.pem" -CAkey "$WORK/master/int.key" \
    -days 1 -out "$WORK/ssl/nodeleaf.pem" >/dev/null 2>&1
cat "$WORK/master/int.pem" "$WORK/master/root.pem" > "$WORK/nodepki/web/ca/.nodeChain.pem"

node_env() {
    reset_env
    PKI_web_vhost_cert="$WORK/ssl/nodeleaf.pem"; PKI_web_vhost_key="$WORK/ssl/nodeleaf.key"
    PKI_root_dir="$WORK/nodepki"
}
node_env; FOG_install_type=S
if out=$(_detectExternalCertManagement); then
    bad "N1: fired on a storage node's master-issued leaf ($out)"
else
    ok "N1: stays quiet on a storage node's master-issued leaf"
fi
# The master's chain counts on a storage node only. A normal server whose leaf
# chains only to some .nodeChain.pem is still not using its own CA.
node_env; FOG_install_type=N
out=$(_detectExternalCertManagement) && [[ $out == *"does not chain"* ]] \
    && ok "N2: a normal server does not read .nodeChain.pem" \
    || bad "N2: a normal server accepted a leaf through .nodeChain.pem (got '$out')"
# A foreign leaf on a storage node is still foreign.
node_env; FOG_install_type=S
PKI_web_vhost_cert="$WORK/ssl/leaf-foreign.pem"
out=$(_detectExternalCertManagement) && [[ $out == *"does not chain"* ]] \
    && ok "N3: fires on a foreign leaf on a storage node" \
    || bad "N3: missed a foreign leaf on a storage node (got '$out')"

# N4/D5: an EXPIRED FOG-issued leaf is still FOG's. It is the one FOG most
# needs to re-issue, so calling it foreign would stop that. The back-dated
# leaves come from `openssl ca -startdate/-enddate`, which OpenSSL 1.1 and 3.0
# accept (x509 -not_before needs 3.4, which CI's runner does not have).
# backdate <csr> <ca cert> <ca key> <out>
backdate() {
    local d
    d=$(mktemp -d "$WORK/ca.XXXXXX") || return 1
    : > "$d/index.txt"; echo 01 > "$d/serial"
    printf '[ca]\ndefault_ca=c\n[c]\ndir=%s\ndatabase=$dir/index.txt\nserial=$dir/serial\nnew_certs_dir=$dir\ndefault_md=sha256\npolicy=p\n[p]\ncommonName=supplied\n' \
        "$d" > "$d/ca.cnf"
    openssl ca -batch -notext -config "$d/ca.cnf" -cert "$2" -keyfile "$3" -in "$1" \
        -startdate 20200101000000Z -enddate 20200201000000Z -out "$4" >/dev/null 2>&1
}
if backdate "$WORK/master/leaf.csr" "$WORK/master/int.pem" "$WORK/master/int.key" "$WORK/ssl/nodeleaf-expired.pem" \
    && backdate "$WORK/ssl/leaf.csr" "$WORK/ssl/ca.pem" "$WORK/ssl/ca.key" "$WORK/ssl/leaf-expired.pem"; then
    node_env; FOG_install_type=S
    PKI_web_vhost_cert="$WORK/ssl/nodeleaf-expired.pem"
    if out=$(_detectExternalCertManagement); then
        bad "N4: fired on a storage node's EXPIRED master-issued leaf ($out)"
    else
        ok "N4: stays quiet on a storage node's expired master-issued leaf"
    fi
    reset_env; unset FOG_install_type
    PKI_web_vhost_cert="$WORK/ssl/leaf-expired.pem"
    if out=$(_detectExternalCertManagement); then
        bad "D5: fired on an EXPIRED FOG-issued leaf ($out)"
    else
        ok "D5: stays quiet on an expired FOG-issued leaf"
    fi
else
    echo "  skip  N4/D5: this openssl cannot back-date a certificate"
fi
unset FOG_install_type

# E. Already pointed elsewhere -- the caller skips detection entirely, so an
#    admin who already aimed the canonical path at their own certificate is
#    never second-guessed. GH-1120 replaced the $acmeLeaf key with this derived
#    test, so the guard is the predicate rather than a persisted value.
#
#    This one assertion is necessarily structural: it is about the ORDER
#    createSSLCA consults things in, and the only way to observe that
#    behaviorally is to run createSSLCA, which mints the vhost, writes under
#    /etc and restarts services. The predicate itself is exercised for real
#    below -- which is the part that used to be missing entirely.
if awk '/Detect-then-LINK/,/_warnExternalCertTooling/' "$FUNCS" | grep -q '! _externallyManagedLeaf'; then
    ok "E: detection is skipped when the leaf is already externally managed"
else
    bad "E: detection does not check _externallyManagedLeaf first"
fi

echo "== _externallyManagedLeaf: the symlink test that replaced \$acmeLeaf =="

# The whole point of retiring $acmeLeaf was to stop asking a persisted key and
# ask the filesystem instead: a canonical vhost path resolving OUTSIDE the web
# zone dir IS the signal that somebody else manages the leaf. Getting it wrong
# is expensive in both directions -- a false negative regenerates the leaf from
# the original CSR against an ACME key and the web server will not start, a
# false positive silently ends FOG's own renewals -- and until now nothing
# executed the predicate at all.
#
# Needs a real $fogprogramdir, which is why the fixture above could not do this:
# _pkiZoneDir derives from it, and unset it resolves to /pki/web.
eml_env() {
    fogprogramdir="$WORK/eml/opt/fog"
    # The tree lives at /etc/fog/pki on a real install. Point it inside the
    # scratch $fogprogramdir instead, or every case below would reach for the
    # host's own /etc/fog -- and _migratePkiTree would try to CREATE it.
    PKI_root_dir="$fogprogramdir/pki"
    EMLZONE="$fogprogramdir/pki/web"
    EMLLEAF="$EMLZONE/leaf"
    mkdir -p "$EMLLEAF" "$WORK/eml/etc/letsencrypt/live/fog"
    : > "$EMLLEAF/.webLeaf.pem"
    : > "$EMLZONE/sibling.pem"
    : > "$WORK/eml/etc/letsencrypt/live/fog/fullchain.pem"
}
eml() { _externallyManagedLeaf && echo external || echo fog; }
eml_env

# FOG's own leaf, the ordinary install. A false positive here is what ends a
# server's renewals with nothing to show why.
PKI_web_vhost_cert="$EMLLEAF/.webLeaf.pem"
check "$(eml)" "fog" "a real file inside the web zone is FOG-managed"

# THE case this exists for: the canonical path is a symlink into an ACME tree.
ln -sf "$WORK/eml/etc/letsencrypt/live/fog/fullchain.pem" "$EMLLEAF/acme.pem"
PKI_web_vhost_cert="$EMLLEAF/acme.pem"
check "$(eml)" "external" "a symlink out of the zone is externally managed"

# A symlink that stays inside the zone is still FOG's -- the test is on where it
# LANDS, not on the fact that it is a link. FOG makes such links itself
# (_linkCanonical), so reading them as external would make FOG disown its own
# certificates.
ln -sf "$EMLZONE/sibling.pem" "$EMLLEAF/inzone.pem"
PKI_web_vhost_cert="$EMLLEAF/inzone.pem"
check "$(eml)" "fog" "a symlink landing inside the zone is still FOG-managed"

# No symlink needed: the key may simply name a path elsewhere.
PKI_web_vhost_cert="$WORK/eml/etc/letsencrypt/live/fog/fullchain.pem"
check "$(eml)" "external" "a path outside the zone needs no symlink to count"

# Unset and unresolvable both mean FOG-managed, which is the SAFE direction: a
# fresh install has no leaf yet and must go on managing its own.
PKI_web_vhost_cert=""
check "$(eml)" "fog" "unset is FOG-managed (a fresh install must still issue)"
PKI_web_vhost_cert="$EMLLEAF/never-created.pem"
check "$(eml)" "fog" "a path that does not exist yet is FOG-managed"
ln -sf "$WORK/eml/no-such-dir/gone.pem" "$EMLLEAF/dangling.pem"
PKI_web_vhost_cert="$EMLLEAF/dangling.pem"
check "$(eml)" "fog" "a dangling symlink is FOG-managed, not external"

# readlink -f on BOTH sides, so an install reached through a symlinked
# $fogprogramdir is not mistaken for somebody else's certificate. Without the
# resolution on the zone side this compares a real path against a symlinked one
# and every such server is declared externally managed.
mkdir -p "$WORK/eml/real"
mv "$WORK/eml/opt/fog" "$WORK/eml/real/fog"
ln -sf "$WORK/eml/real/fog" "$WORK/eml/opt/fog"
PKI_web_vhost_cert="$fogprogramdir/pki/web/leaf/.webLeaf.pem"
check "$(eml)" "fog" "a symlinked \$fogprogramdir is still FOG-managed"

echo "== the paths are captured, and captured from the vhost =="

# F/G. Both directive spellings, so an nginx server is read as well as apache.
reset_env
etcconf="$WORK/nginx.conf"
printf 'server {\n    ssl_certificate %s;\n    ssl_certificate_key %s;\n}\n' \
    "$WORK/foreign/fullchain.pem" "$WORK/foreign/priv.key" > "$etcconf"
check "$(_vhostCertPath)" "$WORK/foreign/fullchain.pem" "F: _vhostCertPath reads nginx ssl_certificate"
check "$(_vhostKeyPath)"  "$WORK/foreign/priv.key"      "G: _vhostKeyPath reads nginx ssl_certificate_key"

# H. The cert directive must not swallow the key directive, in either spelling.
reset_env
etcconf="$WORK/apache2.conf"
printf '    SSLCertificateKeyFile %s\n    SSLCertificateFile %s\n' \
    "$WORK/foreign/priv.key" "$WORK/foreign/fullchain.pem" > "$etcconf"
check "$(_vhostCertPath)" "$WORK/foreign/fullchain.pem" "H: KeyFile listed first is not read as the cert"

# I. Persisted, or FOG re-emits its own paths on the next run and points the web
#    server at a certificate whose key is not the one on disk. GH-1120 folded
#    webCertFile/webKeyFile into the canonical vhost pair: the path IS the
#    record now, so these are the keys that have to survive.
# Comments stripped and whitespace split, so this does not depend on one key
# per line (the array is grouped in category blocks) and does not pass for a key
# that is merely MENTIONED in the array's explanatory prose.
managedNow="$(sed -n '/local -a managedKeys=(/,/^    )/p' "$FUNCS" \
    | sed -e 's/#.*$//' -e 's/local -a managedKeys=(//' -e 's/)//' \
    | tr -s ' \n' '\n\n' | grep -vE '^$')"
for k in PKI_web_vhost_cert PKI_web_vhost_key PKI_custom_dir; do
    if printf '%s\n' "$managedNow" | grep -qxF "$k"; then
        ok "I: $k is in managedKeys"
    else
        bad "I: $k is not persisted"
    fi
done

# J. No prompt on the detect path. Under -y there is nobody to answer, and that
#    is precisely the run that used to do the damage, so the safe behavior must
#    be the default rather than an answer to a question.
if awk '/Detect-then-LINK/,/_warnExternalCertTooling/' "$FUNCS" | grep -qE '(^|[^_[:alnum:]])read($|[[:space:]])'; then
    bad "J: the detect path prompts, so an unattended run cannot benefit"
else
    ok "J: detection never prompts"
fi

echo "== a FOG fullchain is not mistaken for somebody else's certificate =="

# K. The shape that made an Alpine install unusable (#863), and which is not
#    Alpine specific at all.
#
#    nginx has no separate chain directive, so what the vhost names -- and what
#    _writeWebChainFiles produces -- is a FULLCHAIN: the leaf plus the Web CA
#    intermediate that signed it. `openssl verify` reads only the FIRST
#    certificate out of the file under test and ignores the rest, so signal 3
#    checked the leaf with no intermediate to check it against unless
#    ${PKI_web_trust_chain} happened to be set.
#
#    ${PKI_web_trust_chain} is settled LATER in createSSLCA and otherwise arrives from
#    .fogsettings -- which an install that died before writeUpdateFile never
#    wrote. Re-running such an install therefore reached this test with FOG's
#    own fullchain and no chain variable, concluded the admin managed the
#    certificate, and recorded acmeLeaf="yes" permanently. From then on FOG
#    stops re-issuing and re-keying its own web certificate, silently.
mkdir -p "$WORK/zoned"
openssl req -newkey rsa:2048 -nodes -subj "/CN=FOG Web CA" \
    -keyout "$WORK/zoned/int.key" -out "$WORK/zoned/int.csr" >/dev/null 2>&1
printf 'basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\n' \
    > "$WORK/zoned/int.ext"
openssl x509 -req -in "$WORK/zoned/int.csr" -CA "$WORK/ssl/ca.pem" -CAkey "$WORK/ssl/ca.key" \
    -days 1 -extfile "$WORK/zoned/int.ext" -out "$WORK/zoned/int.pem" >/dev/null 2>&1
openssl req -newkey rsa:2048 -nodes -subj "/CN=fog.example.org" \
    -keyout "$WORK/zoned/leaf.key" -out "$WORK/zoned/leaf.csr" >/dev/null 2>&1
openssl x509 -req -in "$WORK/zoned/leaf.csr" -CA "$WORK/zoned/int.pem" \
    -CAkey "$WORK/zoned/int.key" -days 1 -out "$WORK/zoned/leaf.pem" >/dev/null 2>&1
cat "$WORK/zoned/leaf.pem" "$WORK/zoned/int.pem" > "$WORK/zoned/fullchain.pem"

reset_env
PKI_web_vhost_cert="$WORK/zoned/fullchain.pem"
PKI_web_trust_chain=""
if _detectExternalCertManagement >/dev/null; then
    bad "K: fired on FOG's own fullchain when \${PKI_web_trust_chain} was empty"
else
    ok "K: a FOG-issued fullchain verifies using the chain it carries"
fi

# K2. And the intermediate really is load-bearing -- if the leaf alone were
#     enough, K would pass for the wrong reason and pin nothing.
reset_env
PKI_web_vhost_cert="$WORK/zoned/leaf.pem"
PKI_web_trust_chain=""
if _detectExternalCertManagement >/dev/null; then
    ok "K2: the bare leaf alone genuinely does not chain (K is a real test)"
else
    bad "K2: the bare leaf verified without its intermediate; K proves nothing"
fi


echo "== signal 0: a pair dropped into the customizations tree is adopted =="

# The blessed custom directory. A cert here is the admin's by construction --
# it is a SIBLING of the PKI tree, so _externallyManagedLeaf() reads it as
# external with no flag to record. Build one genuine self-signed pair, plus a
# second unrelated key to prove the pair test is real.
mkdir -p "$WORK/custom-pki"
openssl req -x509 -newkey rsa:2048 -nodes -subj "/CN=fog.example.org" \
    -keyout "$WORK/custom-pki/web-leaf.key" -out "$WORK/custom-pki/web-leaf.pem" \
    -days 1 >/dev/null 2>&1
openssl genrsa -out "$WORK/custom-pki/unrelated.key" 2048 >/dev/null 2>&1

# L. Both files present and a genuine pair -- the whole point of the feature.
reset_env
if _detectExternalCertManagement >/dev/null; then
    ok "L: a matching pair in PKI_custom_dir is detected"
else
    bad "L: a matching pair in PKI_custom_dir was not detected"
fi

# L2. And the caller can get the paths back. The detector runs in a command
#     substitution, so it cannot hand them over -- _customPkiPair() is what the
#     adoption site asks instead, and if it ever stops agreeing with the
#     detector the vhost gets pointed at the wrong file.
reset_env
if pair=$(_customPkiPair) \
    && [[ $(echo "$pair" | sed -n 1p) == "$WORK/custom-pki/web-leaf.pem" ]] \
    && [[ $(echo "$pair" | sed -n 2p) == "$WORK/custom-pki/web-leaf.key" ]]; then
    ok "L2: _customPkiPair returns the cert then the key"
else
    bad "L2: _customPkiPair did not return the pair the detector fired on"
fi

# M. A leaf with no key beside it. MUST NOT fire: adopting it points the vhost
#    at a certificate the web server cannot start with, and FOG's own leaf was
#    working. Declining leaves a serving server, which is the safe direction.
reset_env
mv "$WORK/custom-pki/web-leaf.key" "$WORK/custom-pki/web-leaf.key.hidden"
if _detectExternalCertManagement >/dev/null; then
    bad "M: fired on a leaf with no key, which would break the web server"
else
    ok "M: a leaf with no key is not adopted"
fi
mv "$WORK/custom-pki/web-leaf.key.hidden" "$WORK/custom-pki/web-leaf.key"

# N. A key that is not the leaf's. Same reasoning as M, and the case a modulus
#    comparison would get wrong for an EC pair -- see _certKeyPairMatches().
reset_env
cp "$WORK/custom-pki/web-leaf.key" "$WORK/custom-pki/web-leaf.key.real"
cp "$WORK/custom-pki/unrelated.key" "$WORK/custom-pki/web-leaf.key"
if _detectExternalCertManagement >/dev/null; then
    bad "N: fired on a cert and key that are not a pair"
else
    ok "N: a mismatched cert/key pair is not adopted"
fi
cp "$WORK/custom-pki/web-leaf.key.real" "$WORK/custom-pki/web-leaf.key"

# O. An empty custom directory must not change the answer for a normal install.
reset_env
PKI_custom_dir="$WORK/custom-pki-empty"
mkdir -p "$PKI_custom_dir"
if _detectExternalCertManagement >/dev/null; then
    bad "O: fired on a genuine FOG install with an empty PKI_custom_dir"
else
    ok "O: an empty PKI_custom_dir leaves a FOG-issued leaf alone"
fi


# P. The optional third name. A leaf signed straight off a root needs no
#    intermediates, so demanding one would refuse a valid setup -- hence
#    _customPkiChain() returns 1 rather than dying when the file is absent.
reset_env
if _customPkiChain >/dev/null 2>&1; then
    bad "P: _customPkiChain claimed a chain file that is not there"
else
    ok "P: no chain file is not an error"
fi
printf 'not-a-chain\n' > "$WORK/custom-pki/web-leaf-chain.pem"
reset_env
if [[ $(_customPkiChain) == "$WORK/custom-pki/web-leaf-chain.pem" ]]; then
    ok "P2: _customPkiChain names the third documented file when it exists"
else
    bad "P2: _customPkiChain did not return the chain path"
fi
rm -f "$WORK/custom-pki/web-leaf-chain.pem"

# Q. _adoptCustomChain() strips self-signed certificates out of what it
#    records, and this is the assertion that matters most in this file.
#    _resolveTrustAnchor() anchors every self-signed certificate it finds in
#    ${PKI_web_trust_chain}, so a root left in the chain would be trusted by
#    this host as a side effect of an admin supplying a chain -- turning the
#    deliberate import on the Certificates page into theatre.
if [[ -f $WORK/ssl/ca.pem && -f $WORK/zoned/int.pem ]]; then
    reset_env
    # A chain file carrying an intermediate AND the self-signed root.
    cat "$WORK/zoned/int.pem" "$WORK/ssl/ca.pem" > "$WORK/custom-pki/web-leaf-chain.pem" 2>/dev/null
    if _adoptCustomChain "$WORK/custom-pki/web-leaf-chain.pem" >/dev/null 2>&1; then
        out="$(_pkiZoneDir web)/leaf/.externalChain.pem"
        check "$(grep -c 'BEGIN CERTIFICATE' "$out" 2>/dev/null)" "1" \
            "Q: the recorded chain keeps one certificate, not two"
        if grep -q 'BEGIN CERTIFICATE' "$out" 2>/dev/null; then
            rm -rf "$WORK/qq"; mkdir -p "$WORK/qq"
            awk -v d="$WORK/qq" '/BEGIN CERTIFICATE/{n++} n{print > (d "/c" n ".pem")}' "$out"
            qsubj=$(openssl x509 -in "$WORK/qq/c1.pem" -noout -subject 2>/dev/null | sed 's/ *= */=/g')
            qissuer=$(openssl x509 -in "$WORK/qq/c1.pem" -noout -issuer 2>/dev/null | sed 's/ *= */=/g')
            if [[ ${qsubj#subject=} == "${qissuer#issuer=}" ]]; then
                bad "Q2: the certificate left in the chain is self-signed -- it would be anchored"
            else
                ok "Q2: what is left in the chain is an intermediate, never a root"
            fi
        fi
        # And ${PKI_web_trust_chain} is repointed at the canonical copy, not at
        # wherever the admin's file happened to be -- the GH-1683 lesson.
        check "$PKI_web_trust_chain" "$(_pkiZoneDir web)/leaf/.externalChain.pem" \
            "Q3: the chain is recorded at a canonical path"
    else
        bad "Q: _adoptCustomChain refused a chain carrying an intermediate"
    fi

    # Q4. A chain file with NOTHING but a root in it records nothing. There is
    #     no intermediate to serve, and repointing the setting at an empty file
    #     would cost the server the chain it already had.
    reset_env
    before="$PKI_web_trust_chain"
    cp "$WORK/ssl/ca.pem" "$WORK/custom-pki/web-leaf-chain.pem"
    _adoptCustomChain "$WORK/custom-pki/web-leaf-chain.pem" >/dev/null 2>&1
    check "$PKI_web_trust_chain" "$before" \
        "Q4: a chain of only a root records nothing and leaves the setting alone"
    rm -f "$WORK/custom-pki/web-leaf-chain.pem"
else
    echo "  SKIP  Q: the openssl fixtures for a chain were not built"
fi

echo "== GH-1784: a drop-in pair is linked on a FRESH install =="

# R. On a fresh install ${PKI_web_vhost_cert}/${PKI_web_vhost_key} are empty
#    when the detect-then-link block runs, and _linkCanonical is a no-op for an
#    empty target. The pair was announced and never linked, and Apache then
#    failed on a missing .webLeaf.pem. Structural for the same reason as E:
#    the defect is the ORDER inside createSSLCA, which cannot run here.
block="$(awk '/Detect-then-LINK/,/_warnExternalCertTooling/' "$FUNCS")"
resolveAt="$(echo "$block" | grep -n '^[[:space:]]*_resolveWebLeafPaths' | head -1 | cut -d: -f1)"
linkAt="$(echo "$block" | grep -n '^[[:space:]]*_linkCanonical' | head -1 | cut -d: -f1)"
if [[ -n $resolveAt && -n $linkAt && $resolveAt -lt $linkAt ]]; then
    ok "R: the canonical leaf paths are resolved before the drop-in is linked"
else
    bad "R: _linkCanonical runs before _resolveWebLeafPaths (resolve=${resolveAt:-none}, link=${linkAt:-none})"
fi

# R2. And that order is enough: from empty settings, resolve-then-link leaves
#     both canonical names pointing at the dropped-in pair.
reset_env
fogprogramdir="$WORK/fresh/opt/fog"
PKI_root_dir="$fogprogramdir/pki"
PKI_web_vhost_cert=""; PKI_web_vhost_key=""
mkdir -p "$WORK/custom-pki"
openssl req -x509 -newkey rsa:2048 -nodes -subj "/CN=fog.example.org" \
    -keyout "$WORK/custom-pki/web-leaf.key" -out "$WORK/custom-pki/web-leaf.pem" \
    -days 1 >/dev/null 2>&1
_resolveWebLeafPaths
_linkCanonical "$WORK/custom-pki/web-leaf.pem" "$PKI_web_vhost_cert"
_linkCanonical "$WORK/custom-pki/web-leaf.key" "$PKI_web_vhost_key"
if [[ $(readlink "$PKI_web_vhost_cert") == "$WORK/custom-pki/web-leaf.pem" \
    && $(readlink "$PKI_web_vhost_key") == "$WORK/custom-pki/web-leaf.key" ]] \
    && _externallyManagedLeaf; then
    ok "R2: from empty settings, both canonical paths link to the drop-in pair"
else
    bad "R2: the drop-in pair was not linked (cert=$PKI_web_vhost_cert key=$PKI_web_vhost_key)"
fi
printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]] || exit 1
exit 0
