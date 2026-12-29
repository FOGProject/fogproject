#!/bin/bash
#
# The levels of the side menu in the browser (#4238): what a click on a
# section, on the name of an area and on its arrow does, which entry is marked,
# and what the search box finds.
#
# This runs the real fog.common.js and adminlte4.min.js in jsdom, on the menu
# that the real PHP draws (tests/lib/side-menu-page.php). Only the answers of
# the server are made here.
#
# Usage: bash tests/side-menu-levels-js.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u
cd "$(dirname "$0")/.." || exit 1
for tool in node php; do
    if ! command -v "$tool" >/dev/null 2>&1; then
        [ -n "${CI:-}" ] && { echo "FAIL: $tool is not installed"; exit 1; }
        echo "SKIP: $tool is not installed"
        exit 0
    fi
done

node <<'NODEEOF'
const fs = require('fs');
const { execFileSync } = require('child_process');
const fog = require('./tests/lib/fog-page.js');
const { check, finish } = fog;
// AdminLTE hides a list 300 ms after the click.
const animation = () => new Promise((done) => setTimeout(done, 350));
const draw = (page) => execFileSync('php', ['tests/lib/side-menu-page.php', JSON.stringify(page)],
  { stdio: ['ignore', 'pipe', 'ignore'] }).toString();

// One browser tab. `page` is what smpNav() takes.
const open = async (page = {}) => {
  const win = fog.open(draw(page)
    + '<div id="ajaxPageWrapper">first</div><div id="scripts"></div>',
  { address: '?node=' + (page.node || 'home') + (page.sub ? '&sub=' + page.sub : '') });
  const $ = win.$;
  const doc = win.document;
  const tab = { win, $, loads: [], stored: [], redirect: null };
  $.fx.off = true;
  $.ajax = (url, options) => {
    if (typeof url === 'object') {
      if (url.url.indexOf('system/userpref/') !== -1) {
        tab.stored.push([url.type, url.url.split('userpref/')[1], JSON.parse(url.data).value]);
        url.complete();
      }
      return $.Deferred().promise();
    }
    const target = new win.URL(url, win.location.href);
    tab.loads.push(target.search);
    options.xhr().fake = true;
    const request = $.Deferred();
    request.resolve(target.search, 'success', {
      getResponseHeader: (name) => (/Stylesheets|JavaScripts/.test(name) ? '[]' : null),
    });
    return request.promise();
  };
  $.ajaxSettings.xhr = () => ({
    get responseURL() { return tab.redirect && fog.base + tab.redirect; },
  });
  win.eval(fs.readFileSync('packages/web/management/js/adminlte4.min.js', 'utf8'));
  await new Promise((done) => setTimeout(done, 30));

  const text = (el) => [...el.childNodes].filter((n) => n.nodeType === 3).map((n) => n.data).join('');
  const label = (link) => text(link.querySelector('p'));
  const row = (name) => [...doc.querySelectorAll('.sidebar-menu .nav-item')]
    .find((li) => li.querySelector('.nav-treeview') && label(li.children[0]) === name);
  return Object.assign(tab, {
    row,
    name: (area) => { row(area).children[0].click(); },
    arrow: (area) => { row(area).querySelector(':scope > button').click(); },
    entry: (search) => { doc.querySelector('.ajax-page-link[href$="' + search + '"]').click(); },
    heading: (key) => { doc.querySelector('.fog-menu-heading[data-section="' + key + '"]').click(); },
    back: () => new Promise((done) => {
      win.addEventListener('popstate', done, { once: true });
      win.history.back();
    }),
    // The open areas. The button must say the same, and no list is hidden.
    areas: () => [...doc.querySelectorAll('.sidebar-menu .nav-item')]
      .filter((li) => li.querySelector('.nav-treeview'))
      .map((li) => {
        const isOpen = li.classList.contains('menu-open');
        const said = li.querySelector(':scope > button').getAttribute('aria-expanded') === String(isOpen);
        const hidden = isOpen && li.querySelector('.nav-treeview').style.display === 'none';
        return isOpen || !said ? label(li.children[0]) + (said ? '' : ' (button)') + (hidden ? ' (hidden)' : '') : '';
      }).filter(Boolean),
    closed: () => [...doc.querySelectorAll('.fog-menu-heading[aria-expanded="false"]')]
      .map((heading) => heading.dataset.section),
    // The marked links: an entry as its address, an area as its name.
    marked: () => [...doc.querySelectorAll('.sidebar-menu .nav-link.active')]
      .map((link) => (link.classList.contains('ajax-page-link') ? link.search : label(link))),
    current: () => [...doc.querySelectorAll('[aria-current]')]
      .map((link) => link.search + ' ' + link.getAttribute('aria-current') + (link.closest('.fog-menu-name') ? ' name' : '')),
    search: (term) => {
      let options;
      $.fn.select2 = (given) => { options = given; };
      const form = $('<form id="universal-search-form"><select id="universal-search-select"></select></form>')
        .appendTo(doc.body);
      win.setupUniversalSearch();
      form.remove();
      const found = options.ajax.processResults({ _lang: { Pages: 'Pages' }, _query: '' }, { term });
      return found.results.length ? found.results[0].children.map((hit) => hit.text) : [];
    },
  });
};

(async () => {
  // ----- the name of an area
  let tab = await open();
  check('all areas and no section are closed at first', [[], []], [tab.areas(), tab.closed()]);
  tab.name('Hosts');
  check('a click on Hosts loads its Overview', ['?node=host&sub=overview'], tab.loads);
  check('and opens Hosts', ['Hosts'], tab.areas());
  check('and marks Overview, with Hosts as the parent', ['Hosts', '?node=host&sub=overview'], tab.marked());
  check('and aria-current is on the entry alone', ['?node=host&sub=overview page'], tab.current());
  tab.name('Hosts');
  await animation();
  check('a second click loads the page again', 2, tab.loads.length);
  check('and leaves Hosts open', ['Hosts'], tab.areas());
  tab.arrow('Hosts');
  await animation();
  check('the arrow closes it, and loads nothing', [[], 2], [tab.areas(), tab.loads.length]);
  tab.name('Hosts');
  check('the name opens it again', ['Hosts'], tab.areas());
  tab.name('Printers');
  check('a click on Printers shows its list', '?node=printer&sub=list', tab.loads.pop());
  check('and closes Hosts, in another section', ['Printers'], tab.areas());
  tab.name('LDAP Management');
  check('a click on a plugin area shows its list',
    ['?node=ldap&sub=list', ['LDAP Management'], ['LDAP Management', '?node=ldap&sub=list']],
    [tab.loads.pop(), tab.areas(), tab.marked()]);
  tab.name('WinPE Boot Media');
  check('an area in a group opens the group too', [['Boot', 'WinPE Boot Media'], ['Boot', 'WinPE Boot Media', '?node=winpe&sub=overview']],
    [tab.areas(), tab.marked()]);

  tab = await open({ node: 'image', sub: 'list' });
  check('a full load of the image list', [['Images'], ['?node=image&sub=list page']], [tab.areas(), tab.current()]);
  tab.name('Images');
  await animation();
  check('a click on the open Images goes to the Overview', [['Images'], ['Images', '?node=image&sub=overview']],
    [tab.areas(), tab.marked()]);

  // ----- a new tab or window: the click stays with the browser
  tab = await open();
  for (const key of ['ctrlKey', 'metaKey', 'shiftKey']) {
    for (const link of [tab.row('Hosts').children[0], tab.win.document.querySelector('.ajax-page-link[href$="?node=image&sub=list"]')]) {
      const click = new tab.win.MouseEvent('click', { bubbles: true, cancelable: true, [key]: true });
      link.dispatchEvent(click);
      await animation();
      check(key + ' and a click on ' + link.search + ' changes nothing here', [false, [], []],
        [click.defaultPrevented, tab.loads, tab.areas()]);
    }
  }

  // ----- arrows, and the rows that are one button
  tab = await open();
  tab.arrow('Hosts');
  tab.arrow('Images');
  await animation();
  check('an arrow opens an area, and leaves the one of another section', ['Hosts', 'Images'], tab.areas());
  tab.arrow('Groups');
  await animation();
  check('and closes the other one of its own section', ['Groups', 'Images'], tab.areas());
  for (const area of ['Boot', 'API', 'Logging', 'Reports']) {
    tab.arrow(area);
    await animation();
    check('a click on ' + area + ' opens it', true, tab.areas().includes(area));
  }
  tab.row('Boot').querySelector('p').click();
  await animation();
  check('and a click on the text of Boot closes it', false, tab.areas().includes('Boot'));
  check('none of them loads a page, or stores anything', [[], []], [tab.loads, tab.stored]);

  // ----- sections
  tab = await open();
  tab.heading('imaging');
  tab.heading('pluginoptions');
  tab.heading('resources');
  check('a heading closes its section', ['imaging', 'pluginoptions', 'resources'], tab.closed());
  check('and FOG stores the closed ones', ['POST', 'menu.closed', 'imaging,pluginoptions,resources'], tab.stored.pop());
  tab.heading('pluginoptions');
  tab.heading('resources');
  tab.heading('imaging');
  check('all open again: an empty value', [[], 'menu.closed', ''], [tab.closed(), ...tab.stored.pop().slice(1)]);
  check('a heading loads nothing and opens no area', [[], []], [tab.loads, tab.areas()]);

  tab = await open({ node: 'host', sub: 'list', closed: 'inventory,imaging' });
  check('the section of the page is open, also a closed one', ['imaging'], tab.closed());
  tab.entry('?node=image&sub=list');
  check('so is the one of the next page', ['inventory'], tab.closed());
  await tab.back();
  check('and Back', ['imaging'], tab.closed());
  check('which stores nothing', [], tab.stored);
  tab.heading('agent');
  check('another section keeps the stored ones', 'inventory,imaging,agent', tab.stored.pop()[2]);
  tab.heading('inventory');
  check('the section of the page closes by hand', ['inventory', 'imaging', 'agent'], tab.closed());

  // ----- Back, and pages that are not in the menu
  tab = await open({ node: 'host', sub: 'edit', closed: 'inventory' });
  check('the page of one host marks Hosts alone', [['Hosts'], []], [tab.marked(), tab.current()]);
  tab.name('Images');
  tab.name('Users');
  await tab.back();
  check('Back marks the entry, not the name', [['Images'], ['Images', '?node=image&sub=overview'], ['?node=image&sub=overview page']],
    [tab.areas(), tab.marked(), tab.current()]);
  await tab.back();
  check('Back to the page of one host opens Hosts and its section', [['Hosts'], ['Hosts'], []],
    [tab.areas(), tab.marked(), tab.closed()]);
  tab.redirect = '?node=network&sub=netoverview';
  tab.entry('?node=home');
  check('after a redirect, the mark is on the page that answered', ['Network', '?node=network&sub=netoverview'], tab.marked());

  // The other pages of an entry: the script marks what PHP marks on a full load.
  for (const [node, sub, marked] of [
    ['module', 'edit', ['?node=service']],
    ['host', 'import', ['Hosts', '?node=host&sub=export']],
    ['hardwaremanufacturer', 'edit', ['Hardware Models', '?node=hardwaremanufacturer&sub=list']],
  ]) {
    tab = await open({ node, sub, closed: 'inventory,agent,imaging' });
    const full = [tab.marked(), tab.current(), tab.areas(), tab.closed()];
    check(node + '/' + sub + ': a full load marks', marked, full[0]);
    tab.entry('?node=image&sub=list');
    await tab.back();
    check(node + '/' + sub + ': Back marks the same, and opens the same',
      full, [tab.marked(), tab.current(), tab.areas(), tab.closed()]);
  }

  // ----- the search box
  tab = await open({ closed: 'inventory,reports' });
  const hosts = tab.search('host');
  check('the search finds the Overview of Hosts once, in a closed section', 1,
    hosts.filter((hit) => hit === 'Hosts › Overview').length);
  check('and no page twice, and no name of an area', [hosts.length, false], [new Set(hosts).size, hosts.includes('Hosts')]);
  check('a hit in Logging keeps the name of its group', ['Logging › Audit Log'], tab.search('audit log'));
  check('and one in Boot both names', true, tab.search('winpe').includes('Boot › WinPE Boot Media › Overview'));
  check('the name of a section finds nothing', [], tab.search('inventory ›'));

  // ----- the plugin page fills Plugin Options again
  tab = await open({ plugin: false });
  const list = tab.$('.plugin-options');
  check('without a plugin the list is empty', '', list.html());
  const drawn = new tab.win.DOMParser().parseFromString(draw({ node: 'plugin' }), 'text/html');
  list.html(drawn.querySelector('.plugin-options').innerHTML);
  tab.arrow('LDAP Management');
  await animation();
  check('the area of a new plugin opens', ['LDAP Management'], tab.areas());
  tab.name('LDAP Management');
  check('and its name shows its list', ['?node=ldap&sub=list'], tab.loads);
  finish();
})();
NODEEOF
