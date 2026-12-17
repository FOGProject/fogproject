#!/bin/bash
#
# The Kernel Update and Initrd Update scripts are one script in two files.
#
#   tests/kernel-initrd-js-in-sync.test.sh
#
# fog.kernels.kernel.js and fog.kernels.initrd.js drive the same page shape
# (KernelManagement::_downloadView()). Each file sets its role on one
# line, `var role = 'kernel';` or `var role = 'initrd';`, and every other line
# is identical. #2344 made them identical; a fix made to one copy only is how
# they drifted before, so this test refuses any difference outside that line.
#
# KERNEL_JS and INITRD_JS point the test at other copies, which is how the
# mutation checks put a defect back without touching the real files. Each of
# these goes red: a line appended to one copy, and a role line that names the
# wrong role.
#
# No network, no root. Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
DIR="$REPO/packages/web/management/js/fog/kernels"
KERNEL_JS="${KERNEL_JS:-$DIR/fog.kernels.kernel.js}"
INITRD_JS="${INITRD_JS:-$DIR/fog.kernels.initrd.js}"

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }

for f in "$KERNEL_JS" "$INITRD_JS"; do
    [[ -f $f ]] || { echo "ERROR: $f not found" >&2; exit 1; }
done

echo "== each file names its own role, once =="
if [[ $(grep -c "^  var role = 'kernel';$" "$KERNEL_JS") -eq 1 ]]; then
    ok "kernel script sets role kernel"
else
    bad "kernel script must set var role = 'kernel'; exactly once"
fi
if [[ $(grep -c "^  var role = 'initrd';$" "$INITRD_JS") -eq 1 ]]; then
    ok "initrd script sets role initrd"
else
    bad "initrd script must set var role = 'initrd'; exactly once"
fi

echo "== every other line is the same =="
norm() { sed "s/^  var role = '\(kernel\|initrd\)';$/  var role = ROLE;/" "$1"; }
if out=$(diff -u <(norm "$KERNEL_JS") <(norm "$INITRD_JS")); then
    ok "the two scripts differ only in the role line"
else
    bad "the two scripts differ outside the role line"
    printf '%s\n' "$out"
fi

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
