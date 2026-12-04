#!/bin/bash
#
# Guards where the installer puts udp-sender.
#
#   tests/installer-udpcast-sbindir.test.sh
#
# The FOGProject/udpcast Makefile.in defines sbindir = @sbindir@ but never
# defines exec_prefix, so make expands the default ${exec_prefix}/sbin to
# /sbin. FOG runs /usr/local/sbin/udp-sender, so an upgraded server kept its
# old IPv4 only binary. configureUDPCast() must pass a literal --sbindir.
# This is a source-shape pin on the ./configure line.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"

[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }

# Take only the body of configureUDPCast(), up to the next top-level function.
body="$(awk '/^configureUDPCast\(\) \{/{f=1} f&&/^}/{print; exit} f' "$FUNCS")"

if grep -Eq '^[[:space:]]*\./configure( .*)? --sbindir=/usr/local/sbin( |$)' <<<"$body"; then
    echo "  ok    configureUDPCast passes --sbindir=/usr/local/sbin to ./configure"
    exit 0
fi
echo "  FAIL  configureUDPCast ./configure line lacks --sbindir=/usr/local/sbin"
exit 1
