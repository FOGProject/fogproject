#!/bin/bash
# A page script must not call a bare escapeHtml() it does not define (#2393).
#
# The shared helper is $.escapeHtml() in fog.common.js. A bare escapeHtml()
# resolves only in a file that declares its own (fog.host.edit.js does). In
# any other file it throws a ReferenceError at render time: the group Power
# Management table drew no rows that way, with no error the user could see.
#
# Usage: bash tests/js-bare-escapehtml.test.sh
# Exit status 0 = pass, 1 = fail.
set -u
root="$(cd "$(dirname "$0")/.." && pwd)"
dir="$root/packages/web/management/js/fog"
fail=0
while IFS= read -r -d '' f; do
    # A file that declares its own escapeHtml may call it bare.
    if grep -qE '(var|let|const|function)[[:space:]]+escapeHtml\b' "$f"; then
        continue
    fi
    # Any reference not reached through an object: a call, the function
    # passed by name (.map(escapeHtml)), or window.escapeHtml. $.escapeHtml
    # and other obj.escapeHtml pass. Comment lines (// or a block-comment *)
    # are skipped.
    hits="$(grep -nE '((^|[^.[:alnum:]_$])|window\.)escapeHtml\b' "$f" \
        | grep -vE '^[0-9]+:[[:space:]]*(//|\*|/\*)')"
    if [ -n "$hits" ]; then
        echo "FAIL: bare escapeHtml() in ${f#$root/}:"
        echo "$hits" | sed 's/^/  /'
        fail=1
    fi
done < <(find "$dir" -name '*.js' -print0)
if [ "$fail" -ne 0 ]; then
    exit 1
fi
echo "ok  no bare escapeHtml() outside a file that defines it"
