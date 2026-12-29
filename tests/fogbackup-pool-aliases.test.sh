#!/bin/bash
#
# FOGBackup leaves out the NFSv4 aliases of the additional storage pools (#3322).
#
#   tests/fogbackup-pool-aliases.test.sh
#
# An alias is a second mount of a whole pool below the image folder. The backup
# copied each pool through it. This runs the real backupImages() on a scratch
# image folder, and compares the result with a copy that has no alias.
#
# No root, no NFS, no install.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT

PASS=0; FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()  { [[ $1 == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }

body=$(sed -n '/^backupImages() {$/,/^}$/p' "$REPO/utils/FOGBackup/FOGBackup.sh")
[[ -n $body ]] || { echo "ERROR: backupImages() not found" >&2; exit 1; }
eval "$body"
dots() { :; }
handleError() { echo "$1"; }

prefix=$(sed -nE "s/^ *public const POOL_ALIAS_PREFIX = '(.*)';$/\1/p" "$REPO/packages/web/src/Util/ImageChunker.php")
is "$(grep -cF "/$prefix" "$REPO/utils/FOGBackup/FOGBackup.sh")" 2 'the script has the prefix that the installer uses'

# Every name, mode, time, size and link count.
listing() { (cd "$1" && find . ! -name "$prefix*" ! -path "*/$prefix*" -printf '%p %m %T@ %y %l %n\n' | sort); }
backup() {
    backupDir="$WORK/$1"
    mkdir -p "$backupDir"/{images,logs}
    screen=$(backupImages)
}

STORAGE_image_share_path="$WORK/store/images"
images=$STORAGE_image_share_path
mkdir -p "$images/dev" "$images/win 11" "$images/.chunks" "$images/-dash"
echo disk > "$images/win 11/d1p1.img"
echo marker > "$images/.mntcheck"
ln "$images/win 11/d1p1.img" "$images/.chunks/linked"
ln -s 'win 11' "$images/link"
chmod 0750 "$images"
touch -d '2020-01-01' "$images/win 11" "$images"
backup plain
is "$screen" 'Done' 'no alias: the backup is done'
is "$(listing "$backupDir/images/images")" "$(listing "$images")" 'no alias: the copy is complete'

mkdir -p "$images/${prefix}7/dev"
echo 'image of a pool' > "$images/${prefix}7/pool-image"
touch -d '2020-01-01' "$images"
backup alias
is "$screen" 'Done' 'an alias: the backup is done'
is "$(find "$backupDir" -name "$prefix*" -o -name pool-image)" '' 'an alias: nothing of the pool is copied'
is "$(listing "$backupDir/images/images")" "$(listing "$WORK/plain/images/images")" 'an alias: the rest is the same copy as without one'
is "$(cat "$images/${prefix}7/pool-image")" 'image of a pool' 'the alias itself is not changed'

STORAGE_image_share_path="$images/"
backup slash
is "$(listing "$backupDir/images/images")" "$(listing "$WORK/plain/images/images")" 'a slash at the end of the path makes no difference'

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]] || exit 1
exit 0
