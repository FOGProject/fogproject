#!/bin/bash
#
# What an uninstall keeps and removes of FOG's PKI after #2336.
#
#   tests/uninstall-ssl-paths.test.sh
#
# The root certificate used to live in $snapindir/ssl/CA, so --purge-snapins
# deleted it with the snapins, and a plain uninstall kept it there. #2336
# moved it into the PKI tree, $(_pkiRootPath), normally /etc/fog/pki -- and a
# plain uninstall removes /etc/fog. So:
#
#   1. A plain uninstall keeps the whole PKI tree, every CA and key, and
#      removes the rest of /etc/fog. A reinstall picks the same root back up,
#      so every fog-client's pin still holds.
#   2. --purge-snapins keeps the PKI tree.
#   3. --purge-ssl removes the whole PKI tree, keys included, the
#      $fogprogramdir/pki link and any $snapindir/ssl. A reinstall mints a new
#      root, with the tree inside /etc/fog or outside it. (Removing only the
#      certificate would leave the root key, and the reinstall would stop at
#      the guard that refuses to mint over it.)
#
# Runs the real uninstallFOG() on a scratch tree, with --force. It names a few
# system paths outright (/etc/fog, /etc/cron.d/fog_reporting), so `rm` is
# wrapped: a call naming any path outside the scratch tree is refused and
# recorded, never run. uninstallFOG() passes the literal /etc/fog to
# _removeEtcFog(), so that step is driven directly, on the scratch etc/fog.
# The reinstall is the root step of createSSLCA: _resolveSslPath and
# _resolveRootCA, with the records a fresh install starts from.
#
# Needs openssl. No network, no root, no install.
#
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"
UNINST="$REPO/lib/common/uninstall.sh"

[[ -f $FUNCS && -f $UNINST ]] || { echo "ERROR: functions.sh or uninstall.sh not found" >&2; exit 1; }
command -v openssl >/dev/null 2>&1 || { echo "SKIP: openssl is not installed"; exit 0; }

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()  { [[ "$1" == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }
there()   { [[ -e $1 || -L $1 ]] && ok "$2" || bad "$2 (missing: ${1#$WORK/})"; }
gone()    { [[ ! -e $1 && ! -L $1 ]] && ok "$2" || bad "$2 (still there: ${1#$WORK/})"; }

# A PATH stub for systemctl, so the auto-update timer teardown never reaches the
# real one (it can raise a polkit prompt on a desktop). It logs each call.
mkdir -p "$WORK/bin" "$WORK/run-systemd"
printf '#!/bin/sh\necho "$*" >> "%s/systemctl.log"\nexit 0\n' "$WORK" > "$WORK/bin/systemctl"
# The same for exportfs: a plain uninstall applies the exports (#3811).
printf '#!/bin/sh\nexit 0\n' > "$WORK/bin/exportfs"
chmod +x "$WORK/bin/systemctl" "$WORK/bin/exportfs"
PATH="$WORK/bin:$PATH"
autoUpdateSystemdRunDir="$WORK/run-systemd"
autoUpdateUnitDir="$WORK/units"

error_log="$WORK/error.log"
: > "$error_log"

# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1
# shellcheck source=/dev/null
. "$UNINST" >/dev/null 2>&1
dots() { :; }
errorStat() { :; }
_caTrustLayout() { return 1; }
apacheuser="$(id -un)"
sum() { sha256sum < "$1" 2>/dev/null; }
# Anything outside the scratch tree is refused, the whole call with it.
rm() {
    local a
    for a in "$@"; do
        case $a in
            -*) ;;
            "$WORK"/*) ;;
            *) echo "refused: rm $*" >> "$WORK/refused.log"; return 0 ;;
        esac
    done
    command rm "$@"
}

# A migrated server, the way createSSLCA leaves it after #2336. $2 is the PKI
# tree; the default is $t/etc/fog/pki, the real layout.
newserver() {
    T="$WORK/$1"
    fogprogramdir="$T/opt/fog"
    PKI_root_dir="${2:-$T/etc/fog/pki}"
    ETC="$T/etc/fog"
    snapindir="$fogprogramdir/snapins"
    PKI_client_cert_dir="$fogprogramdir/pki/client"
    PKI_root_ca_cert=""
    PKI_root_ca_key=""
    servicedst="$T/opt/fog/service"
    servicelogs="$T/opt/fog/log"
    WEB_docroot="$T/var/www/"
    webdirdest="$T/var/www/fog/"
    STORAGE_image_share_path="$T/images"
    DB_backup_path="$T/no-backups"
    serviceList=""
    systemctl="no"
    initdpath="$T/init.d"
    etcconf=""
    nfsconfig=""; ftpconfig=""; dhcpconfig=""; tftpdirdst=""
    dnsmasqservice=""; dnsmasqconfig=""; dnsmasqunit=""; dnsmasqinit=""; dnsmasqleasedir=""
    uninstallforce=1
    uninstalldryrun=0
    purgedb=0; purgeimages=0; purgesnapins=0; purgessl=0; purgeuser=0
    recreateCA=""
    timestamp="test"
    ROOT="$PKI_root_dir/root/ca"
    LEAF="$PKI_root_dir/client/leaf"
    mkdir -p "$ROOT" "$LEAF" "$PKI_root_dir/web/ca" "$snapindir/a-snapin" "$servicedst" \
        "$webdirdest" "$ETC/other"
    ln -s "$PKI_root_dir" "$fogprogramdir/pki"
    openssl req -x509 -new -nodes -newkey rsa:2048 -days 1 -subj "/CN=FOG Server CA" \
        -addext "basicConstraints=critical,CA:TRUE" -addext "keyUsage=critical,keyCertSign,cRLSign" \
        -keyout "$ROOT/.fogCA.key" -out "$ROOT/.fogCA.pem" >>"$error_log" 2>&1
    echo 1001 > "$ROOT/.fogCA.srl"
    echo "[ req ]" > "$ROOT/root.cnf"
    echo key > "$LEAF/.srvprivate.key"
    echo crt > "$LEAF/.srvpublic.crt"
    echo webkey > "$PKI_root_dir/web/ca/.fogWebCA.key"
    ln -s "$LEAF/.srvprivate.key" "$PKI_root_dir/client/.srvprivate.key"
    ln -s "$LEAF/.srvpublic.crt" "$PKI_root_dir/client/.srvpublic.crt"
    echo "fog.conf" > "$ETC/fog.conf"
    echo "other" > "$ETC/other/file"
    echo "a snapin" > "$snapindir/a-snapin/setup.exe"
    echo "# fixture" > "$fogprogramdir/.fogsettings"
    rootsum=$(sum "$ROOT/.fogCA.pem")
    keysum=$(sum "$ROOT/.fogCA.key")
}
# The root step of a reinstall, from the records a fresh install starts with
# (uninstall removed .fogsettings). In a subshell: the orphan-key guard exits.
reinstall() {
    ( PKI_root_ca_cert=""; PKI_root_ca_key=""; PKI_client_cert_dir=""; recreateCA=""
      _resolveSslPath; _resolveRootCA ) > "$WORK/reinstall.out" 2>&1
    rc=$?
}

echo "uninstall ssl paths:"

# --- 1. a plain uninstall keeps the PKI tree ---------------------------------
newserver plain
# The code folder of the root services holds the database password (#3929).
mkdir -p "$fogprogramdir/lib/web/commons" "$servicedst/etc"
echo "a password" > "$fogprogramdir/lib/web/commons/config"
echo "<?php" > "$servicedst/etc/config.php"
( uninstallFOG ) > "$WORK/plain.out" 2>&1
gone "$fogprogramdir/lib/web" "plain: the code folder of the root services is removed"
gone "$servicedst/etc/config.php" "plain: ...and the config.php that names it"
grep -qF "$fogprogramdir/lib/web" "$WORK/plain.out" \
    && ok "plain: ...and the plan names it" || bad "plain: the plan does not name the code folder"
_removeEtcFog "$ETC"
there "$ROOT/.fogCA.pem" "plain: the root certificate is kept"
is "$(sum "$ROOT/.fogCA.pem")" "$rootsum" "plain: ...with the same bytes"
is "$(sum "$ROOT/.fogCA.key")" "$keysum" "plain: the root key is kept, the same bytes"
there "$LEAF/.srvprivate.key" "plain: the client leaf key is kept"
there "$PKI_root_dir/web/ca/.fogWebCA.key" "plain: the Web CA key is kept"
gone "$ETC/fog.conf" "plain: the rest of /etc/fog is removed (a file)"
gone "$ETC/other" "plain: the rest of /etc/fog is removed (a directory)"
there "$fogprogramdir/pki" "plain: the \$fogprogramdir/pki link is kept"
grep -q "PKI tree in $PKI_root_dir .*KEPT" "$WORK/plain.out" \
    && ok "plain: the plan says the PKI tree is kept" \
    || bad "plain: the plan does not say the PKI tree is kept"
grep -q "The PKI tree in $PKI_root_dir, every CA certificate and key, was kept" "$WORK/plain.out" \
    && ok "plain: the summary says the PKI tree was kept" \
    || bad "plain: the summary does not say the PKI tree was kept"
reinstall
is "$rc" "0" "plain, reinstall: the root step completes"
is "$(sum "$ROOT/.fogCA.pem")" "$rootsum" "plain, reinstall: the same root, so the pin holds"
is "$(sum "$ROOT/.fogCA.key")" "$keysum" "plain, reinstall: the same root key"

# --- 2. --purge-snapins keeps the PKI tree -----------------------------------
newserver snapins
purgesnapins=1
( uninstallFOG ) > "$WORK/snapins.out" 2>&1
gone "$snapindir" "--purge-snapins: the snapin folder is removed"
is "$(sum "$ROOT/.fogCA.pem")" "$rootsum" "--purge-snapins: the root certificate is kept"
is "$(sum "$ROOT/.fogCA.key")" "$keysum" "--purge-snapins: the root key is kept"
there "$PKI_root_dir/client/.srvprivate.key" "--purge-snapins: the client compat link is kept"

# --- 3. --purge-ssl removes the PKI tree ------------------------------------
newserver ssl
purgessl=1
mkdir -p "$snapindir/ssl/CA"
echo old > "$snapindir/ssl/CA/.fogCA.pem"
( uninstallFOG ) > "$WORK/ssl.out" 2>&1
gone "$PKI_root_dir" "--purge-ssl: the PKI tree is removed, keys included"
gone "$fogprogramdir/pki" "--purge-ssl: the \$fogprogramdir/pki link is removed"
gone "$snapindir/ssl" "--purge-ssl: a leftover \$snapindir/ssl is removed"
there "$snapindir/a-snapin/setup.exe" "--purge-ssl: the snapins stay"
grep -q "PKI tree in $PKI_root_dir .*DELETED" "$WORK/ssl.out" \
    && ok "--purge-ssl: the plan says the PKI tree is deleted" \
    || bad "--purge-ssl: the plan does not say the PKI tree is deleted"
reinstall
is "$rc" "0" "--purge-ssl, reinstall: the root step completes"
[[ -f $ROOT/.fogCA.pem && $(sum "$ROOT/.fogCA.pem") != "$rootsum" ]] \
    && ok "--purge-ssl, reinstall: a new root is minted" \
    || bad "--purge-ssl, reinstall: no new root"

# --- 4. --purge-ssl with the PKI tree outside /etc/fog ----------------------
newserver outside "$WORK/outside/srv/pki"
purgessl=1
( uninstallFOG ) > "$WORK/outside.out" 2>&1
gone "$PKI_root_dir" "outside, --purge-ssl: the PKI tree is removed, keys included"
reinstall
is "$rc" "0" "outside, --purge-ssl, reinstall: the root step completes"
[[ -f $ROOT/.fogCA.pem && $(sum "$ROOT/.fogCA.pem") != "$rootsum" ]] \
    && ok "outside, --purge-ssl, reinstall: a new root is minted" \
    || bad "outside, --purge-ssl, reinstall: no new root ($(head -3 "$WORK/reinstall.out"))"

# --- 5. the PKI tree IS /etc/fog ---------------------------------------------
newserver etcistree "$WORK/etcistree/etc/fog"
_pkiTreeInEtcFog "$ETC"
is "$?" "2" "tree is /etc/fog: the shared predicate says equal"
_removeEtcFog "$ETC"
is "$(sum "$ROOT/.fogCA.pem")" "$rootsum" "tree is /etc/fog: the root certificate is kept"
is "$(sum "$ROOT/.fogCA.key")" "$keysum" "tree is /etc/fog: the root key is kept"
there "$ETC/fog.conf" "tree is /etc/fog: nothing in it is removed"

# --- 6. --purge-ssl refuses a path that is not a PKI tree --------------------
# Each case: the guard refuses, nothing is removed, and no rm is even tried.
# CDIR_ANCESTOR is a -c/--ssl-path directory that holds $fogprogramdir: the
# late check in _purgeSslCA itself, behind the preflight in uninstallFOG.
for bad_tree in / /etc FOGPROGRAMDIR NOROOT CDIR_ANCESTOR; do
    newserver "refuse-${bad_tree//\//_}"
    mkdir -p "$snapindir/ssl"
    case $bad_tree in
        FOGPROGRAMDIR) PKI_root_dir="$fogprogramdir" ;;
        NOROOT) PKI_root_dir="$T/srv/empty"; mkdir -p "$PKI_root_dir/somedir" ;;
        CDIR_ANCESTOR) PKI_client_cert_dir="$T/opt" ;;
        *) PKI_root_dir="$bad_tree" ;;
    esac
    refusedBefore=$(cat "$WORK/refused.log" 2>/dev/null | wc -l)
    _purgeSslCA > "$WORK/refuse.out" 2>&1
    rc=$?
    [[ $rc -ne 0 ]] && ok "refuse $bad_tree: --purge-ssl returns non-zero" \
        || bad "refuse $bad_tree: --purge-ssl returned 0"
    grep -q "Refusing to remove" "$WORK/refuse.out" && ok "refuse $bad_tree: ...and says why" \
        || bad "refuse $bad_tree: no refusal line ($(cat "$WORK/refuse.out"))"
    is "$(cat "$WORK/refused.log" 2>/dev/null | wc -l)" "$refusedBefore" \
        "refuse $bad_tree: no rm outside the scratch tree was tried"
    there "$fogprogramdir/.fogsettings" "refuse $bad_tree: \$fogprogramdir is untouched"
    there "$snapindir/ssl" "refuse $bad_tree: \$snapindir/ssl is untouched"
    there "$T/etc/fog/pki/root/ca/.fogCA.key" "refuse $bad_tree: the real tree is untouched"
done

# --- 6b. a -c/--ssl-path --purge-ssl must not remove, refused up front ------
# The whole uninstall stops at the plan, before anything is removed: the web
# files, the program files and the PKI tree stay, and no rm is tried, so the
# real /etc/fog is never reached either.
for bad_c in /etc / FOGPROGRAMDIR CDIR_ANCESTOR; do
    newserver "refusec-${bad_c//\//_}"
    purgessl=1
    case $bad_c in
        FOGPROGRAMDIR) PKI_client_cert_dir="$fogprogramdir" ;;
        CDIR_ANCESTOR) PKI_client_cert_dir="$T/opt" ;;
        *) PKI_client_cert_dir="$bad_c" ;;
    esac
    refusedBefore=$(cat "$WORK/refused.log" 2>/dev/null | wc -l)
    ( uninstallFOG ) > "$WORK/refusec.out" 2>&1
    rc=$?
    [[ $rc -ne 0 ]] && ok "-c $bad_c: the uninstall stops non-zero" \
        || bad "-c $bad_c: the uninstall returned 0"
    grep -q "Refusing to remove" "$WORK/refusec.out" && ok "-c $bad_c: ...and says why" \
        || bad "-c $bad_c: no refusal line"
    grep -q "nothing was changed" "$WORK/refusec.out" && ok "-c $bad_c: ...and that nothing changed" \
        || bad "-c $bad_c: does not say nothing changed"
    is "$(cat "$WORK/refused.log" 2>/dev/null | wc -l)" "$refusedBefore" \
        "-c $bad_c: no rm outside the scratch tree was tried (/etc/fog included)"
    there "$webdirdest" "-c $bad_c: the web files are in place"
    there "$servicedst" "-c $bad_c: the program files are in place"
    there "$ROOT/.fogCA.key" "-c $bad_c: the PKI tree is in place"
done

# --- 7. a real, unmigrated $fogprogramdir/pki -------------------------------
newserver unmigrated
command rm -f "$fogprogramdir/pki"
mkdir -p "$fogprogramdir/pki/root/ca"
openssl req -x509 -new -nodes -newkey rsa:2048 -days 1 -subj "/CN=Old Root" \
    -addext "basicConstraints=critical,CA:TRUE" -addext "keyUsage=critical,keyCertSign,cRLSign" \
    -keyout "$fogprogramdir/pki/root/ca/.fogCA.key" -out "$fogprogramdir/pki/root/ca/.fogCA.pem" \
    >>"$error_log" 2>&1
oldsum=$(sum "$fogprogramdir/pki/root/ca/.fogCA.pem")
purgessl=1
( uninstallFOG ) > "$WORK/unmigrated.out" 2>&1
gone "$fogprogramdir/pki" "unmigrated: --purge-ssl removes the real \$fogprogramdir/pki"
gone "$PKI_root_dir" "unmigrated: ...and the PKI tree"
reinstall
is "$rc" "0" "unmigrated, reinstall: the root step completes"
newsum=$(sum "$ROOT/.fogCA.pem")
[[ -n $newsum && $newsum != "$oldsum" && $newsum != "$rootsum" ]] \
    && ok "unmigrated, reinstall: a new root is minted, not the old one" \
    || bad "unmigrated, reinstall: the old root came back or none was minted"

# --- 7b. the nginx site link the installer made (Debian/Ubuntu) --------------
# _enableNginxSite links sites-available/001-fog.conf into sites-enabled/.
# Uninstall removes the vhost, so it must remove that link too, and only that
# link. --dry-run lists it.
a2dissite() { :; }
newserver nginxsite
etcconf="$T/etc/nginx/sites-available/001-fog.conf"
mkdir -p "$T/etc/nginx/sites-available" "$T/etc/nginx/sites-enabled"
echo "# fog vhost" > "$etcconf"
echo "# admin vhost" > "$T/etc/nginx/sites-available/admin.conf"
ln -s "$etcconf" "$T/etc/nginx/sites-enabled/001-fog.conf"
ln -s "$T/etc/nginx/sites-available/admin.conf" "$T/etc/nginx/sites-enabled/admin.conf"
uninstalldryrun=1
( uninstallFOG ) > "$WORK/nginxdry.out" 2>&1
uninstalldryrun=0
grep -q "etc/nginx/sites-enabled/001-fog.conf" "$WORK/nginxdry.out" \
    && ok "nginx site: --dry-run lists the sites-enabled link" \
    || bad "nginx site: --dry-run does not list the sites-enabled link"
there "$T/etc/nginx/sites-enabled/001-fog.conf" "nginx site: --dry-run removes nothing"
( uninstallFOG ) > "$WORK/nginxsite.out" 2>&1
gone "$etcconf" "nginx site: the vhost is removed"
gone "$T/etc/nginx/sites-enabled/001-fog.conf" "nginx site: the sites-enabled link is removed, no dangling link"
there "$T/etc/nginx/sites-enabled/admin.conf" "nginx site: another site's link is kept"

# --- 7c. the auto-update timer teardown follows $systemctl -------------------
# systemctl=no (OpenRC, SysV): the uninstaller must not call systemctl at all.
# systemctl=yes: it disables the timer, here through the stub.
newserver timerno
: > "$WORK/systemctl.log"
( uninstallFOG ) > "$WORK/timerno.out" 2>&1
is "$(cat "$WORK/systemctl.log")" "" "timer: systemctl=no never calls systemctl"
newserver timeryes
systemctl="yes"
: > "$WORK/systemctl.log"
( uninstallFOG ) > "$WORK/timeryes.out" 2>&1
grep -q "disable --now fog-update.timer" "$WORK/systemctl.log" \
    && ok "timer: systemctl=yes disables the timer (through the stub)" \
    || bad "timer: systemctl=yes did not disable the timer"

# --- 8. the sandbox held ----------------------------------------------------
if [[ -s $WORK/refused.log ]]; then
    ok "the rm wrapper refused the system paths ($(wc -l < "$WORK/refused.log") calls)"
else
    bad "the rm wrapper refused nothing, so it may not have been in force"
fi

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]] || exit 1
exit 0
