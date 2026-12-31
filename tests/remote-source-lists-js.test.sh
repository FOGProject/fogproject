#!/bin/bash
#
# The lists of source images, groups, snapins and printers on a Remote FOG card (#4207).
#
# This EXECUTES the whole page script with the real fog.common.js, jQuery,
# DataTables and Bootstrap on a DOM (jsdom), on the HTML that
# RemoteServerManagement makes. Only the wire is a stand-in. It checks that:
#  - each list is a table that can be searched and sorted, with no control in a row;
#  - the buttons below a list follow the ticked rows and the rights of the user;
#  - each action posts for the ticked rows, one after the other, a refusal does
#    not stop the next one, and Cancel and a server that does not answer do;
#  - a list opens, closes and opens again, also while an answer is on its way;
#  - a refused load keeps a list closed, or keeps the rows it has;
#  - the snapin list and the printer list ask for each page of the source;
#  - a value of the source with a tag is text;
#  - the reason that "Pull all images" did not add an image is text, and the
#    edit form shows and sends that option (#3089);
#  - a source printer is mapped, unlinked, or made here with the form of the
#    printer page, for the name and the type that the list showed (#3089);
#  - a saved link shows at once, also when the source refuses then (#4405);
#  - the token of a ready server can be replaced (#4405).
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node, php or jsdom missing the test FAILS if CI is
# set, and prints SKIP otherwise.
#
# Usage: bash tests/remote-source-lists-js.test.sh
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

node - "$ROOT" <<'NODEEOF'
const root = process.argv[2];
const jsdom = require(root + '/tests/lib/find-jsdom.js')(root);
if (!jsdom) {
  console.log((process.env.CI ? 'FAIL' : 'SKIP') + ': jsdom was not found (set FOG_JSDOM_PATH, or npm install jsdom)');
  process.exit(process.env.CI ? 1 : 0);
}
const lib = require(root + '/tests/lib/remote-server-page.js');
const html = lib.render(root, {all: ['*'], view: ['remoteserver.view'], printerForm: ['*']});

let failures = 0, count = 0;
function same(name, want, got) {
  count++;
  if (JSON.stringify(want) === JSON.stringify(got)) {
    return;
  }
  console.log('FAIL: ' + name + '\n  want ' + JSON.stringify(want) + '\n  got  ' + JSON.stringify(got));
  failures++;
}
const link = (id, state, more) => Object.assign({id, state, message: '', auto: 0}, more);
const image = (id, name, more) => Object.assign({
  id, name, generation: 1, size: 0, transferable: true, link: null, defaultName: name + ' here', defaultPath: '/images/' + id
}, more);
const snapin = (id, more) => Object.assign({id, name: 'Snapin ' + id, sha512: 'ab'.repeat(64), size: id, transferable: true, hasArguments: false}, more);
const GiB = 1073741824;
// A and B are linked, A is in conflict, and C, D and E are not linked.
const images = () => ({data: [
  image(1, 'A', {generation: 10, size: 9 * GiB, link: link(11, 'conflict', {auto: 1})}),
  image(2, 'B', {generation: 9, size: 10 * GiB, link: link(12, 'idle')}),
  image(3, 'C', {generation: 2, size: 1023}),
  image(4, 'D', {size: 2048, transferable: false}),
  image(5, 'E')
]});
const groups = () => ({data: [{name: 'Lab, north'}, {name: '<b>Office</b>'}, {name: 'Annex'}], sites: [{id: 4, name: '<i>Site</i>'}]});
const snapins = () => ({data: [snapin(1)], next: null, picks: [], groups: [{id: 1, name: 'default'}]});
const printer = (id, name, more) => Object.assign({
  id, name, type: 'Local', knownType: 'Local', typeName: 'TCP/IP Port Printer', hasDriver: false, hasConfig: false,
  serverId: 'ab'.repeat(16), linked: false, localID: 0, localName: ''
}, more);
// Lab has a local printer, Hall has one that the user may not see, Plot is of a
// type that this server does not know, and Desk and Room are not linked.
const printers = () => ({data: [
  printer(1, 'Lab', {hasDriver: true, linked: true, localID: 9, localName: 'Lab here'}),
  printer(2, 'Hall', {hasConfig: true, linked: true}),
  printer(3, 'Plot', {type: '<b>Plotter</b>', knownType: '', typeName: '<b>Plotter</b>'}),
  printer(4, 'Desk', {type: 'cups', knownType: 'Cups', typeName: 'CUPS Printer'}),
  printer(5, 'Room', {linked: true, localID: 8, localName: '<b>Room</b> here'})
], next: null, local: [{id: 8, name: '<b>Room</b> here'}, {id: 9, name: 'Lab here'}]});
const lists = {getRemoteImages: images, getRemoteGroups: groups, getRemoteSnapins: snapins, getRemotePrinters: printers};
const KINDS = ['images', 'groups', 'snapins', 'printers'];
const SUBS = {images: 'getRemoteImages', groups: 'getRemoteGroups', snapins: 'getRemoteSnapins', printers: 'getRemotePrinters'};
const NO_ANSWER = 'The server gave no answer.';
const TOO_MANY = 'The source sent too many snapins to list.';
// The page with each may-* flag of the list off, but for the given ones.
const only = (...flags) => html.all.replace(/data-may-(edit|pull|pull-group|pick-snapin|map-printer|create-printer)="1"/g,
  (all, flag) => flags.includes(flag) ? all : 'data-may-' + flag + '=""');
const pages = [];
async function open(answers, servers, page) {
  const p = await lib.open(root, jsdom, page || html.all, servers || [{id: 7}], Object.assign({}, lists, answers));
  pages.push(p);
  return p;
}
const refresh = async (p, id, kind) => {
  p.box(id, kind).find('.dt-buttons button').filter((i, b) => /Refresh/.test(p.$(b).text()))[0].click();
  await lib.settle();
};
const sort = (p, kind, at, dir) => {
  p.table(7, kind).order([at, dir || 'asc']).draw();
  return p.cells(7, kind, 0);
};
const texts = p => p.toasts.map(toast => toast[1]);

(async function() {
  // ---------------------------------------------------------------- the tables
  let p = await open();
  for (const kind of KINDS) {
    await p.click(7, 'show-' + kind);
    const box = p.box(7, kind);
    same(kind + ': one DataTable with the ID of the server', ['remoteserver-' + kind + '-7', true],
      [box.find('table[id]').attr('id'), p.$.fn.dataTable.isDataTable(box.find('table[id]')[0])]);
    same(kind + ': no control in a row', 0, box.find('tbody').find('button, input, select').length);
    same(kind + ': the buttons are right after the container', true,
      box.find('.dt-container').next().is('.btn-actionbox[data-select-hint="Select one or more rows first"]'));
    same(kind + ': the button reads Hide', 'Hide source ' + kind, p.btn(7, 'show-' + kind).text());
  }
  const heads = kind => p.box(7, kind).find('.dt-scroll-head thead th').get().map(th => p.$(th).text());
  same('images: columns', ['Name', 'Generation', 'Size', 'Ready to pull', 'Local copy', 'Auto'], heads('images'));
  same('groups: columns', ['Host group'], heads('groups'));
  same('snapins: columns', ['Name', 'Size', 'SHA-512', 'Local copy'], heads('snapins'));
  same('printers: columns', ['Name', 'Printer Type', 'Driver file on the source', 'Settings file on the source', 'Local printer'], heads('printers'));
  same('snapins: SHA-512 can break in its cell', true, p.$(p.rows(7, 'snapins')[0]).children().eq(2).hasClass('text-break'));
  same('images: Auto is Yes or No for a linked image and empty for another', ['Yes', 'No', '', '', ''], p.cells(7, 'images', 5));
  same('images: Generation sorts by number', ['A', 'B', 'C'], sort(p, 'images', 1, 'desc').slice(0, 3));
  same('images: Size sorts by bytes', ['E', 'C', 'D', 'A', 'B'], sort(p, 'images', 2));
  same('images: and shows units', ['0 B', '1023 B', '2.0 KiB', '9.0 GiB', '10.0 GiB'], p.cells(7, 'images', 2));
  p.table(7, 'images').search('9.0 GiB').draw();
  same('images: a search finds the size that shows', ['A'], p.cells(7, 'images', 0));
  const classes = kind => p.box(7, kind).find('.btn-actionbox button').not('.dropdown-toggle-split').get().map(b => {
    const group = p.$(b).closest('.btn-group');
    return [p.$(b).text(), p.$(b).is('.dropdown-item') ? 'menu' : b.className.match(/btn btn-(\w+)/)[1],
      (group.length ? group : p.$(b)).is('.float-start') ? 'left' : 'right'].join(' ');
  });
  same('images: the buttons', ['Unlink selected danger left', 'Accept source copy warning left', 'Pull now secondary left',
    'Turn on Auto menu left', 'Turn off Auto menu left', 'Pull primary right'], classes('images'));
  same('groups: the button', ['Pull group primary right'], classes('groups'));
  same('snapins: the button', ['Pick snapin primary right'], classes('snapins'));
  same('printers: the buttons', ['Unlink selected danger left', 'Map printer primary right', 'Create a local printer menu right'],
    classes('printers'));

  p = await open({
    getRemoteImages: {data: [
      image(1, '<b>one</b>', {link: link(1, 'pulling', {message: '<b>cut</b>'})}),
      image(2, 'two', {link: link(2, 'pulling')}), image(3, 'three', {link: link(3, 'from <b>later</b>')})
    ]},
    getRemoteSnapins: {data: [snapin(1, {name: '<b>s</b>'})], next: null, groups: [],
      picks: [{rspSourceID: 1, rspState: 'failed', rspMessage: '<b>m</b>'}]}
  });
  for (const kind of KINDS) {
    await p.click(7, 'show-' + kind);
    same(kind + ': a tag is text', 0, p.box(7, kind).find('tbody b, tbody i').length);
  }
  same('images: a name with a tag shows', '<b>one</b>', p.cells(7, 'images', 0)[0]);
  same('images: paused with its message, then the state, then an unknown state',
    ['Paused - <b>cut</b>', 'Unknown', 'Pulling'], p.cells(7, 'images', 4));
  p.table(7, 'images').search('<b>one').draw();
  same('images: a search finds the text of a tag', ['<b>one</b>'], p.cells(7, 'images', 0));
  same('groups: a name with a tag shows', true, p.cells(7, 'groups', 0).includes('<b>Office</b>'));
  same('snapins: a name and a message with a tag show', ['<b>s</b>', 'Failed: <b>m</b>'],
    [p.cells(7, 'snapins', 0)[0], p.cells(7, 'snapins', 3)[0]]);

  // ---------------------------------------------------------------- pull all images (#3089)
  p = await open({getRemoteImages: {data: [
    image(1, 'Ubuntu', {reason: 'An image named <b>Ubuntu</b> exists already.'}), image(2, 'win11')
  ]}}, [{id: 7, pullAll: 1, pullAllError: 'No image is added: <b>why</b>'}, {id: 8, pullAll: 0}]);
  same('card: why no image is added shows as text, on its own server', [true, false],
    [7, 8].map(id => p.$('.remoteserver-card[data-id="' + id + '"] .remoteserver-status').text().includes('No image is added: <b>why</b>')));
  await p.click(7, 'show-images');
  same('images: the reason that an image was not added shows as text', ['An image named <b>Ubuntu</b> exists already.', ''],
    p.cells(7, 'images', 4));
  await p.tick(7, 'images', 'Ubuntu');
  same('images: and Pull is on for it', ['pull-open'], p.on(7, 'images'));
  const pullAll = p.$('#remoteserver-edit-pull-all');
  for (const [id, was] of [[7, true], [8, false]]) {
    await p.click(id, 'edit');
    same('edit: the option shows the value of server ' + id, was, pullAll.prop('checked'));
    await p.press('#remoteserver-edit-commit');
    same('edit: an unchanged option is sent as it is', ['editserver', was ? '1' : '0'], [p.last().sub, p.last().data.pullall]);
    p.last().reply(409, {error: 'no'});
    await lib.settle();
    pullAll[0].click();
    await p.press('#remoteserver-edit-commit');
    same('edit: a changed option is sent', was ? '0' : '1', p.last().data.pullall);
    p.last().reply(409, {error: 'no'});
    await lib.settle();
  }

  // ---------------------------------------------------------------- the rights
  p = await open({}, null, html.view);
  await p.click(7, 'show-images');
  await p.click(7, 'show-groups');
  same('a user who may only view has no snapin list and no printer list', 0, p.btn(7, 'show-snapins').add(p.btn(7, 'show-printers')).length);
  for (const kind of ['images', 'groups']) {
    await p.tick(7, kind, p.cells(7, kind, 0)[0]);
    same(kind + ': a user who may only view gets the rows, no tick and no button',
      [kind === 'images' ? 5 : 3, 0, 0, 0], [p.rows(7, kind).length, p.ticked(7, kind).length,
        p.box(7, kind).find('.btn-actionbox').length, p.box(7, kind).find('.buttons-select-all').length]);
  }
  same('groups: and the names', ['<b>Office</b>', 'Annex', 'Lab, north'], p.cells(7, 'groups', 0));
  same('and no dialog to unlink, accept or pull a group', 0, p.$('.remoteserver-rows-modal').length);
  same('and none to map or create a printer', 0, p.$('[id^=remoteserver-map-printer], [id^=remoteserver-create-printer]').length);
  for (const [flag, kind, want] of [
    ['edit', 'images', ['unlink', 'accept', 'pull-now', 'auto-on', 'auto-off']], ['pull', 'images', ['pull-open']],
    ['pull-group', 'images', null], ['edit', 'groups', null], ['pull', 'groups', null], ['pull-group', 'groups', ['pull-group']],
    ['pick-snapin', 'snapins', ['pick-snapin']], ['pick-snapin', 'images', null],
    ['map-printer', 'printers', ['unlink-printer', 'map-printer']]
  ]) {
    p = await open({}, null, only(flag));
    await p.click(7, 'show-' + kind);
    const box = p.box(7, kind).find('.btn-actionbox');
    same(kind + ': only the buttons of may-' + flag, want, box.length
      ? box.find('button[class*=remoteserver-]').get().map(b => /remoteserver-([a-z-]+)$/.exec(b.className)[1]) : null);
  }

  // ------------------------------------------------- the buttons and the ticks
  p = await open();
  await p.click(7, 'show-images');
  const title = name => p.btn(7, name).attr('title');
  same('images: nothing ticked, nothing on', [], p.on(7, 'images'));
  same('images: the hints with nothing ticked', ['Select one or more linked images', 'Select one image'], [title('unlink'), title('pull-open')]);
  await p.tick(7, 'images', 'A');
  same('images: one image in conflict', ['unlink', 'accept', 'pull-now', 'auto-on', 'auto-off'], p.on(7, 'images'));
  same('images: Pull says that the image is linked', 'This image is linked already.', title('pull-open'));
  await p.tick(7, 'images', 'B');
  same('images: A in conflict and B not: Accept source copy is off', ['unlink', 'pull-now', 'auto-on', 'auto-off'], p.on(7, 'images'));
  await p.tick(7, 'images', 'C');
  same('images: with C, not linked, all are off', [], p.on(7, 'images'));
  same('images: and the arrow', true, p.box(7, 'images').find('.dropdown-toggle-split').prop('disabled'));
  await p.tick(7, 'images', 'A', 'B');
  same('images: C alone can be pulled', ['pull-open'], p.on(7, 'images'));
  await p.tick(7, 'images', 'E');
  same('images: two images cannot', [[], 'Select one image'], [p.on(7, 'images'), title('pull-open')]);
  await p.tick(7, 'images', 'C', 'E', 'D');
  same('images: one that is not ready cannot', [[], 'The source is not ready to send this image.'],
    [p.on(7, 'images'), title('pull-open')]);

  // --------------------------------------------------------------------- Pull
  await p.tick(7, 'images', 'D', 'C');
  await p.click(7, 'pull-open');
  same('Pull opens its dialog with the name and the path of the row', ['C', 'C here', '/images/3'],
    [p.$('#remoteserver-pull-source').text(), p.$('#remoteserver-pull-name').val(), p.$('#remoteserver-pull-path').val()]);
  await p.press('#remoteserver-pull-commit');
  same('Pull posts pick', [['pick', {id: '7', remoteid: '3', name: 'C here', path: '/images/3', auto: '0'}]], p.posts());
  let asked = p.reads.length;
  p.last().reply(200, {msg: 'ok'});
  await lib.settle();
  same('and then the list loads again, not the cards', [asked + 1, SUBS.images], [p.reads.length, p.reads[p.reads.length - 1].sub]);

  // ------------------------------------------ Pull now, the example of the issue
  p = await open();
  await p.click(7, 'show-images');
  await p.tick(7, 'images', 'A', 'B');
  await p.click(7, 'pull-now');
  same('Pull now: one post at a time', [['pullnow', {link: '11'}]], p.posts());
  same('Pull now: the link buttons are off meanwhile', [], p.on(7, 'images'));
  const refusal = 'The local copy changed. Accept the source copy first.';
  p.last().reply(409, {error: refusal});
  await lib.settle(5);
  same('Pull now: a refusal does not stop the next one', ['pullnow', {link: '12'}], p.posts()[1]);
  asked = p.reads.length;
  p.last().reply(200, {msg: 'The pull starts at the next pass.'});
  await lib.settle();
  same('Pull now: the reason of the refusal shows', [refusal, 'The pull starts at the next pass.'], texts(p));
  same('Pull now: the list loads again, and the refused row keeps its tick', [asked + 1, ['A']], [p.reads.length, p.ticked(7, 'images')]);
  same('Pull now: the buttons are on again', ['unlink', 'accept', 'pull-now', 'auto-on', 'auto-off'], p.on(7, 'images'));

  // --------------------------------------------------------------------- Auto
  for (const [name, auto] of [['auto-on', '1'], ['auto-off', '0']]) {
    p = await open();
    await p.click(7, 'show-images');
    await p.tick(7, 'images', 'A', 'B');
    await p.click(7, name);
    p.last().reply(200, {msg: 'Saved.'});
    p.last().reply(200, {msg: 'Saved.'});
    same(name + ' posts for each row', [['setauto', {link: '11', auto}], ['setauto', {link: '12', auto}]], p.posts());
  }

  // --------------------------------------------- Unlink, three rows, one refused
  const linked = () => ({data: ['A', 'B', 'C'].map((name, i) => image(i + 1, name, {link: link(i + 11, 'idle')}))});
  p = await open({getRemoteImages: linked});
  await p.click(7, 'show-images');
  await p.tick(7, 'images', 'A', 'B', 'C');
  await p.click(7, 'unlink');
  const question = name => p.$('#remoteserver-' + name + '-modal .remoteserver-rows-question').text();
  same('Unlink opens a dialog of its own that names the images', [true, ['A', 'B', 'C'],
    'Unlink each image below? It stays on this server as a local image.'], [p.shows('unlink'), p.names('unlink'), question('unlink')]);
  same('and posts nothing yet', [], p.posts());
  await p.press('#remoteserver-unlink-commit');
  await p.press('#remoteserver-unlink-commit');
  same('Unlink: one post, also after two clicks', [['unlink', {link: '11'}]], p.posts());
  p.last().reply(200, {msg: 'ok'});
  p.last().reply(500, {error: 'The image could not be unlinked.'});
  p.last().reply(200, {msg: 'ok'});
  await lib.settle();
  same('Unlink: the first and the third are done', ['11', '12', '13'], p.posts().map(post => post[1].link));
  same('Unlink: the reason of the second shows, and the dialog stays', [['B: The image could not be unlinked.'], true],
    [p.names('unlink'), p.shows('unlink')]);
  await p.press('#remoteserver-unlink-commit');
  same('Unlink: the button asks again for the refused one only', [4, '12', ['B']],
    [p.posts().length, p.posts()[3][1].link, p.names('unlink')]);
  p.last().reply(200, {msg: 'ok'});
  await lib.settle();
  same('Unlink: then the dialog closes', false, p.shows('unlink'));

  p = await open({getRemoteImages: {data: [image(1, 'A', {link: link(11, 'moving')}), image(2, 'B', {link: link(12, 'idle')})]}});
  await p.click(7, 'show-images');
  await p.tick(7, 'images', 'A', 'B');
  await p.click(7, 'unlink');
  same('Unlink warns about a moving image and names it', [true, ['A (Moving files)', 'B']],
    [/are moving now: that image stays disabled/.test(question('unlink')), p.names('unlink')]);
  await p.press('#remoteserver-unlink-cancel');
  await p.tick(7, 'images', 'A');
  await p.click(7, 'unlink');
  same('and not when no ticked image moves', [false, ['B']], [/moving/.test(question('unlink')), p.names('unlink')]);

  // ------------------------------------------------- Cancel, and no answer at all
  p = await open({getRemoteImages: linked});
  await p.click(7, 'show-images');
  await p.tick(7, 'images', 'A', 'B', 'C');
  await p.click(7, 'unlink');
  await p.press('#remoteserver-unlink-commit');
  await p.press('#remoteserver-unlink-cancel');
  same('Cancel closes the dialog, and the buttons wait for the open post', [false, []], [p.shows('unlink'), p.on(7, 'images')]);
  p.last().reply(200, {msg: 'ok'});
  await lib.settle();
  same('Cancel: no more posts go out, and the rest stays ticked', [1, ['B', 'C']], [p.posts().length, p.ticked(7, 'images')]);
  same('Cancel: the buttons are on again', ['unlink', 'pull-now', 'auto-on', 'auto-off'], p.on(7, 'images'));
  await p.click(7, 'unlink');
  await p.press('#remoteserver-unlink-commit');
  asked = p.reads.length;
  p.last().drop();
  await lib.settle();
  same('no answer: no more posts go out', 2, p.posts().length);
  same('no answer: the page says so once', 1, texts(p).filter(text => text === NO_ANSWER).length);
  same('no answer: the list loads again and the dialog keeps the rows', [asked + 1, ['B', 'C']], [p.reads.length, p.names('unlink')]);

  // ------------------------------------------------------------ Accept source copy
  p = await open({getRemoteImages: {data: [image(1, 'A', {link: link(11, 'conflict')}), image(2, 'B', {link: link(12, 'conflict')})]}});
  await p.click(7, 'show-images');
  await p.tick(7, 'images', 'A', 'B');
  await p.click(7, 'accept');
  same('Accept source copy names the images first', [true, ['A', 'B'], []], [p.shows('accept'), p.names('accept'), p.posts()]);
  await p.press('#remoteserver-accept-commit');
  p.last().reply(200, {msg: 'ok'});
  p.last().reply(200, {msg: 'ok'});
  await lib.settle();
  same('and then posts for each one', [['accept', {link: '11'}], ['accept', {link: '12'}]], p.posts());
  same('and closes', false, p.shows('accept'));

  // ------------------------------------------------------------------ Pull group
  p = await open();
  await p.click(7, 'show-groups');
  same('groups: nothing ticked, nothing on, no site above the table', [[], 0, 'Select one or more rows first'],
    [p.on(7, 'groups'), p.box(7, 'groups').find('.remoteserver-pull-site').length, title('pull-group')]);
  await p.tick(7, 'groups', 'Lab, north', '<b>Office</b>');
  await p.click(7, 'pull-group');
  const site = p.$('#remoteserver-pull-group-site');
  same('Pull group names the groups as text', ['<b>Office</b>', 'Lab, north'], p.names('pull-group'));
  same('Pull group offers the sites and starts blank', [false, '', ['The site of the same name as on the source', '<i>Site</i>']],
    [p.$('#remoteserver-pull-group-sites').hasClass('d-none'), site.val(), site.find('option').get().map(o => p.$(o).text())]);
  site.val('4');
  await p.press('#remoteserver-pull-group-commit');
  same('Pull group: the choice stays while the posts go out', true, site.prop('disabled'));
  p.last().reply(200, {msg: 'ok'});
  p.last().reply(409, {error: 'No.'});
  await lib.settle();
  same('Pull group posts one site for each group', [['pullgroup', {id: '7', group: '<b>Office</b>', site: '4'}],
    ['pullgroup', {id: '7', group: 'Lab, north', site: '4'}]], p.posts());
  same('Pull group: a refused group stays, also ticked, with a comma in its name', [['Lab, north: No.'], ['Lab, north']],
    [p.names('pull-group'), p.ticked(7, 'groups')]);
  same('Pull group asks in the dialog only', 0, p.confirms);
  p = await open({getRemoteGroups: {data: [{name: 'Lab'}], sites: []}});
  await p.click(7, 'show-groups');
  await p.tick(7, 'groups', 'Lab');
  await p.click(7, 'pull-group');
  same('Pull group: no site to choose, no field', true, p.$('#remoteserver-pull-group-sites').hasClass('d-none'));
  await p.press('#remoteserver-pull-group-commit');
  same('and the site is empty', '', p.posts()[0][1].site);

  // ----------------------------------------------------------------- the snapins
  const bySource = total => request => {
    const from = request.after, data = [];
    for (let id = from + 1; id <= Math.min(from + 100, total); id++) {
      data.push(snapin(id));
    }
    return {data, next: from + 100 < total ? from + 100 : null, picks: [], groups: [{id: 1, name: 'default'}]};
  };
  p = await open({getRemoteSnapins: bySource(250)});
  p.btn(7, 'show-snapins')[0].click();
  same('snapins: Show is off while the first load runs', true, p.btn(7, 'show-snapins').prop('disabled'));
  p.btn(7, 'show-snapins')[0].click();
  await lib.settle(60);
  same('snapins: the requests follow the cursor, one load only', [0, 100, 200],
    p.reads.filter(r => r.sub === SUBS.snapins).map(r => r.after));
  same('snapins: 250 rows', 250, p.table(7, 'snapins').rows().count());
  p.table(7, 'snapins').search('Snapin 240').draw();
  same('snapins: a search finds number 240', ['Snapin 240'], p.cells(7, 'snapins', 0));
  p.table(7, 'snapins').search('').draw();
  same('snapins: Size sorts by bytes', 'Snapin 250', sort(p, 'snapins', 1, 'desc')[0]);

  const pick = (id, state) => ({rspSourceID: id, rspSourceName: 'Snapin ' + id, rspHash: 'ab'.repeat(64), rspLocalID: 1, rspState: state, rspMessage: ''});
  const many = [1, 2, 3, 4, 5, 6, 7].map(id => snapin(id, {transferable: id !== 2}));
  const picks = [pick(3, 'complete'), pick(4, 'queued'), pick(5, 'running'), pick(6, 'cleanup'), pick(7, 'failed')];
  p = await open({getRemoteSnapins: {data: many, next: null, picks, groups: [{id: 1, name: 'default'}]}});
  await p.click(7, 'show-snapins');
  for (const [id, want, why] of [[1, true, undefined], [2, false, 'The source cannot send this snapin.'],
    [3, false, 'This snapin is already here. Delete the local snapin to pick it again.'],
    [4, false, 'The last pick of this snapin is not finished.'], [5, false, 'The last pick of this snapin is not finished.'],
    [6, false, 'The last pick of this snapin is not finished.'], [7, true, undefined]]) {
    await p.tick(7, 'snapins', 'Snapin ' + id);
    same('Pick snapin with snapin ' + id, [want, why], [p.on(7, 'snapins').length === 1, title('pick-snapin')]);
    await p.tick(7, 'snapins', 'Snapin ' + id);
  }
  await p.tick(7, 'snapins', 'Snapin 1', 'Snapin 7');
  same('Pick snapin is off for two', [[], 'Select one snapin'], [p.on(7, 'snapins'), title('pick-snapin')]);
  await p.tick(7, 'snapins', 'Snapin 1');
  await p.click(7, 'pick-snapin');
  p.$('form.modal-content').trigger('submit');
  same('Pick snapin posts for the ticked snapin', ['pickSnapin', '7', '7', 'Snapin 7'],
    [p.last().sub, p.last().data.id, p.last().data.source, p.last().data.sourceName]);
  asked = p.reads.length;
  p.last().reply(200, {msg: 'ok'});
  await lib.settle();
  same('and then the list loads again', asked + 1, p.reads.length);
  p = await open({getRemoteSnapins: Object.assign(snapins(), {groups: []})});
  await p.click(7, 'show-snapins');
  await p.tick(7, 'snapins', 'Snapin 1');
  same('Pick snapin is off with no storage group', [[], 'There is no storage group to pick this snapin into.'],
    [p.on(7, 'snapins'), title('pick-snapin')]);

  // The limit of the requests, first for a first load and then for a Refresh.
  p = await open({getRemoteSnapins: request => ({data: [snapin(request.after + 1)], next: request.after + 1, picks: [], groups: []})});
  p.btn(7, 'show-snapins')[0].click();
  for (let i = 0; i < 400 && p.btn(7, 'show-snapins').prop('disabled'); i++) {
    await lib.settle(50);
  }
  same('snapins: after 1,000 requests the load is refused', [1000, [TOO_MANY], 0, 'Show source snapins'],
    [p.reads.filter(r => r.sub === SUBS.snapins).length, texts(p), p.box(7, 'snapins').children().length, p.btn(7, 'show-snapins').text()]);

  // A refused second page.
  p = await open({getRemoteSnapins: null});
  p.btn(7, 'show-snapins')[0].click();
  p.last().reply(200, bySource(250)({after: 0}));
  same('snapins: the second page is asked for', 100, p.last().after);
  p.last().reply(502, {error: 'The source is away.'});
  await lib.settle();
  same('snapins: a refused second page opens no list', [0, 'Show source snapins', false, ['The source is away.']],
    [p.box(7, 'snapins').children().length, p.btn(7, 'show-snapins').text(), p.btn(7, 'show-snapins').prop('disabled'), texts(p)]);
  p.btn(7, 'show-snapins')[0].click();
  p.last().reply(200, bySource(2)({after: 0}));
  await lib.settle();
  await refresh(p, 7, 'snapins');
  p.last().reply(200, bySource(250)({after: 0}));
  p.last().reply(502, {error: 'The source is away.'});
  await lib.settle();
  same('snapins: a refused second page of Refresh keeps the rows of before', ['Snapin 1', 'Snapin 2'], p.cells(7, 'snapins', 0));

  // The list closes between two pages, by its button and by new cards.
  for (const [how, close] of [['the list closes', () => p.click(7, 'show-snapins')], ['the cards are drawn again', async () => {
    p.$('#remoteserver-name').val('new');
    await p.press('#remoteserver-add');
    p.sent.find(one => one.sub === 'addserver').reply(200, {msg: 'ok'});
    await lib.settle();
  }]]) {
    await refresh(p, 7, 'snapins');
    const page = p.last();
    await close();
    asked = p.reads.filter(r => r.sub === SUBS.snapins).length;
    page.reply(200, bySource(250)({after: 0}));
    await lib.settle();
    same('snapins: no more pages after ' + how, [asked, 0, 'Show source snapins'],
      [p.reads.filter(r => r.sub === SUBS.snapins).length, p.box(7, 'snapins').children().length, p.btn(7, 'show-snapins').text()]);
    p.btn(7, 'show-snapins')[0].click();
    p.last().reply(200, bySource(2)({after: 0}));
    await lib.settle();
    same('snapins: and it opens again', 2, p.rows(7, 'snapins').length);
  }

  // ---------------------------------------------------------------- the printers (#3089)
  p = await open();
  p.printerForm = html.printerForm;
  await p.click(7, 'show-printers');
  const row = name => p.rows(7, 'printers').find(tr => p.$(tr).children().first().text() === name);
  const texted = name => p.$(row(name)).children().get().map(td => p.$(td).text());
  same('printers: the cells of a mapped printer', ['Lab', 'TCP/IP Port Printer', 'Yes', 'No', 'Lab here'], texted('Lab'));
  same('printers: and its link', '../management/index.php?node=printer&sub=edit&id=9', p.$(row('Lab')).find('a').attr('href'));
  same('printers: a local printer that the user may not see has no link', ['A printer that you may not see', 0],
    [texted('Hall')[4], p.$(row('Hall')).find('a').length]);
  same('printers: an unknown type shows as text', '<b>Plotter</b> (not known on this server)', texted('Plot')[1]);
  same('printers: a name with a tag shows', '<b>Room</b> here', texted('Room')[4]);
  p.table(7, 'printers').search('Lab here').draw();
  same('printers: a search finds the local name', ['Lab'], p.cells(7, 'printers', 0));
  p.table(7, 'printers').search('').draw();
  const why = () => ['unlink-printer', 'map-printer', 'create-printer'].map(name => p.btn(7, name).attr('data-hint') || '');
  const NOT_LINKED = 'Select one or more printers that have a local printer', ONE = 'Select one printer',
    HIDDEN = 'You may not see the local printer of this row. Ask an administrator to change it.',
    UPDATE = 'This server does not know this printer type. Update this FOG server.';
  same('printers: with no row every button is off', [[], [NOT_LINKED, ONE, ONE]], [p.on(7, 'printers'), why()]);
  for (const [ticked, on, hints] of [
    [['Lab'], ['unlink-printer', 'map-printer', 'create-printer'], [NOT_LINKED, '', '']],
    [['Desk'], ['map-printer', 'create-printer'], [NOT_LINKED, '', '']],
    [['Lab', 'Room'], ['unlink-printer'], [NOT_LINKED, ONE, ONE]],
    [['Lab', 'Desk'], [], [NOT_LINKED, ONE, ONE]],
    [['Hall'], [], [HIDDEN, HIDDEN, HIDDEN]],
    [['Lab', 'Hall'], [], [HIDDEN, ONE, ONE]],
    [['Plot'], [], [NOT_LINKED, UPDATE, UPDATE]]
  ]) {
    await p.tick(7, 'printers', ...ticked);
    same('printers: the buttons for ' + ticked, [on, hints], [p.on(7, 'printers'), why()]);
    await p.tick(7, 'printers', ...ticked);
  }

  // Map: the post names what the list showed.
  const fields = (id, name, type, expected) => ({id: '7', source: String(id), serverId: 'ab'.repeat(16), sourceName: name, sourceType: type,
    expected: String(expected)});
  await p.tick(7, 'printers', 'Desk');
  await p.click(7, 'map-printer');
  const choiceOf = page => page.$('#remoteserver-map-printer-local'), choice = choiceOf(p);
  same('Map printer: the dialog names the printer and offers the local ones as text', [true, 'Desk', ['Choose', '<b>Room</b> here', 'Lab here'], 0],
    [p.shows('map-printer'), p.$('#remoteserver-map-printer-modal .remoteserver-printer-name').text(),
      choice.find('option').get().map(o => p.$(o).text()), choice.find('b').length]);
  same('Map printer: Map is off with no choice', true, p.$('#remoteserver-map-printer-commit').prop('disabled'));
  choice.val('9').trigger('change');
  await p.press('#remoteserver-map-printer-commit');
  same('Map printer: the post', ['mapRemotePrinter', Object.assign({target: '9'}, fields(4, 'Desk', 'cups', 0))], p.posts().pop());
  same('Map printer: Map is off while the post goes out', true, p.$('#remoteserver-map-printer-commit').prop('disabled'));
  asked = p.reads.length;
  p.last().reply(409, {error: 'Changed.'});
  await lib.settle();
  same('Map printer: a refusal keeps the dialog, for another try', [true, false, 'Changed.', asked],
    [p.shows('map-printer'), p.$('#remoteserver-map-printer-commit').prop('disabled'), texts(p).pop(), p.reads.length]);
  await p.press('#remoteserver-map-printer-commit');
  p.last().reply(200, {msg: 'ok'});
  await lib.settle();
  same('Map printer: then the dialog closes and the list loads again', [false, asked + 1], [p.shows('map-printer'), p.reads.length]);
  await p.tick(7, 'printers', ...p.ticked(7, 'printers'), 'Lab');
  await p.click(7, 'map-printer');
  same('Map printer: a mapped printer shows its local printer', '9', choice.val());
  await p.press('#remoteserver-map-printer-close');

  // Create: the form of the printer page, in the dialog.
  await p.tick(7, 'printers', 'Lab', 'Desk');
  await p.click(7, 'create-printer');
  const made = p.$('#remoteserver-create-printer-form form');
  const visible = () => made.find('.printer-type-section').not('.d-none').find('[name]').get().map(input => input.name);
  same('Create a local printer: name and type of the source are filled in', [true, 'Desk', 'Cups'],
    [p.shows('create-printer'), made.find('[name=printer]').val(), made.find('[name=printertype]').val()]);
  same('Create a local printer: only the fields of the type show', ['inf', 'ip', 'configFile'], visible());
  made.find('[name=printertype]').val('iPrint').trigger('change');
  await lib.settle();
  same('Create a local printer: and they follow the type', ['port', 'configFile'], visible());
  same('Create a local printer: no ID is there twice', [],
    p.$('[id]').get().map(el => el.id).filter((id, i, ids) => id && ids.indexOf(id) !== i));
  // jsdom has no layout, so jQuery finds no field visible without this.
  p.w.Element.prototype.getClientRects = function() { return this.closest('.d-none') ? [] : [1]; };
  made.find('[name=printer]').val('');
  asked = p.sent.length;
  await p.press('#remoteserver-create-printer-commit');
  same('Create a local printer: a name is needed', [asked, false], [p.sent.length, p.$('#remoteserver-create-printer-commit').prop('disabled')]);
  made.find('[name=printer]').val('Desk 2');
  made.find('.iprint [name=port]').val('9100');
  made.trigger('submit');
  await lib.settle();
  same('Create a local printer: the post', ['mapRemotePrinter', Object.assign({printercopy: '', printertype: 'iPrint', printer: 'Desk 2',
    description: '', uri: '', port: '9100', configFile: '', create: '1'}, fields(4, 'Desk', 'cups', 0))], p.posts().pop());
  asked = p.reads.length;
  p.last().reply(200, {msg: 'ok'});
  await lib.settle();
  same('Create a local printer: then the dialog closes and the list loads again', [false, asked + 1], [p.shows('create-printer'), p.reads.length]);

  // The form comes late, or does not come.
  p.printerForm = null;
  await p.click(7, 'create-printer');
  const lateForm = p.forms.pop();
  await p.press('#remoteserver-create-printer-close');
  await p.tick(7, 'printers', 'Desk', 'Room');
  await p.click(7, 'create-printer');
  lateForm.html(html.printerForm);
  await lib.settle();
  same('Create a local printer: a late form of another printer is not used', [0, true],
    [p.$('#remoteserver-create-printer-form form').length, p.$('#remoteserver-create-printer-commit').prop('disabled')]);
  p.forms.pop().html('');
  await lib.settle();
  same('Create a local printer: with no form the dialog says what to do',
    ['The printer form could not be loaded. Close this dialog and try again.', true],
    [p.$('#remoteserver-create-printer-form').text(), p.$('#remoteserver-create-printer-commit').prop('disabled')]);
  await p.press('#remoteserver-create-printer-close');

  // Unlink: one post for each ticked printer.
  await p.tick(7, 'printers', 'Lab');
  await p.click(7, 'unlink-printer');
  same('Unlink printers: the dialog names both printers', ['Lab (Lab here)', 'Room (<b>Room</b> here)'], p.names('unlink-printer'));
  asked = p.posts().length;
  await p.press('#remoteserver-unlink-printer-commit');
  p.last().reply(409, {error: 'Changed.'});
  p.last().reply(200, {msg: 'ok'});
  await lib.settle();
  same('Unlink printers: a post for each', [['unlinkRemotePrinter', fields(1, 'Lab', 'Local', 9)], ['unlinkRemotePrinter', fields(5, 'Room', 'Local', 8)]],
    p.posts().slice(asked));
  same('Unlink printers: the refused one stays', [['Lab (Lab here): Changed.'], ['Lab']], [p.names('unlink-printer'), p.ticked(7, 'printers')]);

  // A link whose source printer is gone. Two have the same ID, of two server IDs.
  const gone = (id, serverId) => Object.assign(printer(id, 'Source printer ' + id), {gone: true, type: '', knownType: '', typeName: '',
    hasDriver: false, hasConfig: false, linked: true, localID: 9, localName: 'Lab here', serverId: serverId});
  p = await open({getRemotePrinters: {data: [printer(1, 'Here'), gone(1, 'cd'.repeat(16)), gone(2, 'ab'.repeat(16))], next: null, local: [{id: 9, name: 'Lab here'}]}});
  await p.click(7, 'show-printers');
  same('printers: a row whose source printer is gone', ['Source printer 2', 'No longer on the source server', '', '', 'Lab here'], texted('Source printer 2'));
  same('printers: each row has its own ID', 3, new Set(p.rows(7, 'printers').map(tr => tr.id)).size);
  await p.tick(7, 'printers', 'Source printer 1');
  same('printers: a gone row can only be unlinked', [['unlink-printer'], [NOT_LINKED, 'No longer on the source server', 'No longer on the source server']],
    [p.on(7, 'printers'), why()]);
  await p.click(7, 'unlink-printer');
  await p.press('#remoteserver-unlink-printer-commit');
  same('printers: and the post names the server ID of the link', ['cd'.repeat(16), '1', '9'],
    (one => [one.serverId, one.source, one.expected])(p.posts().pop()[1]));

  // The source refuses from here: each row shows what was saved, before the
  // source answers and after it refused (#4405).
  const mixed = printers();
  p = await open({getRemotePrinters: Object.assign(mixed, {data: mixed.data.concat(gone(7, 'cd'.repeat(16)))})});
  p.printerForm = html.printerForm;
  await p.click(7, 'show-printers');
  delete p.answers.getRemotePrinters;
  const local = () => Object.fromEntries(p.rows(7, 'printers').map(tr => [p.$(tr).children().first().text(), p.$(tr).children().last().text()]));
  // In the order of the table, which is by name.
  const kept = {Desk: '', Hall: 'A printer that you may not see', Lab: 'Lab here', Plot: '', Room: '<b>Room</b> here'};
  const refuse = async () => {
    same('a saved row: the list asks the source', 'getRemotePrinters', p.last().sub);
    p.last().reply(409, {error: 'The source refused.'});
    await lib.settle();
  };
  await p.tick(7, 'printers', 'Lab', 'Source printer 7');
  await p.click(7, 'unlink-printer');
  await p.press('#remoteserver-unlink-printer-commit');
  p.last().reply(200, {msg: 'ok'});
  p.last().reply(200, {msg: 'ok'});
  same('a saved row: an unlink shows before the source answers', '', local().Lab);
  same('a saved row: and the row of a printer that is gone goes', false, 'Source printer 7' in local());
  await refuse();
  same('a saved row: an unlink stays when the source refuses', Object.assign({}, kept, {Lab: ''}), local());
  await p.tick(7, 'printers', 'Lab');
  same('a saved row: and Unlink is off for it', [['Lab'], ['map-printer', 'create-printer'], NOT_LINKED],
    [p.ticked(7, 'printers'), p.on(7, 'printers'), why()[0]]);
  await p.click(7, 'map-printer');
  choiceOf(p).val('8').trigger('change');
  await p.press('#remoteserver-map-printer-commit');
  same('a saved row: the next post names no local printer', '0', p.last().data.expected);
  p.last().reply(200, {msg: 'ok', localId: 8});
  same('a saved row: a map shows before the source answers', '<b>Room</b> here', local().Lab);
  await refuse();
  same('a saved row: a map stays when the source refuses', Object.assign({}, kept, {Lab: '<b>Room</b> here'}), local());
  same('a saved row: and Unlink is on for it', [['Lab'], ['unlink-printer', 'map-printer', 'create-printer']],
    [p.ticked(7, 'printers'), p.on(7, 'printers')]);
  await p.tick(7, 'printers', 'Lab', 'Desk');
  await p.click(7, 'create-printer');
  p.w.Element.prototype.getClientRects = function() { return this.closest('.d-none') ? [] : [1]; };
  p.$('#remoteserver-create-printer-form [name=printer]').val(' New one ');
  p.$('#remoteserver-create-printer-form [name=printertype]').val('iPrint').trigger('change');
  await lib.settle();
  p.$('#remoteserver-create-printer-form .iprint [name=port]').val('9100');
  await p.press('#remoteserver-create-printer-commit');
  p.last().reply(200, {msg: 'ok', localId: 12});
  await refuse();
  same('a saved row: a new local printer stays when the source refuses', 'New one', local().Desk);
  await p.click(7, 'map-printer');
  same('a saved row: and it can be chosen for a printer', ['12', 'New one'],
    [choiceOf(p).val(), choiceOf(p).find('option:selected').text()]);
  await p.press('#remoteserver-map-printer-close');
  // Refresh empties the table until the source answers.
  await p.tick(7, 'printers', 'Desk', 'Room');
  await p.click(7, 'unlink-printer');
  await refresh(p, 7, 'printers');
  await p.press('#remoteserver-unlink-printer-commit');
  p.last().reply(200, {msg: 'ok'});
  await refuse();
  same('a saved row: an unlink during a Refresh stays too', '', local().Room);

  // An answer that comes late changes the list, not the dialog that is open.
  p = await open();
  await p.click(7, 'show-printers');
  await p.tick(7, 'printers', 'Lab');
  await p.click(7, 'map-printer');
  choiceOf(p).val('8').trigger('change');
  await p.press('#remoteserver-map-printer-commit');
  const lateMap = p.last();
  await p.press('#remoteserver-map-printer-close');
  await p.click(7, 'unlink-printer');
  lateMap.reply(200, {msg: 'ok', localId: 8});
  await p.press('#remoteserver-unlink-printer-commit');
  same('a late answer: the dialog posts the printer that it shows', [['Lab (Lab here)'], '9'],
    [p.names('unlink-printer'), p.last().data.expected]);

  // The images: the same, for an unlink and a pick (#4405).
  const away = image(9, 'Away', {transferable: false, gone: true, link: link(19, 'idle')});
  p = await open({getRemoteImages: {data: images().data.concat(away)}});
  await p.click(7, 'show-images');
  delete p.answers.getRemoteImages;
  const copies = () => p.rows(7, 'images').map(tr => p.$(tr).children().get().map(td => p.$(td).text())).map(c => [c[0], c[4], c[5]]);
  const start = copies();
  const now = changed => start.map(row => changed[row[0]] ? [row[0]].concat(changed[row[0]]) : row).filter(row => row.length === 3);
  const refuseImages = async () => {
    same('a saved image: the list asks the source', 'getRemoteImages', p.last().sub);
    p.last().reply(409, {error: 'The source refused.'});
    await lib.settle();
  };
  await p.tick(7, 'images', 'B', 'Away');
  await p.click(7, 'unlink');
  await p.press('#remoteserver-unlink-commit');
  p.last().reply(200, {msg: 'ok'});
  p.last().reply(200, {msg: 'ok'});
  const unlinked = now({B: ['', ''], Away: ['gone']});
  same('a saved image: an unlink shows before the source answers, and an image that is gone goes', unlinked, copies());
  await refuseImages();
  same('a saved image: an unlink stays when the source refuses', unlinked, copies());
  await p.tick(7, 'images', 'B');
  same('a saved image: and only Pull is on for it', [['B'], ['pull-open']], [p.ticked(7, 'images'), p.on(7, 'images')]);
  await p.click(7, 'pull-open');
  same('a saved image: and the pull form has its name and path', ['B here', '/images/2'],
    [p.$('#remoteserver-pull-name').val(), p.$('#remoteserver-pull-path').val()]);
  await p.press('#remoteserver-pull-commit');
  p.last().reply(202, {msg: 'ok', imageid: 70, link: link(30, 'new', {auto: 1})});
  const picked = now({B: ['New', 'Yes'], Away: ['gone']});
  same('a saved image: a pick shows before the source answers', picked, copies());
  await refuseImages();
  same('a saved image: a pick stays when the source refuses', picked, copies());
  same('a saved image: and the buttons of a linked image are on', [['B'], ['unlink', 'pull-now', 'auto-on', 'auto-off']],
    [p.ticked(7, 'images'), p.on(7, 'images')]);
  await p.click(7, 'unlink');
  await p.press('#remoteserver-unlink-commit');
  same('a saved image: the next post names the new link', ['unlink', {link: '30'}], p.posts().pop());

  // The snapins: a pick.
  p = await open();
  await p.click(7, 'show-snapins');
  delete p.answers.getRemoteSnapins;
  await p.tick(7, 'snapins', 'Snapin 1');
  await p.click(7, 'pick-snapin');
  p.$('form.modal-content').trigger('submit');
  p.last().reply(202, {msg: 'ok', id: 5, state: 'queued'});
  same('a saved snapin: a pick shows before the source answers', ['Queued'], p.cells(7, 'snapins', 3));
  same('a saved snapin: the list asks the source', 'getRemoteSnapins', p.last().sub);
  p.last().reply(409, {error: 'The source refused.'});
  await lib.settle();
  same('a saved snapin: a pick stays when the source refuses, and Pick is off', [['Queued'], [], 'The last pick of this snapin is not finished.'],
    [p.cells(7, 'snapins', 3), p.on(7, 'snapins'), p.btn(7, 'pick-snapin').attr('data-hint')]);

  p = await open({getRemotePrinters: Object.assign(printers(), {local: []})});
  await p.click(7, 'show-printers');
  await p.tick(7, 'printers', 'Desk');
  same('printers: with no local printer only Create is on', [['create-printer'], 'There is no local printer to map to. Create one.'],
    [p.on(7, 'printers'), p.btn(7, 'map-printer').attr('data-hint')]);
  p = await open({getRemotePrinters: request => ({data: [printer(request.after + 1, 'P' + request.after)],
    next: request.after < 2 ? request.after + 1 : null, local: []})});
  await p.click(7, 'show-printers');
  await lib.settle(60);
  same('printers: the requests follow the cursor', [[0, 1, 2], 3], [p.reads.filter(r => r.sub === SUBS.printers).map(r => r.after),
    p.table(7, 'printers').rows().count()]);

  // ------------------------------------------------- Replace token (#4405)
  p = await open();
  const tokenBox = () => p.btn(7, 'new-token'), input = () => p.btn(7, 'token');
  const labels = () => tokenBox().find('button').get().map(b => p.$(b).text());
  same('Replace token: a ready card shows no box', [1, 0], [p.btn(7, 'replace-token').length, input().length]);
  await p.click(7, 'show-printers');
  await p.click(7, 'replace-token');
  await p.click(7, 'replace-token');
  const help = () => tokenBox().find('p').get().map(line => p.$(line).text());
  const HELP = ['Save an API token of the source. The token is tested before it is saved and is never shown again.',
    'The pin and the links stay. Snapin pulls that wait or run stop.'];
  const PULL_ALL = 'Pull all images then uses your account. If you may not create images here, or cannot use its storage group, it turns off.';
  const STOPS = 'The scheduled Apply stops. Run Apply once, then save the schedule again.';
  same('Replace token: one empty password box, the help, Save and Close', [1, 'password', '', 'API token', HELP, ['Save token and test', 'Close']],
    [input().length, input().attr('type'), input().val(), input().attr('placeholder'), help(), labels()]);
  input().val('typed');
  await p.click(7, 'close-token');
  same('Replace token: Close puts the card back, and an open list stays', [0, 5], [tokenBox().length, p.rows(7, 'printers').length]);
  await p.click(7, 'replace-token');
  same('Replace token: the box is empty when it opens again', '', input().val());
  await p.click(7, 'save-token');
  same('Replace token: the server answers an empty box', ['settoken', {id: '7', token: ''}], p.posts().pop());
  p.last().reply(400, {error: 'The token must be 1 to 4096 bytes.'});
  await lib.settle();
  input().val('new token');
  await p.click(7, 'save-token');
  same('Replace token: the post', ['settoken', {id: '7', token: 'new token'}], p.posts().pop());
  asked = p.reads.length;
  p.last().reply(409, {error: 'Refused.'});
  await lib.settle();
  same('Replace token: a refusal keeps the box open and empty', [1, '', false, 'Refused.', asked],
    [tokenBox().length, input().val(), p.btn(7, 'save-token').prop('disabled'), texts(p).pop(), p.reads.length]);
  input().val('another');
  await p.click(7, 'save-token');
  delete p.answers.getRemoteServerList;
  p.last().reply(202, {msg: 'The source accepted the token.'});
  await lib.settle();
  same('Replace token: a saved token closes the box and shows the message', [0, 'The source accepted the token.', 'getRemoteServerList'],
    [tokenBox().length, texts(p).pop(), p.last().sub]);
  const plan = enabled => ({enabled: enabled, ready: true, status: 'waiting', interval: 15, groupIds: [], site: 0});
  p = await open({}, [{id: 7, pullAll: 1, schedule: plan(true)}, {id: 8, pullAll: 0, schedule: plan(false)}, {id: 9, state: 'needs_token', schedule: plan(true)}]);
  await p.click(7, 'replace-token');
  same('Replace token: what happens to Pull all images and a schedule that are on', HELP.concat(PULL_ALL, STOPS), help());
  input().val('typed here');
  await p.click(7, 'replace-token');
  same('Replace token: a second click on the same card keeps the box', 'typed here', input().val());
  p.card(8).find('[name=enabled]').prop('checked', true);
  await p.click(8, 'replace-token');
  same('Replace token: a schedule that is not saved as on does not', HELP, p.btn(8, 'new-token').find('p').get().map(line => p.$(line).text()));
  same('Replace token: a second card closes the box of the first, with its typed token', [0, 1], [tokenBox().length, p.btn(8, 'new-token').length]);
  same('Replace token: a server with no token gets no line on what stops', [1, false],
    [p.btn(9, 'token').length, /stop/.test(p.btn(9, 'token').parent().children('p').text())]);
  p = await open({}, null, html.view);
  same('Replace token: not for a user who may only view', [1, 0], [p.btn(7, 'test-run').length, p.btn(7, 'replace-token').length]);

  // ------------------------------------- open, close, open again, and refused loads
  for (const kind of KINDS) {
    p = await open();
    await p.click(7, 'show-' + kind);
    const rows = p.rows(7, kind).length;
    asked = p.reads.length;
    await p.click(7, 'show-' + kind);
    same(kind + ': Hide closes the list and asks nothing', [asked, 0, 'Show source ' + kind],
      [p.reads.length, p.box(7, kind).children().length, p.btn(7, 'show-' + kind).text()]);
    same(kind + ': and its table is gone', 0, p.$.fn.dataTable.tables().length);
    await p.click(7, 'show-' + kind);
    same(kind + ': it opens again with one table and its rows', [1, 1, rows],
      [p.box(7, kind).find('table[id]').length, p.$.fn.dataTable.tables().length, p.rows(7, kind).length]);

    p.answers[SUBS[kind]] = null;
    await refresh(p, 7, kind);
    p.last().reply(500, {error: 'Refused.'});
    await lib.settle();
    same(kind + ': a refused Refresh keeps the rows and shows the reason', [rows, ['Refused.']], [p.rows(7, kind).length, texts(p)]);
    await refresh(p, 7, kind);
    const late = p.last();
    await p.click(7, 'show-' + kind);
    late.reply(200, lists[SUBS[kind]]());
    await lib.settle();
    same(kind + ': an answer after Hide draws nothing', 0, p.box(7, kind).children().length);

    p.btn(7, 'show-' + kind)[0].click();
    p.last().reply(500, {error: 'Refused.'});
    await lib.settle();
    same(kind + ': a refused first load leaves the list closed', [0, 'Show source ' + kind, false],
      [p.box(7, kind).children().length, p.btn(7, 'show-' + kind).text(), p.btn(7, 'show-' + kind).prop('disabled')]);

    // The saved layout of the table comes from the server too.
    p.answers[SUBS[kind]] = lists[SUBS[kind]];
    p.holdPrefs = true;
    p.prefs = [];
    await p.click(7, 'show-' + kind);
    await p.click(7, 'show-' + kind);
    p.prefs.forEach(one => one.reply(200, {}));
    await lib.settle();
    same(kind + ': Hide before the saved layout is here draws nothing and leaves no table', [true, 0, 0],
      [p.prefs.length > 0, p.box(7, kind).children().length, p.$.fn.dataTable.tables().length]);
  }

  // Two Refresh clicks: the late answer of the first one is not used.
  p = await open();
  await p.click(7, 'show-images');
  p.answers.getRemoteImages = null;
  await refresh(p, 7, 'images');
  const first = p.last();
  await refresh(p, 7, 'images');
  p.last().reply(200, {data: [image(1, 'new')]});
  first.reply(200, {data: [image(1, 'old')]});
  await lib.settle();
  same('the last Refresh wins', ['new'], p.cells(7, 'images', 0));

  // The list closes, and opens again, while posts go out.
  p = await open();
  await p.click(7, 'show-images');
  await p.tick(7, 'images', 'A', 'B');
  await p.click(7, 'pull-now');
  await p.click(7, 'show-images');
  await p.click(7, 'show-images');
  await p.tick(7, 'images', 'A');
  same('a list that opens again waits for the posts of before', [], p.on(7, 'images'));
  p.last().reply(200, {msg: 'ok'});
  p.last().reply(200, {msg: 'ok'});
  await lib.settle();
  same('and has its buttons after them', 2, p.posts().length);
  await p.tick(7, 'images', 'B');
  same('for the rows ticked then', ['unlink', 'pull-now', 'auto-on', 'auto-off'], p.on(7, 'images'));

  // The posts end while the list that opened again still loads: its answer can
  // be older than the last post, so it is not used.
  p = await open();
  await p.click(7, 'show-images');
  await p.tick(7, 'images', 'A');
  await p.click(7, 'pull-now');
  const lastPost = p.last();
  p.answers.getRemoteImages = null;
  await p.click(7, 'show-images');
  await p.click(7, 'show-images');
  const older = p.last();
  lastPost.reply(200, {msg: 'ok'});
  same('a list that still loads when the posts end asks again', true, p.last() !== older && p.last().sub === 'getRemoteImages');
  p.last().reply(200, {data: [image(1, 'new')]});
  older.reply(200, {data: [image(1, 'old')]});
  await lib.settle();
  same('and shows the newer rows', [['new'], 'Hide source images', false],
    [p.cells(7, 'images', 0), p.btn(7, 'show-images').text(), p.btn(7, 'show-images').prop('disabled')]);

  // The same, while the table waits for its saved layout.
  p = await open();
  await p.click(7, 'show-images');
  await p.tick(7, 'images', 'A');
  await p.click(7, 'pull-now');
  const waitingPost = p.last();
  await p.click(7, 'show-images');
  p.holdPrefs = true;
  p.prefs = [];
  await p.click(7, 'show-images');
  p.answers.getRemoteImages = {data: [image(1, 'new')]};
  waitingPost.reply(200, {msg: 'ok'});
  p.holdPrefs = false;
  same('the saved layout is still on its way', true, p.prefs.length > 0);
  p.prefs.forEach(one => one.reply(200, {}));
  await lib.settle();
  same('a table that waits for its layout when the posts end shows the newer rows once', ['new'], p.cells(7, 'images', 0));

  // The source does not list a refused group any more. Its name holds
  // characters that a selector does not take.
  const odd = 'Lab A (100%) #1.b:c_d';
  p = await open({getRemoteGroups: {data: [{name: odd}, {name: 'Annex'}], sites: []}});
  await p.click(7, 'show-groups');
  await p.tick(7, 'groups', odd);
  await p.click(7, 'pull-group');
  await p.press('#remoteserver-pull-group-commit');
  p.answers.getRemoteGroups = {data: [{name: 'Annex'}], sites: []};
  p.last().reply(404, {error: 'Gone.'});
  await lib.settle();
  same('a refused group that is gone leaves no tick and no button on', [['Annex'], [], []],
    [p.cells(7, 'groups', 0), p.ticked(7, 'groups'), p.on(7, 'groups')]);

  // The search finds the name of the local snapin.
  p = await open({getRemoteSnapins: Object.assign(snapins(), {data: [snapin(1), snapin(2)], picks: [
    {rspSourceID: 2, rspState: 'complete', rspSourceName: 'Snapin 2', rspHash: 'ab'.repeat(64), rspMessage: '', rspLocalID: 5, sName: 'My copy'}
  ]})});
  await p.click(7, 'show-snapins');
  p.table(7, 'snapins').search('My copy').draw();
  same('snapins: a search finds the local name that shows', ['Snapin 2'], p.cells(7, 'snapins', 0));

  // ------------------------------------------------------------------- two cards
  p = await open({}, [{id: 7}, {id: 9}]);
  for (const id of [7, 9]) {
    for (const kind of KINDS) {
      await p.click(id, 'show-' + kind);
    }
  }
  same('two cards: eight lists are open', 8, p.$.fn.dataTable.tables().length);
  await p.tick(9, 'groups', 'Annex');
  same('two cards: a tick turns on the button of its own card', [[], ['pull-group']], [p.on(7, 'groups'), p.on(9, 'groups')]);
  await p.click(9, 'pull-group');
  await p.press('#remoteserver-pull-group-commit');
  same('two cards: the post names the server of the card', {id: '9', group: 'Annex', site: ''}, p.posts()[0][1]);
  // A canceled run of one card must not write in the dialog of another.
  await p.press('#remoteserver-pull-group-cancel');
  await p.tick(7, 'groups', 'Lab, north');
  await p.click(7, 'pull-group');
  p.last().reply(409, {error: 'Late.'});
  await lib.settle();
  same('two cards: a late refusal stays out of the dialog of the other card', [['Lab, north'], true],
    [p.names('pull-group'), p.shows('pull-group')]);
  await p.press('#remoteserver-pull-group-cancel');
  await p.tick(7, 'images', 'C');
  await p.click(7, 'pull-open');
  await p.press('#remoteserver-pull-commit');
  const latePull = p.last();
  p.$.hideModal(p.$('#remoteserver-pull-modal'));
  await lib.settle();
  await p.tick(9, 'images', 'E');
  await p.click(9, 'pull-open');
  asked = p.reads.length;
  latePull.reply(200, {msg: 'ok'});
  await lib.settle();
  same('two cards: a late answer of Pull leaves the dialog of the other card open', [true, false, 'E here', asked + 1],
    [p.shows('pull'), p.$('#remoteserver-pull-commit').prop('disabled'), p.$('#remoteserver-pull-name').val(), p.reads.length]);
  await p.click(7, 'show-groups');
  same('two cards: Hide closes one list only', 7, p.$.fn.dataTable.tables().length);

  same('no script error on any page', [], [].concat(...pages.map(page => page.errors)));
  console.log(failures ? failures + ' of ' + count + ' checks failed' : 'ok  ' + count + ' checks passed');
  process.exit(failures ? 1 : 0);
})().catch(error => {
  console.log('FAIL: ' + (error && error.stack || error));
  process.exit(1);
});
NODEEOF
