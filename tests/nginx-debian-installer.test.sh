#!/bin/bash
#
# Guards the nginx installer on Debian/Ubuntu (and Arch, and Fedora's wget).
#
#   tests/nginx-debian-installer.test.sh
#
# An nginx install ran as a user that does not exist, never enabled its vhost,
# and left Debian's default site (no PHP handler, default_server) serving PHP
# source. Fedora 44 has no "wget" package.
#
#   1. apacheuser is www-data on Debian/Ubuntu for nginx as well as Apache, and
#      http on Arch nginx. A value set before config.sh runs is kept.
#   2. The vhost in sites-available/ is linked into sites-enabled/. Only the
#      distro's own default site link is removed. A regular file at
#      sites-enabled/001-fog.conf is moved aside. A second run changes nothing.
#   3. Switching to Apache removes FOG's nginx link, and only that link.
#   4. wget resolves to wget2-wget where "wget" is not available, for the
#      install path and for --list-packages.
#
# The vhost is RENDERED: the real `case ${WEB_server_engine}` block of
# createSSLCA is extracted from functions.sh and run on a scratch tree.
#
# No install, no network, no root.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"

[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT
PASS=0; FAIL=0
ok()    { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad()   { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()    { [[ $1 == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }
has()   { [[ " $1 " == *" $2 "* ]] && ok "$3" || bad "$3 (not in '$1')"; }
hasnt() { [[ " $1 " != *" $2 "* ]] && ok "$3" || bad "$3 (unexpectedly in '$1')"; }

# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1

echo "== 1. the web user =="
# user_of <distro dir> <engine> [preset value]
user_of() {
    ( WEB_server_engine="$2"; OSVersion=24; linuxReleaseName_lower=ubuntu
      [[ -n $3 ]] && apacheuser="$3"
      # shellcheck source=/dev/null
      . "$REPO/lib/$1/config.sh" >/dev/null 2>&1
      echo "$apacheuser" )
}
is "$(user_of ubuntu nginx)" "www-data" "Debian/Ubuntu nginx runs as www-data (there is no nginx user)"
is "$(user_of ubuntu apache2)" "www-data" "Debian/Ubuntu Apache runs as www-data"
is "$(user_of ubuntu nginx custom)" "custom" "Debian/Ubuntu: a preset apacheuser is kept"
is "$(user_of arch nginx)" "http" "Arch nginx runs as http (there is no nginx user)"
is "$(user_of arch nginx custom)" "custom" "Arch: a preset apacheuser is kept"

echo "== 2. the vhost is enabled =="
engine_block=$(sed -n '/^    case \${WEB_server_engine} in$/,/^    esac$/p' "$FUNCS")
[[ -n $engine_block ]] || { echo "ERROR: could not extract the vhost writer from createSSLCA" >&2; exit 1; }
dots() { :; }
errorStat() { :; }
diffconfig() { :; }
linkIfAbsent() { :; }
ip() { :; }
nginx() {
    case $1 in
        -v) echo "nginx version: nginx/1.26.2" >&2 ;;
        -V) echo "configure arguments: --with-http_v2_module" >&2 ;;
    esac
    return 0
}
_pkiZoneDir() { echo "$WORK/pki/$1"; }
mkdir -p "$WORK/pki/web" "$WORK/logs/error_logs"
: > "$WORK/pki/web/dhparam.pem"

# render <etcconf>: writes the nginx vhost to <etcconf>.
render() {
    local WEB_server_engine=nginx WEB_https_redirect=no FOG_os_id="${2:-2}" STORAGE_image_share_path=/images
    local etcconf="$1" phploc="$WORK/php.loc"
    local novhost="" timestamp="1700000000" OSVersion=24
    local fogprogramdir="/opt/fog" WEB_root="/fog/" webrootre="/fog/" webrootbare="fog"
    local WEB_docroot="/var/www/html/" webdirdest="/var/www/html/fog/"
    local BOOT_url_proto="http" NET_fog_server_ip="10.0.0.5" PKI_san_ip_addresses="10.0.0.5"
    local vhostname="fog.example.org" vhostaliases=" 10.0.0.5"
    local PKI_web_vhost_cert="/etc/fog/web.pem" PKI_web_vhost_key="/etc/fog/web.key"
    local PKI_web_chain_file="" sslfullchain="" PKI_agent_ca_bundle=""
    local workingdir="$WORK/logs" version="test" error_log="$WORK/logs/error.log"
    RENDER_OUT="$(_render_eval 2>&1)"
}
_render_eval() { eval "$engine_block"; }

N="$WORK/etc/nginx"
AVAIL="$N/sites-available/001-fog.conf"
ENABLED="$N/sites-enabled/001-fog.conf"
fresh() {
    rm -rf "$WORK/etc" "$WORK/admin"
    mkdir -p "$N/sites-available" "$N/sites-enabled" "$WORK/admin"
    echo "# distro default" > "$N/sites-available/default"
    ln -s "$N/sites-available/default" "$N/sites-enabled/default"
}

fresh
render "$AVAIL"
[[ -L $ENABLED && $(readlink -f "$ENABLED") == "$(readlink -f "$AVAIL")" ]] \
    && ok "the vhost is linked into sites-enabled" || bad "no sites-enabled link to the vhost"
# GH-2529: this looked for fastcgi_pass, which only the maintenance/ location
# emitted in the rendered vhost. That location answers 404 and hands nothing to
# PHP now, so a server_name the vhost always carries is the sign it rendered.
grep -q 'server_name fog.example.org' "$AVAIL" && ok "the vhost was rendered" || bad "the vhost was not rendered"
[[ ! -e $N/sites-enabled/default && ! -L $N/sites-enabled/default ]] \
    && ok "the distro default site link is removed" || bad "the distro default site link is still enabled"
[[ -f $N/sites-available/default ]] && ok "the distro default site file is kept" \
    || bad "the distro default site file was deleted"

echo "== a default that is not the distro's own is kept =="
fresh
rm -f "$N/sites-enabled/default"
echo "# admin site" > "$WORK/admin/site.conf"
ln -s "$WORK/admin/site.conf" "$N/sites-enabled/default"
render "$AVAIL"
[[ -L $N/sites-enabled/default && $(readlink -f "$N/sites-enabled/default") == "$WORK/admin/site.conf" ]] \
    && ok "a default linked to an admin site is kept" || bad "an admin's default link was removed"
[[ $RENDER_OUT == *"Kept $N/sites-enabled/default"* ]] && ok "one line says it was kept" \
    || bad "no line says the default was kept (got '$RENDER_OUT')"
[[ -L $ENABLED ]] && ok "the FOG vhost is still enabled" || bad "the FOG vhost was not enabled"

echo "== a regular file at sites-enabled/001-fog.conf is moved aside =="
fresh
echo "# 1.5 vhost an admin edited" > "$ENABLED"
render "$AVAIL"
[[ -L $ENABLED ]] && ok "the link replaces the file" || bad "sites-enabled/001-fog.conf is not a link"
grep -q "1.5 vhost" "$AVAIL.shadowed.1700000000" 2>/dev/null \
    && ok "the admin's file is kept beside the vhost" || bad "the admin's file was lost"

echo "== a second run changes nothing =="
fresh
render "$AVAIL"
before=$(readlink "$ENABLED")
render "$AVAIL"
[[ -L $ENABLED && $(readlink "$ENABLED") == "$before" ]] && ok "the link is the same after a second run" \
    || bad "the link changed on the second run"
is "$(ls "$N/sites-available" | grep -c shadowed)" "0" "a second run moves nothing aside"
[[ -f $N/sites-available/default ]] && ok "the default site file survives a second run" \
    || bad "the default site file was lost"

echo "== a vhost outside sites-available is not a Debian layout =="
rm -rf "$WORK/etc"; mkdir -p "$WORK/etc/conf.d"
render "$WORK/etc/conf.d/fog.conf"
[[ ! -e $WORK/etc/sites-enabled ]] && ok "no sites-enabled directory is made" || bad "a sites-enabled directory was made"

echo "== 3. switching to Apache =="
fresh
render "$AVAIL"
_dropFogVhostLink "$AVAIL"
[[ ! -e $ENABLED && ! -L $ENABLED ]] && ok "FOG's nginx link is removed" || bad "FOG's nginx link is still there"
[[ -f $AVAIL ]] && ok "the nginx vhost file is kept" || bad "the nginx vhost file was removed"
fresh
echo "# admin" > "$WORK/admin/001-fog.conf"
ln -s "$WORK/admin/001-fog.conf" "$ENABLED"
_dropFogVhostLink "$AVAIL"
[[ -L $ENABLED ]] && ok "a link to something else is kept" || bad "a link to an admin file was removed"
fresh
echo "# admin file" > "$ENABLED"
_dropFogVhostLink "$AVAIL"
[[ -f $ENABLED ]] && ok "a regular file is kept" || bad "a regular file was removed"
# The Apache branch calls it for the nginx site, on Debian/Ubuntu only.
# The Debian/Ubuntu guard block (`if FOG_os_id -eq 2 ... fi`, same indent) that
# holds the Apache a2dissite is cut out by name, so no line offset matters.
apache_guard=$(awk '
    !inb && /^[[:space:]]*if \[\[ \$\{FOG_os_id\} -eq 2 \]\]; then$/ { inb = 1; match($0, /^[[:space:]]*/); ind = substr($0, 1, RLENGTH); buf = "" }
    inb { buf = buf $0 "\n" }
    inb && $0 == ind "fi" { inb = 0; if (buf ~ /a2dissite 001-fog /) { printf "%s", buf; exit } }
' "$FUNCS")
disLine=$(grep -n '^[[:space:]]*a2dissite 001-fog ' <<<"$apache_guard" | head -1 | cut -d: -f1)
callLine=$(grep -n '^[[:space:]]*_dropFogVhostLink /etc/nginx/sites-available/001-fog.conf$' <<<"$apache_guard" | head -1 | cut -d: -f1)
[[ -n $callLine && -n $disLine && $callLine -gt $disLine ]] \
    && ok "the Apache branch drops the nginx link, on Debian/Ubuntu, after a2dissite" \
    || bad "call line '$callLine', a2dissite line '$disLine' (guard block: ${apache_guard:-not found})"

echo "== 3b. switching to nginx =="
# The fake logs to a file: the installer redirects a2dissite's own output, and
# render runs in a subshell.
A2LOG="$WORK/a2dissite.log"
a2dissite() { echo "$*" >> "$A2LOG"; }
APACHE_SITE="$WORK/apache2/sites-enabled/001-fog.conf"
_fogTestApacheSite="$APACHE_SITE"
mkdir -p "$WORK/apache2/sites-enabled"
fresh
echo "# apache fog" > "$APACHE_SITE"
rm -f "$A2LOG"; render "$AVAIL"
is "$(cat "$A2LOG" 2>/dev/null)" "001-fog" "nginx on Debian/Ubuntu disables FOG's Apache site when it is enabled"
fresh
rm -f "$APACHE_SITE" "$A2LOG"; render "$AVAIL"
is "$(cat "$A2LOG" 2>/dev/null)" "" "no Apache site: a2dissite is not run"
fresh
echo "# apache fog" > "$APACHE_SITE"
rm -f "$A2LOG"; render "$AVAIL" 1
is "$(cat "$A2LOG" 2>/dev/null)" "" "not Debian/Ubuntu: a2dissite is not run"
unset _fogTestApacheSite
unset -f a2dissite

echo "== 4. wget =="
AVAILABLE=""
pkgFirstAvailable() {
    local p
    for p in "$@"; do
        [[ " $AVAILABLE " == *" $p "* ]] && { echo "$p"; return 0; }
    done
    return 1
}
AVAILABLE="wget wget2-wget"; is "$(_wgetPackage)" "wget" "wget is chosen when it exists"
AVAILABLE="wget2-wget";      is "$(_wgetPackage)" "wget2-wget" "wget2-wget is chosen when wget does not exist (Fedora 44)"
AVAILABLE="";                is "$(_wgetPackage)" "wget" "neither exists: wget, so the usual skip message follows"
# installPackages resolves each name in its package loop with this helper.
# The `wget)` case arm is cut out by name, up to its `;;`, so no offset matters.
wget_arm=$(awk '/^[[:space:]]+wget\)$/ { inb = 1; next } inb { print } inb && /;;/ { exit }' "$FUNCS")
grep -q 'x=\$(_wgetPackage)' <<<"$wget_arm" \
    && ok "installPackages maps wget with the helper" || bad "installPackages does not map wget with the helper"

list() {  # list <release name> <engine>
    (
        cd "$REPO/bin" || exit 1
        PATH="$WORK/fakebin:$PATH"
        listPackages=1
        error_log="$WORK/list.err"
        fogprogramdir="$WORK/opt"
        fogpriorconfig="$WORK/no-such-fogsettings"
        linuxReleaseName_lower="$1"
        OSVersion=44
        WEB_server_engine="$2"
        listPackages 2>/dev/null
    )
}
mkdir -p "$WORK/fakebin"
printf '#!/bin/sh\nexit 0\n' > "$WORK/fakebin/dnf"
chmod +x "$WORK/fakebin/dnf"
AVAILABLE="wget2-wget"
up=$(list fedora nginx)
has   "$up" "wget2-wget" "--list-packages: Fedora 44 lists wget2-wget"
hasnt "$up" "wget" "--list-packages: ...and not wget"
AVAILABLE="wget"
has   "$(list fedora nginx)" "wget" "--list-packages: wget stays wget where it exists"

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]] || exit 1
exit 0
