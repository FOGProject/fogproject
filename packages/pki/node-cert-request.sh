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

# Prints the PHP CLI of this node, or fails when there is none. Alpine names it
# php84 and the like, with no plain php. The installer knows the name
# ($php_apk). renewal-helper does not, so the newest one is the last resort.
_nodeCertPhp() {
    local name
    for name in ${php_apk:+"php${php_apk}"} php php8{9..0}; do
        command -v "$name" 2>/dev/null && return 0
    done
    return 1
}

# The request's HMAC-SHA256 as lowercase hex, over "<type>\n<base64 CSR>", keyed
# on DB_password. $1 type, $2 the base64 CSR. The password never appears in a
# command line (openssl dgst -hmac would put it in argv, readable by every local
# user): it goes in the environment of this one php child, and the message goes
# in on stdin. The PHP CLI is on every FOG node, and nodecert.php computes the
# same value with hash_hmac. printf, not echo: echo would add a newline and the
# two sides would disagree by one byte.
_nodeCertHmac() {
    printf '%s\n%s' "$1" "$2" \
        | K="${DB_password}" "$(_nodeCertPhp)" -r 'echo hash_hmac("sha256", stream_get_contents(STDIN), getenv("K"));'
}

# Check the master's answer before anything is written (#2916). The request is
# sent with curl -k, so TLS proves nothing about who answered. The master signs
# its answer with the same shared secret: HMAC-SHA256 over
#   "nodecert-response\n" <type> "\n" sha256hex(<base64 CSR>) "\n" <leaf> "\n" <chain>
# The prefix keeps it distinct from the request's HMAC. The CSR hash binds the
# answer to this request, so an answer to an earlier request cannot be replayed.
# $1 type, $2 the base64 CSR, $3 the response JSON (on stdin to php; the leaf
# and chain are compared as PHP decodes them, the same strings jq extracts).
# Returns 0 when the mac verifies, 2 when the answer carries no mac (a master
# that predates this check), 1 otherwise. The secret goes in the environment of
# this one php child, never in argv.
_nodeCertResponseOk() {
    printf '%s' "$3" | K="${DB_password}" T="$1" C="$2" "$(_nodeCertPhp)" -r '
        $r = json_decode(stream_get_contents(STDIN), true);
        if (!is_array($r)) { exit(1); }
        if (!isset($r["mac"])) { exit(2); }
        if (!is_string($r["mac"]) || !is_string($r["leaf"] ?? null) || !is_string($r["chain"] ?? null)) { exit(1); }
        $want = hash_hmac(
            "sha256",
            "nodecert-response\n" . getenv("T") . "\n" . hash("sha256", (string) getenv("C"))
            . "\n" . $r["leaf"] . "\n" . $r["chain"],
            (string) getenv("K")
        );
        exit(hash_equals($want, $r["mac"]) ? 0 : 1);
    '
}

# Check the master's answer to an identity request (#2974) before it is believed.
# The master signs it with the same shared secret: HMAC-SHA256 over
#   "nodecert-response\nidentity\n" sha256hex(<base64 key>) "\n" <state> "\n" <fingerprint>
# $1 the base64 public key, $2 the response JSON (on stdin to php), $3 the
# fingerprint of the key just sent (the answer must carry the same one). Returns
# 0 when the mac verifies and the fingerprint is the one of the key just sent.
# The secret goes in the environment of this one php child, never in argv.
_nodeIdentityResponseOk() {
    printf '%s' "$2" | K="${DB_password}" C="$1" F="$3" "$(_nodeCertPhp)" -r '
        $r = json_decode(stream_get_contents(STDIN), true);
        if (!is_array($r) || !is_string($r["mac"] ?? null) || !is_string($r["identity"] ?? null)
            || !is_string($r["fingerprint"] ?? null) || $r["fingerprint"] !== getenv("F")) { exit(1); }
        $want = hash_hmac(
            "sha256",
            "nodecert-response\nidentity\n" . hash("sha256", (string) getenv("C"))
            . "\n" . $r["identity"] . "\n" . $r["fingerprint"],
            (string) getenv("K")
        );
        exit(hash_equals($want, $r["mac"]) ? 0 : 1);
    '
}

# Lets the node's web server read the node key (#2988, ADR 0062). The web
# server sends the node's web-path writes (boot arm, boot token, snapin start,
# task bind) to the master as ops signed with this key, so it must read it.
# Tom approved this on 2026-12-16 (option A): a break-in through the web server
# could already write those tables before #2988, and the master still accepts
# each op only for the node's own rows. Directory 0750, key 0640, both root and
# the primary group of the web user. Returns non-zero when the user or a step
# fails; the key stays as it was then.
#
# $1 the key file; $2 the web user ($apacheuser)
_nodeKeyWebReadable() {
    local keyfile=$1 webuser=$2 group
    [[ -n $webuser && -s $keyfile ]] || return 1
    group=$(id -gn "$webuser" 2>/dev/null) || return 1
    [[ -n $group ]] || return 1
    chgrp "$group" "$(dirname "$keyfile")" "$keyfile" 2>/dev/null || return 1
    chmod 0750 "$(dirname "$keyfile")" 2>/dev/null || return 1
    chmod 0640 "$keyfile" 2>/dev/null || return 1
}

# Make this node's report key and tell the master about it (#2974, ADR 0059).
#
# A storage node signs its archive and restore reports with an EC P-256 key.
# The key is made once at /etc/fog/pki/node/identity.key, readable by root and
# the web user's group (0640, #2988: _nodeKeyWebReadable below), and
# a key that is there is kept. The public half goes to nodecert.php as
# type=identity, with the same HMAC and the same source address as a certificate
# request. The master trusts the first key of a node record. A different key
# waits as "pending" until an admin approves it on the storage node page.
#
# Idempotent: a second run sends the same key, and the master answers ok with no
# change. Returns non-zero on any failure, and every installer caller treats that
# as "carry on": a master that has not been updated answers 400, and the node's
# archive results then wait (nothing is lost). The next installer run retries.
_enrollNodeIdentity() {
    # The same path NodeIdentity::keyFile() reads: the PKI root, custom or not.
    local keyfile="${PKI_root_dir:-/etc/fog/pki}/node/identity.key"
    local errlog="${error_log:-/dev/null}"
    local tmpdir pub b64 mac resp body b64enc fp state bind=()

    [[ -z ${DB_host:-} || -z ${DB_password:-} ]] && return 1
    [[ ${DB_host} == localhost || ${DB_host} == 127.0.0.1 ]] && return 1
    command -v curl >/dev/null 2>&1 || return 1
    command -v jq >/dev/null 2>&1 || return 1
    _nodeCertPhp >/dev/null || return 1
    command -v openssl >/dev/null 2>&1 || return 1

    if [[ ! -s $keyfile ]]; then
        mkdir -p "$(dirname "$keyfile")" >>"$errlog" 2>&1 || return 1
        chmod 0700 "$(dirname "$keyfile")" >>"$errlog" 2>&1
        local newkey
        newkey=$(mktemp "$(dirname "$keyfile")/.identity.key.XXXXXX" 2>>"$errlog") || return 1
        if ! openssl ecparam -name prime256v1 -genkey -noout -out "$newkey" >>"$errlog" 2>&1 \
            || ! chmod 0600 "$newkey" >>"$errlog" 2>&1 \
            || ! mv -f "$newkey" "$keyfile" >>"$errlog" 2>&1; then
            rm -f "$newkey" >>"$errlog" 2>&1
            return 1
        fi
    fi
    # Every enrollment run, for a key made by an older installer too. A run
    # that returned above cannot enroll the key either, so the root services
    # cannot sign then; the web path is no worse off. A failure here only
    # warns: the services, which run as root, still sign.
    _nodeKeyWebReadable "$keyfile" "${apacheuser:-}" \
        || { installRetry=1; echo " * The web server cannot read the node key, so its writes through the master fail until the next installer run."; }
    pub=$(openssl pkey -in "$keyfile" -pubout 2>>"$errlog") || return 1
    [[ -n $pub ]] || return 1
    # The fingerprint the master will answer with: SHA-256 of the DER key, hex.
    fp=$(openssl pkey -in "$keyfile" -pubout -outform DER 2>>"$errlog" | openssl dgst -sha256 -r 2>>"$errlog" | cut -d' ' -f1)
    [[ -n $fp ]] || return 1
    b64=$(printf '%s\n' "$pub" | openssl base64 -A 2>>"$errlog")
    mac=$(_nodeCertHmac identity "$b64" 2>>"$errlog")
    [[ -n $mac && -n $b64 ]] || return 1
    tmpdir=$(mktemp -d) || return 1
    body="${tmpdir}/body"
    b64enc=$(printf '%s' "$b64" | jq -sRr '@uri' 2>>"$errlog")
    printf 'type=identity&hmac=%s&csr=%s' "$mac" "$b64enc" > "$body" 2>>"$errlog" || {
        rm -rf "$tmpdir" >>"$errlog" 2>&1
        return 1
    }
    # -k for the reason _requestNodeCert gives: this is the node<->master
    # bootstrap. The control is the HMAC above and the master's HMAC over its
    # answer, checked below, not TLS. The request carries no secret.
    [[ -n ${NET_fog_server_ip:-} ]] && bind=(--interface "${NET_fog_server_ip}")
    # -w appends the HTTP code on its own last line; it is split off below, so
    # the body the HMAC check reads is the body alone.
    local out code
    out=$(curl -sS --noproxy '*' -k ${bind[@]+"${bind[@]}"} -X POST \
        --data-binary "@${body}" -w $'\n%{http_code}' \
        "${WEB_url_proto:-http}://${DB_host}${WEB_root:-/fog/}service/nodecert.php" 2>>"$errlog")
    rm -rf "$tmpdir" >>"$errlog" 2>&1
    code=${out##*$'\n'}
    resp=${out%$'\n'*}
    if [[ $code =~ ^[0-9]+$ && ( $code -lt 200 || $code -gt 299 ) ]]; then
        echo " * The master answered HTTP ${code} to the report key request."
    fi
    state=$(echo "$resp" | jq -r '.identity // empty' 2>/dev/null)
    if [[ -z $state ]]; then
        local why
        why=$(echo "$resp" | jq -r '.error // empty' 2>/dev/null)
        [[ -n $why ]] && echo " * The master declined the report key: ${why}"
        return 1
    fi
    if ! _nodeIdentityResponseOk "$b64" "$resp" "$fp" 2>>"$errlog"; then
        echo " * The master's answer to the report key did not verify, so it was not used."
        return 1
    fi
    case $state in
        approved) echo " * The master accepted this node's report key." ;;
        pending) echo " * This node's report key is new to the master. An admin must approve it on the storage node page." ;;
    esac
    return 0
}

# Fetch the node's own credentials from the master (#2998, ADR 0063): its
# signing key and its snapin content key, signed with the report key that
# _enrollNodeIdentity just enrolled. A node reads the database through views
# with no secret, so without this a new node has no key of its own until a
# daemon makes its first pass, and the master's signed calls to it (getfiles,
# freespace, hw) fail until then. Runs maintenance/node_creds.php as root: the
# report key is root-only, as it is for a daemon. So it runs the copy that only
# root can change, not the one in the web folder (#3929).
#
# Returns non-zero on any failure, and the caller carries on: the first daemon
# pass or the next installer run asks again.
#
# The script also reports the SSH host keys of this node (#3995). Status 3 to 5
# are a failure of that part only: one warning, and the credentials are here.
_fetchNodeCreds() {
    local errlog="${error_log:-/dev/null}"
    local script st=0
    _nodeCertPhp >/dev/null || return 1
    # In lib/common/functions.sh. Only the installer calls this function.
    if ! script=$(_rootCodeScript node_creds.php); then
        echo " * $script." | tee -a "$errlog"
        return 1
    fi
    "$(_nodeCertPhp)" "$script" >>"$errlog" 2>&1 || st=$?
    # The warnings are in lib/common/functions.sh, too.
    case $st in
        3) _warnPoolRead "the SSH host keys of this node were not stored there, see ${errlog}" ;;
        4) _warnPoolRead "this node has no readable SSH host keys" ;;
        5) _warnPoolReadMainNotReady ;;
        *) return $st ;;
    esac
    return 0
}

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
    # The master's reason when it declines, for the caller's hint (#3481).
    nodeCertDeclined=""

    [[ -z ${DB_host:-} || -z ${DB_password:-} ]] && return 1
    [[ ${DB_host} == localhost || ${DB_host} == 127.0.0.1 ]] && return 1
    command -v curl >/dev/null 2>&1 || return 1
    command -v jq >/dev/null 2>&1 || return 1
    _nodeCertPhp >/dev/null || return 1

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
    mac=$(_nodeCertHmac "$type" "$b64" 2>>"$errlog")
    if [[ -z $mac ]]; then
        rm -rf "$tmpdir" >>"$errlog" 2>&1
        return 1
    fi
    # The POST body goes in a 0600 file (inside the 0700 tmpdir), so neither the
    # HMAC nor the CSR is in curl's argv, where any local user could read it.
    # The same fields and the same encoding curl's own -d and --data-urlencode
    # produce: type and hmac as they are, the CSR percent-encoded.
    local body="${tmpdir}/body" b64enc
    b64enc=$(printf '%s' "$b64" | jq -sRr '@uri' 2>>"$errlog")
    printf 'type=%s&hmac=%s&csr=%s' "$type" "$mac" "$b64enc" > "$body" 2>>"$errlog" || {
        rm -rf "$tmpdir" >>"$errlog" 2>&1
        return 1
    }
    # -k on purpose. This is the node<->master bootstrap: a node that has
    # never been issued a certificate has no anchor for the master either. The
    # control on this request is not TLS but the HMAC computed just above, keyed
    # on ${DB_password} -- a secret only a genuine node of this master holds --
    # and the master's HMAC over its answer, checked below before any write
    # (#2916). See registerStorageNode for the full reasoning.
    # nodecert.php finds the node by the source address, so send from the
    # address this node registered (${NET_fog_server_ip}), not the one the
    # kernel picks on a node with more than one address.
    local bind=()
    [[ -n ${NET_fog_server_ip:-} ]] && bind=(--interface "${NET_fog_server_ip}")
    resp=$(curl -sS --noproxy '*' -k ${bind[@]+"${bind[@]}"} -X POST \
        --data-binary "@${body}" \
        "${WEB_url_proto:-http}://${DB_host}${WEB_root:-/fog/}service/nodecert.php" 2>>"$errlog")

    if [[ -z $resp ]] || ! echo "$resp" | jq -e '.leaf' >/dev/null 2>&1; then
        # Surface the master's own explanation when it gave one -- "no storage
        # node is registered at this address" is a different problem from "the
        # master is too old", and they need different fixes.
        local why
        why=$(echo "$resp" | jq -r '.error // empty' 2>/dev/null)
        [[ -n $why ]] && echo " * The master declined to issue a ${type} certificate: ${why}"
        nodeCertDeclined="$why"
        rm -rf "$tmpdir" >>"$errlog" 2>&1
        return 1
    fi

    # Only an answer the master signed is used (#2916). Its leaf and chain go
    # into the web server, and the installer anchors the chain's root in the
    # system trust store, so an unsigned answer must not reach either.
    local macrc=0
    _nodeCertResponseOk "$type" "$b64" "$resp" 2>>"$errlog" || macrc=$?
    if [[ $macrc -ne 0 ]]; then
        if [[ $macrc -eq 2 ]]; then
            echo " * The master's answer is not signed, so it was not used. Update the master to this release, then retry. Nothing was changed."
        else
            echo " * The master's answer did not verify, so it was not used. Nothing was changed."
        fi
        rm -rf "$tmpdir" >>"$errlog" 2>&1
        return 1
    fi

    # A destination may be a symlink (an admin's own layout). Resolve it and
    # stage beside the REAL file, so the move replaces that file and the link
    # stays a link.
    local rkey rpem rchain
    rkey=$(readlink -f "$keyout" 2>/dev/null); [[ -n $rkey ]] || rkey="$keyout"
    rpem=$(readlink -f "$pemout" 2>/dev/null); [[ -n $rpem ]] || rpem="$pemout"
    rchain=$(readlink -f "$chainout" 2>/dev/null); [[ -n $rchain ]] || rchain="$chainout"
    # Stage all three beside their destinations. mktemp makes each 0600; the
    # final modes are set before the move.
    local newkey newpem newchain
    newkey=$(mktemp "$(dirname "$rkey")/.$(basename "$rkey").XXXXXX" 2>>"$errlog") || st=1
    newpem=$(mktemp "$(dirname "$rpem")/.$(basename "$rpem").XXXXXX" 2>>"$errlog") || st=1
    newchain=$(mktemp "$(dirname "$rchain")/.$(basename "$rchain").XXXXXX" 2>>"$errlog") || st=1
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
        local keypub
        keypub=$(openssl pkey -in "$newkey" -pubout 2>>"$errlog")
        openssl x509 -in "$newpem" -noout >>"$errlog" 2>&1 || st=1
        openssl x509 -in "$newchain" -noout >>"$errlog" 2>&1 || st=1
        [[ $(openssl x509 -in "$newpem" -noout -pubkey 2>>"$errlog") == "$keypub" ]] || st=1
        # An empty pair of keys would compare equal, so require one to exist.
        [[ -n $keypub ]] || st=1
    fi
    if [[ $st -ne 0 ]]; then
        rm -f "$newkey" "$newpem" "$newchain" >>"$errlog" 2>&1
        return 1
    fi
    # Chain first, then the key, then the leaf, so the window in which a key
    # and certificate disagree is as short as it can be. Index order matches.
    local -a tgt=("$rchain" "$rkey" "$rpem") nw=("$newchain" "$newkey" "$newpem")
    local -a bk=("" "" "") dm=(0644 0600 0644)
    local i
    for i in 0 1 2; do
        # The new file takes the owner and mode of the one it replaces; the
        # default is for a first install, or a chmod without --reference
        # (busybox).
        if [[ -e ${tgt[i]} ]]; then
            chown --reference="${tgt[i]}" "${nw[i]}" >>"$errlog" 2>&1
            chmod --reference="${tgt[i]}" "${nw[i]}" >>"$errlog" 2>&1 || chmod "${dm[i]}" "${nw[i]}" >>"$errlog" 2>&1 || st=1
        else
            chmod "${dm[i]}" "${nw[i]}" >>"$errlog" 2>&1 || st=1
        fi
        # A copy of what is there now, beside it (0600, from mktemp), so a
        # failed move can put every file back.
        if [[ -f ${tgt[i]} ]]; then
            bk[i]=$(mktemp "$(dirname "${tgt[i]}")/.$(basename "${tgt[i]}").bak.XXXXXX" 2>>"$errlog") || st=1
            [[ -n ${bk[i]} ]] && { cat "${tgt[i]}" > "${bk[i]}" 2>>"$errlog" || st=1; }
        fi
    done
    if [[ $st -ne 0 ]]; then
        rm -f "$newkey" "$newpem" "$newchain" "${bk[@]}" >>"$errlog" 2>&1
        return 1
    fi
    local failed="" fi_=0
    for i in 0 1 2; do
        if ! mv -f "${nw[i]}" "${tgt[i]}" >>"$errlog" 2>&1; then
            failed="${tgt[i]}"
            fi_=$i
            break
        fi
    done
    if [[ -n $failed ]]; then
        local rst=0
        for i in 0 1 2; do
            if [[ -n ${bk[i]} ]]; then
                # Written in place, so the owner and mode of the file stay.
                cat "${bk[i]}" > "${tgt[i]}" 2>>"$errlog" || rst=1
            elif [[ $i -lt $fi_ ]]; then
                # Moved into place, and there was nothing before it.
                rm -f "${tgt[i]}" >>"$errlog" 2>&1
            fi
        done
        rm -f "$newkey" "$newpem" "$newchain" >>"$errlog" 2>&1
        if [[ $rst -eq 0 ]]; then
            rm -f "${bk[@]}" >>"$errlog" 2>&1
            echo " * Could not replace ${failed}; the original key, leaf and chain were put back."
        else
            echo " * Could not replace ${failed}, and putting the originals back FAILED. The key and leaf may not match."
            echo " * Copies of the originals are beside each file, named .<file>.bak.*"
        fi
        return 1
    fi
    rm -f "${bk[@]}" >>"$errlog" 2>&1
    # Restore the SELinux context where there is one; a failure changes nothing.
    command -v restorecon >/dev/null 2>&1 && restorecon "${tgt[@]}" >>"$errlog" 2>&1
    return 0
}
