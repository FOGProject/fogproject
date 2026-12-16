#!/bin/bash
#
# Pins the WinPE boot media folder and its web config (FOGProject/fogproject#2914).
#
#   tests/winpe-media-web-config.test.sh
#
# winpe/<id>/{bcd,boot.sdi,boot.wim} lives in $fogprogramdir/winpe, outside the
# web tree, and is served read-only as ${WEB_root}service/ipxe/winpe/ with PHP
# off. Files arrive over SFTP as the storage account, so that account owns the
# folder. It is modeled on the WinGet software cache (#2236); the web server
# config is emitted by configureHttpd(), which storage nodes run too.
#
# Pure source analysis of lib/common/functions.sh: no install, no root.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="${FUNCS:-$REPO/lib/common/functions.sh}"

fail=0
ok() { echo "ok   - $1"; }
bad() { echo "FAIL - $1"; fail=1; }
# count <fixed string> -> number of lines in functions.sh containing it
count() { grep -cF -- "$1" "$FUNCS"; }
need() { # need <min count> <fixed string> <label>
    local n
    n=$(count "$2")
    if [[ $n -ge $1 ]]; then ok "$3"; else bad "$3 (found $n, need $1)"; fi
}

need 1 'mkdir -p $fogprogramdir/winpe ' "folder is created under fogprogramdir"
need 1 'chown ${SVC_user}:${apacheuser} $fogprogramdir/winpe ' "folder is owned by the storage account, group is the web user"
need 1 'chmod 0755 $fogprogramdir/winpe ' "folder mode is 0755"
need 1 'setSELinuxContext "$fogprogramdir/winpe" httpd_sys_content_t' "SELinux label is read-only web content"
need 4 'alias ${fogprogramdir}/winpe/;' "nginx alias is present in the :80 and :443 blocks of both arms"
need 4 'location ^~ ${WEB_root}service/ipxe/winpe/ {' "nginx location uses ^~ so the php handler never applies (all four blocks)"
need 3 'Alias ${WEB_root}service/ipxe/winpe/ ${fogprogramdir}/winpe/' "Apache Alias is present (:80 once, :443 in both arms)"
need 3 '<Directory ${fogprogramdir}/winpe>' "Apache Directory block is present (:80 once, :443 in both arms)"
need 3 'RewriteRule ^${webrootre}service/ipxe/winpe/ - [L]' "Apache API catch-all rewrite skips winpe/ (non-redirect :80, both :443)"

# Every Apache :443 vhost, and every nginx server block that listens on 443,
# must carry the winpe alias: iPXE fetches boot files over BOOT_url_proto.
# awk prints "<vhosts seen> <vhosts with the alias>" per kind.
read -r seen has < <(awk '
    /echo "<VirtualHost \*:443>"/ {inb=1; n++; f=0}
    inb && /echo "    Alias \$\{WEB_root\}service\/ipxe\/winpe\// {f=1}
    inb && /echo "<\/VirtualHost>"/ {inb=0; h+=f}
    END {print n+0, h+0}' "$FUNCS")
if [[ $seen -ge 2 && $seen -eq $has ]]; then ok "every Apache :443 vhost ($seen) has the winpe Alias"; else bad "Apache :443 vhosts with the winpe Alias: $has of $seen"; fi
read -r seen has < <(awk '
    /echo "server \{"/ {inb=1; f=0; is443=0}
    inb && /listen \$\{NET_fog_server_ip\}:443/ {is443=1; n++}
    inb && is443 && /location \^~ \$\{WEB_root\}service\/ipxe\/winpe\// {f=1}
    inb && /^ *echo "\}" >> / {if (is443) {h+=f}; inb=0}
    END {print n+0, h+0}' "$FUNCS")
if [[ $seen -ge 2 && $seen -eq $has ]]; then ok "every nginx 443 server block ($seen) has the winpe location"; else bad "nginx 443 server blocks with the winpe location: $has of $seen"; fi

# PHP must be off inside the Apache winpe Directory block, and listing off.
block=$(awk '/<Directory \$\{fogprogramdir\}\/winpe>/ {on=1} on {print} on && /<\/Directory>/ {exit}' "$FUNCS")
for want in 'Options None' 'RemoveHandler .php' 'RemoveType .php' 'SetHandler None'; do
    if grep -qF -- "$want" <<<"$block"; then ok "Apache winpe block has: $want"; else bad "Apache winpe block lacks: $want"; fi
done
# nginx autoindex off after each winpe alias.
n=$(grep -A1 -F 'alias ${fogprogramdir}/winpe/;' "$FUNCS" | grep -cF 'autoindex off;')
if [[ $n -ge 2 ]]; then ok "nginx winpe locations turn autoindex off"; else bad "nginx winpe locations turn autoindex off (found $n)"; fi
# The storage account writes the folder, so nginx must not follow a symlink
# out of it. Apache's Options None already turns FollowSymLinks off.
need 4 'disable_symlinks on from=${fogprogramdir}/winpe;' "every nginx winpe location refuses symlinks"
# With https boot, the nginx :80 redirect arm must redirect winpe/ as Apache
# does: its winpe location sits inside the BOOT_url_proto != https guard.
guarded=$(awk '
    /if \[\[ \$\{BOOT_url_proto\} != https \]\]; then/ {g=1}
    g && /location \^~ \$\{WEB_root\}service\/ipxe\/winpe\// {print "yes"; exit}
    g && /^ *fi$/ {g=0}' "$FUNCS")
if [[ $guarded == yes ]]; then ok "nginx :80 winpe location follows the boot URL guard"; else bad "nginx :80 winpe location is not inside the BOOT_url_proto != https guard"; fi

# The folder must not be touched by the web-tree delete, and the folder step
# must run for storage nodes (installFOGServices is called by both branches).
if grep -n 'rm -rf' "$FUNCS" | grep -F 'winpe' >/dev/null; then bad "something rm -rf's winpe"; else ok "nothing rm -rf's winpe"; fi
if [[ $(grep -c 'installFOGServices$' "$REPO/bin/installfog.sh") -ge 2 ]]; then ok "installFOGServices runs for storage nodes and the master"; else bad "installFOGServices is not called by both install types"; fi

# service/ipxe/ is already exempt from the HTTPS redirect, so no separate
# exemption exists or is needed.
if grep -F 'RewriteCond %{REQUEST_URI} !^${webrootre}service/${nbdir}/' "$FUNCS" >/dev/null &&
    grep -F 'for nbdir in ipxe secureboot uboot' "$FUNCS" >/dev/null; then
    ok "service/ipxe/ redirect exemption covers winpe/"
else
    bad "service/ipxe/ redirect exemption is gone"
fi

exit $fail
