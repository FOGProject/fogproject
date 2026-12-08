#!/bin/bash
#
#  FOG is a computer imaging solution.
#  Copyright (C) 2007  Chuck Syperski & Jian Zhang
#
#   This program is free software: you can redistribute it and/or modify
#   it under the terms of the GNU General Public License as published by
#   the Free Software Foundation, either version 3 of the License, or
#    any later version.
#
#   This program is distributed in the hope that it will be useful,
#   but WITHOUT ANY WARRANTY; without even the implied warranty of
#   MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
#   GNU General Public License for more details.
#
#   You should have received a copy of the GNU General Public License
#   along with this program.  If not, see <http://www.gnu.org/licenses/>.
#
# A sourced library: it defines _requestNodeCert and nothing else, and does
# nothing when it is sourced. Two callers use the one implementation, so the
# request cannot drift between them (#2592):
#   - the installer (lib/common/functions.sh, from the repo), when a node first
#     asks the master for its web certificate;
#   - renewal-helper (from /opt/fog/pki), when the daily job renews that
#     certificate on a storage node.
#
# The caller supplies DB_host, DB_password, WEB_root, WEB_url_proto and
# NET_fog_server_ip (the installer's variables, which .fogsettings also holds),
# and may set error_log. The password is read from the caller's environment at
# the moment of the request. This file stores and copies nothing.

# Ask the master for a certificate, as a storage node.
#
# Returns non-zero on any failure, and every installer caller treats that as
# "carry on with what this node did before". That fallback is not politeness: a
# node install must not break against a master that has not been updated yet,
# and during a staged rollout that is the normal case rather than the exception.
#
# Authentication is an HMAC over the request keyed with the fogstorage
# password, which this node already holds because it is how it reaches the
# master's database. The secret never crosses the wire. TLS verification is off
# for the same reason it has to be: this runs before the node has a certificate
# anything would trust, which is what it is here to fix.
#
# Nothing live changes until the answer is complete and checked. The leaf, the
# chain and the key are each written to a temporary file in their own
# destination directory, the leaf is checked against the new key, and only then
# is each moved into place. A failure before that point leaves the current
# files untouched, so a key and certificate that do not match cannot result.
_requestNodeCert() {
    local type="$1" keyout="$2" pemout="$3" chainout="$4"
    local csr b64 mac resp tmpdir st=0
    local errlog="${error_log:-/dev/null}"

    [[ -z ${DB_host:-} || -z ${DB_password:-} ]] && return 1
    [[ ${DB_host} == localhost || ${DB_host} == 127.0.0.1 ]] && return 1
    command -v curl >/dev/null 2>&1 || return 1
    command -v jq >/dev/null 2>&1 || return 1

    tmpdir=$(mktemp -d) || return 1
    csr="${tmpdir}/node.csr"
    # A fresh keypair each time. The node has no certificate to preserve
    # compatibility with -- unlike the communication key, nothing has pinned
    # this one.
    openssl genrsa -out "${tmpdir}/node.key" 4096 >>"$errlog" 2>&1 || st=1
    # The subject is a formality: the master ignores the names in this request
    # entirely and issues for what its own record of this node says. Sending
    # them anyway keeps the CSR well-formed and readable in a log.
    openssl req -new -sha256 -key "${tmpdir}/node.key" -out "$csr" \
        -subj "/CN=${NET_hostname:-${NET_fog_server_ip:-}}" >>"$errlog" 2>&1 || st=1
    if [[ $st -ne 0 ]]; then
        rm -rf "$tmpdir" >>"$errlog" 2>&1
        return 1
    fi
    # openssl base64 -A rather than base64 -w0: busybox base64 has no -w.
    b64=$(openssl base64 -A -in "$csr" 2>>"$errlog")
    # Exactly the bytes the endpoint hashes: type, LF, the base64 body, and
    # nothing after it. printf, not echo, because echo appends a newline and
    # the two sides would then disagree by one byte and every request would be
    # rejected as a bad signature.
    mac=$(printf '%s\n%s' "$type" "$b64" \
        | openssl dgst -sha256 -hmac "${DB_password}" -hex 2>>"$errlog" \
        | awk '{print $NF}')
    # -k on purpose. This is the node<->master bootstrap: a node that has
    # never been issued a certificate has no anchor for the master either. The
    # control on this request is not TLS but the HMAC computed just above, keyed
    # on ${DB_password} -- a secret only a genuine node of this master holds -- and
    # what comes back is a certificate chain the caller validates on its own
    # terms. See registerStorageNode for the full reasoning.
    # nodecert.php finds the node by the source address, so send from the
    # address this node registered (${NET_fog_server_ip}), not the one the
    # kernel picks on a node with more than one address.
    local bind=()
    [[ -n ${NET_fog_server_ip:-} ]] && bind=(--interface "${NET_fog_server_ip}")
    resp=$(curl -sS --noproxy '*' -k "${bind[@]}" -X POST \
        -d "type=${type}" \
        -d "hmac=${mac}" \
        --data-urlencode "csr=${b64}" \
        "${WEB_url_proto:-http}://${DB_host}${WEB_root:-/fog/}service/nodecert.php" 2>>"$errlog")

    if [[ -z $resp ]] || ! echo "$resp" | jq -e '.leaf' >/dev/null 2>&1; then
        # Surface the master's own explanation when it gave one -- "no storage
        # node is registered at this address" is a different problem from "the
        # master is too old", and they need different fixes.
        local why
        why=$(echo "$resp" | jq -r '.error // empty' 2>/dev/null)
        [[ -n $why ]] && echo " * The master declined to issue a ${type} certificate: ${why}"
        rm -rf "$tmpdir" >>"$errlog" 2>&1
        return 1
    fi

    # Stage all three beside their destinations. mktemp makes each 0600; the
    # final modes are set before the move.
    local newkey newpem newchain
    newkey=$(mktemp "$(dirname "$keyout")/.$(basename "$keyout").XXXXXX" 2>>"$errlog") || st=1
    newpem=$(mktemp "$(dirname "$pemout")/.$(basename "$pemout").XXXXXX" 2>>"$errlog") || st=1
    newchain=$(mktemp "$(dirname "$chainout")/.$(basename "$chainout").XXXXXX" 2>>"$errlog") || st=1
    if [[ $st -eq 0 ]]; then
        echo "$resp" | jq -r '.leaf'  > "$newpem" 2>>"$errlog" || st=1
        echo "$resp" | jq -r '.chain' > "$newchain" 2>>"$errlog" || st=1
        cp -f "${tmpdir}/node.key" "$newkey" >>"$errlog" 2>&1 || st=1
    fi
    rm -rf "$tmpdir" >>"$errlog" 2>&1
    # A truncated or empty body passes the jq check above but produces a file
    # openssl cannot read; and a leaf that is not for this key must never
    # replace a pair that works. Compare the public keys.
    if [[ $st -eq 0 ]]; then
        openssl x509 -in "$newpem" -noout >>"$errlog" 2>&1 || st=1
        openssl x509 -in "$newchain" -noout >>"$errlog" 2>&1 || st=1
        [[ $(openssl x509 -in "$newpem" -noout -pubkey 2>>"$errlog") \
            == "$(openssl pkey -in "$newkey" -pubout 2>>"$errlog")" ]] || st=1
        # An empty pair of keys would compare equal, so require one to exist.
        [[ -n $(openssl pkey -in "$newkey" -pubout 2>>"$errlog") ]] || st=1
    fi
    if [[ $st -ne 0 ]]; then
        rm -f "$newkey" "$newpem" "$newchain" >>"$errlog" 2>&1
        return 1
    fi
    chmod 0600 "$newkey" >>"$errlog" 2>&1 || st=1
    chmod 0644 "$newpem" "$newchain" >>"$errlog" 2>&1 || st=1
    # Chain first, then the key, then the leaf, so the window in which a key
    # and certificate disagree is as short as it can be.
    if [[ $st -eq 0 ]]; then
        mv -f "$newchain" "$chainout" >>"$errlog" 2>&1 || st=1
        mv -f "$newkey" "$keyout" >>"$errlog" 2>&1 || st=1
        mv -f "$newpem" "$pemout" >>"$errlog" 2>&1 || st=1
    fi
    rm -f "$newkey" "$newpem" "$newchain" >>"$errlog" 2>&1
    [[ $st -eq 0 ]]
}
