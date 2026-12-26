'use strict';
// Loads jsdom for a test's node half, found as in form-disable-state.test.sh:
// FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the global npm root. null
// when it is not installed.
const fs = require('fs');
const path = require('path');
const os = require('os');
const cp = require('child_process');

module.exports = function findJsdom(repo) {
    const roots = [];
    if (process.env.FOG_JSDOM_PATH) {
        roots.push(process.env.FOG_JSDOM_PATH);
        roots.push(path.join(process.env.FOG_JSDOM_PATH, 'node_modules'));
    }
    roots.push(repo);
    const npx = path.join(os.homedir(), '.npm', '_npx');
    try {
        fs.readdirSync(npx).forEach(d => roots.push(path.join(npx, d, 'node_modules')));
    } catch (e) { /* no npx cache */ }
    try {
        roots.push(cp.execSync('npm root -g', {stdio: ['ignore', 'pipe', 'ignore']})
            .toString().trim());
    } catch (e) { /* no npm */ }
    for (const root of roots) {
        try {
            return require(require.resolve('jsdom', {paths: [root]}));
        } catch (e) { /* next */ }
    }
    return null;
};
