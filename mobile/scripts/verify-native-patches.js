'use strict';

const fs = require('node:fs');
const path = require('node:path');
const {createHash} = require('node:crypto');
const root = path.resolve(__dirname, '..');

// patch-package owns application. Verify the audited versions before install
// and Git post-image hashes afterwards, including on cached native builds.
function verifyPatch(patchFile, projectRoot = root, versionsOnly = false) {
  const parts = path.basename(patchFile, '.patch').split('+');
  const version = parts.pop();
  const name = parts.join('/');
  const packageRoot = path.join(projectRoot, 'node_modules', name);
  const installed = JSON.parse(
    fs.readFileSync(path.join(packageRoot, 'package.json'), 'utf8'),
  );
  if (installed.version !== version)
    throw new Error(
      'Re-audit the native patch for ' + name + '@' + installed.version,
    );
  if (versionsOnly) return;
  const diff = fs.readFileSync(patchFile, 'utf8').replace(/\r\n/g, '\n');
  const files = diff.split(/^diff --git /m).slice(1);
  if (!files.length) throw new Error('Empty native patch: ' + patchFile);
  for (const file of files) {
    const target = /^\+\+\+ b\/([^\n]+)$/m.exec(file)?.[1];
    const expected = /^index [a-f0-9]{40}\.\.([a-f0-9]{40}) /m.exec(file)?.[1];
    if (!target?.startsWith('node_modules/' + name + '/') || !expected)
      throw new Error('Missing file or full Git index in ' + patchFile);
    const contents = Buffer.from(
      fs
        .readFileSync(path.join(projectRoot, target), 'utf8')
        .replace(/\r\n/g, '\n'),
    );
    const digest = createHash('sha1')
      .update('blob ' + contents.length + '\0')
      .update(contents)
      .digest('hex');
    if (digest !== expected)
      throw new Error('Unexpected patched source: ' + target);
  }
}

function verifyNativePatches(versionsOnly = false) {
  const directory = path.join(root, 'patches');
  for (const file of fs
    .readdirSync(directory)
    .filter(name => name.endsWith('.patch'))) {
    verifyPatch(path.join(directory, file), root, versionsOnly);
  }
}

if (require.main === module)
  verifyNativePatches(process.argv.includes('--versions'));
module.exports = {verifyNativePatches, verifyPatch};
