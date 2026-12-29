#!/bin/bash
#
# The certificate list of FOG Configuration -> Certificates in the browser (#4228).
#
# This EXECUTES fog.about.certificates.js with the real fog.common.js, jQuery
# and DataTables on a DOM (jsdom), on the HTML that FOGConfigurationPage draws.
# It checks that:
#  - the rows have every fact, in the order of the server, and no row has a
#    button or a link;
#  - Download is off with no row, on with one, and off while a search hides
#    the selected row;
#  - only one row can be selected, and Download opens the address of its slot;
#  - a click on a fingerprint does not select, and the next click in the row
#    does, also while the fingerprint is marked;
#  - Expires sorts by time, and a date that FOG cannot read comes last;
#  - a search finds the name, the subject, the issuer and the fingerprint;
#  - a subject with a tag is text.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node, php or jsdom missing the test FAILS if CI is
# set, and prints SKIP otherwise.
#
# Usage: bash tests/certificate-table-js.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u

ROOT="$(cd "$(dirname "$0")/.." && pwd)"

missing() {
    if [ -n "${CI:-}" ]; then
        echo "FAIL: $1"
        exit 1
    fi
    echo "SKIP: $1"
    exit 0
}

command -v node >/dev/null 2>&1 || missing "node is not installed"
command -v php >/dev/null 2>&1 || missing "php is not installed"

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT

FOG_TEST_ROOT="$ROOT" php >"$WORK/page.html" 2>"$WORK/errors" <<'PHPEOF'
<?php
require_once getenv('FOG_TEST_ROOT') . '/tests/lib/fog-test-harness.php';
FogTestHarness::boot('certificate-table-js');
FogTestHarness::fakeDb();
$cert = static function (string $slot, string $notAfter, array $more = []): array {
    return $more + [
        'slot' => $slot, 'present' => true, 'self_signed' => false, 'count' => 1,
        'subject' => "CN = subject-$slot", 'issuer' => "CN = issuer-$slot",
        'not_after' => $notAfter, 'sha256' => 'AA:' . strtoupper(bin2hex($slot))
    ];
};
$method = new \ReflectionMethod(\FOG\Pages\FOGConfigurationPage::class, '_certificateChain');
if (PHP_VERSION_ID < 80100) {
    $method->setAccessible(true);
}
// As text, "Dec 2027" is after "Apr 2035", and so is the year of the expired one.
$html = $method->invoke(new \FOG\Pages\FOGConfigurationPage(), ['certificates' => [
    $cert('root', 'Apr  1 00:00:00 2035 GMT', ['self_signed' => true]),
    $cert('webca', 'Dec  1 00:00:00 2027 GMT'),
    $cert('webchain', 'no date at all', ['count' => 2]),
    $cert('anchor', 'Jul  1 00:00:00 2034 GMT', ['self_signed' => true]),
    $cert('vhost', 'Mar  1 00:00:00 2020 GMT', ['subject' => 'CN = <b>bold</b> &amp; co']),
    $cert('commleaf', 'Jan  1 00:00:00 2033 GMT'),
    $cert('sbca', 'Jan  1 00:00:00 2032 GMT'),
    $cert('externalroot', 'Jan  1 00:00:00 2031 GMT', ['self_signed' => true])
]]);
while (ob_get_level()) {
    ob_end_clean();
}
echo $html;
PHPEOF

grep -q 'id="certificate-table"' "$WORK/page.html" || {
    echo "FAIL: FOGConfigurationPage drew no certificate table"
    cat "$WORK/errors"
    exit 1
}

node - "$ROOT" "$WORK/page.html" <<'NODEEOF'
const fs = require('fs');
const [ROOT, PAGE] = process.argv.slice(2);
const fogPage = require(ROOT + '/tests/lib/fog-page.js');
const same = fogPage.check;
const script = fs.readFileSync(ROOT + '/packages/web/management/js/fog/about/fog.about.certificates.js', 'utf8');
const ALL = ['root', 'webca', 'webchain', 'anchor', 'vhost', 'commleaf', 'sbca', 'externalroot'];

(async function() {
  const win = fogPage.open(fs.readFileSync(PAGE, 'utf8'), {tables: true, address: '?node=about&sub=certificates'});
  const $ = win.$;
  const settle = function() { return fogPage.settle(win); };
  $.ajaxTransport('+*', function() {
    return {
      send: function(headers, complete) { complete(200, 'x', {text: '{}'}, 'Content-Type: application/json'); },
      abort: function() {}
    };
  });
  // jsdom goes nowhere, and its location cannot be replaced. So the script
  // gets a window that writes down where it goes.
  const opened = [];
  win.Function('window', script)({location: {assign: function(url) { opened.push(url); }}});
  await settle();

  const slots = function() {
    return $('#certificate-table tbody tr[id]').toArray().map(function(tr) { return tr.id; });
  };
  const cell = function(slot, at) { return $('#' + slot + ' td').eq(at); };
  // A real click: jQuery's trigger() also runs the handlers of a button that is off.
  const click = function(el) {
    el.dispatchEvent(new win.MouseEvent('mousedown', {bubbles: true}));
    el.dispatchEvent(new win.MouseEvent('mouseup', {bubbles: true}));
    el.click();
  };
  const selected = function() {
    return $('#certificate-table tr.selected').toArray().map(function(tr) { return tr.id; });
  };
  const download = $('#certificate-download')[0];
  const state = function() { return [selected(), download.disabled ? 'off' : 'on']; };
  const search = async function(text) {
    $('.dt-search input').val(text).trigger('input');
    await settle();
  };

  // ------------------------------------------------------------------ the rows
  same('the order of the server', ALL, slots());
  same('no row has a button or a link', 0, $('#certificate-table tbody').find('button, a').length);
  same('name and description', ['Root', true],
    [cell('root', 0).find('strong').text(), /^The trust anchor/.test(cell('root', 0).find('small').text())]);
  same('a certificate that signed itself says so', ['CN = subject-root', ['Self-signed']],
    [cell('root', 1).find('code').text(), cell('root', 1).find('small').toArray().map(function(el) { return $(el).text(); })]);
  same('another names its issuer, and a bundle its number', ['Issued by CN = issuer-webchain', '2 certificates in this file'],
    cell('webchain', 1).find('small').toArray().map(function(el) { return $(el).text(); }));
  same('the expiry, with its badge, and a date that FOG cannot read as it is', ['2035-04-01', '2020-03-01', 'Expired', 'no date at all'],
    [cell('root', 2).text(), cell('vhost', 2).find('small').text(), cell('vhost', 2).find('.badge').text(), cell('webchain', 2).text()]);
  same('the fingerprint, which one click marks', ['AA:726F6F74', true, true],
    [cell('root', 3).text(), cell('root', 3).children('.user-select-all').length === 1, cell('root', 3).children('.font-monospace').length === 1]);
  same('a subject with a tag is text', ['CN = <b>bold</b> &amp; co', 0],
    [cell('vhost', 1).find('code').text(), $('#certificate-table tbody b').length]);
  const toolbar = $('.fog-dt-toolbar').text();
  same('the toolbar of the other tables, with nothing that selects more than one', [true, 1, false],
    [/Column Visibility/.test(toolbar), $('.fog-dt-toolbar .dt-search input').length, /Select All/.test(toolbar)]);
  same('all the rows in one box that scrolls, with no page bar', [1, 0], ['.dt-scroll-body', '.dt-paging, .dt-length'].map(function(sel) { return $(sel).length; }));

  // --------------------------------------------------------------- the button
  same('no row: Download is off', [[], 'off'], state());
  same('and says why', 'Select a certificate first', $(download).attr('title'));
  click(download);
  same('a click on it does nothing', [], opened);
  click(cell('root', 0)[0]);
  same('one row: Download is on', [['root'], 'on'], state());
  await settle();
  same('and has no hint', undefined, $(download).attr('title'));
  click(cell('webca', 1)[0]);
  same('a second row takes the place of the first', [['webca'], 'on'], state());
  click(cell('webca', 1)[0]);
  same('a click on the selected row clears it', [[], 'off'], state());
  for (const slot of ALL) {
    click(cell(slot, 0)[0]);
    click(download);
  }
  same('Download opens the address of each slot', ALL.map(function(slot) {
    return '?node=about&sub=certificatedownload&slot=' + slot;
  }), opened);

  click(cell('root', 0)[0]);
  await search('subject-webca');
  same('a search that hides the selected row turns Download off', [['webca'], 'off'], [slots(), state()[1]]);
  same('and it says why', 'Select a certificate first', $(download).attr('title'));
  opened.length = 0;
  click(download);
  same('so nothing opens', [], opened);
  await search('subject-root');
  same('a search that shows it leaves Download on', [['root'], [['root'], 'on']], [slots(), state()]);
  await search('');
  same('and so does no search', [ALL, [['root'], 'on']], [slots(), state()]);

  // ---------------------------------------------------------- the fingerprint
  click(cell('sbca', 3).children()[0]);
  same('a click on a fingerprint selects no row', [['root'], 'on'], state());
  win.getSelection().selectAllChildren(cell('sbca', 3).children()[0]);
  same('it is marked', 'AA:73626361', win.getSelection().toString());
  click(cell('sbca', 2)[0]);
  same('a click on another cell then selects the row', [['sbca'], 'on'], state());

  // ------------------------------------------------------ the search, the sort
  for (const [what, text] of [
    ['the name', 'Client communication certificate'], ['the subject', 'subject-commleaf'],
    ['the issuer', 'issuer-commleaf'], ['the fingerprint', 'AA:636F6D6D6C656166']
  ]) {
    await search(text);
    same('a search finds ' + what, ['commleaf'], slots());
  }
  await search('<b>bold</b> &amp;');
  same('and a tag, as text', ['vhost'], slots());
  await search('');
  const head = $('.dt-scroll-head thead th').eq(2)[0];
  const byTime = ['vhost', 'webca', 'externalroot', 'sbca', 'commleaf', 'anchor', 'root'];
  head.click();
  await settle();
  same('Expires sorts by time, with the date that FOG cannot read last', byTime.concat('webchain'), slots());
  head.click();
  await settle();
  same('and the other way round', ['webchain'].concat(byTime.slice().reverse()), slots());

  fogPage.finish();
}()).catch(function(e) {
  console.log('FAIL: ' + (e && e.stack || e));
  process.exit(1);
});
NODEEOF
