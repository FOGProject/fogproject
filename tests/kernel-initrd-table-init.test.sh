#!/bin/bash
# Run both page scripts with the shared table initializer and bundled DataTables.
set -eu
cd "$(dirname "$0")/.."

if ! command -v node >/dev/null 2>&1; then
    echo "Node.js is required for the Kernel/Initrd initialization test"
    [ -z "${CI:-}" ]
    exit
fi

node <<'NODEEOF'
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {execSync} = require('node:child_process');

const roots = [process.env.FOG_JSDOM_PATH, process.cwd()];
const npmCache = path.join(os.homedir(), '.npm', '_npx');
if (fs.existsSync(npmCache)) {
  roots.push(...fs.readdirSync(npmCache).map(dir => path.join(npmCache, dir)));
}
try {
  roots.push(execSync('npm root -g', {encoding: 'utf8'}).trim());
} catch (err) {
  // The explicitly configured or local package can still be available.
}
function findJsdom() {
  for (const root of roots.filter(Boolean)) {
    let resolved;
    try {
      resolved = require.resolve('jsdom', {paths: [root]});
    } catch (err) {
      if (err.code !== 'MODULE_NOT_FOUND') {
        throw err;
      }
      if (path.basename(root) === 'jsdom' && fs.existsSync(path.join(root, 'package.json'))) {
        resolved = path.resolve(root);
      }
    }
    if (resolved) {
      return require(resolved);
    }
  }
}
const jsdom = findJsdom();
if (!jsdom) {
  console.log('jsdom is required (set FOG_JSDOM_PATH or install jsdom)');
  process.exit(process.env.CI ? 1 : 0);
}

const js = 'packages/web/management/js/';
const html = `<!doctype html>
  <select id="fos-update-channel"><option>release</option><option>latest</option></select>
  <span id="fos-update-status" data-loading="Loading" data-resolved="Resolved"></span>
  <button id="download-send">Download</button>
  <table id="dataTable"><thead><tr>
    <th>Tag</th><th>Version</th><th>Architecture</th><th>Type</th><th>Date</th><th>Action</th>
  </tr></thead></table>`;

let failures = 0;
for (const [role, sub] of [['kernel', 'getKernels'], ['initrd', 'getInitrds']]) {
  for (const delayed of [true, false]) {
    const {window} = new jsdom.JSDOM(html, {
      url: 'https://fog.example/management/index.php?node=kernels&sub=' + role,
      runScripts: 'outside-only',
      pretendToBeVisual: true
    });
    const readScript = file => window.eval(
      fs.readFileSync(js + file, 'utf8') + '\n//# sourceURL=' + file
    );
    try {
      readScript('jquery.min.js');
      readScript('datatables.min.js');
      window.Pace = {track: callback => callback()};
      readScript('fog/fog.common.js');
      const $ = window.jQuery;
      const requests = [];
      let finishPreferences;
      window.fogPrefStore = () => {};
      window.fogPrefFetch = (key, callback) => {
        if (delayed) {
          finishPreferences = () => callback(null, null);
        } else {
          callback(null, null);
        }
      };
      $.ajax = options => {
        const request = $.Deferred();
        requests.push({options, request});
        return request;
      };
      readScript('fog/kernels/fog.kernels.' + role + '.js');

      if (delayed) {
        assert.equal(typeof finishPreferences, 'function');
        assert.equal(requests.length, 0, 'wait for table initialization');
        finishPreferences();
      }
      assert.equal(requests.length, 1, 'load the catalog once');
      assert.equal(requests[0].options.data.sub, sub);
      assert.equal(requests[0].options.data.fosChannel, 'release');
      requests[0].request.resolve({
        status: 'ready',
        tag: 'test-build',
        companions: [],
        data: [{
          tag_name: 'test-build', version: 'test', arch: '64', type: 'FOS',
          created: '2026-01-01', date: '2026-01-01', download: '#test-build'
        }]
      });
      assert.equal($('#dataTable').DataTable().rows().count(), 1);
      assert.equal($('#fos-update-status').text(), 'Resolved: test-build');
      $('#fos-update-channel').val('latest').trigger('change');
      assert.equal(requests.length, 2, 'load once when the channel changes');
      assert.equal(requests[1].options.data.fosChannel, 'latest');
      console.log('PASS ' + role + ' with ' + (delayed ? 'delayed' : 'immediate') + ' preferences');
    } catch (err) {
      failures++;
      console.error(role + ' with ' + (delayed ? 'delayed' : 'immediate') + ' preferences:', err.stack);
    } finally {
      window.close();
    }
  }
}
process.exitCode = failures ? 1 : 0;
NODEEOF
