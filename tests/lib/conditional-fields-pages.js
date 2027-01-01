'use strict';
// The page half of tests/conditional-fields-pages.test.php: the markup the real
// pages rendered, in jsdom, with jQuery, fog.common.js and
// fog.conditional.fields.js, driven by real events.
//
//   node conditional-fields-pages.js fragments.json repo-root
const fs = require('fs');
const [file, repo] = process.argv.slice(2);
const jsdom = require('./find-jsdom.js')(repo);
if (!jsdom) {
    console.log((process.env.CI ? 'FAIL' : 'SKIP') + ': jsdom is not installed');
    process.exit(process.env.CI ? 1 : 0);
}
const fragments = JSON.parse(fs.readFileSync(file, 'utf8'));
const js = repo + '/packages/web/management/js/';
const read = name => fs.readFileSync(js + name, 'utf8');

let failed = 0;
function check(name, ok) {
    console.log((ok ? 'PASS: ' : 'FAIL: ') + name);
    failed += ok ? 0 : 1;
}

function page(body) {
    const quiet = new jsdom.VirtualConsole();
    const w = new jsdom.JSDOM('<!doctype html><body></body>', {
        runScripts: 'outside-only',
        pretendToBeVisual: true,
        virtualConsole: quiet,
        url: 'http://localhost/fog/management/index.php'
    }).window;
    w.eval(read('jquery.min.js'));
    w.Pace = {track: fn => fn()};
    w.eval(read('fog/fog.common.js'));
    w.eval(read('fog/fog.conditional.fields.js'));
    w.document.body.innerHTML = body;
    const $ = w.jQuery;
    const el = id => w.document.getElementById(id);
    const fire = (id, type) => el(id).dispatchEvent(new w.Event(type, {bubbles: true}));
    return {
        w: w,
        $: $,
        el: el,
        fire: fire,
        set: (id, value) => {
            el(id).value = value;
            fire(id, 'change');
        },
        tick: (id, on) => {
            el(id).checked = on;
            fire(id, 'change');
        },
        // A field is off the screen when it, or something around it, is.
        shown: id => !el(id).closest('.d-none'),
        settle: () => new Promise(done => w.setTimeout(done, 80))
    };
}

(async function () {
    // ----- Network Settings
    let p = page(fragments.netsettings);
    await p.settle();
    const ns = key => 'ns-DHCP6_' + key;
    const need = key => p.el(ns(key)).required;
    check('network: with nothing set, neither range end is required',
        !need('range_start') && !need('range_end'));
    check('network: stateless shows, RA, SLAAC and boot only do not',
        p.shown(ns('stateless')) && !p.shown(ns('ra'))
        && !p.shown(ns('slaac')) && !p.shown(ns('boot_only')));
    check('network: the local domain hides while FOG DNS is off',
        !p.shown('ns-DHCP_dnsmasq_domain'));
    p.set(ns('range_start'), '2001:db8::1');
    check('network: a start requires an end', need('range_end') && !need('range_start'));
    check('network: a start shows boot only, and hides stateless',
        p.shown(ns('boot_only')) && !p.shown(ns('stateless')));
    p.set(ns('range_end'), '2001:db8::9');
    check('network: a range shows RA', p.shown(ns('ra')));
    p.set(ns('ra'), 'router');
    check('network: a range and RA show SLAAC', p.shown(ns('slaac')));
    p.set(ns('slaac'), 'yes');
    check('network: SLAAC requires the range and RA',
        need('range_start') && need('range_end') && need('ra'));
    p.set(ns('range_start'), '');
    p.set(ns('range_end'), '');
    check('network: a set SLAAC and RA stay on the screen, to be cleared',
        p.shown(ns('slaac')) && p.shown(ns('ra')));
    p.set(ns('slaac'), '');
    p.set(ns('ra'), '');
    p.set(ns('boot_only'), 'yes');
    check('network: boot only requires the range', need('range_start') && need('range_end'));
    p.set(ns('boot_only'), '');
    p.set(ns('stateless'), 'yes');
    check('network: stateless shows RA, and hides SLAAC and boot only',
        p.shown(ns('ra')) && !p.shown(ns('slaac')) && !p.shown(ns('boot_only')));
    p.set('ns-DHCP_dnsmasq_dns', 'yes');
    check('network: FOG DNS shows the local domain', p.shown('ns-DHCP_dnsmasq_domain'));
    p.set('ns-DHCP_dnsmasq_domain', 'lan');
    p.set('ns-DHCP_dnsmasq_dns', '');
    check('network: a set domain stays on the screen', p.shown('ns-DHCP_dnsmasq_domain'));

    // ----- DHCP Scopes: a site with no network (#3688)
    for (const [name, full] of [['scopes', true], ['scopesSite', false]]) {
        p = page('<div id="scopes" data-can-edit="1">' + fragments[name + 'Table'] + '</div>' + fragments[name]);
        p.w.eval(read('datatables.min.js'));
        p.$.fn.modal = function() { return this; };
        let sent = null;
        p.$.apiCall = (method, url, data) => { sent = new URLSearchParams(data); };
        // The one scope of the server, for the table. Nothing else is asked.
        p.$.ajaxTransport('+*', options => ({
            send: (headers, complete) => complete(200, 'OK', {
                text: JSON.stringify(/sub=getnetscopes/.test(options.url) ? {data: [fragments.scopeRow]} : {})
            }, 'Content-Type: application/json'),
            abort: () => {}
        }));
        p.w.eval(read('fog/network/fog.network.netscopes.js'));
        await p.settle();
        const click = id => p.el(id).dispatchEvent(new p.w.Event('click', {bubbles: true, cancelable: true}));
        const type = (id, value) => {
            p.el(id).value = value;
            p.fire(id, 'input');
        };
        const blank = () => ['network', 'prefix', 'rangeStart', 'rangeEnd', 'router']
            .every(key => !sent.get(key));
        p.w.document.querySelector('#scopesTable tbody tr#\\39  td')
            .dispatchEvent(new p.w.Event('click', {bubbles: true, cancelable: true}));
        await p.settle();
        click('scopeEdit');
        await p.settle();
        click('scopeSave');
        check(name + ': an IPv6 site with no network posts no network and no prefix',
            sent.get('action') === 'edit' && sent.get('id') === '9' && blank());
        check(name + ': no field of the form is required',
            !p.w.document.querySelector('#scope-form [required]'));
        type('scope-network', '2001:db8:5::');
        check(name + ': a typed IPv6 network gets its prefix', p.el('scope-prefix').value === '64');
        type('scope-network', '');
        check(name + ': an emptied one loses it', p.el('scope-prefix').value === '');
        if (full) {
            type('scope-rangeStart', '2001:db8:5::10');
            check(name + ': a range alone keeps the prefix, so the server checks it all',
                p.el('scope-prefix').value === '64');
        }
        click('scopeAdd');
        await p.settle();
        click('scopeSave');
        check(name + ': a new blank IPv4 form posts none of the five fields',
            sent.get('action') === 'add' && sent.get('family') === 'v4' && blank());
    }

    // ----- Auto Log Out
    p = page('<form>' + fragments.autologout + '</form>');
    await p.settle();
    p.set('updatetme', '4');
    check('auto log out: no warning field below 5 minutes', !p.shown('updatewarn'));
    p.el('updatetme').value = '5';
    p.fire('updatetme', 'input');
    await p.settle();
    check('auto log out: it shows from 5 minutes, while the number is typed',
        p.shown('updatewarn'));

    // ----- Role grids
    for (const [name, all, table] of [
        ['roleperm', 'role-perm-all', 'role-perm-table'],
        ['roletask', 'role-tasktype-all', 'role-tasktype-list']
    ]) {
        p = page('<form>' + fragments[name] + '</form>');
        // A grid with no rows from the fake database still needs a cell.
        const cell = p.w.document.createElement('input');
        cell.type = 'checkbox';
        cell.id = 'cf-cell';
        (p.el(table).querySelector('td') || p.el(table)).appendChild(cell);
        await p.settle();
        p.tick(all, true);
        check(name + ': "all" disables the grid', p.el('cf-cell').disabled === true);
        p.tick(all, false);
        check(name + ': unticked, the grid takes clicks', p.el('cf-cell').disabled === false);
    }

    // ----- DNS record
    p = page(fragments.dns);
    await p.settle();
    p.set('dnsrecord-type', 'host');
    check('dns: a host with no address requires one of the two',
        p.el('dnsrecord-value').required && p.el('dnsrecord-value6').required);
    p.set('dnsrecord-value', '10.0.0.1');
    check('dns: with IPv4 filled, IPv6 is optional', !p.el('dnsrecord-value6').required);
    p.set('dnsrecord-type', 'cname');
    check('dns: an alias has no IPv6 field, and does not post one',
        !p.shown('dnsrecord-value6') && p.el('dnsrecord-value6').disabled
        && p.el('dnsrecord-value').required);

    // ----- the download's other file
    p = page(fragments.kernel);
    await p.settle();
    check('kernel: the companion name is required while its box is ticked',
        p.shown('initrd-name') && p.el('initrd-name').required);
    p.tick('download-companion', false);
    check('kernel: unticked, it hides and is not required',
        !p.shown('initrd-name') && !p.el('initrd-name').required);

    // ----- agent enrollment token
    p = page(fragments.tokens);
    await p.settle();
    p.tick('tokenUnlimited', true);
    check('token: unlimited disables the number of uses', p.el('tokenUses').disabled);
    p.tick('tokenUnlimited', false);
    check('token: unticked, the number is back', !p.el('tokenUses').disabled);

    // ----- the snapin's existing file
    p = page('<form>' + fragments.snapin + '</form>');
    await p.settle();
    const fileCount = p.el('snapinfilecount');
    check('snapin: the selector shows and is required while the node holds files',
        fileCount.getAttribute('data-value') !== '0'
        && p.shown('snapinfileexist') && p.el('snapinfileexist').required);
    fileCount.setAttribute('data-value', '0');
    p.fire('snapinfilecount', 'change');
    check('snapin: with no files it hides', !p.shown('snapinfileexist'));
    fileCount.setAttribute('data-value', '2');
    Object.defineProperty(p.el('snapinfile'), 'value', {get: () => 'C:\\fakepath\\a.sh'});
    p.fire('snapinfile', 'change');
    check('snapin: a chosen upload hides it',
        !p.shown('snapinfileexist') && !p.el('snapinfileexist').required);

    // ----- iPXE: a value that no longer applies stays, and posts
    p = page(fragments.ipxe);
    await p.settle();
    const form = p.el('default') || p.el('isDefault').form;
    p.tick('isDefault', true);
    p.el('winpe').value = '1';
    p.fire('winpe', 'change');
    p.tick('submenu', true);
    let sent = new p.w.FormData(form);
    check('ipxe: ticking Submenu keeps a ticked Default on the screen, and posts it',
        p.shown('isDefault') && sent.has('default'));
    check('ipxe: and keeps a chosen WinPE media, and posts it',
        p.shown('winpe') && sent.get('winpe') === '1');
    check('ipxe: the script, which does not run, hides', !p.shown('params'));
    p.tick('isDefault', false);
    p.set('winpe', '');
    check('ipxe: once cleared, both hide',
        !p.shown('isDefault') && !p.shown('winpe'));

    // ----- the keep box of the script check, with the script's row hidden
    p = page(fragments.ipxe);
    const editorOf = textarea => {
        const wrap = p.w.document.createElement('div');
        textarea.parentNode.insertBefore(wrap, textarea.nextSibling);
        const nothing = () => {};
        return {
            getWrapperElement: () => wrap, getValue: () => textarea.value,
            setValue: nothing, save: nothing, on: nothing, refresh: nothing,
            clearHistory: nothing, removeLineClass: nothing, addLineClass: nothing,
            getLineHandle: () => null, lineCount: () => 1
        };
    };
    p.w.CodeMirror = {fromTextArea: editorOf};
    p.w.Common = {id: 0};
    p.$.ajaxTransport('+*', () => ({
        send: (headers, done) => done(200, 'OK', {text: JSON.stringify({
            confirm: true,
            warnings: [{line: 1, message: 'password check'}]
        })}, 'Content-Type: application/json'),
        abort: () => {}
    }));
    p.el('winpe').value = '1';
    await p.settle();
    p.w.eval(read('fog/ipxe/fog.ipxe.script.js'));
    p.$('#params').ipxeScriptEditor();
    await p.settle();
    const keep = p.w.document.querySelector('input[name="keeplegacypassword"]');
    check('ipxe: WinPE media hides the script row', !p.shown('params'));
    check('ipxe: the keep box the save asks for is still on the screen',
        !!keep && !keep.closest('.d-none')
        && !keep.closest('[style*="display: none"]') && !!keep.closest('form'));

    // ----- registration profile: the shutdown of the deploy (#4609)
    for (const form of ['regprofileadd', 'regprofileaddmodal', 'regprofileedit']) {
        p = page(fragments[form]);
        await p.settle();
        const stored = form === 'regprofileedit';
        const rows = Array.from(p.w.document.querySelectorAll('input[type="checkbox"]')).map(box => box.id);
        check(form + ': the shutdown box is directly below the deploy box',
            rows.indexOf('shutdown') === rows.indexOf('deploy') + 1);
        check(form + ': the shutdown box shows only with the deploy box, and starts as stored',
            p.shown('shutdown') === stored && p.el('shutdown').checked === stored);
        p.tick('deploy', !stored);
        check(form + ': a click on the deploy box ' + (stored ? 'hides' : 'shows') + ' it',
            p.shown('shutdown') === !stored);
    }

    // ----- the create modal: prefixed ids
    p = page('<button id="s-create" data-create-node="user">c</button>'
        + '<div id="s-createModal"><div id="s-create-form"></div>'
        + '<button id="s-create-send">s</button></div>');
    p.$.fn.modal = function (act) {
        return act === 'show' ? this.trigger('show.bs.modal') : this;
    };
    // A boot-file picker, as FOGPage::kernelFileSelect() draws one.
    const picker = '<div class="fog-bootfile">'
        + '<select class="fog-bootfile-picker" data-target="kernel" id="kernel-picker">'
        + '<option value="">-</option><option value="bzImage">bzImage</option></select>'
        + '<input type="text" class="fog-bootfile-value" name="kernel" id="kernel" value=""></div>';
    const fetched = fragments.useraddmodal.replace('</form>', picker + '</form>');
    p.$.ajaxTransport('+*', () => ({
        send: (headers, done) => done(200, 'OK', {text: fetched}),
        abort: () => {}
    }));
    // The page's own field with the unprefixed id, which the picker must not
    // write into.
    p.w.document.body.insertAdjacentHTML('afterbegin', '<input id="kernel" value="host">');
    p.w.wireCreateModal('s', {});
    p.$('#s-create').trigger('click');
    await p.settle();
    check('modal: the create form arrived with prefixed ids', !!p.el('s-create-apionly'));
    p.el('s-create-password').value = 'typed';
    p.el('s-create-password_name').value = 'typed';
    p.tick('s-create-apionly', true);
    check('modal: API only hides the passwords, and clears them',
        !p.shown('s-create-password') && p.el('s-create-password').disabled
        && p.el('s-create-password').value === ''
        && p.el('s-create-password_name').value === '');
    p.tick('s-create-apionly', false);
    check('modal: unticked, the passwords are back',
        p.shown('s-create-password') && !p.el('s-create-password').disabled);
    check('modal: a boot-file picker names the renamed input',
        p.el('s-create-kernel-picker').getAttribute('data-target') === 's-create-kernel');

    // ----- A cell the server locked, and a modal opened by an answer
    // The one-time token modal opens from an AJAX answer, with no click. What
    // re-enables a stuck opener on close must leave a ruled control alone.
    p = page('<button id="opener" disabled></button>'
        + '<form><input type="checkbox" id="all">'
        + '<input type="checkbox" id="locked" disabled'
        + ' data-enable-when="{&quot;all&quot;:[&quot;unchecked&quot;]}">'
        + '<input type="checkbox" id="free"'
        + ' data-enable-when="{&quot;all&quot;:[&quot;unchecked&quot;]}"></form>'
        + '<div class="modal" id="once"></div>');
    await p.settle();
    p.$('#once').trigger('show.bs.modal').trigger('hidden.bs.modal');
    p.tick('all', true);
    p.tick('all', false);
    check('modal: a cell the server locked stays locked after another modal closes',
        p.el('locked').disabled);
    check('modal: a free cell and a stuck opener are enabled',
        !p.el('free').disabled && !p.el('opener').disabled);

    // ----- The validator and a disabled field
    p = page('<form id="f"><input id="off" disabled beRegexTo="^.{8,}$" value="">'
        + '<input id="on" beRegexTo="^.{8,}$" value="longenough"></form>');
    check('validate: a disabled field, which does not post, is not checked',
        p.$('#f').validateForm() === true);
    p.el('on').value = 'short';
    p.$('#f').setContainerDisable(true);
    check('validate: a field that only the submit lock disabled still is',
        p.$('#f').validateForm() === false);

    process.exit(failed ? 1 : 0);
})().catch(e => {
    console.log('FAIL: ' + (e && e.stack || e));
    process.exit(1);
});
