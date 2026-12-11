'use strict';

const {execFileSync, spawnSync} = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const patterns = require('./provider-patterns.json');

const root = path.resolve(__dirname, '../..');
const {createHash} = require('node:crypto');
const version = '8.30.1';
const archives = {
  linux_x64: '551f6fc83ea457d62a0d98237cbad105af8d557003051f41f3e7ca7b3f2470eb',
  linux_arm64: 'e4a487ee7ccd7d3a7f7ec08657610aa3606637dab924210b3aee62570fb4b080',
  darwin_x64: 'dfe101a4db2255fc85120ac7f3d25e4342c3c20cf749f2c20a18081af1952709',
  darwin_arm64: 'b40ab0ae55c505963e365f271a8d3846efbc170aa17f2607f13df610a9aeb6a5',
  windows_x64: 'd29144deff3a68aa93ced33dddf84b7fdc26070add4aa0f4513094c8332afc4e',
};

function executable(directory) {
  const supplied = process.env.ROKN_GITLEAKS || 'gitleaks';
  const probe = spawnSync(supplied, ['version'], {encoding: 'utf8'});
  if (probe.status === 0 && probe.stdout.trim() === version) return supplied;
  if (process.env.ROKN_GITLEAKS) throw new Error('ROKN_GITLEAKS must point to Gitleaks ' + version);
  const windows = process.platform === 'win32';
  const target = (windows ? 'windows' : process.platform) + '_' + process.arch;
  if (!archives[target]) throw new Error('Install Gitleaks ' + version + ' for ' + target);
  const filename = 'gitleaks_' + version + '_' + target + (windows ? '.zip' : '.tar.gz');
  const cached = path.join(os.tmpdir(), filename);
  const digest = file => createHash('sha256').update(fs.readFileSync(file)).digest('hex');
  if (!fs.existsSync(cached) || digest(cached) !== archives[target]) {
    const download = path.join(directory, filename);
    execFileSync(windows ? 'curl.exe' : 'curl', ['--fail', '--silent', '--show-error', '--location',
      '--output', download, 'https://github.com/gitleaks/gitleaks/releases/download/v' + version + '/' + filename]);
    if (digest(download) !== archives[target]) throw new Error('Gitleaks archive checksum mismatch');
    fs.copyFileSync(download, cached);
  }
  // Verify the private copy before extracting, including when the shared cache was populated by another run.
  const archive = path.join(directory, 'release');
  fs.copyFileSync(cached, archive);
  if (digest(archive) !== archives[target]) throw new Error('Gitleaks archive checksum mismatch');
  const name = windows ? 'gitleaks.exe' : 'gitleaks';
  execFileSync('tar', ['-xf', archive, '-C', directory, name]);
  return path.join(directory, name);
}

const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'rokn-gitleaks-'));
try {
  const binary = executable(directory);
  const config = path.join(directory, 'rules.toml');
  const rules = Object.entries(patterns).map(([name, pattern]) => [
    '[[rules]]',
    'id = ' + JSON.stringify('rokn-' + name.replaceAll('_', '-')),
    'description = ' + JSON.stringify(name.replaceAll('_', ' ')),
    'regex = ' + JSON.stringify(pattern),
  ].join('\n'));
  fs.writeFileSync(config, [fs.readFileSync(path.join(root, '.gitleaks.toml'), 'utf8'), ...rules].join('\n\n'));
  const result = spawnSync(binary, ['git', '--log-opts=--all', '--redact', '--no-banner',
    '--config', config, '--exit-code', '1', '.'], {cwd: root, stdio: 'inherit'});
  if (result.error) throw result.error;
  process.exitCode = result.status ?? 2;
} finally {
  fs.rmSync(directory, {recursive: true, force: true});
}
