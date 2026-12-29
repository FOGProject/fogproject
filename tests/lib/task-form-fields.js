'use strict';
// The page half of tests/task-form-fields.test.php: the create-task forms the
// real pages rendered, in jsdom, with jQuery, the cron plugin, fog.common.js
// and fog.conditional.fields.js, driven by real clicks.
//
//   node task-form-fields.js forms.json repo-root
const fs = require('fs');
const [file, repo] = process.argv.slice(2);
const jsdom = require('./find-jsdom.js')(repo);
if (!jsdom) {
    console.log((process.env.CI ? 'FAIL' : 'SKIP') + ': jsdom is not installed');
    process.exit(process.env.CI ? 1 : 0);
}
const forms = JSON.parse(fs.readFileSync(file, 'utf8'));
const js = repo + '/packages/web/management/js/';
const read = name => fs.readFileSync(js + name, 'utf8');

let failed = 0;
function check(name, ok) {
    console.log((ok ? 'PASS: ' : 'FAIL: ') + name);
    failed += ok ? 0 : 1;
}

const CRON = ['cronMin', 'cronHour', 'cronDom', 'cronMonth', 'cronDow'];

async function page(body, wire) {
    const w = new jsdom.JSDOM('<!doctype html><body></body>', {
        runScripts: 'outside-only',
        pretendToBeVisual: true,
        virtualConsole: new jsdom.VirtualConsole(),
        url: 'http://localhost/fog/management/index.php'
    }).window;
    w.eval(read('jquery.min.js'));
    w.Pace = {track: fn => fn()};
    w.eval(read('jquery-cron.min.js'));
    w.eval(read('fog/fog.common.js'));
    w.eval(read('fog/fog.conditional.fields.js'));
    const el = id => w.document.getElementById(id);
    // A field is off the screen when it, or something around it, is.
    const shown = id => !el(id).closest('.d-none');
    // What the picker was asked, and whether its input was on the screen then.
    const opened = [];
    w.jQuery.fn.datetimepicker = function (arg) {
        if (arg === 'show') {
            this.each(function () {
                opened.push(shown(this.id));
            });
        }
        return this;
    };
    w.document.body.innerHTML = body;
    const form = w.document.querySelector('form');
    if (wire) {
        w.jQuery.wireTaskSchedule(w.jQuery(form));
    }
    const settle = () => new Promise(done => w.setTimeout(done, 80));
    await settle();
    return {
        w: w,
        el: el,
        shown: shown,
        opened: opened,
        click: id => el(id).click(),
        set: (id, value) => {
            el(id).value = value;
            el(id).dispatchEvent(new w.Event('change', {bubbles: true}));
        },
        sent: () => new w.FormData(form),
        need: id => el(id).required,
        valid: () => w.jQuery(form).validateForm()
    };
}

const none = (p, what) => CRON.every(id => !what(p, id));
const all = (p, what) => CRON.every(id => what(p, id));
const isShown = (p, id) => p.shown(id);
const isNeeded = (p, id) => p.need(id);

(async function () {
    // ----- Deploy: each schedule type
    let p = await page(forms.deploy, true);
    check('instant: Later, Cron and Shutdown are offered',
        p.shown('delayed') && p.shown('cron') && p.shown('shutdown'));
    check('instant: no start time and no cron entry, and neither is required',
        !p.shown('delayedinput') && !p.need('delayedinput')
        && none(p, isShown) && none(p, isNeeded)
        && !!p.el('cronMin').closest('.row.mb-3.d-none'));
    check('instant: firmware first is shown and enabled',
        p.shown('firmwarefirst') && !p.el('firmwarefirst').disabled);
    check('instant: the disk choice is shown', p.shown('diskselect'));
    check('instant: the form is valid', p.valid() === true);

    p.click('firmwarefirst');
    check('instant: a ticked firmware first posts', p.sent().has('firmwarefirst'));
    p.click('delayed');
    check('later: the start time shows and is required',
        p.shown('delayedinput') && p.need('delayedinput'));
    check('later: the picker opens on a shown input',
        p.opened.length === 1 && p.opened[0] === true);
    check('later: no cron entry', none(p, isShown) && none(p, isNeeded));
    check('later: firmware first hides, is disabled and does not post',
        !p.shown('firmwarefirst') && p.el('firmwarefirst').disabled
        && !p.sent().has('firmwarefirst'));
    check('later: an unticked disk choice hides', !p.shown('diskselect'));
    check('later: a Current image generation hides',
        !p.shown('archiveGeneration'));
    check('later: an empty start time is not valid', p.valid() === false);

    p.click('cron');
    check('cron: the widget and five inputs show, and all five are required',
        all(p, isShown) && all(p, isNeeded)
        && !p.el('cronMin').closest('.row.mb-3').querySelector('.fogcron')
            .closest('.d-none'));
    check('cron: the start time hides and is not required',
        !p.shown('delayedinput') && !p.need('delayedinput'));
    check('cron: the widget filled the inputs, so the form is valid',
        CRON.every(id => p.el(id).value === '*') && p.valid() === true);

    p.click('instant');
    check('back to instant: the schedule fields hide',
        !p.shown('delayedinput') && none(p, isShown) && none(p, isNeeded));
    check('back to instant: the Cron choice is still there', p.shown('cron'));
    check('back to instant: firmware first is back, still ticked',
        p.shown('firmwarefirst') && !p.el('firmwarefirst').disabled
        && p.sent().has('firmwarefirst'));

    // ----- a ticked disk choice stays, and posts
    p.click('diskselect');
    p.click('delayed');
    check('later: a ticked disk choice stays on the screen and posts',
        p.shown('diskselect') && !p.el('diskselect').disabled
        && p.sent().has('diskselect'));

    // ----- Debug Task
    for (const [from, fields] of [['delayed', ['delayedinput']], ['cron', CRON]]) {
        p = await page(forms.deploy, true);
        p.click(from);
        p.click('checkdebug');
        check('debug from ' + from + ': the task is instant',
            p.el('instant').checked && p.sent().get('scheduleType') === 'instant');
        check('debug from ' + from + ': Later, Cron and Shutdown hide',
            !p.shown('delayed') && !p.shown('cron') && !p.shown('shutdown'));
        check('debug from ' + from + ': its fields hide and are not required',
            fields.every(id => !p.shown(id) && !p.need(id)));
        p.click('checkdebug');
        check('debug off again: Later, Cron and Shutdown are back',
            p.shown('delayed') && p.shown('cron') && p.shown('shutdown')
            && !p.shown(fields[0]));
    }

    p = await page(forms.debugdefault, true);
    check('debug by default: at load Later, Cron and Shutdown are hidden',
        p.el('checkdebug').checked && !p.shown('delayed') && !p.shown('cron')
        && !p.shown('shutdown') && !p.shown('delayedinput')
        && none(p, isShown));
    p.click('checkdebug');
    check('debug by default: unticked, they show',
        p.shown('delayed') && p.shown('cron') && p.shown('shutdown'));

    // ----- a form with no Debug Task box
    p = await page(forms.nodebug, true);
    check('no Debug box: Later and Cron are offered',
        !p.el('checkdebug') && p.shown('delayed') && p.shown('cron'));
    check('no Debug box: at load no start time, no cron, none required',
        !p.shown('delayedinput') && !p.need('delayedinput')
        && none(p, isShown) && none(p, isNeeded));
    p.click('delayed');
    check('no Debug box: Later shows and requires the start time',
        p.shown('delayedinput') && p.need('delayedinput') && none(p, isShown));
    p.click('cron');
    check('no Debug box: Cron shows and requires the five',
        all(p, isShown) && all(p, isNeeded) && !p.shown('delayedinput'));

    // ----- multicast family
    p = await page(forms.multicast, true);
    check('family: shown for an instant task', p.shown('mcastFamily'));
    p.click('delayed');
    check('family: Auto hides on a scheduled task', !p.shown('mcastFamily'));
    p.click('instant');
    p.set('mcastFamily', '4');
    p.click('delayed');
    check('family: a chosen one stays on the screen and posts',
        p.shown('mcastFamily') && !p.el('mcastFamily').disabled
        && p.sent().get('mcastFamily') === '4');
    p.set('mcastFamily', '0');
    check('family: back to Auto, it hides', !p.shown('mcastFamily'));

    // ----- image generation: only a task that starts now can use an archive
    for (const name of ['deploy', 'multicast']) {
        p = await page(forms[name], true);
        const select = p.el('archiveGeneration');
        select.add(new p.w.Option('Archive 0', 'archive:0'));
        check(name + ' generation: shown for an instant task',
            p.shown('archiveGeneration'));
        p.click('cron');
        check(name + ' generation: Current hides on a cron task',
            !p.shown('archiveGeneration'));
        p.click('instant');
        p.set('archiveGeneration', 'archive:0');
        p.click('delayed');
        check(name + ' generation: an archived one stays on the screen and posts',
            p.shown('archiveGeneration') && !select.disabled
            && p.sent().get('archiveGeneration') === 'archive:0');
        p.set('archiveGeneration', 'current');
        check(name + ' generation: back to Current, it hides',
            !p.shown('archiveGeneration'));
        p.set('archiveGeneration', '');
        check(name + ' generation: the empty option hides too',
            select.value === '' && select.selectedIndex >= 0
            && !p.shown('archiveGeneration'));
    }

    // ----- no schedule fields: the host list's form runs no page script
    p = await page(forms.many, false);
    check('many hosts: firmware first is shown and enabled',
        p.shown('firmwarefirst') && !p.el('firmwarefirst').disabled);
    check('many hosts: Shutdown is offered', p.shown('shutdown'));
    p.click('checkdebug');
    check('many hosts: Debug Task hides Shutdown', !p.shown('shutdown'));
    p.click('checkdebug');
    check('many hosts: unticked, Shutdown is back', p.shown('shutdown'));

    // The several-host form shows the generation when the hosts share an image.
    // The same helper writes its rule, so take the row from the deploy form.
    p = await page(forms.deploy, false);
    const row = p.el('archiveGeneration').closest('.row.mb-3').outerHTML;
    p = await page(forms.many.replace('</form>', row + '</form>'), false);
    check('many hosts: the image generation is shown',
        p.shown('archiveGeneration') && p.sent().has('archiveGeneration'));

    p = await page(forms.manymulticast, false);
    check('many hosts: the multicast family is shown', p.shown('mcastFamily'));

    process.exit(failed ? 1 : 0);
})().catch(e => {
    console.log('FAIL: ' + (e && e.stack || e));
    process.exit(1);
});
