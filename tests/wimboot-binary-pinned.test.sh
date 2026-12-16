#!/bin/bash
#
# The wimboot binary FOG ships is the upstream release, byte for byte.
#
# packages/web/service/ipxe/wimboot is the x86_64 build, asset name
# "wimboot", of ipxe/wimboot release v2.9.0 (sha256
# 5f067ccdc4d084d5bf77b6c853bd0f8402dfc2b4cd1b103d358993ae97fae8e3, the
# digest GitHub shows for that release asset, 76064 bytes). A blob in git has
# no diff a reviewer can read, so this is what stands in for one: a file that
# no longer matches -- a stray re-sign, a partial copy, a "helpful" rebuild --
# fails here rather than on a client's screen.
#
# Also refuses a countersigned copy. installfog.sh countersigns the DEPLOYED
# file for Secure Boot (_resignKernels). The sync scripts exclude it for that
# reason. One pulled back into the tree would carry a server's key as though
# it were upstream. The added signature changes the file, so the sum catches it.
#
# wimboot is a bzImage-style PE, like the Memtest86+ binaries: "MZ" at 0 so
# UEFI firmware chains it as a PE, "HdrS" at 0x202 so iPXE on BIOS can load
# it as a kernel. Either missing and one platform stops booting it.
#
# Usage: bash tests/wimboot-binary-pinned.test.sh
# Exit status 0 = pass, 1 = fail.

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
f="$here/../packages/web/service/ipxe/wimboot"
want=5f067ccdc4d084d5bf77b6c853bd0f8402dfc2b4cd1b103d358993ae97fae8e3

fail=0
if [[ ! -f $f ]]; then
    echo "FAIL: wimboot is missing from packages/web/service/ipxe"
    exit 1
fi
got=$(sha256sum "$f" | awk '{print $1}')
if [[ $got != "$want" ]]; then
    echo "FAIL: wimboot sha256 $got, expected $want (wimboot v2.9.0 upstream)"
    fail=1
else
    echo "ok    wimboot matches upstream v2.9.0"
fi
if [[ $(dd if="$f" bs=1 skip=514 count=4 2>/dev/null) != HdrS ]]; then
    echo "FAIL: wimboot has no Linux boot-protocol header; BIOS clients cannot kernel it"
    fail=1
fi
if [[ $(dd if="$f" bs=1 count=2 2>/dev/null) != MZ ]]; then
    echo "FAIL: wimboot has no PE header; UEFI clients cannot chain it"
    fail=1
fi
[[ $fail -eq 0 ]] && echo "ok    wimboot carries both boot headers"

[[ $fail -eq 0 ]] || exit 1
echo "PASS"
