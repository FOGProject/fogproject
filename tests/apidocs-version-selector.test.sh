#!/bin/bash
# Exercise the page's boot script through direct and AJAX navigation.

set -eu
command -v node >/dev/null 2>&1 || { echo 'SKIP: node is not installed'; exit 0; }
root=$(cd "$(dirname "$0")/.." && pwd)

node - "$root/packages/web/management/js/fog/apidocs/fog.apidocs.list.js" "$root/packages/web/src/Pages/ApiDocumentation.php" <<'NODE'
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function element() {
    const attributes = new Map();
    return {
        isConnected: true,
        getAttribute: name => attributes.get(name),
        setAttribute: (name, value) => attributes.set(name, value),
        appendChild: function (child) { this.child = child; },
        querySelector: () => null
    };
}

// The names and their order come from the page itself.
const names = Array.from(fs.readFileSync(process.argv[3], 'utf8').matchAll(/'name' => _\('([^']+)'\)/g), m => m[1]);
assert.deepEqual(names, ['API v2 (newest)', 'API v1', 'Old addresses without a version (deprecated)']);
const urls = ['/fog/management/index.php?node=apidocs&sub=getV2Document', '/fog/api/v1/system/openapi/ui', '/fog/system/openapi'];
const definitions = names.map((name, i) => ({name, url: urls[i]}));
function pageContainer() {
    const made = element();
    made.setAttribute('data-definitions', JSON.stringify(definitions));
    made.setAttribute('data-texts', JSON.stringify({label: 'API version'}));
    return made;
}
let container = pageContainer();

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
assert.equal(options['urls.primaryName'], 'API v2 (newest)');
const topbar = new (options.presets[1][0]({}).components.Topbar)();
assert.ok(topbar instanceof Topbar);
assert.doesNotThrow(() => topbar.setSearch(definitions[1]));
assert.equal(options.layout, 'StandaloneLayout');
assert.equal(options.withCredentials, true);
assert.equal(options.requestSnippetsEnabled, true);
assert.ok(options.plugins.includes(snippets.plugin));
// Last, so it is around the component of each OpenAPI version.
const added = options.plugins[options.plugins.length - 1]({React: {}});
assert.deepEqual(Object.keys(added.wrapComponents), ['InfoContainer', 'Markdown']);

const mount = container.child;
container = pageContainer();
script.runInContext(context);
assert.equal(renders.length, 1);
assert.equal(container.child, mount);

container = element();
script.runInContext(context);
assert.equal(renders.length, 1);
assert.equal(container.child, undefined);
console.log('PASS: version 2 is the default, the three versions are in order and AJAX navigation reuses the Swagger mount');
NODE
