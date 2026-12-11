'use strict';

const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const {
  ALLOWED_LICENSES,
  LEGAL_FILE_ABSENCE_ALLOWLIST,
  buildArtifacts,
  buildInventory,
  collectProductionPackagePaths,
  selectLicense,
  validateSnapshot,
} = require('../generate-third-party-notices');

const root = path.resolve(__dirname, '../..');
const lock = JSON.parse(
  fs.readFileSync(path.join(root, 'package-lock.json'), 'utf8'),
);
const nodeForgeVersion = lock.packages['node_modules/node-forge'].version;

const writeLock = (t, lockfile) => {
  const directory = fs.mkdtempSync(
    path.join(require('node:os').tmpdir(), 'notice-lock-'),
  );
  t.after(() => fs.rmSync(directory, {recursive: true, force: true}));
  fs.writeFileSync(
    path.join(directory, 'package.json'),
    JSON.stringify({name: 'notices-fixture', version: '1.0.0', ...lockfile.packages['']}),
  );
  fs.writeFileSync(
    path.join(directory, 'package-lock.json'),
    JSON.stringify(lockfile),
  );
  return directory;
};

test('production closure follows runtime, optional and required peer edges only', async t => {
  const fixture = {
    lockfileVersion: 3,
    packages: {
      '': {dependencies: {app: '1.0.0'}, devDependencies: {dev: '1.0.0'}},
      'node_modules/app': {
        version: '1.0.0',
        license: 'MIT',
        dependencies: {runtime: '1.0.0'},
        optionalDependencies: {optional: '1.0.0'},
        peerDependencies: {peer: '1.0.0', skipped: '1.0.0'},
        peerDependenciesMeta: {skipped: {optional: true}},
      },
      'node_modules/runtime': {version: '1.0.0', license: 'MIT'},
      'node_modules/optional': {version: '1.0.0', license: 'MIT'},
      'node_modules/peer': {version: '1.0.0', license: 'MIT'},
      'node_modules/skipped': {version: '1.0.0', license: 'MIT'},
      'node_modules/dev': {version: '1.0.0', license: 'MIT', dev: true},
    },
  };

  assert.deepEqual(await collectProductionPackagePaths(writeLock(t, fixture)), [
    'node_modules/app',
    'node_modules/optional',
    'node_modules/peer',
    'node_modules/runtime',
  ]);
});

test('documented exceptional package licenses fail closed', () => {
  assert.equal(
    selectLicense({name: 'base-64', version: '0.1.0', declaredLicense: null}),
    'MIT',
  );
  assert.equal(
    selectLicense({
      name: 'node-forge',
      version: nodeForgeVersion,
      declaredLicense: '(BSD-3-Clause OR GPL-2.0)',
    }),
    'BSD-3-Clause',
  );
  assert.equal(
    selectLicense({name: 'unknown', version: '1.0.0', declaredLicense: null}),
    '',
  );
});

test('inventory rejects non-canonical or credentialed npm tarball URLs', async t => {
  const canonical = 'https://registry.npmjs.org/example/-/example-1.0.0.tgz';
  const fixture = resolved => ({
    lockfileVersion: 3,
    packages: {
      '': {dependencies: {example: '1.0.0'}},
      'node_modules/example': {
        version: '1.0.0',
        license: 'MIT',
        integrity: 'sha512-fixture',
        resolved,
      },
    },
  });

  assert.equal(
    (await buildInventory(writeLock(t, fixture(canonical)))).packages[0]
      .resolved,
    canonical,
  );
  for (const tampered of [
    'http://registry.npmjs.org/example/-/example-1.0.0.tgz',
    'https://registry.example.com/example/-/example-1.0.0.tgz',
    'https://user:token@registry.npmjs.org/example/-/example-1.0.0.tgz',
    'https://registry.npmjs.org/example/-/renamed-1.0.0.tgz',
    'https://registry.npmjs.org/example/-/example-1.0.0.tgz?token=value',
  ]) {
    await assert.rejects(
      buildInventory(writeLock(t, fixture(tampered))),
      /Non-canonical npm tarball URL/,
      tampered,
    );
  }

  const tamperedDevOnly = fixture(canonical);
  tamperedDevOnly.packages['node_modules/dev-only'] = {
    version: '2.0.0',
    dev: true,
    license: 'MIT',
    integrity: 'sha512-fixture',
    resolved: 'https://example.invalid/dev-only-2.0.0.tgz',
  };
  await assert.rejects(
    buildInventory(writeLock(t, tamperedDevOnly)),
    /Non-canonical npm tarball URL for dev-only@2\.0\.0/,
  );

  const missingResolvedDevOnly = fixture(canonical);
  missingResolvedDevOnly.packages['node_modules/dev-only'] = {
    version: '2.0.0',
    dev: true,
    license: 'MIT',
    integrity: 'sha512-fixture',
  };
  await assert.rejects(
    buildInventory(writeLock(t, missingResolvedDevOnly)),
    /Incomplete resolved npm lock entry: node_modules\/dev-only/,
  );
});

test('retains every package legal file and every reviewed absence record', async () => {
  const artifacts = await buildArtifacts(root);
  assert.ok(artifacts.inventory.packages.length > 500);
  assert.ok(
    artifacts.inventory.packagePathCount >= artifacts.inventory.packages.length,
  );
  assert.ok(
    artifacts.inventory.packages.every(item =>
      ALLOWED_LICENSES.has(item.license),
    ),
  );
  assert.equal(
    artifacts.snapshot.packages.length,
    artifacts.inventory.packages.length,
  );
  assert.deepEqual(
    new Set(artifacts.snapshot.packages.map(item => item.coordinate)),
    new Set(artifacts.inventory.packages.map(item => item.coordinate)),
  );
  assert.equal(
    artifacts.snapshot.packages.filter(
      item => item.legalSource === 'package-root',
    ).length,
    artifacts.inventory.packages.length - LEGAL_FILE_ABSENCE_ALLOWLIST.size,
  );
  const fallbacks = artifacts.snapshot.packages.filter(
    item => item.legalSource === 'reviewed-metadata-fallback',
  );
  assert.equal(fallbacks.length, LEGAL_FILE_ABSENCE_ALLOWLIST.size);
  assert.deepEqual(
    new Set(fallbacks.map(item => item.coordinate)),
    LEGAL_FILE_ABSENCE_ALLOWLIST,
  );
  for (const item of artifacts.snapshot.packages) {
    assert.ok(item.files.length > 0, item.coordinate);
    for (const file of item.files) {
      assert.match(file.sha256, /^[a-f0-9]{64}$/);
      assert.ok(file.text.length > 0, `${item.coordinate}/${file.path}`);
    }
  }

  const byCoordinate = new Map(
    artifacts.snapshot.packages.map(item => [item.coordinate, item]),
  );
  for (const coordinate of [
    'compression@1.8.2',
    'source-map-js@1.2.2',
    'js-yaml@4.3.2',
  ]) {
    assert.equal(
      byCoordinate.get(coordinate)?.legalSource,
      'package-root',
      coordinate,
    );
  }
  for (const coordinate of [
    'argparse@1.0.10',
    'esprima@4.0.1',
    'js-yaml@3.15.2',
    'sprintf-js@1.0.3',
    'compression@1.8.1',
    'source-map-js@1.2.1',
  ]) {
    assert.equal(byCoordinate.has(coordinate), false, coordinate);
  }
  const netInfo = byCoordinate.get('@react-native-community/netinfo@11.5.2');
  assert.equal(netInfo.selectedLicense, 'MIT');
  assert.equal(netInfo.legalSource, 'package-root');
  const netInfoLicense = netInfo.files.find(file => file.path === 'LICENSE');
  assert.ok(netInfoLicense);
  for (const licensePath of [
    'node_modules/@react-native-community/netinfo/LICENSE',
    'scripts/licenses/upstream/react-native-netinfo-11.5.2-LICENSE',
  ]) {
    assert.equal(
      netInfoLicense.text.trim(),
      fs
        .readFileSync(path.join(root, licensePath), 'utf8')
        .replace(/\r\n/g, '\n')
        .trim(),
    );
  }
  const base64 = byCoordinate.get('base-64@0.1.0');
  assert.equal(base64.selectedLicense, 'MIT');
  assert.ok(base64.files.some(file => file.path === 'LICENSE-MIT.txt'));

  const nodeForge = byCoordinate.get(`node-forge@${nodeForgeVersion}`);
  assert.equal(nodeForge.selectedLicense, 'BSD-3-Clause');
  assert.match(nodeForge.files[0].text, /New BSD License \(3-clause\)/);
  assert.match(nodeForge.files[0].text, /Digital Bazaar/);

  const apachePackages = artifacts.snapshot.packages.filter(
    item => item.selectedLicense === 'Apache-2.0',
  );
  assert.ok(apachePackages.length > 0);
  assert.ok(
    apachePackages.every(item =>
      ['included', 'not-published'].includes(item.apacheNotice),
    ),
  );
  const xcode = byCoordinate.get('xcode@3.0.1');
  assert.equal(xcode.apacheNotice, 'included');
  assert.ok(xcode.files.some(file => file.path === 'NOTICE'));

  assert.match(artifacts.markdown, /### base-64@0\.1\.0/);
  assert.match(artifacts.markdown, /#### LICENSE-MIT\.txt/);
  assert.match(artifacts.markdown, /### xcode@3\.0\.1/);
  assert.match(artifacts.markdown, /Apache NOTICE: `included`/);

  const appData = JSON.parse(artifacts.appData);
  assert.equal(appData.schemaVersion, 2);
  assert.equal(appData.packages.length, artifacts.inventory.packages.length);
  assert.equal(appData.licenseTexts, undefined);
  assert.ok(Buffer.byteLength(artifacts.appData) < 250000);

  assert.equal(
    fs.readFileSync(path.join(root, 'THIRD_PARTY_NOTICES.md'), 'utf8'),
    artifacts.markdown,
  );
  assert.equal(
    fs.readFileSync(
      path.join(root, 'src/data/thirdPartyNotices.generated.json'),
      'utf8',
    ),
    artifacts.appData,
  );
  assert.equal(
    fs.readFileSync(
      path.join(root, 'android/app/src/main/assets/THIRD_PARTY_NOTICES.md'),
      'utf8',
    ),
    artifacts.markdown,
  );
  assert.equal(
    fs.readFileSync(path.join(root, 'ios/Rokn/THIRD_PARTY_NOTICES.md'), 'utf8'),
    artifacts.markdown,
  );
  assert.match(
    fs.readFileSync(
      path.join(root, 'ios/Rokn.xcodeproj/project.pbxproj'),
      'utf8',
    ),
    /THIRD_PARTY_NOTICES\.md in Resources/,
  );
});

test('new Expo modules retain their actual upstream copyright even without installed comparison', async () => {
  const artifacts = await buildArtifacts(root);
  const upstream = fs
    .readFileSync(
      path.join(root, 'scripts/licenses/upstream/expo-expo-LICENSE'),
      'utf8',
    )
    .replace(/\r\n/g, '\n')
    .trim();
  for (const coordinate of [
    'expo-image@55.0.11',
    'expo-splash-screen@55.0.25',
  ]) {
    const entry = artifacts.snapshot.packages.find(
      item => item.coordinate === coordinate,
    );
    assert.equal(entry.legalSource, 'reviewed-metadata-fallback');
    assert.ok(entry.files[0].text.trim().endsWith(upstream));
    assert.match(entry.files[0].text, /650 Industries, Inc\. \(aka Expo\)/);
    assert.doesNotMatch(entry.files[0].text, /Sebastian McKenzie/);
    const tampered = JSON.parse(JSON.stringify(artifacts.snapshot));
    const file = tampered.packages.find(item => item.coordinate === coordinate)
      .files[0];
    file.text = file.text.replace(
      '650 Industries, Inc. (aka Expo)',
      'Wrong copyright holder',
    );
    file.sha256 = crypto.createHash('sha256').update(file.text).digest('hex');
    assert.throws(
      () =>
        validateSnapshot(artifacts.inventory, tampered, {
          compareInstalled: false,
        }),
      /Missing pinned upstream attribution/,
    );
  }
});

test('gate rejects removal of a published Apache NOTICE', async () => {
  const artifacts = await buildArtifacts(root);
  const tampered = {
    ...artifacts.snapshot,
    packages: artifacts.snapshot.packages.map(item =>
      item.coordinate === 'xcode@3.0.1'
        ? {
            ...item,
            files: item.files.filter(file => file.path !== 'NOTICE'),
            publishedLegalFileCount: item.publishedLegalFileCount - 1,
            apacheNotice: 'not-published',
          }
        : item,
    ),
  };
  assert.throws(
    () => validateSnapshot(artifacts.inventory, tampered),
    /Installed legal files changed for xcode@3\.0\.1/,
  );
});
