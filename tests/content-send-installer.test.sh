#!/bin/bash
#
# Guards the installer half of the send path (#2504, ADR 0046 step 1).
#
#   tests/content-send-installer.test.sh
#
# FOG\Net\ContentSender hands a file under the image store to the web server.
# It works only when the installer wrote both halves, and a missing half shows
# no error at install time: PHP just sees no FOG_SEND_HEADER and refuses.
#
#   nginx   every PHP location passes FOG_SEND_HEADER and FOG_SEND_ROOT, and
#           every server block has the `internal` /fog-internal-images/
#           location. An X-Accel-Redirect stays in the server block that ran
#           PHP, so a block without the location answers 404.
#   Apache  every <VirtualHost> has the <IfModule xsendfile_module> block,
#           and Debian/Ubuntu runs `a2enmod xsendfile`.
#   packages  an Apache install lists the module package, on a fresh install
#           and on an upgrade that reuses a saved FOG_packages. An nginx
#           install does not.
#
# The vhosts are RENDERED: the real `case ${WEB_server_engine}` block of
# createSSLCA is extracted from functions.sh and run against stubs for the web
# server binaries, so the assertions read the config an install writes, not
# the source text. The package lists come from the real listPackages().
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
# No test may read or write the NFS state of the box that runs it.
_nfsEtab() { :; }
_nfsRefreshMarker() { echo "$WORK/pending.$1"; }
# The table of an NFS server that has each line of the exports files.
exportsTable() { grep -hv '^#' "$nfsconfig" "${nfsfogexports%/*}"/*.exports 2>/dev/null; return 0; }

# The vhost writer, as createSSLCA runs it.
engine_block=$(sed -n '/^    case \${WEB_server_engine} in$/,/^    esac$/p' "$FUNCS")
[[ -n $engine_block ]] || { echo "ERROR: could not extract the vhost writer from createSSLCA" >&2; exit 1; }

# Stubs for everything outside the config text.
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
a2enmod() { echo "$*" >> "$WORK/a2enmod.calls"; }
a2ensite() { :; }
a2dissite() { :; }
apache2ctl() { return 0; }
_pkiZoneDir() { echo "$WORK/pki/$1"; }
mkdir -p "$WORK/pki/web" "$WORK/logs/error_logs"
: > "$WORK/pki/web/dhparam.pem"

# render <engine> <redirect yes|no> <os id> <store path>
# Writes the vhost to $WORK/out/<engine>-<redirect>.conf and, for nginx, the
# shared PHP location to $WORK/out/php.loc.
render() {
    local WEB_server_engine="$1" WEB_https_redirect="$2" FOG_os_id="$3" STORAGE_image_share_path="$4"
    local out="$WORK/out"
    rm -rf "$out"; mkdir -p "$out"
    local etcconf="$out/fog.conf" phploc="$out/php.loc"
    local novhost="" timestamp="1700000000" OSVersion=24
    local fogprogramdir="/opt/fog" WEB_root="/fog/" webrootre="/fog/" webrootbare="fog"
    local WEB_docroot="/var/www/html/" webdirdest="/var/www/html/fog/"
    local BOOT_url_proto="http" NET_fog_server_ip="10.0.0.5" PKI_san_ip_addresses="10.0.0.5"
    local vhostname="fog.example.org" vhostaliases=" 10.0.0.5"
    local PKI_web_vhost_cert="/etc/fog/web.pem" PKI_web_vhost_key="/etc/fog/web.key"
    local PKI_web_chain_file="" sslfullchain="" PKI_agent_ca_bundle=""
    local workingdir="$WORK/logs" version="test" error_log="$WORK/logs/error.log"
    : > "$WORK/a2enmod.calls"
    _render_eval > "$out/render.log" 2>&1
    RENDERED="$(cat "$etcconf")"
    PHPLOC="$(cat "$phploc" 2>/dev/null)"
}
# A function, so the block's `local` lines are legal.
_render_eval() { eval "$engine_block"; }

# count <text> <fixed string>
count() { grep -cF -- "$2" <<< "$1"; }

# Splits a rendered nginx config into its top-level server blocks, one file
# each, and echoes the count.
nginx_blocks() {
    rm -f "$WORK"/blk.*
    awk -v dir="$WORK" '
        /^server \{/ { n++; f = dir "/blk." n }
        n { print > f }
        END { print n + 0 }
    ' <<< "$1"
}

for redirect in no yes; do
    echo "== nginx, redirect=$redirect =="
    render nginx "$redirect" 1 /images
    php="$RENDERED"$'\n'"$PHPLOC"
    nb=$(nginx_blocks "$RENDERED")
    is "$nb" "2" "nginx/$redirect: two server blocks are written (:80 and :443)"
    for i in $(seq 1 "$nb"); do
        blk=$(cat "$WORK/blk.$i")
        listen=$(grep -m1 -oE 'listen [^;]*' <<< "$blk")
        is "$(count "$blk" 'location ^~ /fog-internal-images/ {')" "1" \
            "nginx/$redirect: '$listen' has the internal image location once"
        internal=$(sed -n '/location ^~ \/fog-internal-images\/ {/,/}/p' <<< "$blk")
        is "$(count "$internal" '        internal;')" "1" "nginx/$redirect: '$listen' location is internal"
        is "$(count "$internal" '        alias /images/;')" "1" "nginx/$redirect: '$listen' location aliases the store"
    done
    # Every PHP location the installer writes goes through emitNginxPhpBody,
    # so every fastcgi_pass must carry both values.
    passes=$(count "$php" 'fastcgi_pass 127.0.0.1:9000;')
    [[ $passes -ge 1 ]] && ok "nginx/$redirect: there are PHP locations ($passes)" \
        || bad "nginx/$redirect: no PHP location rendered"
    is "$(count "$php" 'fastcgi_param FOG_SEND_HEADER X-Accel-Redirect;')" "$passes" \
        "nginx/$redirect: every PHP location passes FOG_SEND_HEADER"
    is "$(count "$php" 'fastcgi_param FOG_SEND_ROOT /images;')" "$passes" \
        "nginx/$redirect: every PHP location passes FOG_SEND_ROOT"
    # Two locations: service/content.php (its own 40m body cap, #3028) and
    # the generic \.php$ one.
    is "$(count "$PHPLOC" 'fastcgi_param FOG_SEND_HEADER X-Accel-Redirect;')" "2" \
        "nginx/$redirect: the shared php.loc passes FOG_SEND_HEADER"
    is "$(count "$PHPLOC" 'client_max_body_size 40m;')" "1" \
        "nginx/$redirect: only the content.php location carries the 40m body cap"
    # nginx cuts a FastCGI reply at 60 s, and the schema POST runs longer.
    is "$(count "$php" 'fastcgi_read_timeout 600;')" "$passes" \
        "nginx/$redirect: every PHP location waits up to 600 s for PHP"
    # No distro ships /var/lib/nginx/html/50x.html, so error_page turned a
    # 504 into a 404 and hid the real status.
    is "$(count "$RENDERED" 'error_page')" "0" "nginx/$redirect: no error_page (it hid a 504 as a 404)"
    is "$(count "$RENDERED" '50x')" "0" "nginx/$redirect: no 50x.html reference"
done

echo "== nginx, the store path is normalized =="
render nginx no 1 /images/
has "$(grep -F 'fastcgi_param FOG_SEND_ROOT' <<< "$PHPLOC")" "/images;" "a trailing slash is dropped from FOG_SEND_ROOT"
is "$(count "$RENDERED" 'alias /images/;')" "2" "a trailing slash is not doubled in the alias"
render nginx no 1 ""
is "$(count "$RENDERED$PHPLOC" 'FOG_SEND')" "0" "no store path: no send values (nginx would reject an empty fastcgi_param)"
is "$(count "$RENDERED" 'fog-internal-images')" "0" "no store path: no internal location"
render nginx no 1 /
is "$(count "$RENDERED$PHPLOC" 'FOG_SEND')" "0" "a store of /: no send values"
is "$(count "$RENDERED" 'fog-internal-images')" "0" "a store of /: the filesystem is not aliased"

for redirect in no yes; do
    for osid in 1 2; do
        echo "== Apache, redirect=$redirect, os id $osid =="
        render apache2 "$redirect" "$osid" /images
        vh=$(count "$RENDERED" '<VirtualHost')
        is "$vh" "2" "apache/$redirect/$osid: two vhosts are written (:80 and :443)"
        # Each vhost, from its opening tag to its closing one.
        for i in $(seq 1 "$vh"); do
            blk=$(awk -v want="$i" '/^<VirtualHost/ { n++ } n == want { print } /^<\/VirtualHost>/ && n == want { exit }' <<< "$RENDERED")
            tag=$(head -1 <<< "$blk")
            sendblk=$(sed -n '/<IfModule xsendfile_module>/,/<\/IfModule>/p' <<< "$blk")
            is "$(count "$blk" '<IfModule xsendfile_module>')" "1" "apache/$redirect/$osid: $tag has the xsendfile block once"
            is "$(count "$sendblk" '        XSendFile On')" "1" "apache/$redirect/$osid: $tag turns XSendFile on"
            is "$(count "$sendblk" '        XSendFilePath /images')" "1" "apache/$redirect/$osid: $tag allows the store"
            is "$(count "$sendblk" '        SetEnv FOG_SEND_HEADER X-Sendfile')" "1" "apache/$redirect/$osid: $tag sets FOG_SEND_HEADER"
            is "$(count "$sendblk" '        SetEnv FOG_SEND_ROOT /images')" "1" "apache/$redirect/$osid: $tag sets FOG_SEND_ROOT"
            is "$(count "$sendblk" '    </IfModule>')" "1" "apache/$redirect/$osid: $tag closes the guard"
            # The 40 MiB cap of a capture upload (#3028) is on the content.php
            # URL only, not on the vhost.
            capblk=$(sed -n '/<LocationMatch "\^.*service\/content\\.php\$">/,/<\/LocationMatch>/p' <<< "$blk")
            is "$(count "$capblk" '        LimitRequestBody 41943040')" "1" "apache/$redirect/$osid: $tag caps content.php at 40 MiB"
            is "$(count "$blk" 'LimitRequestBody 41943040')" "1" "apache/$redirect/$osid: $tag has the 40 MiB cap once"
        done
        a2=$(cat "$WORK/a2enmod.calls")
        if [[ $osid == 2 ]]; then
            grep -qx xsendfile <<< "$a2" && ok "apache/$redirect/$osid: Debian/Ubuntu enables the module" \
                || bad "apache/$redirect/$osid: Debian/Ubuntu never runs 'a2enmod xsendfile'"
        else
            is "$a2" "" "apache/$redirect/$osid: no a2enmod off Debian/Ubuntu"
        fi
    done
done
render apache2 no 2 ""
is "$(count "$RENDERED" 'xsendfile')" "0" "apache: no store path, no xsendfile block"

echo "== packages: the real listPackages() =="
# list <fogsettings or ''> <release name> <engine for a fresh install>
# A saved .fogsettings is the upgrade: listPackages reuses its FOG_packages.
# No .fogsettings is a fresh install: the distro config.sh list is used.
list() {
    (
        cd "$REPO/bin" || exit 1
        # lib/redhat/config.sh exits when it finds no dnf or yum, and the CI
        # runner is Ubuntu. A no-op dnf on PATH lets the Red Hat cases run
        # anywhere; listPackages only reads the lists, it never calls it.
        PATH="$WORK/fakebin:$PATH"
        listPackages=1
        error_log="$WORK/list.err"
        fogprogramdir="$WORK/opt"
        fogpriorconfig="${1:-$WORK/no-such-fogsettings}"
        linuxReleaseName_lower="$2"
        OSVersion=24
        [[ -n $3 ]] && WEB_server_engine="$3"
        listPackages 2>/dev/null
    )
}
mkdir -p "$WORK/fakebin"
printf '#!/bin/sh\nexit 0\n' > "$WORK/fakebin/dnf"
chmod +x "$WORK/fakebin/dnf"
saved() {  # saved <os id> <engine> <packages>
    printf "FOG_os_id='%s'\nWEB_server_engine='%s'\nFOG_packages='%s'\n" "$1" "$2" "$3" > "$WORK/fogsettings"
    echo "$WORK/fogsettings"
}

has   "$(list '' ubuntu '')" "libapache2-mod-xsendfile" "fresh Ubuntu (Apache by default): libapache2-mod-xsendfile"
hasnt "$(list '' ubuntu nginx)" "libapache2-mod-xsendfile" "fresh Ubuntu on nginx: no module package"
has   "$(list '' fedora '')" "mod_xsendfile" "fresh Fedora (httpd by default): mod_xsendfile"
has   "$(list '' rocky '')" "mod_xsendfile" "fresh Rocky (httpd, EPEL): mod_xsendfile"
hasnt "$(list '' fedora nginx)" "mod_xsendfile" "fresh Fedora on nginx: no module package"
has   "$(list '' mageia '')" "apache-mod_xsendfile" "fresh Mageia: apache-mod_xsendfile"

up=$(list "$(saved 2 apache2 'apache2 php-fpm curl')" ubuntu '')
has   "$up" "libapache2-mod-xsendfile" "Ubuntu upgrade, saved list without it: added"
up=$(list "$(saved 1 httpd 'httpd php-fpm curl')" rocky '')
has   "$up" "mod_xsendfile" "Rocky upgrade, saved list without it: added"
up=$(list "$(saved 1 nginx 'nginx php-fpm curl')" fedora '')
hasnt "$up" "mod_xsendfile" "Fedora nginx upgrade: not added"
up=$(list "$(saved 1 nginx 'nginx php-fpm mod_xsendfile curl')" fedora '')
hasnt "$up" "mod_xsendfile" "Fedora nginx upgrade: a copy an earlier Apache install saved is dropped"
up=$(list "$(saved 2 apache2 'apache2 libapache2-mod-xsendfile curl')" ubuntu '')
is "$(tr ' ' '\n' <<< "$up" | grep -cx libapache2-mod-xsendfile)" "1" "Ubuntu upgrade, already saved: listed once"
up=$(list "$(saved 4 nginx 'nginx php-fpm curl')" arch '')
hasnt "$up" "xsendfile" "Arch: no module package"

echo "== packages: installPackages adds it on every run =="
# listPackages above proves the helper's rule end to end. installPackages is
# the function an install runs, and it is too entangled with the package
# manager to drive here, so pin that it calls the same helper.
calls=$(grep -nE '^[[:space:]]+_addSendFilePackage[[:space:]]*$' "$FUNCS" | cut -d: -f1)
owners=""
for line in $calls; do
    owners+="$(head -n "$line" "$FUNCS" | grep -E '^[A-Za-z_][A-Za-z0-9_]*\(\) *\{' | tail -1 | cut -d'(' -f1) "
done
is "$owners" "listPackages installPackages " "the helper is called by listPackages and installPackages"

echo "== additional storage pools =="
SVC_user=$(id -un)
plan=$'42\t/second pool\n39\t/third'
printf '/admin *(ro,fsid=2)\n' > "$WORK/admin.exports"
renderStoragePoolExports "$plan" "$WORK/pools.exports" "$WORK/admin.exports" > "$WORK/pools.exports.new"
mv "$WORK/pools.exports.new" "$WORK/pools.exports"
is "$(grep -cF '/second\040pool *(ro,' "$WORK/pools.exports")" 1 'pool root is a readable export'
is "$(grep -cF '/second\040pool/dev *(rw,' "$WORK/pools.exports")" 1 'dev is a writable export'
is "$(grep -cF 'fsid=3)' "$WORK/pools.exports")" 1 'new ID leaves the admin export ID alone'
renderStoragePoolExports "$plan" "$WORK/pools.exports" "$WORK/admin.exports" > "$WORK/pools.exports.new"
cmp -s "$WORK/pools.exports" "$WORK/pools.exports.new" && ok 'repeat provisioning preserves IDs' || bad 'repeat provisioning changed IDs'
(
    findmnt() {
        case "$5" in
            '/second pool'|'/second pool/dev') printf '/\n' ;;
            /third|/third/dev) printf '/third\n' ;;
            *) return 1 ;;
        esac
    }
    _guardStoragePoolMounts=yes renderStoragePoolExports "$plan" "$WORK/pools.exports" "$WORK/admin.exports" > "$WORK/guarded.exports" &&
        [[ $(grep -cF 'mountpoint=/,' "$WORK/guarded.exports") == 2 ]] &&
        [[ $(grep -cF 'mountpoint=/third,' "$WORK/guarded.exports") == 2 ]] &&
        cmp <(sed 's/,mountpoint=[^,]*//' "$WORK/guarded.exports") "$WORK/pools.exports"
) && ok 'guarded exports use the backing mount for both rows and preserve IDs' || bad 'mount guards changed paths or IDs'
(
    _rootControlledDir() { [[ -d $1 ]]; }
    findmnt() { printf '/second pool\n'; }
    key=$(printf '/second pool' | sha256sum)
    guard="$WORK/guard-links/${key%% *}"
    spacedPlan=$'42\t/second pool/nested'
    _guardStoragePoolMounts=yes _storagePoolMountGuardDir="$WORK/guard-links" \
        renderStoragePoolExports "$spacedPlan" "$WORK/none.exports" > "$WORK/spaced-guard.exports" &&
        [[ $(readlink -- "$guard") == '/second pool' ]] &&
        [[ $(grep -cF "mountpoint=$guard/.," "$WORK/spaced-guard.exports") == 2 ]] &&
        _guardStoragePoolMounts=yes _storagePoolMountGuardDir="$WORK/guard-links" \
        renderStoragePoolExports "$spacedPlan" "$WORK/spaced-guard.exports" > "$WORK/spaced-repeat.exports" &&
        cmp -s "$WORK/spaced-guard.exports" "$WORK/spaced-repeat.exports"
) && ok 'spaced mount paths use a stable guard while preserving export paths and IDs' || bad 'a spaced mount path did not get a stable guard'
(
    # A bind mount from the disk of its parent folder. mountd takes it for a
    # plain folder and would refuse the pool.
    mkdir -p "$WORK/bound/dev"
    findmnt() { printf '%s\n' "$WORK/bound"; }
    _guardStoragePoolMounts=yes renderStoragePoolExports $'42\t'"$WORK/bound" "$WORK/none.exports" > "$WORK/bound.exports" &&
        [[ $(grep -c "^$WORK/bound" "$WORK/bound.exports") == 2 ]] &&
        ! grep -q 'mountpoint=' "$WORK/bound.exports"
) && ok 'a bind mount from the same disk keeps its export, with no mount guard' || bad 'a bind mount from the same disk got a guard that mountd refuses'
(
    storagePoolSkips=()
    findmnt() {
        case "$5" in
            '/second pool'|'/second pool/dev') printf '/second pool\n' ;;
            /third|/third/dev) printf '/third\n' ;;
        esac
    }
    _guardStoragePoolMounts=yes renderStoragePoolExports "$plan" "$WORK/pools.exports" "$WORK/admin.exports" > "$WORK/refused-guard.exports" &&
        [[ ${storagePoolSkips[42]} == *'mount point cannot be used'* ]] &&
        ! grep -q '^/second' "$WORK/refused-guard.exports" &&
        [[ $(grep -cF '# Reserved: /second\040pool' "$WORK/refused-guard.exports") == 2 ]] &&
        [[ $(grep -c '^/third' "$WORK/refused-guard.exports") == 2 ]]
) && ok 'unsafe mount option skips only its pool and reserves its IDs' || bad 'an unsafe mount option was accepted'
# A file that is cut short must not replace the old one, which has the IDs.
for full in "$plan" ''; do
    renderStoragePoolExports "$full" "$WORK/pools.exports" 2>/dev/null > /dev/full &&
        bad "a failed write is not an error, plan '${full:0:3}'" || ok "a failed write is an error, plan '${full:0:3}'"
done
printf '"/second pool/dev" *(rw,fsid=12)\n' >> "$WORK/admin.exports"
printf '%s\n' '/second\040pool/dev *(rw,fsid=12)' > "$WORK/escaped-admin.exports"
for admin in admin escaped-admin; do
    # Only the pool that the administrator exports is left out (#3997).
    storagePoolSkips=()
    renderStoragePoolExports "$plan" "$WORK/pools.exports" "$WORK/$admin.exports" > "$WORK/conflict"
    is "$?" 0 "$admin: a pool that an admin export names does not stop the others"
    is "$(grep -v '^#' "$WORK/conflict")" "$(grep '^/third' "$WORK/pools.exports")" \
        "$admin: that pool gets no second export, and the other one keeps its lines and IDs"
    [[ ${#storagePoolSkips[@]} -eq 1 && ${storagePoolSkips[42]} == *'/second\ pool is not exported: another NFS export already names it'* ]] &&
        ok "$admin: the skip names the pool and the reason" || bad "$admin: the skip is '${storagePoolSkips[*]}'"
    renderStoragePoolSend "$plan" "$WORK/skip-loc" "$WORK/skip-php" "$WORK/skip-apache"
    is "$(cat "$WORK/skip-loc" "$WORK/skip-php" "$WORK/skip-apache" | grep -c 'second pool\|-42/\|42:')" 0 \
        "$admin: that pool gets no web server entry"
    is "$(cat "$WORK/skip-loc" "$WORK/skip-apache" | grep -c '"/third/*"')" 2 "$admin: the other pool gets its web server entries"
    rm -f "$WORK"/skip-*
done
storagePoolSkips=()
# A plan line that is not "<id><TAB><absolute path>" must never render. An
# empty path would otherwise export "/dev" read-write.
for badplan in $'7' $'7\t' $'x\t/pool' $'0\t/pool' $'7\trelative' $'7\t/' $'7\t/a/../etc' $'7\t/a/./b' $'7\t/a"b' 'FOG: a stray line'; do
    if renderStoragePoolExports "$badplan" "$WORK/none.exports" > "$WORK/bad.exports" 2>/dev/null; then
        bad "a malformed plan line rendered an export: $(printf '%q' "$badplan")"
    else
        ok "a malformed plan line is refused: $(printf '%q' "$badplan")"
    fi
    if renderStoragePoolSend "$badplan" "$WORK/bad-loc" "$WORK/bad-php" "$WORK/bad-apache"; then
        bad "a malformed plan line rendered a send entry: $(printf '%q' "$badplan")"
    else
        ok "a malformed plan line renders no send entry: $(printf '%q' "$badplan")"
    fi
done
renderStoragePoolSend "$plan" "$WORK/locations" "$WORK/params" "$WORK/apache"
has "$(cat "$WORK/locations")" 'location ^~ /fog-internal-images-42/' 'nginx pool location'
is "$(grep -cF 'alias "/second pool/";' "$WORK/locations")" 1 'nginx quoted pool root'
is "$(grep -cF 'FOG_SEND_POOLS 42:' "$WORK/params")" 1 'the PHP allowlist matches the generated pool location'
is "$(grep -cF 'XSendFilePath "/second pool"' "$WORK/apache")" 1 'Apache pool root'

(
    mkdir "$WORK/activation" "$WORK/activation/exports.d"
    nfsconfig="$WORK/activation/admin.exports"
    nfsfogexports="$WORK/activation/exports.d/fog.exports"
    error_log="$WORK/activation/error.log"
    WEB_server_engine=nginx
    novhost=no
    echo '/legacy *(ro,fsid=0)' > "$nfsconfig"
    _reloadStoragePoolWeb() { return 0; }
    exportfs() { [[ $1 != -s ]] || exportsTable; }
    nginx() { return 0; }
    _asSvc() { "$@"; }
    mkdir -p "$WORK/activation/pool/dev" "$WORK/activation/replacement/dev"
    printf 'existing marker\n' > "$WORK/activation/pool/.mntcheck"
    activationPlan=$(printf '42\t%s' "$WORK/activation/pool")
    configureStoragePools "$activationPlan" "$WORK/activation/web" || exit 1
    [[ $(cat "$WORK/activation/pool/.mntcheck") == 'existing marker' ]] || exit 1
    [[ -f $WORK/activation/pool/dev/.mntcheck ]] || exit 1
    cp "$WORK/activation/exports.d/fog-pools.exports" "$WORK/previous-pools"
    cp "$WORK/activation/web/fog-pools-nginx-location.conf" "$WORK/previous-locations"
    replacementPlan=$(printf '77\t%s' "$WORK/activation/replacement")
    nginx() { return 1; }
    if configureStoragePools "$replacementPlan" "$WORK/activation/web"; then exit 1; fi
    [[ -f $WORK/activation/replacement/.mntcheck && -f $WORK/activation/replacement/dev/.mntcheck ]] || exit 1
    cmp -s "$WORK/previous-pools" "$WORK/activation/exports.d/fog-pools.exports" &&
        cmp -s "$WORK/previous-locations" "$WORK/activation/web/fog-pools-nginx-location.conf" &&
        [[ $(cat "$nfsconfig") == '/legacy *(ro,fsid=0)' ]]
) && ok 'a rejected web config restores the prior managed exports and send entries' || bad 'rejected web configuration did not roll back'

(
    mkdir -p "$WORK/no-marker/pool/dev"
    printf 'unchanged\n' > "$WORK/no-marker/original"
    ln -s "$WORK/no-marker/original" "$WORK/no-marker/pool/.mntcheck"
    error_log="$WORK/no-marker/error.log"
    nfsconfig="$WORK/no-marker/nfsconfig"
    nfsfogexports="$WORK/no-marker/fog.exports"
    WEB_server_engine=nginx
    novhost=no
    _asSvc() { "$@"; }
    exportfs() { [[ $1 != -s ]] || exportsTable; }
    nginx() { return 0; }
    _reloadStoragePoolWeb() { return 0; }
    localPlan=$(printf '42\t%s' "$WORK/no-marker/pool")
    configureStoragePools "$localPlan" "$WORK/no-marker/web" &&
        [[ $(cat "$WORK/no-marker/original") == 'unchanged' && -n ${storagePoolSkips[42]} ]] &&
        ! grep -rqF "$WORK/no-marker/pool" "$WORK/no-marker/fog-pools.exports" "$WORK/no-marker/web" &&
        grep -qF "$WORK/no-marker/pool/.mntcheck: it is a symbolic link" "$error_log"
) && ok 'a symlink cannot stand in for the FOS marker or activate the pool, and the log says why' || bad 'a symlink marker changed or activated the pool, or the log does not say why'
(
    mkdir -p "$WORK/dir-marker/pool/dev" "$WORK/dir-marker/pool/.mntcheck"
    error_log="$WORK/dir-marker/error.log"
    _asSvc() { "$@"; }
    _prepareStoragePoolMountChecks "$(printf '42\t%s' "$WORK/dir-marker/pool")" >> "$error_log" 2>&1 &&
        [[ -n ${storagePoolSkips[42]} ]] &&
        grep -qF "$WORK/dir-marker/pool/.mntcheck: it is not a regular file" "$error_log"
) && ok 'a pool with a marker that is not a regular file is skipped, and the log says why' || bad 'the log does not say why a non-file marker was refused'
(
    # No dev directory, so the second marker cannot be created (even by root).
    mkdir -p "$WORK/no-dev/pool"
    error_log="$WORK/no-dev/error.log"
    _asSvc() { "$@"; }
    _prepareStoragePoolMountChecks "$(printf '42\t%s' "$WORK/no-dev/pool")" >> "$error_log" 2>&1 &&
        [[ -n ${storagePoolSkips[42]} ]] &&
        grep -qF "Could not create storage pool mount marker $WORK/no-dev/pool/dev/.mntcheck" "$error_log"
) && ok 'a pool whose marker cannot be created is skipped, and the log names the marker' || bad 'the log does not name a marker that could not be created'
(
    _runMaintenanceScript() { echo 'simulated UUID mismatch'; return 1; }
    configureNFS() { touch "$WORK/legacy-export"; }
    configureStoragePools() { touch "$WORK/unsafe-reexport"; }
    updateStorageNodeCredentials() { touch "$WORK/credentials"; }
    error_log="$WORK/mount-mismatch.log"
    STORAGE_rebuild_nfs_exports=yes
    configureNFS && configureAdditionalStoragePools && updateStorageNodeCredentials &&
        [[ -e $WORK/legacy-export && -e $WORK/credentials && ! -e $WORK/unsafe-reexport ]] &&
        grep -q 'UUID mismatch' "$error_log"
) && ok 'a UUID mismatch preserves legacy exports and installer continuation' || bad 'a UUID mismatch did not isolate the additional pools'
(
    STORAGE_rebuild_nfs_exports=yes
    nfsfogexports="$WORK/withdrawn.exports"
    printf '%s\n' '# Written by the FOG installer for additional storage pools.' > "$WORK/withdrawn-pools.exports"
    error_log="$WORK/plan-failure.log"
    : > "$error_log"
    exportfs() { [[ $1 == -s ]] || echo "exportfs $*" >> "$WORK/plan-failure.calls"; }
    _runMaintenanceScript() { echo 'simulated plan failure'; return 1; }
    output=$(configureAdditionalStoragePools) && [[ $output == *'exports were withdrawn'* &&
        $output == *'/images export is unaffected'* && $output == *'run the installer again'* &&
        $output == *'simulated plan failure'* ]] &&
        [[ ! -e $WORK/withdrawn-pools.exports && -f $WORK/withdrawn-pools.exports.inactive &&
        $(cat "$WORK/plan-failure.calls") == 'exportfs -ra' ]] &&
        grep -q 'exports were withdrawn' "$error_log" && grep -q 'run the installer again' "$error_log"
) && ok 'an auto-mode plan failure withdraws the pool exports and says so' || bad 'an auto-mode plan failure did not withdraw the pool exports, or the warning is wrong'
(
    STORAGE_rebuild_nfs_exports=yes
    nfsfogexports="$WORK/fresh.exports"
    error_log="$WORK/plan-failure-fresh.log"
    : > "$error_log"
    _runMaintenanceScript() { echo 'not local'; return 1; }
    output=$(configureAdditionalStoragePools) && [[ $output == *'provisioning skipped'* && $output != *'withdrawn'* ]] &&
        ! grep -q 'withdrawn' "$error_log"
) && ok 'an auto-mode plan failure with no earlier pool file keeps the skipped warning' || bad 'a fresh auto-mode plan failure claims a withdrawal'
(
    STORAGE_rebuild_nfs_exports=yes
    nfsfogexports="$WORK/admin.exports"
    printf '%s\n' '# administrator managed' > "$WORK/admin-pools.exports"
    error_log="$WORK/plan-failure-admin.log"
    : > "$error_log"
    _runMaintenanceScript() { echo 'simulated plan failure'; return 1; }
    output=$(configureAdditionalStoragePools) && [[ $output == *'provisioning skipped'* && $output != *'withdrawn'* &&
        -f $WORK/admin-pools.exports ]]
) && ok 'an admin-owned pool file is not moved and no withdrawal is claimed' || bad 'an admin-owned pool file produced a withdrawal claim'
(
    STORAGE_rebuild_nfs_exports=yes
    nfsfogexports="$WORK/mvfail.exports"
    printf '%s\n' '# Written by the FOG installer for additional storage pools.' > "$WORK/mvfail-pools.exports"
    printf '%s\n' '# Written by the FOG installer for additional storage pools.' > "$WORK/mvfail-pools.exports.inactive"
    mv() { return 1; }
    error_log="$WORK/plan-failure-mvfail.log"
    : > "$error_log"
    _runMaintenanceScript() { echo 'simulated plan failure'; return 1; }
    output=$(configureAdditionalStoragePools) && [[ $output == *'could not set aside'* &&
        $output == *'provisioning skipped'* && $output != *'withdrawn'* ]]
) && ok 'a failed set-aside keeps its warning and claims no withdrawal' || bad 'a failed set-aside claimed a withdrawal'
(
    STORAGE_rebuild_nfs_exports=no
    _runMaintenanceScript() { echo 'simulated plan failure'; return 1; }
    error_log="$WORK/plan-failure-manual.log"
    : > "$error_log"
    output=$(configureAdditionalStoragePools) && [[ $output == *'provisioning skipped'* && $output != *'withdrawn'* ]]
) && ok 'a manual-mode plan failure keeps the skipped warning' || bad 'the manual-mode plan failure warning is wrong'
(
    STORAGE_rebuild_nfs_exports=yes
    # Own paths, so the withdrawn check never reads pool files from the cwd.
    nfsfogexports="$WORK/applyok.exports"
    error_log="$WORK/apply-ok.log"
    : > "$error_log"
    _runMaintenanceScript() { printf '42\t/new-pool\n'; }
    configureStoragePools() { return 1; }
    output=$(configureAdditionalStoragePools) && [[ $output == *'provisioning failed'* && $output != *'withdrawn'* ]]
) && ok 'a pool apply failure is reported and returns success to the installer' || bad 'a pool failure stopped installer continuation'
(
    STORAGE_rebuild_nfs_exports=yes
    nfsfogexports="$WORK/applyfail.exports"
    printf '%s\n' '# Written by the FOG installer for additional storage pools.' > "$WORK/applyfail-pools.exports"
    error_log="$WORK/apply-failure.log"
    : > "$error_log"
    exportfs() { [[ $1 != -s ]] || exportsTable; }
    _runMaintenanceScript() { printf '42\t/new-pool\n'; }
    configureStoragePools() { return 1; }
    output=$(configureAdditionalStoragePools) && [[ $output == *'exports were withdrawn'* &&
        $output == *'/images export is unaffected'* && $output == *"See $error_log"* &&
        ! -e $WORK/applyfail-pools.exports && -f $WORK/applyfail-pools.exports.inactive ]]
) && ok 'a pool apply failure withdraws the pool exports and says so' || bad 'an apply failure did not withdraw the pool exports, or the warning is wrong'
(
    STORAGE_rebuild_nfs_exports=no
    nfsfogexports="$WORK/manual.exports"
    printf '%s\n' '# administrator managed' > "$WORK/manual-pools.exports"
    _runMaintenanceScript() {
        [[ $* == *'--mode=manual'* ]] || return 1
        printf '42\t/second pool\n39\t/third\n'
    }
    configureStoragePools() { touch "$WORK/unsafe-manual-export"; }
    output=$(configureAdditionalStoragePools) &&
        [[ $output == *'/second\ pool'*'/third'* && $output != *$'\n'* && ! -e $WORK/unsafe-manual-export ]] &&
        [[ $(cat "$WORK/manual-pools.exports") == '# administrator managed' ]]
) && ok 'manual exports are preserved and additional roots are listed in one line' || bad 'manual export preference was not respected'

echo "== one storage pool that is not ready (#3997) =="
# The real pool step on folders of its own. Only the plan script, the switch to
# the storage account, the NFS server and the web server are stand-ins. An
# earlier run exported pool 6 (bad) and pool 7 (good), in that order, so the
# good one has the IDs 4 and 5 and a new count would give it 2 and 3.
eval "_real$(declare -f configureStoragePools)"
_asSvc() { "$@"; }
exportfs() { [[ $1 != -s ]] || exportsTable; }
_reloadStoragePoolWeb() { return 0; }
configureStoragePools() { _realconfigureStoragePools "$1" "$T/web"; }
_runMaintenanceScript() { printf '%s\n' "$poolPlan"; }
STORAGE_rebuild_nfs_exports=yes
WEB_server_engine=nginx
novhost=no
poolServer() {
    T="$WORK/server-$1"
    error_log="$T/error.log"
    nfsconfig="$T/etc/exports"
    nfsfogexports="$T/etc/exports.d/fog.exports"
    POOLS="$T/etc/exports.d/fog-pools.exports"
    B="$T/bad pool"
    G="$T/good"
    mkdir -p "$T/etc/exports.d" "$T/web" "$B/dev" "$G/dev"
    echo '/images *(ro,fsid=0)' > "$nfsfogexports"
    echo '/admin *(ro,fsid=1)' > "$nfsconfig"
    : > "$error_log"
    storagePoolSkips=()
    poolStep "6"$'\t'"$B"$'\n'"7"$'\t'"$G"
    goodLines=$(grep "^$G" "$POOLS")
}
# poolStep <plan>: one installer run. The step always lets the install go on.
poolStep() {
    poolPlan="$1"
    configureAdditionalStoragePools > "$T/screen" 2>&1
    is "$?" 0 "${T##*/}: the install goes on"
}
# onlyGood <case> <reason>: pool 7 has all it had, pool 6 has nothing.
onlyGood() {
    is "$(grep -v '^#' "$POOLS")" "$goodLines" "$1: the exports file has the two lines of the good pool, with the same IDs"
    is "$(grep -c '^location' "$T/web/fog-pools-nginx-location.conf")" 1 "$1: nginx has one pool location"
    has "$(cat "$T/web/fog-pools-nginx-location.conf")" '/fog-internal-images-7/' "$1: it is the one of the good pool"
    is "$(cat "$T/web/fog-pools-nginx-php.conf")" "fastcgi_param FOG_SEND_POOLS 7:$(printf %s "$G" | base64 | tr -d '\n');" \
        "$1: PHP may send from the good pool only"
    is "$(grep -c XSendFilePath "$T/web/fog-pools-apache.conf")" 1 "$1: Apache has one pool"
    is "$(cat "$nfsfogexports" "$nfsconfig")" $'/images *(ro,fsid=0)\n/admin *(ro,fsid=1)' "$1: the /images export and the admin exports are not changed"
    warns "$1" "$2"
}
# warns <case> <sentence>: one warning, on the screen and in the log.
warns() {
    is "$(cat "$T/screen")" "Warning: $2" "$1: one warning on the screen"
    is "$(grep -cxF -- "$2" "$error_log")" 1 "$1: the same warning in the log"
}
rest='run the installer again. The other pools are unaffected.'

poolServer mount
guard=$(findmnt -nl -o TARGET --target "$G")
is "$goodLines" "$(printf '%s *(ro,sync,no_wdelay,subtree_check,insecure_locks,all_squash,mountpoint=%s,anonuid=%s,anongid=%s,fsid=4)\n%s/dev *(rw,async,no_wdelay,subtree_check,all_squash,mountpoint=%s,anonuid=%s,anongid=%s,fsid=5)' \
    "$G" "$guard" "$(id -u)" "$(id -g)" "$G" "$guard" "$(id -u)" "$(id -g)")" 'the earlier run gave the good pool the IDs 4 and 5'
is "$(cat "$T/screen")" '' 'two pools that are ready give no warning'
poolStep "skip"$'\t'"6"$'\t'"mount"$'\t'"$B"$'\n'"7"$'\t'"$G"
onlyGood 'a dead disk' "Storage pool ${B// /\\ } is not exported: its disk is not mounted. Mount it and $rest"
poolStep "6"$'\t'"$B"$'\n'"7"$'\t'"$G"
is "$(grep -c "^${B// /\\\\040}" "$POOLS") $(grep "^$G" "$POOLS")" "2 $goodLines" \
    'the pool is exported again after its disk is back, and the good one keeps its IDs'
poolStep "skip"$'\t'"6"$'\t'"folder"$'\t'"$B"$'\n'"7"$'\t'"$G"
onlyGood 'a missing folder' "Storage pool ${B// /\\ } is not exported: its folder or its dev folder is missing, is a symbolic link, is on another disk or is closed to the web server. Correct the folder and $rest"
poolStep "7"$'\t'"$G"$'\n'"skip"$'\t'"6"$'\t'"uuid"$'\t'"$B"
onlyGood 'no UUID' "Storage pool ${B// /\\ } is not exported: no filesystem UUID is on record for its disk. Remove the pool, add it again and $rest"
# What the plan prints for a stored path with a line break and "5<TAB>/etc".
poolStep "skip"$'\t'"6"$'\t'"path"$'\t'$'\n'"7"$'\t'"$G"
onlyGood 'a path that the installer does not accept' "Storage pool with ID 6 is not exported: its path has characters that the installer does not accept. Correct the path and $rest"

# The name of the storage node does not resolve in this run.
noName="skip"$'\t'"6"$'\t'"name"$'\t'"$B"$'\n'"7"$'\t'"$G"
why="Storage pool ${B// /\\ } is not exported: the name of its storage node does not resolve, so FOG cannot tell if it is this machine. Correct the name or DNS and $rest"
poolStep "$noName"
onlyGood 'a name that does not resolve' "$why"
poolStep "$noName"
is "$(cat "$T/screen")" "Warning: $why" 'the name still does not resolve: the warning comes again'
mkdir -p "$T/other/dev"
poolStep "$noName"$'\n'"8"$'\t'"$T/other"
is "$(grep "^$T/other" "$POOLS" | grep -o 'fsid=[0-9]*' | tr '\n' ' ')" 'fsid=6 fsid=7 ' 'a new pool does not get the IDs of the pool with the name'
poolStep "6"$'\t'"$B"$'\n'"7"$'\t'"$G"
is "$(grep "^${B// /\\\\040}" "$POOLS" | grep -o 'fsid=[0-9]*' | tr '\n' ' ')" 'fsid=2 fsid=3 ' 'the name resolves again: the pool has its old IDs'
poolStep "skip"$'\t'"9"$'\t'"name"$'\t'"/pool of another node"$'\n'"6"$'\t'"$B"$'\n'"7"$'\t'"$G"
is "$(cat "$T/screen")$(grep 'another' "$POOLS")" '' 'a pool that this machine never exported: no warning and no reservation'

# A disk that went read-only after the earlier run made the markers. Only root
# can mount one, so the touch of the shell child answers as on such a disk.
poolServer read-only
mkdir "$T/bin"
printf '#!/bin/sh\ncase $1 in "%s"/*) echo "touch: Read-only file system" >&2; exit 1 ;; esac\n' "$B" > "$T/bin/touch"
chmod +x "$T/bin/touch"
[[ -f $B/.mntcheck && -f $B/dev/.mntcheck ]] && ok 'read-only: the earlier run made both markers' || bad 'read-only: a marker is missing'
_asSvc() { PATH="$T/bin:$PATH" "$@"; }
poolStep "6"$'\t'"$B"$'\n'"7"$'\t'"$G"
_asSvc() { "$@"; }
onlyGood 'a read-only disk' "Storage pool ${B// /\\ } is not exported: the storage account cannot write its .mntcheck marker or its dev folder (see $error_log). Correct that and $rest"
is "$(grep -cF "Storage pool folder $B/dev is not writable" "$error_log")" 1 'a read-only disk: the log names the folder'

poolServer admin-export
echo "\"$B\" *(ro,fsid=1)" > "$nfsconfig"
poolStep "6"$'\t'"$B"$'\n'"7"$'\t'"$G"
is "$(cat "$nfsconfig")" "\"$B\" *(ro,fsid=1)" 'an admin export of a pool: that export stays'
echo '/admin *(ro,fsid=1)' > "$nfsconfig"
onlyGood 'an admin export of a pool' "Storage pool ${B// /\\ } is not exported: another NFS export already names it, and that export stays. Remove the export or the pool and $rest"

poolServer none-ready
poolStep "skip"$'\t'"6"$'\t'"mount"$'\t'"$B"$'\n'"skip"$'\t'"7"$'\t'"mount"$'\t'"$G"
is "$(grep -v '^#' "$POOLS")" '' 'no pool ready: no pool export'
is "$(cat "$T"/web/fog-pools-*)" '' 'no pool ready: no web server entry'
is "$(cat "$nfsfogexports")" '/images *(ro,fsid=0)' 'no pool ready: the /images export is not changed'
is "$(grep -c 'its disk is not mounted' "$T/screen")" 2 'no pool ready: one warning for each'
# A pool that sat out a run gets its IDs again, and no other pool gets them.
# A client that still has it mounted would reach the files of the other one.
poolStep "skip"$'\t'"6"$'\t'"mount"$'\t'"$B"$'\n'"7"$'\t'"$G"
is "$(grep -v '^#' "$POOLS")" "$goodLines" 'one pool is back: it has the same IDs as before'
mkdir -p "$T/new/dev"
poolStep "skip"$'\t'"6"$'\t'"mount"$'\t'"$B"$'\n'"7"$'\t'"$G"$'\n'"8"$'\t'"$T/new"
is "$(grep "^$G" "$POOLS")" "$goodLines" 'a pool is added while another is dead: the good one keeps its IDs'
is "$(grep "^$T/new" "$POOLS" | grep -o 'fsid=[0-9]*' | tr '\n' ' ')" 'fsid=6 fsid=7 ' 'the added pool does not get the IDs of the dead one'
poolStep "6"$'\t'"$B"$'\n'"7"$'\t'"$G"$'\n'"8"$'\t'"$T/new"
is "$(grep -o 'fsid=[0-9]*' "$POOLS" | tr '\n' ' ')" 'fsid=2 fsid=3 fsid=4 fsid=5 fsid=6 fsid=7 ' 'the dead pool is back: each pool has its own IDs'
poolStep "7"$'\t'"$G"
gone="# Reserved: $T/new fsid=6"$'\n'"# Reserved: $T/new/dev fsid=7"
gone+=$'\n'"# Reserved: ${B// /\\040} fsid=2"$'\n'"# Reserved: ${B// /\\040}/dev fsid=3"
is "$(sort "$POOLS")" "$(sort <<< '# Written by the FOG installer for additional storage pools.'$'\n'"$goodLines"$'\n'"$gone")" \
    'two pools are removed: their IDs stay reserved'
mkdir -p "$T/later/dev"
poolStep "7"$'\t'"$G"$'\n'"9"$'\t'"$T/later"
is "$(grep "^$T/later" "$POOLS" | grep -o 'fsid=[0-9]*' | tr '\n' ' ')" 'fsid=8 fsid=9 ' 'a new pool does not get the IDs of a removed one'
poolStep ''
is "$(grep -v '^#' "$POOLS")" '' 'the last pool is removed: no pool export'
is "$(grep -c '^# Reserved: ' "$POOLS") $(grep -cv '^# ' "$POOLS")" '8 0' 'the last pool is removed: the file has the header and the reserved IDs'
poolStep "7"$'\t'"$G"
is "$(grep -v '^#' "$POOLS")" "$goodLines" 'a removed pool is back: it has its old IDs'
rm -f "$POOLS" "$T"/web/*
poolStep "skip"$'\t'"6"$'\t'"mount"$'\t'"$B"
is "$(ls "$T/web" "$T/etc/exports.d" | grep pools)" '' 'no pool ready, and none before: no file is written'
poolStep ''
is "$(ls "$T/web" "$T/etc/exports.d" | grep pools) $(cat "$T/screen")" ' ' 'no pool: no file is written, and there is no warning'

# A live pools file that could not be set aside is not an admin export.
poolServer live
cp "$POOLS" "$POOLS.inactive"
poolStep "skip"$'\t'"6"$'\t'"mount"$'\t'"$B"$'\n'"7"$'\t'"$G"
onlyGood 'a pools file that was not set aside' "Storage pool ${B// /\\ } is not exported: its disk is not mounted. Mount it and $rest"

# A line that does not parse refuses the whole plan, also a skip line. The
# writers do not run, so not even a marker is made.
for badline in $'5\t/a/../etc' 'FOG: a stray line' $'5' 'skip' $'skip\t6' $'skip\t6\tmount' $'skip\tx\tmount\t/x' \
    $'skip\t6\tother\t/x' $'skip\t6\tmount\t/a/../etc' $'skip\t6\tmount\t/x\t/etc' $'skip\t6\tpath\t/x' $'skip\t0\tpath\t' \
    $'skip\t\tmount\t/x' $'skip\t6\tmarker\t/x' $'skip 6 mount /x'; do
    poolServer malformed
    rm -f "$G/.mntcheck"
    poolStep "7"$'\t'"$G"$'\n'"$badline"
    [[ ! -e $POOLS && ! -e $G/.mntcheck ]] && grep -q 'exports were withdrawn' "$T/screen" &&
        grep -qF 'Refused storage pool plan line' "$error_log" &&
        ok "a plan line that does not parse refuses the whole plan: $(printf '%q' "$badline")" ||
        bad "a plan line that does not parse did not refuse the plan: $(printf '%q' "$badline")"
    rm -rf "$T"
done

# The web server refuses the new files, so all pools are withdrawn. The skip
# must not say that the other pools are unaffected.
poolServer rejected
nginx() { return 1; }
poolStep "skip"$'\t'"6"$'\t'"mount"$'\t'"$B"$'\n'"7"$'\t'"$G"
nginx() { return 0; }
is "$(grep -c 'exports were withdrawn' "$T/screen") $(grep -c 'its disk is not mounted' "$T/screen") $(grep -c 'are unaffected' "$T/screen")" '1 1 0' \
    'a failed apply with a skipped pool says both, and not that the others are unaffected'

# exportfs -ra answers 1 also when one line of the administrator names a folder
# that is gone, and it exports the others. So the table decides.
exportfs() {
    case "$1 $exportfsState" in
        '-s '*) cat "$T/table" ;;
        '-ra stuck') echo 'exportfs: broken stub' >&2; return 1 ;;
        '-ra silent') ;;
        '-ra locked')
            echo 'exportfs: could not open /var/lib/nfs/.etab.lock for locking: errno 13 (Permission denied)' >&2
            echo "exportfs: can't lock /var/lib/nfs/etab for writing" >&2
            return 1
            ;;
        *)
            kept=''
            [[ $exportfsState != keeps ]] || kept=$(grep "^$T/new" "$T/table")
            { grep -hv '^#' "$nfsconfig" "$T"/etc/exports.d/*.exports; printf '%s\n' "$kept"; } > "$T/table"
            [[ $exportfsState != admin ]] || { echo 'exportfs: Failed to stat /gone: No such file or directory' >&2; return 1; }
            ;;
    esac
}
exportfsState=''
poolServer exportfs-status
exportfsState=admin
mkdir -p "$T/new/dev"
poolStep "7"$'\t'"$G"$'\n'"8"$'\t'"$T/new"
is "$(cat "$T/screen")" '' 'a fault in a line of the administrator: the pool step succeeds'
is "$(grep -c "^$G" "$POOLS") $(grep -c "^$T/new" "$T/table") $(grep -c "^${B// /\\\\040}" "$T/table")" '2 2 0' \
    '...the new pool is exported, and the removed one is not'
# The administrator takes over a pool: its folder stays in the table.
echo "$G *(ro,fsid=90)" >> "$nfsconfig"
poolStep "7"$'\t'"$G"$'\n'"8"$'\t'"$T/new"
is "$(grep -c 'withdrawn' "$T/screen") $(grep -c "^$T/new" "$POOLS")" '0 2' '...also when the administrator exports the folder of a pool'
exportfsState=stuck
poolStep "7"$'\t'"$G"
[[ ! -e $POOLS ]] && grep -q 'exports were withdrawn' "$T/screen" && ok 'exportfs changes nothing: the pools are withdrawn' ||
    bad 'exportfs changes nothing, and the pools stay in the file'
is "$(grep -c 'the NFS server still exports additional storage pools' "$T/screen")" 1 '...and the screen says that the server still exports them'
[[ -s $WORK/pending.pools ]] && ok '...and the marker of the refresh stays' || bad '...but no marker of the refresh stays'
# The plan fails too, so only the marker says that the withdrawal is not done.
exportfsState=''
_runMaintenanceScript() { echo 'no plan'; return 1; }
poolStep ''
_runMaintenanceScript() { printf '%s\n' "$poolPlan"; }
is "$(grep -c "^$T/new" "$T/table") $(ls "$WORK/pending.pools" 2>/dev/null)" '0 ' 'the next run ends the withdrawal, and the marker goes'

# A run was stopped after it wrote the file. The next one has nothing to write.
newPool="7"$'\t'"$G"$'\n'"8"$'\t'"$T/new"
: > "$nfsconfig"
poolStep "$newPool"
grep -v "^$T/new" "$T/table" > "$T/old-table"
mv "$T/old-table" "$T/table"
echo refresh > "$WORK/pending.pools"
poolStep "$newPool"
is "$(cat "$T/screen")$(grep -c "^$T/new" "$T/table") $(ls "$WORK/pending.pools" 2>/dev/null)" '2 ' \
    'a stopped run left a pool without its export: the next run exports it, and the marker goes'
grep -v "^$T/new" "$T/table" > "$T/old-table"
mv "$T/old-table" "$T/table"
poolStep "$newPool"
is "$(cat "$T/screen")$(grep -c "^$T/new" "$T/table")" 2 '...also without a marker'
# exportfs answers 0 and changes nothing.
exportfsState=silent
mkdir -p "$T/newer/dev"
poolStep "$newPool"$'\n'"9"$'\t'"$T/newer"
is "$(grep -c 'exports were withdrawn' "$T/screen") $(ls "$WORK/pending.pools" 2>/dev/null)" "1 $WORK/pending.pools" \
    'exportfs answers 0 without the new pool: the pools are withdrawn, and the marker stays'
pending() { ls "$WORK/pending.pools" 2>/dev/null; }

# The table has each pool, but exportfs could not write it again.
exportfsState=''
poolStep "$newPool"
is "$(cat "$T/screen")$(pending)" '' 'exportfs works again: the pools are back'
exportfsState=locked
echo refresh > "$WORK/pending.pools"
poolStep "$newPool"
is "$(grep -c 'exportfs cannot write its table' "$T/screen") $(pending)" "1 $WORK/pending.pools" 'exportfs cannot write its table: the screen says so, and the marker stays'

# FOG set the pools aside, and the server does not let go of one of them.
exportfsState=''
poolStep "$newPool"
mv "$POOLS" "$POOLS.inactive"
exportfsState=keeps
poolStep "7"$'\t'"$G"
is "$(grep -c 'the NFS server still exports additional storage pools' "$T/screen") $(grep -c "^$T/new" "$POOLS.inactive") $(pending)" "1 2 $WORK/pending.pools" \
    'a pool that was withdrawn is still served: the screen says so, and the marker and the old file stay'
exportfsState=''
poolStep "7"$'\t'"$G"
is "$(cat "$T/screen")$(ls "$POOLS.inactive" 2>/dev/null)$(pending)" '' '...until the server lets go of it'
# The administrator copies a line of a pool with its fsid.
grep "^$G" "$POOLS" >> "$nfsconfig"
gIDs=$(grep "^$G" "$POOLS" | grep -o 'fsid=[0-9]*' | cut -d= -f2 | paste -sd'|')
poolStep "$newPool"
is "$(grep -c 'withdr' "$T/screen") $(grep -c "^$G" "$POOLS") $(grep -c "^$T/new" "$POOLS")$(pending)" '0 0 2' 'the administrator took the lines of a pool with their fsid: the other pool is exported'
# The administrator removes them again, and another pool is new. A client can
# still have the first pool mounted, so its IDs stay its own.
: > "$nfsconfig"
poolStep "9"$'\t'"$T/newer"
is "$(grep -c "^# Reserved: $G" "$POOLS") $(grep '^/' "$POOLS" | grep -cE "fsid=($gIDs)\)")" '2 0' 'the administrator removed the lines: no other pool gets their fsid'
is "$(grep '^# Reserved: ' "$POOLS")" "$(grep '^# Reserved: ' "$POOLS" | LC_ALL=C sort)" 'the reserved IDs have a fixed order'
# A killed run leaves its temporary files. Another file of the server stays.
cp "$POOLS" "$T/pools-before"
touch "$POOLS.fog-old.Ab1Cd2" "$T/web/fog-pools-apache.conf.fog-new.Ab1Cd2" "$POOLS.old.backup"
poolStep "9"$'\t'"$T/newer"
is "$(cat "$T/screen")$(cmp "$T/pools-before" "$POOLS" 2>&1)" '' 'a second run changes nothing in the file'
is "$(ls "$POOLS".*old.* "$T"/web/*.fog-* 2>/dev/null)" "$POOLS.old.backup" '...and removes the temporary files of a killed run, and no other file'
rm -f "$POOLS.old.backup"

# The first pool exports of a server are taken back, because the web server
# refuses its config.
poolServer first
poolStep ''
rm -f "$POOLS" "$POOLS.inactive" "$T"/web/*
exportfsState=admin
nginx() { [[ $1 != -t ]] || echo "$(pending)" > "$T/at-check"; return 1; }
poolStep "7"$'\t'"$G"
nginx() { return 0; }
is "$(cat "$T/at-check") $(ls "$POOLS" "$POOLS.inactive" 2>/dev/null)$(pending)" "$WORK/pending.pools " 'the first pool exports are taken back: no marker is left, though the administrator has a faulty line'
echo refresh > "$WORK/pending.pools"
poolStep ''
is "$(cat "$T/screen")$(pending)" '' 'a run with no pool and a marker refreshes once, though the administrator has a faulty line'
exportfsState=locked
echo refresh > "$WORK/pending.pools"
poolStep ''
is "$(pending)" "$WORK/pending.pools" '...but not when exportfs cannot write its table'
exportfsState=''
rm -f "$WORK/pending.pools"
exportfs() { [[ $1 != -s ]] || exportsTable; }

poolServer manual
STORAGE_rebuild_nfs_exports=no
poolStep "skip"$'\t'"6"$'\t'"path"$'\t'$'\n'"7"$'\t'"$G"$'\n'"8"$'\t'"$B"
is "$(cat "$T/screen")" "Manually export the root and dev directory for these additional pools: $G ${B// /\\ }
Warning: Storage pool with ID 6 is not exported: its path has characters that the installer does not accept. Correct the path and $rest" \
    'manual mode lists the pools in one line and names the one with a bad path'

installSource=$(cat "$REPO/bin/installfog.sh")
originalOrder=$(grep -E '^[[:space:]]+(configureNFS|configureFirewall|configureAdditionalStoragePools)[[:space:]]*$' <<< "$installSource" | awk '{$1=$1; print}')
is "$originalOrder" $'configureNFS\nconfigureFirewall\nconfigureAdditionalStoragePools\nconfigureNFS\nconfigureFirewall\nconfigureAdditionalStoragePools' 'both installer roles keep their native NFS order'

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]] || exit 1
exit 0
