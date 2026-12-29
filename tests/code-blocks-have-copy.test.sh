#!/bin/bash
#
# Every block of code on a page has a Copy button.
#
# FOGPageRender::codeBlock() makes the block, and one handler in fog.common.js
# copies its text. So no page writes <pre><code> by hand.
#
# This runs the real fog.common.js in jsdom (tests/lib/fog-page.js) on the real
# HTML of codeBlock(). The clipboard is made here.
#
# Usage: bash tests/code-blocks-have-copy.test.sh
# Exit status 0 = pass (or a local skip of the browser half), 1 = fail.

set -u
cd "$(dirname "$0")/.." || exit 1

BY_HAND="$(grep -rnE '<pre[^>]*>[[:space:]]*<code|user-select-all.*<code' \
    packages/web/src packages/web/management/js/fog \
    | grep -v 'src/Base/FOGPageRender.php')"
if [ -n "$BY_HAND" ]; then
    echo "FAIL: use FOGPageRender::codeBlock() for these blocks of code:"
    echo "$BY_HAND"
    exit 1
fi
echo "ok: no page writes a block of code by hand"

for TOOL in node php; do
    if ! command -v "$TOOL" >/dev/null 2>&1; then
        [ -n "${CI:-}" ] && { echo "FAIL: $TOOL is not installed"; exit 1; }
        echo "SKIP: $TOOL is not installed"
        exit 0
    fi
done

BLOCK="$(php -r '
require "tests/lib/fog-test-harness.php";
FogTestHarness::boot("code-blocks-have-copy");
echo "\n@@", \FOG\Base\FOGPage::codeBlock("line <one>\n  line \"two\" & three");
' 2>/dev/null)"
export BLOCK="${BLOCK##*@@}"

node <<'NODEEOF'
const { open, check, finish } = require('./tests/lib/fog-page.js');
const code = 'line <one>\n  line "two" & three';
const settle = () => new Promise((done) => { setTimeout(done, 20); });

// A page with one block. `clip` is the Clipboard API, null on plain HTTP.
const page = (clip, works = true) => {
  const win = open('<div id="page"></div>');
  const seen = [];
  Object.defineProperty(win, 'isSecureContext', { value: clip !== null });
  if (clip) {
    Object.defineProperty(win.navigator, 'clipboard', { value: { writeText: (text) => {
      seen.push(text);
      return works ? win.Promise.resolve() : win.Promise.reject(new Error('no'));
    } } });
  }
  win.document.execCommand = () => {
    seen.push(win.document.activeElement.value || win.document.querySelector('textarea').value);
    return works;
  };
  // The block comes after the script, as in an answer of the server.
  win.document.getElementById('page').innerHTML = process.env.BLOCK;
  const button = win.document.querySelector('.fog-code-copy');
  return { win, seen, button, label: () => button.textContent.trim() };
};

(async () => {
  let p = page('api');
  check('the block shows the code as text', code, p.win.document.querySelector('pre > code').textContent);
  check('the button says Copy', 'Copy', p.label());
  p.button.click();
  await settle();
  check('a click copies the code, unchanged', [code], p.seen);
  check('and says so', 'Copied', p.label());

  p = page(null);
  p.button.click();
  await settle();
  check('on plain HTTP it copies the same', [[code], 'Copied'], [p.seen, p.label()]);
  check('and leaves no field behind', 0, p.win.document.querySelectorAll('textarea').length);

  p = page('api', false);
  p.button.click();
  await settle();
  check('when the browser refuses, the code is marked for Ctrl+C', [code, 'Press Ctrl+C'],
    [p.win.getSelection().toString(), p.label()]);
  finish();
})();
NODEEOF
