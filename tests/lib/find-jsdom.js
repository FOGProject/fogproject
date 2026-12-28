/**
 * Finds jsdom for a test: FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
 * global npm root. Without it the test FAILS if CI is set, and skips otherwise.
 *
 * @param {string} root the repo root
 *
 * @return {object} the jsdom module
 */
const cp = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');

module.exports = function(root) {
  const roots = [process.env.FOG_JSDOM_PATH, root].filter(Boolean);
  const npx = path.join(os.homedir(), '.npm', '_npx');
  try {
    fs.readdirSync(npx).forEach((dir) => roots.push(path.join(npx, dir)));
  } catch (e) { /* no npx cache */ }
  try {
    roots.push(cp.execSync('npm root -g', { stdio: ['ignore', 'pipe', 'ignore'] }).toString().trim());
  } catch (e) { /* no npm */ }
  for (const dir of roots) {
    try {
      return require(require.resolve('jsdom', { paths: [dir, path.dirname(dir)] }));
    } catch (e) { /* try the next root */ }
  }
  console.log((process.env.CI ? 'FAIL' : 'SKIP')
    + ': jsdom was not found (set FOG_JSDOM_PATH, or npm install jsdom)');
  process.exit(process.env.CI ? 1 : 0);
};
