#!/bin/bash
#
# WinPE Boot Media -> Overview in the browser (#3842).
#
# THE RISK. The pane shows one media while another one is selected, the pane
# of a deleted media stays as if it existed, or a card that cannot load takes
# the list with it.
#
# This EXECUTES fog.winpe.overview.js, the shared fog.overview.js and the real
# setupWimReadiness() of fog.common.js on a jsdom page with the real jQuery.
# The test records each request, answers it when it wants to, and runs the
# intervals by hand.
#
#  - the list draws a badge only for a media with missing files, and a name is
#    text;
#  - two selections at once: the old answer is dropped, for the pane and for
#    the refresh;
#  - a refresh with the same answer does not touch the pane;
#  - a media that was deleted says so, and the refresh stops; another error
#    leaves the last pane;
#  - the refresh stops when its page is gone (ADR 0012);
#  - the readiness card fails: the list and the pane still work.
#
# Needs node and jsdom (tests/lib/find-jsdom.js). With one of them missing the
# test FAILS if CI is set, and prints SKIP otherwise.
#
# Usage: bash tests/winpe-overview-js.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u

ROOT="$(cd "$(dirname "$0")/.." && pwd)"

if ! command -v node >/dev/null 2>&1; then
    [ -n "${CI:-}" ] && { echo "FAIL: node is not installed"; exit 1; }
    echo "SKIP: node is not installed"
    exit 0
fi

node - "$ROOT" <<'NODEEOF'
'use strict';

const fs = require('fs');
const path = require('path');
const root = process.argv[2];
const js = path.join(root, 'packages/web/management/js');
const jsdom = require(path.join(root, 'tests/lib/find-jsdom.js'))(root);
if (!jsdom) {
    console.log((process.env.CI ? 'FAIL' : 'SKIP') + ': jsdom was not found (set FOG_JSDOM_PATH, or npm install jsdom)');
    process.exit(process.env.CI ? 1 : 0);
}

let failed = 0;
let passed = 0;
function check(name, got, want) {
    if (JSON.stringify(got) === JSON.stringify(want)) {
        passed++;
        return;
    }
    failed++;
    console.log('FAIL: ' + name + '\n      got  ' + JSON.stringify(got) + '\n      want ' + JSON.stringify(want));
}

const read = file => fs.readFileSync(path.join(js, file), 'utf8');
const common = read('fog/fog.common.js');
function cut(start, end) {
    const from = common.indexOf(start);
    const to = common.indexOf(end, from);
    if (from < 0 || to < 0) {
        console.log('FAIL: fog.common.js has no ' + start);
        process.exit(1);
    }
    return common.slice(from, to + end.length);
}
const helpers = cut('$.escapeHtml = function(', '\n}\n') + cut('function setupWimReadiness(', '\n}\n');
const sources = [read('jquery.min.js'), helpers, 'setupWimReadiness();', read('fog/fog.overview.js'), read('fog/winpe/fog.winpe.overview.js')];

// What WinpeManagement::overview() draws, cut to what the scripts use.
const i18n = {noItems: 'None.', more: 'First %d.', loadFail: 'Unable.', gone: 'No <b>longer</b>.'};
const markup = '<div id="page"><div class="mb-3"><div class="card" id="wim-readiness" data-url="?node=winpe&amp;sub=getWimReadiness"'
    + ' data-send="?node=winpe&amp;sub=wimturnon" data-error="Could not check"><div class="card-body">Loading</div></div></div>'
    + '<div id="winpe-media-overview" data-node="winpe" data-list-sub="getOverviewMedia" data-items-key="media" data-badge-key="missing"'
    + ' data-selected="SELECTED" data-i18n="' + JSON.stringify(i18n).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;') + '">'
    + '<input type="search" id="winpe-media-overview-search"><div id="winpe-media-overview-list"></div>'
    + '<p id="winpe-media-overview-more"></p><div id="winpe-media-overview-pane"><p>Select.</p></div></div></div>';

function open(selected) {
    const dom = new jsdom.JSDOM('<!doctype html><body>' + markup.replace('SELECTED', selected) + '</body>', {
        runScripts: 'outside-only',
        url: 'https://fog.example/fog/management/index.php?node=winpe&sub=overview'
    });
    const win = dom.window;
    const p = {win: win, asked: [], polls: []};
    win.setInterval = (fn, ms) => { p.polls.push([fn.name, ms, fn]); return p.polls.length; };
    win.eval(sources[0]);
    win.$.ajax = o => { p.asked.push(o); };
    sources.slice(1).forEach(source => win.eval(source));
    // The requests of one sub that wait for an answer, oldest first.
    p.waiting = sub => p.asked.filter(o => !o.answered && o.url.includes('sub=' + sub));
    p.answer = (o, what) => {
        o.answered = true;
        return typeof what === 'number' ? o.error({status: what}) : o.success(what);
    };
    p.poll = () => p.polls.filter(q => q[0] === 'loadWinpeOverview').forEach(q => q[2]());
    p.pick = id => win.document.querySelector('#winpe-media-overview-list a[data-id="' + id + '"]')
        .dispatchEvent(new win.MouseEvent('click', {bubbles: true, cancelable: true}));
    p.pane = () => win.document.getElementById('winpe-media-overview-pane').textContent;
    p.card = () => win.document.getElementById('winpe-overview-card');
    p.ids = sub => p.waiting(sub).map(o => /&id=(\d+)/.exec(o.url)[1]);
    return p;
}
const pane = (id, text) => '<div id="winpe-overview-card" data-media-id="' + id + '"><a href="?node=winpe&sub=edit&id=' + id + '">' + text + '</a></div>';
const media = [
    {id: 1, name: 'ready', missing: 0, badgeClass: 'text-bg-warning'},
    {id: 2, name: '<img src=x>', missing: 2, badgeClass: 'text-bg-warning'}
];
/** A page with the list drawn and the pane of media 1 open. */
function opened() {
    const p = open(0);
    p.answer(p.waiting('getOverviewMedia')[0], {media: media, more: false});
    p.pick(1);
    p.answer(p.waiting('overviewPane')[0], pane(1, 'one'));
    return p;
}

// ----- the page opens

let p = open(0);
check('the card and the list are asked for at once, and no pane', p.asked.map(o => /sub=(\w+)/.exec(o.url)[1]), ['getWimReadiness', 'getOverviewMedia']);
p.answer(p.waiting('getOverviewMedia')[0], {media: media, more: false});
const list = p.win.document.getElementById('winpe-media-overview-list');
check('only the media with missing files has a badge', [...list.querySelectorAll('a')].map(a => [...a.querySelectorAll('.badge')].map(b => b.className + ' ' + b.textContent)),
    [[], ['badge text-bg-warning rounded-pill 2']]);
check('a name is text', [list.querySelectorAll('img').length, list.querySelectorAll('.text-truncate')[1].textContent], [0, '<img src=x>']);
p = open(0);
p.answer(p.waiting('getOverviewMedia')[0], {media: [], more: false});
p.poll();
check('no media: the text of the list, and nothing to refresh', [p.win.document.getElementById('winpe-media-overview-list').textContent, p.ids('getOverview&')], ['None.', []]);
p = open(2);
check('a page opened with ?id=2 asks for its pane', p.ids('overviewPane'), ['2']);

// ----- the readiness card fails

p = open(0);
p.answer(p.waiting('getWimReadiness')[0], 500);
p.answer(p.waiting('getOverviewMedia')[0], {media: media, more: false});
p.pick(1);
p.answer(p.waiting('overviewPane')[0], pane(1, 'one'));
check('the card fails: it says so, and the list and the pane work',
    [p.win.document.querySelector('#wim-readiness .card-body').textContent, p.win.document.querySelectorAll('#winpe-media-overview-list a').length, p.pane()],
    ['Could not check', 2, 'one']);

// ----- two selections at once

p = open(0);
p.answer(p.waiting('getOverviewMedia')[0], {media: media, more: false});
p.pick(1);
p.pick(2);
const both = p.waiting('overviewPane');
p.answer(both[1], pane(2, 'two'));
p.answer(both[0], pane(1, 'one'));
check('the answer of the media that was left is dropped', p.pane(), 'two');

// ----- the refresh

p = opened();
check('the refresh is one interval of 10 seconds', p.polls.filter(q => q[0] === 'loadWinpeOverview').map(q => q[1]), [10000]);
p.poll();
check('it asks for the media of the pane', p.ids('getOverview&'), ['1']);
let before = p.card();
p.answer(p.waiting('getOverview&')[0], {content: pane(1, 'one')});
check('the same answer does not touch the pane', p.card() === before, true);
p.poll();
p.answer(p.waiting('getOverview&')[0], {content: pane(1, 'one, changed')});
check('another answer is drawn', p.pane(), 'one, changed');
p.poll();
p.pick(2);
p.answer(p.waiting('overviewPane')[0], pane(2, 'two'));
p.answer(p.waiting('getOverview&')[0], {content: pane(1, 'late')});
check('a late refresh of the media that was left is dropped', p.pane(), 'two');
p.poll();
p.pick(1);
p.answer(p.waiting('getOverview&')[0], 404);
check('and so is its 404', p.pane(), 'two');

// ----- errors

p = opened();
p.poll();
p.answer(p.waiting('getOverview&')[0], 500);
check('an error leaves the last pane', p.pane(), 'one');
p.poll();
check('and the refresh goes on', p.ids('getOverview&'), ['1']);
p.answer(p.waiting('getOverview&')[0], 404);
check('a deleted media says so, as text', p.pane(), 'No <b>longer</b>.');
p.poll();
check('and its refresh stops', p.ids('getOverview&'), []);

// ----- the page is gone

p = opened();
p.poll();
p.win.document.getElementById('page').remove();
p.answer(p.waiting('getOverview&')[0], {content: pane(1, 'late')});
p.poll();
check('a page that is gone asks for nothing and draws nothing', [p.ids('getOverview&'), p.card()], [[], null]);

if (failed) {
    process.exit(1);
}
console.log('ok  ' + passed + ' checks passed');
NODEEOF
