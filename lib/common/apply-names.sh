#!/bin/bash
#
# Issues the web leaf again for the server names in /opt/fog/.fognetwork, and
# puts the same names in the web server's vhost, without running the installer.
#
#   apply-names.sh          (takes NO arguments, and ignores any it is given)
#
# CALLED BY FOGNetworkServices ONLY (packages/web/src/Service/
# NetworkServiceRunner.php), as root, from $fogprogramdir/lib/common, the copy
# that installUtilities puts there on every install and upgrade. It is not an
# administrator tool: the administrator's way to add a name is the installer
# (--extra-server-name) or Network -> DNS Names (#2313).
#
# WHY A SCRIPT, AND WHY THIS ONE. The DNS Names page stores a request. The root
# daemon validates it again, writes NET_extra_server_names in .fognetwork, and
# then something has to turn that list into a certificate and a vhost. The
# installer already has that code: _writePkiNameConfs() writes the subjectAltName
# lists, _createWebLeaf() signs the leaf with the Web CA, _writeWebChainFiles()
# builds the served chain, and _rewriteVhostNames() puts the names in the vhost.
# A second copy would drift from them. So this script is the smallest wrapper
# that lets those functions run alone. It adds nothing to them but the checks
# below, and takes NOTHING from the caller: the daemon passes no argument and no
# request data, so a request cannot reach this script's command line. The names
# come from .fognetwork, which the script PARSES (loadNetworkSettings) and never
# sources.
#
# THE WEB CA IS NEVER RE-ISSUED. Only the leaf and the vhost change. A Web CA
# keeps the nameConstraints it was issued with, and a name outside them gives a
# leaf that no client accepts. So each requested name is checked against the CA's
# DNS subtrees before anything is issued (a name outside them: exit status 5,
# nothing changed), and the new leaf has to pass `openssl verify` and carry
# every requested name before it is kept: that is the gate. When it does not
# pass, every file this script changed is put back, the web server is not
# touched, and the exit status is 1, with what openssl said.
#
# WHAT IT READS (all of it root's, which the daemon checks before it runs):
#   /etc/fog/fog.conf          the fogprogramdir pointer, as apply-network.sh does
#   $fogprogramdir/.fogsettings  SOURCED, as every installer script does
#   $fogprogramdir/.fognetwork   PARSED by loadNetworkSettings(), never sourced
#   lib/common/functions.sh and config.sh, beside this file
#   lib/<distro>/config.sh      through doOSSpecificIncludes()
# It writes ca.cnf and req.cnf, the web leaf and its chain files in the web PKI
# zone, the FOG managed block of the vhost, and its own log,
# $fogprogramdir/log/fognames-apply.log. It never reads or writes the Web CA's
# key beyond signing with it, which is _createWebLeaf()'s own job.
#
# THE EXIT STATUS. 0 = applied. 1 = failed (everything put back). 4 = the
# served leaf is managed outside FOG, so FOG does not issue it and nothing was
# changed. 5 = a requested name is outside the Web CA's DNS subtrees, so the
# leaf would not verify, and nothing was issued or changed. stdout carries one
# line that says what happened, which the daemon stores.

# The installer's functions read $1 and $@ in places. Drop whatever this script
# was given, so a caller cannot steer them even by accident.
set --

applyFail() {
    echo "Failed: $*"
    exit 1
}

libdir="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")" && pwd)" || applyFail "cannot find the directory of this script"

# The same resolution order as apply-network.sh: the /etc/fog/fog.conf pointer,
# then the default. A value already in the environment wins, which is how the
# tests aim this script at a temporary tree; the daemon starts it with no such
# variable.
[[ -z $fogprogramdir && -r /etc/fog/fog.conf ]] && . /etc/fog/fog.conf
[[ -z $fogprogramdir ]] && fogprogramdir="/opt/fog"
fogprogramdir="${fogprogramdir%/}"

mkdir -p "$fogprogramdir/log" 2>/dev/null
error_log="$fogprogramdir/log/fognames-apply.log"
# The braces put the redirect error inside the 2>/dev/null, as in
# apply-network.sh. A log that cannot be written stops the run: the installer's
# functions append to the log with no check of their own.
{ : > "$error_log"; } 2>/dev/null || applyFail "cannot write $error_log"

# exitFail, as apply-network.sh sets it: a failing errorStat returns control here
# instead of ending the process, so the daemon gets a status and the output.
exitFail=1
# shellcheck source=/dev/null
. "$libdir/functions.sh"

[[ -r "$fogprogramdir/.fogsettings" ]] || applyFail "$fogprogramdir/.fogsettings is missing; there is no FOG install to configure"
# shellcheck source=/dev/null
. "$fogprogramdir/.fogsettings"
# Before the first read of a renamed key, as in apply-network.sh.
migrateDeprecatedKeys
# NET_extra_server_names lives in .fognetwork. Parsed as data, never sourced.
loadNetworkSettings "$fogprogramdir/.fognetwork"
linuxReleaseName_lower="${FOG_os_name,,}"

cd "$fogprogramdir/utils" 2>/dev/null || applyFail "$fogprogramdir/utils is missing; run the FOG installer again"
# shellcheck source=/dev/null
. "$libdir/config.sh"
[[ -n ${FOG_os_id} ]] || applyFail "FOG_os_id is not set in $fogprogramdir/.fogsettings"
# Sets etcconf, the vhost file, among the distro's paths. The installer
# functions below name $etcconf and $webdirdest.
doOSSpecificIncludes >>"$error_log" 2>&1 || applyFail "doOSSpecificIncludes failed for FOG_os_id=${FOG_os_id}; see $error_log"
timestamp=$(date +"%Y%m%d_%H%M%S")

# A certificate that FOG did not issue cannot take a name from this server: the
# administrator adds the name to that certificate. _createWebLeaf() returns
# early on the same two tests, so without this check the script would report
# success for a name that is not in the served certificate.
if _webLeafNotIssuedByFog; then
    echo "Refused: the web certificate is managed outside FOG, so FOG does not issue it. Add the name to that certificate."
    exit 4
fi
[[ -n ${PKI_web_ca_cert} && -s ${PKI_web_ca_cert} ]] || applyFail "the Web CA certificate ${PKI_web_ca_cert} is missing"
[[ -n ${PKI_web_ca_key} && -s ${PKI_web_ca_key} ]] || applyFail "the Web CA key ${PKI_web_ca_key} is missing, so FOG cannot sign a new leaf"
[[ -n ${PKI_web_vhost_cert} && -n ${PKI_web_vhost_key} ]] || applyFail "PKI_web_vhost_cert or PKI_web_vhost_key is empty in .fogsettings"

# Every requested name is checked against the DNS subtrees the Web CA permits
# (the bases of its nameConstraints) BEFORE anything is issued or changed. A
# name inside no base cannot verify, so this is the refusal the administrator
# can act on: it names the name, what the CA permits, and that only the
# installer can make a CA for another domain. It names no installer flag, since
# a flag does not fix a name outside the CA. A CA with no DNS base limits no
# name, and a failed verify is then reported as what it is (below).
#
# Two base forms follow OpenSSL's own rule: a base with a leading dot
# (".example.com") permits names beneath it and not the bare domain, and an
# EMPTY base permits every name, so nothing is checked then.
bases=()
openbase=0
while read -r base; do
    [[ -z $base ]] && openbase=1
    bases+=("$base")
done < <(openssl x509 -noout -text -in "${PKI_web_ca_cert}" 2>/dev/null \
    | awk '/Permitted:/ {p=1; next} /Excluded:/ {p=0} /^ *X509v3|^ *Signature/ {p=0} p && /DNS:/ {sub(/^ *DNS:/, ""); print tolower($0)}')
refused=()
# read -ra, not an unquoted expansion: a value of `*` must not glob.
read -ra added <<< "${NET_extra_server_names}"
if [[ ${#bases[@]} -gt 0 && $openbase -eq 0 ]]; then
    for n in "${added[@]}"; do
        inside=0
        for base in "${bases[@]}"; do
            if [[ $base == .* ]]; then
                [[ $n == *"$base" ]] && inside=1
            elif [[ $n == "$base" || $n == *".$base" ]]; then
                inside=1
            fi
            [[ $inside -eq 1 ]] && break
        done
        [[ $inside -eq 0 ]] && refused+=("$n")
    done
fi
if [[ ${#refused[@]} -gt 0 ]]; then
    msg="Refused: the FOG Web CA does not permit ${refused[*]}, so the certificate would not verify. Nothing was changed."
    msg+=" The CA permits names under: $(IFS=,; echo "${bases[*]}" | sed 's/,/, /g'). Use a name under one of them."
    msg+=" A different domain needs a new Web CA, which only the installer can create."
    echo "$msg"
    exit 5
fi

# _resolveWebLeafPaths comes BEFORE the backup: it can repoint
# PKI_web_vhost_cert on a legacy layout, and the backup has to cover the files
# that are written, not the ones the old path names.
_resolveWebLeafPaths >>"$error_log" 2>&1
# What this script changes, copied first so that a failure puts every file
# back. A file that is not there is remembered as absent.
bak="$(mktemp -d "$fogprogramdir/.fognames.XXXXXX" 2>/dev/null)" || applyFail "cannot make a backup directory under $fogprogramdir"
chmod 0700 "$bak" 2>/dev/null
trap 'rm -rf "$bak"' EXIT
leafdir="$(_pkiZoneDir web)/leaf"
confdir="$(_pkiConfDir)"
changed=(
    "$confdir/ca.cnf" "$confdir/req.cnf"
    "${PKI_web_vhost_cert}" "$leafdir/.webLeaf.csr" "$leafdir/.webLeaf.sans"
    "$leafdir/.webChain.pem" "$leafdir/.webFullChain.pem"
    "${etcconf}"
)
backupAll() {
    local i=0 f
    for f in "${changed[@]}"; do
        i=$((i + 1))
        if [[ -e $f ]]; then
            cp -p "$f" "$bak/$i" 2>>"$error_log" || applyFail "cannot back up $f"
        else
            : > "$bak/$i.absent"
        fi
    done
}
restoreAll() {
    local i=0 f
    for f in "${changed[@]}"; do
        i=$((i + 1))
        if [[ -e "$bak/$i.absent" ]]; then
            rm -f "$f" 2>>"$error_log"
        elif [[ -e "$bak/$i" ]]; then
            # Through the file, so the owner and mode stay.
            cat "$bak/$i" > "$f" 2>>"$error_log"
        fi
    done
}
backupAll

# The same order createSSLCA() runs these in: the name lists, the paths, the
# leaf, the chain files.
_writePkiNameConfs >>"$error_log" 2>&1
if ! _createWebLeaf >>"$error_log" 2>&1; then
    restoreAll
    echo "Failed: the web certificate could not be issued; the previous certificate was put back. See $error_log"
    exit 1
fi

# The gate. _createWebLeaf() only warns when the new leaf does not verify, so
# the check is made here, with the same trust arguments it uses: -trusted, never
# -CAfile (which adds the host's own trust store, and FOG's CA is in it). The
# anchor is the root the chain ends in; FOG's own root is the fallback for a
# chain with no root of its own.
vtmp="$(mktemp -d "$fogprogramdir/.fognames-verify.XXXXXX" 2>/dev/null)" || { restoreAll; applyFail "cannot make a directory to verify in"; }
vroot=""
vchain=""
if [[ -n ${PKI_web_trust_chain} && -e ${PKI_web_trust_chain} ]]; then
    vchain="${PKI_web_trust_chain}"
    _rootFromChain "${PKI_web_trust_chain}" > "$vtmp/root.pem" 2>>"$error_log"
    [[ -s $vtmp/root.pem ]] && vroot="$vtmp/root.pem"
fi
[[ -z $vroot && -n ${PKI_root_ca_cert} && -f ${PKI_root_ca_cert} ]] && vroot="${PKI_root_ca_cert}"
if [[ -z $vroot ]]; then
    rm -rf "$vtmp"
    restoreAll
    applyFail "no root certificate to verify the new leaf against, so the previous certificate was put back"
fi
verifyOut="$(openssl verify -trusted "$vroot" ${vchain:+-untrusted "$vchain"} -untrusted "${PKI_web_ca_cert}" "${PKI_web_vhost_cert}" 2>&1)"
verifyStatus=$?
rm -rf "$vtmp"
printf '%s\n' "$verifyOut" >>"$error_log"
if [[ $verifyStatus -ne 0 ]]; then
    # The names were checked against the Web CA before anything was issued
    # (exit 5 above), so a failure here is something else: a broken chain, a
    # wrong root, an expired certificate. Say what openssl said, and put every
    # file back.
    restoreAll
    echo "Failed: The new certificate did not verify: $(printf '%s' "$verifyOut" | tr '\n' ' ' | cut -c1-400) The previous certificate was put back. See $error_log"
    exit 1
fi

# The leaf must carry every requested name. _createWebLeaf() can keep a leaf
# whose stamp matched, and the names are only as good as what is in the file,
# so the subjectAltName is read back and compared. A missing name is a failure,
# never "Applied".
leafSans="$(openssl x509 -noout -ext subjectAltName -in "${PKI_web_vhost_cert}" 2>>"$error_log" | tr ',' '\n' | sed -n 's/^ *DNS: *//p' | tr 'A-Z' 'a-z')"
read -ra wanted <<< "${NET_extra_server_names}"
missing=()
for n in "${wanted[@]}"; do
    grep -qxF "$n" <<<"$leafSans" || missing+=("$n")
done
if [[ ${#missing[@]} -gt 0 ]]; then
    restoreAll
    echo "Failed: the new certificate does not carry ${missing[*]}, so the previous certificate was put back. See $error_log"
    exit 1
fi

# The served chain, then the vhost. The names are the same list in both.
_writeWebChainFiles >>"$error_log" 2>&1
if ! _rewriteVhostNames >>"$error_log" 2>&1; then
    # No FOG managed block: the vhost is not FOG's (--no-vhost). The leaf
    # carries the names; the web server needs no change from here.
    echo "Note: no FOG managed block in ${etcconf}, so the vhost was not changed." >>"$error_log"
    vhostChanged=0
else
    vhostChanged=1
fi

# The web server must accept the files before it is asked to read them.
case ${WEB_server_engine} in
    nginx)
        nginx -t >>"$error_log" 2>&1
        webTest=$?
        ;;
    httpd|apache*)
        webTest=0
        for httpdcandidate in apache2ctl apachectl httpd; do
            if command -v $httpdcandidate >/dev/null 2>&1; then
                $httpdcandidate -t >>"$error_log" 2>&1
                webTest=$?
                break
            fi
        done
        ;;
    *)
        webTest=0
        ;;
esac
if [[ $webTest -ne 0 ]]; then
    restoreAll
    echo "Failed: the web server refused the new configuration, so every file was put back. See $error_log"
    exit 1
fi

# A reload, not a restart: the web server keeps its connections and takes the
# new certificate and names.
if [[ -n ${WEB_server_engine} ]] && ! systemctl reload "${WEB_server_engine}" >>"$error_log" 2>&1; then
    restoreAll
    echo "Failed: the web server did not reload, so every file was put back. See $error_log"
    exit 1
fi

if [[ $vhostChanged -eq 1 ]]; then
    echo "Applied: the web certificate and the vhost carry the server names."
else
    echo "Applied: the web certificate carries the server names. The vhost is not managed by FOG and was not changed."
fi
exit 0
