#!/bin/bash
# Exercise the page's boot script through direct and AJAX navigation.

set -eu
command -v node >/dev/null 2>&1 || { echo 'SKIP: node is not installed'; exit 0; }
root=$(cd "$(dirname "$0")/.." && pwd)

node - "$root/packages/web/management/js/fog/apidocs/fog.apidocs.list.js" <<'NODE'
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function element() {
    const attributes = new Map();
    return {
        isConnected: true,
        getAttribute: name => attributes.get(name),
        setAttribute: (name, value) => attributes.set(name, value),
        appendChild: function (child) { this.child = child; }
    };
}

const definitions = [
    {name: 'API v1', url: '/fog/api/v1/system/openapi/ui'},
    {name: 'Unversioned (frozen)', url: '/fog/system/openapi'}
];
let container = element();
container.setAttribute('data-definitions', JSON.stringify(definitions));

const renders = [];
const bundle = options => renders.push(options);
bundle.presets = {apis: {}};
class Topbar {
    constructor() {
        this.setSearch = () => { throw new Error('Swagger rewrote FOG history'); };
    }
}
const preset = [() => ({components: {Topbar}})];
const snippets = {config: () => ({}), plugin: () => ({})};
const context = vm.createContext({
    SwaggerUIBundle: bundle,
    SwaggerUIStandalonePreset: preset,
    FogRequestSnippets: snippets,
    document: {
        readyState: 'complete',
        getElementById: () => container,
        createElement: element
    },
    window: {}
});
const script = new vm.Script(fs.readFileSync(process.argv[2], 'utf8'));
script.runInContext(context);
assert.equal(renders.length, 1);
const options = renders[0];
assert.equal(JSON.stringify(options.urls), JSON.stringify(definitions));
assert.equal(options['urls.primaryName'], 'API v1');
const topbar = new (options.presets[1][0]({}).components.Topbar)();
assert.ok(topbar instanceof Topbar);
assert.doesNotThrow(() => topbar.setSearch(definitions[1]));
assert.equal(options.layout, 'StandaloneLayout');
assert.equal(options.withCredentials, true);
assert.equal(options.requestSnippetsEnabled, true);
assert.ok(options.plugins.includes(snippets.plugin));

const mount = container.child;
container = element();
container.setAttribute('data-definitions', JSON.stringify(definitions));
script.runInContext(context);
assert.equal(renders.length, 1);
assert.equal(container.child, mount);

container = element();
script.runInContext(context);
assert.equal(renders.length, 1);
assert.equal(container.child, undefined);
console.log('PASS: API v1 is the default and AJAX navigation reuses the Swagger mount');
NODE
