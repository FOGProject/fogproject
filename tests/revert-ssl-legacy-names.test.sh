#!/bin/bash
#
# bin/revertfog.sh puts back the SSL names FOG 1.5 reads (#2336).
#
#   tests/revert-ssl-legacy-names.test.sh
#
# #2336 retired $snapindir/ssl: the root certificate moved to the root zone and
# the client compat links to the client zone, and PKI_client_cert_dir now
# names the client zone. FOG 1.5 reads `sslpath` as the directory holding
# .srvprivate.key, .srvpublic.crt and CA/.fogCA.pem, and the restored 1.5
# database names $snapindir/ssl as every storage node's SSL path. So a revert
# has to:
#
#   1. write `sslpath` as $snapindir/ssl, not as the client zone;
#   2. put those three names back in $snapindir/ssl as SYMLINKS to the files
#      where they live now, so there is still one copy of each;
#   3. leave a name that already exists alone.
#
# Runs the real revertfog.sh as uid 0 in a user namespace, against a fake
# install with stub mysql/mysqldump/systemctl/chown on PATH, the way
# tests/revert-refuses-without-dump.test.sh does. If unprivileged user
# namespaces are unavailable the test SKIPS.
#
# No install, no network, no database, no real root.
#
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
SCRIPT="$REPO/bin/revertfog.sh"

[[ -f $SCRIPT ]] || { echo "ERROR: $SCRIPT not found" >&2; exit 1; }

if ! unshare -r true >/dev/null 2>&1; then
    echo "  SKIP  unprivileged user namespaces unavailable; cannot run revertfog.sh as root"
    exit 0
fi

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()  { [[ "$1" == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }

STUB="$WORK/stub"
LOG="$WORK/calls.log"
PROG="$WORK/fog"
PKIROOT="$WORK/etc/fog/pki"
BACKUPS="$WORK/backups"
DUMPS="$BACKUPS/fogDBbackups"
mkdir -p "$STUB" "$PROG" "$DUMPS" "$WORK/www/fog/src/Base"
# The script runs from a copy whose lock is a stub: the lock belongs to the whole
# machine, and it has its own test, installer-lock.test.sh.
TREE="$WORK/tree"
mkdir "$TREE"
cp -r "$REPO/bin" "$REPO/lib" "$TREE/"
ln -s "$REPO/packages" "$TREE/packages"
echo 'takeInstallLock() { :; }' > "$TREE/lib/common/installlock.sh"

for c in mysql mysqldump systemctl chown; do
    cat > "$STUB/$c" <<EOF
#!/bin/bash
echo "$c \$*" >> "\$STUBLOG"
exit 0
EOF
    chmod +x "$STUB/$c"
done
# #2526: the installer prefers the mariadb names when they are on the PATH, so
# the stubs answer to those too, and still log the old name.
ln -s mysql "$STUB/mariadb"
ln -s mysqldump "$STUB/mariadb-dump"

# A migrated server: the root in the root zone, the keypair in the client
# zone's leaf/, the compat links in the client zone.
mkdir -p "$PKIROOT/root/ca" "$PKIROOT/client/leaf"
ln -s "$PKIROOT" "$PROG/pki"
echo "root-cert" > "$PKIROOT/root/ca/.fogCA.pem"
echo "root-key" > "$PKIROOT/root/ca/.fogCA.key"
echo "comm-key" > "$PKIROOT/client/leaf/.srvprivate.key"
echo "comm-cert" > "$PKIROOT/client/leaf/.srvpublic.crt"
ln -s "$PKIROOT/client/leaf/.srvprivate.key" "$PKIROOT/client/.srvprivate.key"
ln -s "$PKIROOT/client/leaf/.srvpublic.crt" "$PKIROOT/client/.srvpublic.crt"

writeSettings() {
    cat > "$PROG/.fogsettings" <<EOF
## Start of FOG Settings
FOG_install_type='N'
FOG_os_id='2'
FOG_os_name='Debian'
FOG_program_dir='$PROG'
DB_name='fog'
DB_host='localhost'
DB_user='fogmaster'
DB_password='secret'
DB_external='no'
DB_backup_path='$BACKUPS/'
WEB_docroot='$WORK/www/'
WEB_root='/fog/'
WEB_server_engine='apache2'
SVC_user='fogproject'
PKI_root_dir='$PKIROOT'
PKI_client_cert_dir='$1'
PKI_root_ca_cert='$PKIROOT/root/ca/.fogCA.pem'
PKI_root_ca_key='$PKIROOT/root/ca/.fogCA.key'
PKI_client_encrypt_key='$PKIROOT/client/leaf/.srvprivate.key'
PKI_client_encrypt_cert='$PKIROOT/client/leaf/.srvpublic.crt'
## End of FOG Settings
EOF
}

# The smallest dump revertfog.sh accepts as 1.5-era: the shape
# tests/revert-refuses-without-dump.test.sh documents.
cat > "$DUMPS/fog_sql_1.6.0_20260829_010000.sql" <<'EOF'
-- mysqldump-php https://github.com/ifsnop/mysqldump-php
--
-- Host: localhost	Database: fog
-- ------------------------------------------------------
-- Server version 	10.11.6-MariaDB

/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;

CREATE TABLE `schemaVersion` (
  `vID` int(11) NOT NULL AUTO_INCREMENT,
  `vValue` varchar(255) NOT NULL,
  PRIMARY KEY (`vID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

INSERT INTO `schemaVersion` VALUES (1,'287');

CREATE TABLE `groups` (
  `groupID` int(11) NOT NULL AUTO_INCREMENT,
  `groupName` varchar(50) NOT NULL,
  `groupKernel` varchar(255) NOT NULL,
  PRIMARY KEY (`groupID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;
EOF

runrevert() {
    : > "$LOG"
    out=$(cd "$TREE/bin" && unshare -r env \
        PATH="$STUB:$PATH" \
        STUBLOG="$LOG" \
        fogprogramdir="$PROG" \
        systemctl=yes \
        bash ./revertfog.sh "$@" 2>&1)
    rc=$?
}

LEG="$PROG/snapins/ssl"

echo "revert ssl legacy names:"

# --- A. a migrated server goes back to 1.5 ----------------------------------
writeSettings "$PROG/pki/client"
runrevert --yes
is "$rc" "0" "A. the revert exits zero"
grep -q "^sslpath='$LEG'$" "$PROG/.fogsettings" \
    && ok "A. sslpath is written as \$snapindir/ssl" \
    || bad "A. sslpath is not \$snapindir/ssl: $(grep '^sslpath=' "$PROG/.fogsettings")"
for pair in ".srvprivate.key=$PKIROOT/client/leaf/.srvprivate.key" \
    ".srvpublic.crt=$PKIROOT/client/leaf/.srvpublic.crt" \
    "CA/.fogCA.pem=$PKIROOT/root/ca/.fogCA.pem"; do
    name="${pair%%=*}"
    if [[ -L $LEG/$name ]]; then
        ok "A. $name is a symlink in \$snapindir/ssl"
    else
        bad "A. $name is not a symlink in \$snapindir/ssl"
    fi
    is "$(readlink -f "$LEG/$name")" "$(readlink -f "${pair#*=}")" "A. $name resolves to the live file"
done
[[ ! -e $LEG/CA/.fogCA.key ]] && ok "A. the root private key is not linked there" \
    || bad "A. the root private key was linked into \$snapindir/ssl"

# --- B. a name that already exists is left alone ----------------------------
rm -rf "$LEG"
mkdir -p "$LEG/CA"
echo "the admin's own" > "$LEG/CA/.fogCA.pem"
writeSettings "$PROG/pki/client"
runrevert --yes
is "$(cat "$LEG/CA/.fogCA.pem")" "the admin's own" "B. an existing CA/.fogCA.pem is not replaced"
[[ -L $LEG/.srvprivate.key ]] && ok "B. the missing names are still linked" \
    || bad "B. .srvprivate.key was not linked"
# The summary says what was linked and what was kept, not all three linked.
[[ $out == *"linked .srvprivate.key, .srvpublic.crt in $LEG"* ]] \
    && ok "B. the summary names the two names linked" \
    || bad "B. the summary does not name exactly the two names linked"
[[ $out == *"kept CA/.fogCA.pem in $LEG"* ]] \
    && ok "B. the summary names the name kept" \
    || bad "B. the summary does not name CA/.fogCA.pem as kept"

# --- C. an admin's own -c/--ssl-path is written as it is --------------------
rm -rf "$LEG"
writeSettings "$WORK/srv/fog-ssl"
runrevert --yes
tail_sslpath=$(grep '^sslpath=' "$PROG/.fogsettings" | tail -1)
is "$tail_sslpath" "sslpath='$WORK/srv/fog-ssl'" "C. sslpath keeps the admin's directory"
[[ ! -e $LEG ]] && ok "C. nothing is created in \$snapindir/ssl" \
    || bad "C. \$snapindir/ssl was created"

# --- D. the code folder of the root services (#3929) ------------------------
# Here because this is the test that runs a whole revert. A dry run keeps it.
mkdir -p "$PROG/lib/web/commons" "$PROG/service/etc"
echo "a password" > "$PROG/lib/web/commons/config"
echo "<?php // 1.6" > "$PROG/service/etc/config.php"
runrevert --dry-run
[[ -f $PROG/lib/web/commons/config ]] && ok "D. a dry run keeps the copy of the 1.6 code" \
    || bad "D. a dry run removed the copy of the 1.6 code"
runrevert --yes
is "$rc" "0" "D. the revert exits zero"
[[ ! -e $PROG/lib/web ]] && ok "D. the copy of the 1.6 code is gone, with its password file" \
    || bad "D. the copy of the 1.6 code is still there"
is "$(cat "$PROG/service/etc/config.php")" "<?php define('WEBROOT','$WORK/www/fog/');" \
    "D. etc/config.php names the web tree, as 1.5 writes it"
grep -q "systemctl start" "$LOG" && bad "D. a daemon of 1.6 was started on the 1.5 tree" \
    || ok "D. no daemon of 1.6 is started on the 1.5 tree"
[[ $out == *"left the FOG daemons stopped; the 1.5 installer starts them"* ]] \
    && ok "D. the summary says so" || bad "D. the summary does not say that the daemons are stopped"

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]] || exit 1
exit 0
