#!/bin/bash
#
# A click on a part of a report graph goes to the rows that it counts (#4296).
#
# This EXECUTES fog.report.panels.js on a jsdom page with the real jQuery and a
# stand-in for Chart.js that keeps the config of each chart. It calls the click
# handlers that Chart.js would call, and reads the address of the link that is
# followed.
#
#  - a slice of a ring, its legend entry, a bar and a point of each line go to
#    their link. A part that counts 0 goes nowhere, and has no hand;
#  - a click on the legend of a ring does not reach the handler of Chart.js,
#    which hides the slice. The legend of two lines keeps that handler;
#  - the links are also a list for the keyboard and for screen readers;
#  - a bar payload is a bar chart with every name, and a line is still a line;
#  - all that works after a theme change, with one list and not two.
#
# Needs node and jsdom (tests/lib/find-jsdom.js). With one of them missing the
# test FAILS if CI is set, and prints SKIP otherwise.
#
# Usage: sh tests/report-graphs-js.test.sh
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

const url = '../management/index.php?node=report&sub=file&f=YWJj&start=2026-06-01+00%3A00%3A00&';
const full = link => 'https://fog.example/fog/management/index.php?node=report&sub=file&f=YWJj&start=2026-06-01+00%3A00%3A00&' + link;
const days = Array.from({length: 90}, (unused, i) => new Date(Date.UTC(2026, 5, 1 + i)).toISOString().slice(0, 10));
const line = (graph, counts) => counts.map((n, i) => n ? 'graph=' + graph + '&part=' + days[i] : '');
const runs = days.map((unused, i) => i % 3);
const refused = days.map((unused, i) => 4 === i ? 1 : 0);
const graphs = {
    ring: {
        type: 'doughnut', url: url, labels: ['Other', '<b>x</b>', 'none', 'Other'],
        series: [{
            label: 'Runs', data: [7, 5, 0, 3],
            links: ['graph=ring&part=Other', 'graph=ring&part=%3Cb%3Ex%3C%2Fb%3E', '', 'graph=ring&other=1']
        }]
    },
    bars: {
        type: 'bar', url: url, labels: ['big', 'small', 'empty'],
        series: [{label: 'Bytes', data: [900, 1, 0], links: ['graph=bars&part=big', 'graph=bars&part=small', '']}]
    },
    one: {type: 'line', url: url, labels: days, series: [{label: 'Runs', data: runs, links: line('one', runs)}]},
    two: {
        type: 'line', url: url, labels: days, lineFormat: '%1$s, %2$s',
        series: [
            {label: 'Events', data: runs, links: line('two', runs)},
            {label: 'Refused', data: refused, links: line('two-refused', refused)}
        ]
    },
    // A graph of a plugin, which has no links.
    plain: {type: 'line', labels: ['a'], series: [{label: 'Runs', data: [2]}]},
    zero: {type: 'line', url: url, labels: ['a'], series: [{label: 'Runs', data: [0], links: ['']}]}
};

const dom = new jsdom.JSDOM('<!doctype html><body>' + Object.keys(graphs).map(id =>
    '<div class="card-body"><div class="fog-report-chart" id="' + id + '" data-chart-height="260"></div>'
    + '<script type="application/json" id="' + id + '-data">' + JSON.stringify(graphs[id]).replace(/</g, '\\u003C') + '</script></div>'
).join('') + '</body>', {runScripts: 'outside-only', url: 'https://fog.example/fog/management/index.php?node=report&sub=file&f=YWJj'});
const win = dom.window;
const doc = win.document;
win.HTMLCanvasElement.prototype.getContext = function() { return {canvas: this}; };
win.matchMedia = () => ({matches: false});
win.eval(fs.readFileSync(path.join(js, 'jquery.min.js'), 'utf8'));

// The stand-in: the newest chart of each box.
const charts = {};
let destroyed = 0;
win.Chart = function(context, config) {
    this.canvas = context.canvas;
    this.config = config;
    this.destroy = () => { destroyed++; };
    this.resize = () => {};
    charts[this.canvas.parentNode.id] = this;
};
win.Chart.defaults = {animation: {}};

// Every address that a click follows. jsdom cannot open a page.
let followed = [];
doc.addEventListener('click', e => {
    const a = e.target.closest('a');
    if (a) {
        followed.push(a.href);
        e.preventDefault();
    }
});
win.eval(fs.readFileSync(path.join(js, 'fog/report/fog.report.panels.js'), 'utf8'));

const go = act => {
    followed = [];
    act();
    return followed;
};
const click = (id, parts) => go(() => charts[id].config.options.onClick({}, parts, charts[id]));
const part = (index, series) => ({datasetIndex: series || 0, index: index});
const legend = id => charts[id].config.options.plugins.legend;
const hand = (id, parts) => {
    charts[id].config.options.onHover({}, parts, charts[id]);
    return charts[id].canvas.style.cursor;
};
// What Chart.js tells the plugins of a chart after an event.
const after = (id, inChartArea) => {
    (charts[id].config.plugins || []).forEach(p => p.afterEvent(charts[id], {inChartArea: inChartArea}));
    return charts[id].canvas.style.cursor;
};
const list = id => Array.from(doc.getElementById(id).parentNode.querySelectorAll('ul a'));

function all(when) {
    check(when + 'a slice goes to its rows', click('ring', [part(0)]), [full('graph=ring&part=Other')]);
    check(when + 'the fold is not the image Other', click('ring', [part(3)]), [full('graph=ring&other=1')]);
    check(when + 'a slice of 0 goes nowhere', click('ring', [part(2)]), []);
    check(when + 'a click beside the ring goes nowhere', click('ring', []), []);
    check(when + 'a legend entry goes to the rows', go(() => legend('ring').onClick({}, {index: 1}, {})), [full('graph=ring&part=%3Cb%3Ex%3C%2Fb%3E')]);
    check(when + 'a legend entry of 0 goes nowhere', go(() => legend('ring').onClick({}, {index: 2}, {})), []);
    check(when + 'a bar goes to its rows', click('bars', [part(1)]), [full('graph=bars&part=small')]);
    check(when + 'a bar of 0 goes nowhere', click('bars', [part(2)]), []);
    check(when + 'a point goes to its day', click('one', [part(1)]), [full('graph=one&part=2026-06-02')]);
    check(when + 'a point of 0 goes nowhere', click('one', [part(3)]), []);
    check(when + 'a point of the first line', click('two', [part(4, 0)]), [full('graph=two&part=2026-06-05')]);
    check(when + 'a point of the second line', click('two', [part(4, 1)]), [full('graph=two-refused&part=2026-06-05')]);
    check(when + 'the first of two points at one place', click('two', [part(4, 1), part(4, 0)]), [full('graph=two-refused&part=2026-06-05')]);
    check(when + 'a graph with no links goes nowhere', click('plain', [part(0)]), []);

    check(when + 'the hand is on a part and off a 0', [hand('ring', [part(0)]), hand('ring', [part(2)]), hand('ring', [])], ['pointer', '', '']);
    check(when + 'the hand is on a point and off a 0', [hand('one', [part(1)]), hand('one', [part(3)])], ['pointer', '']);
    legend('ring').onHover({}, {index: 0}, {});
    check(when + 'the hand is on a legend entry', after('ring', false), 'pointer');
    legend('ring').onLeave({}, {index: 0}, {});
    check(when + 'and off beside it', after('ring', false), '');
    legend('ring').onHover({}, {index: 2}, {});
    check(when + 'and off an entry of 0', after('ring', false), '');
    legend('ring').onLeave({}, {index: 2}, {});
    hand('one', [part(1)]);
    check(when + 'the hand stays inside the plot, and goes on the axis', [after('one', true), after('one', false)], ['pointer', '']);

    check(when + 'the links of the ring', list('ring').map(a => [a.textContent, a.href, a.className]), [
        ['Other: 7', full('graph=ring&part=Other'), 'visually-hidden-focusable'],
        ['<b>x</b>: 5', full('graph=ring&part=%3Cb%3Ex%3C%2Fb%3E'), 'visually-hidden-focusable'],
        ['Other: 3', full('graph=ring&other=1'), 'visually-hidden-focusable']
    ]);
    check(when + 'the links of the bars', list('bars').map(a => a.textContent), ['big: 900', 'small: 1']);
    check(when + 'the links of one line are its days above 0', [list('one').length, list('one')[0].textContent], [60, '2026-06-02: 1']);
    check(when + 'the links of two lines name the line', [
        list('two').length, list('two')[0].textContent, list('two')[60].textContent
    ], [61, 'Events, 2026-06-02: 1', 'Refused, 2026-06-05: 1']);
    check(when + 'no links, no list entries', [list('plain').length, list('zero').length], [0, 0]);
}
all('');

const bars = charts.bars.config;
check('a bar payload is a bar chart', [bars.type, bars.data.datasets.length], ['bar', 1]);
check('every bar has the first color', bars.data.datasets[0].backgroundColor, '#3c8dbc');
check('every bar has its name', [bars.data.labels, bars.options.scales.x.ticks.autoSkip], [['big', 'small', 'empty'], false]);
check('the names can turn', 0 !== bars.options.scales.x.ticks.maxRotation, true);
check('the bars have no legend', bars.options.plugins.legend.display, false);
check('a bar is hit at any height', bars.options.interaction, {mode: 'index', intersect: false});
check('the bars have the y axis of a line', bars.options.scales.y, charts.one.config.options.scales.y);
check('a line payload is a line chart', [charts.one.config.type, charts.two.config.type, charts.two.config.data.datasets.length], ['line', 'line', 2]);
check('the nearest point is hit', charts.one.config.options.interaction, {mode: 'nearest', intersect: false});
check('one line has no legend, two have one', [legend('one').display, legend('two').display], [false, true]);
check('the legend of two lines keeps hide and show', legend('two').onClick, undefined);
check('a ring is still a ring', [charts.ring.config.type, legend('ring').position], ['doughnut', 'right']);

const old = charts.ring;
doc.documentElement.setAttribute('data-bs-theme', 'dark');
doc.dispatchEvent(new win.Event('fog:themechange'));
check('a theme change draws again', [old !== charts.ring, destroyed], [true, 5]);
check('in the colors of the theme', legend('ring').labels.color, '#c8ccd0');
all('after a theme change, ');

// The next visit runs the file again on new markup, and the listeners of the
// last visit are still there. This graph was empty the last time.
const again = doc.getElementById('zero');
again.parentNode.innerHTML = '<div class="fog-report-chart" id="zero"></div><script type="application/json" id="zero-data">'
    + JSON.stringify(Object.assign({}, graphs.zero, {series: [{label: 'Runs', data: [4], links: ['graph=zero&part=a']}]})) + '</script>';
win.eval(fs.readFileSync(path.join(js, 'fog/report/fog.report.panels.js'), 'utf8'));
doc.dispatchEvent(new win.Event('fog:themechange'));
check('a second visit has one list', list('zero').map(a => a.textContent), ['a: 4']);
check('and its chart still opens the rows', click('zero', [part(0)]), [full('graph=zero&part=a')]);

if (failed) {
    console.log(failed + ' failed, ' + passed + ' passed');
    process.exit(1);
}
console.log('PASS report-graphs-js (' + passed + ' checks)');
NODEEOF
