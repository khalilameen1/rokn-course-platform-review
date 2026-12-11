'use strict';

const crypto = require('crypto');
const fs = require('fs');
const {default: pMap} = require('p-map');
const path = require('path');
const tar = require('tar');
const ssri = require('ssri');

const ROOT = path.resolve(__dirname, '..');
const {execFile} = require('node:child_process');
const {promisify} = require('node:util');
const runFile = promisify(execFile);
const SNAPSHOT_PATH = path.join(
  ROOT,
  'scripts',
  'licenses',
  'third-party-package-notices.generated.json',
);
const MARKDOWN_PATH = path.join(ROOT, 'THIRD_PARTY_NOTICES.md');
const APP_DATA_PATH = path.join(
  ROOT,
  'src',
  'data',
  'thirdPartyNotices.generated.json',
);
const ANDROID_NOTICE_PATH = path.join(
  ROOT,
  'android',
  'app',
  'src',
  'main',
  'assets',
  'THIRD_PARTY_NOTICES.md',
);
const IOS_NOTICE_PATH = path.join(
  ROOT,
  'ios',
  'Rokn',
  'THIRD_PARTY_NOTICES.md',
);

const ALLOWED_LICENSES = new Set([
  '0BSD',
  'Apache-2.0',
  'BSD-2-Clause',
  'BSD-3-Clause',
  'BlueOak-1.0.0',
  'CC-BY-4.0',
  'CC0-1.0',
  'FSL-1.1-MIT',
  'ISC',
  'MIT',
  'MPL-2.0',
  'Python-2.0',
  'Unicode-DFS-2016',
  'Unlicense',
]);

// These exact packages publish the standard terms used only when an upstream
// npm tarball publishes license metadata but no standalone legal document.
// Package-specific files always take precedence and are never replaced by
// these texts.
const CANONICAL_LICENSE_SOURCES = {
  'Unicode-DFS-2016': ['node_modules/make-plural', 'LICENSE'],
  '0BSD': ['node_modules/jsc-safe-url', 'LICENSE'],
  'Apache-2.0': ['node_modules/baseline-browser-mapping', 'LICENSE.txt'],
  'BSD-2-Clause': ['node_modules/css-select', 'LICENSE'],
  'BSD-3-Clause': ['node_modules/@sinonjs/commons', 'LICENSE'],
  'BlueOak-1.0.0': [
    'node_modules/@expo/config-plugins/node_modules/glob',
    'LICENSE.md',
  ],
  'CC-BY-4.0': ['node_modules/caniuse-lite', 'LICENSE'],
  'CC0-1.0': ['node_modules/mdn-data', 'LICENSE'],
  'FSL-1.1-MIT': ['node_modules/@sentry/cli', 'LICENSE'],
  ISC: ['node_modules/@isaacs/ttlcache', 'LICENSE'],
  MIT: ['node_modules/@babel/code-frame', 'LICENSE'],
  'MPL-2.0': ['node_modules/lightningcss', 'LICENSE'],
  'Python-2.0': ['node_modules/argparse', 'LICENSE'],
  Unlicense: ['node_modules/big-integer', 'LICENSE'],
};

// These exact tarballs omit their monorepo LICENSE. Retain Expo's actual
// attribution from their published gitHead instead of another MIT author's
// copyright. Package-root legal files still take precedence.
const UPSTREAM_LICENSE_SOURCES = new Map(
  [
    ['expo-image@55.0.11', 'bb1d4bd298e5bcaff86b04aabca7c56659e57138'],
    ['expo-splash-screen@55.0.25', '856b99321eeb04bd528b33f90c0e7fa2859a1fcb'],
    ['expo@55.0.32', '0cf0c5a69371bf46b796226ab69a20a77a344e91'],
    ['@expo/cli@55.0.37', '0cf0c5a69371bf46b796226ab69a20a77a344e91'],
    ['expo-modules-core@55.0.27', '0cf0c5a69371bf46b796226ab69a20a77a344e91'],
    ['expo-modules-autolinking@55.0.28', '0cf0c5a69371bf46b796226ab69a20a77a344e91'],
  ].map(([coordinate, gitHead]) => [
    coordinate,
    {
      gitHead,
      path: 'scripts/licenses/upstream/expo-expo-LICENSE',
      sha256:
        '371567d5d8999eeffba61ddbcb60ffbe4f25c3f165f1772e2c66befd0251bffa',
      sourceUrl: `https://github.com/expo/expo/blob/${gitHead}/LICENSE`,
    },
  ]),
);

const sliderLicense = {
  npmCoordinate: '@react-native-community/slider@5.2.2',
  gitHead: '76629d1f4051d31fab8495f71912c08e5e8c7cdf',
  integrity: 'sha512-KdWURcFqHZ/nvQwt9S7P2PHBREl83GZeflWZU1VpR/qJ+lF/mdiOBZshJQztE2hBDgW5iBIrRb3RY9uAie5k/w==',
  path: 'scripts/licenses/upstream/callstack-react-native-slider-LICENSE.md',
  sha256: '7d060af61ae5e95c26d620ce2d40fec91ff3175824e516905e8a61b4d94b07af',
  sourceUrl: 'https://github.com/callstack/react-native-slider/blob/76629d1f4051d31fab8495f71912c08e5e8c7cdf/LICENSE.md',
};
UPSTREAM_LICENSE_SOURCES.set(sliderLicense.npmCoordinate, sliderLicense);
const undiciTypesCoordinate = 'undici-types@5.26.5';
UPSTREAM_LICENSE_SOURCES.set(undiciTypesCoordinate, {
  gitHead: '9197790ae0d015b40b75fd0c5cdb7420704b5272',
  integrity:
    'sha512-JlCMO+ehdEIKqlFxk6IfVoAUVmgz7cU7zD/h9XZ0qzeosSHmUJVOzSQvvYSYWXkFXC+IfLKSIffhv0sVZup6pA==',
  license: 'MIT',
  path: 'scripts/licenses/upstream/nodejs-undici-9197790-LICENSE',
  sha256: 'fe64958bfaef10b1c9628b4ee9f1c48170b0219bd4b2a7ef4a0c41aebd920c9e',
  sourceUrl:
    'https://github.com/nodejs/undici/blob/9197790ae0d015b40b75fd0c5cdb7420704b5272/LICENSE',
});

// Each coordinate below was inspected because its exact npm package root
// contains no LICENSE/LICENCE/COPYING/NOTICE/COPYRIGHT file. A new or changed
// coordinate fails closed and requires a fresh review instead of inheriting a
// broad family exception.
const formattedContentLicenses = require('./licenses/upstream/formatted-content.json');
for (const [coordinate, review] of Object.entries(formattedContentLicenses)) {
  UPSTREAM_LICENSE_SOURCES.set(coordinate, review);
}

const LEGAL_FILE_ABSENCE_ALLOWLIST = new Set([
  ...Object.keys(formattedContentLicenses),
  sliderLicense.npmCoordinate,
  undiciTypesCoordinate,
  '@expo/cli@55.0.37',
  'expo@55.0.32',
  'expo-modules-autolinking@55.0.28',
  'expo-modules-core@55.0.27',
  '@firebase/ai@2.14.0',
  '@firebase/analytics-compat@0.2.29',
  '@firebase/analytics-types@0.8.4',
  '@firebase/analytics@0.10.23',
  '@firebase/app-check-compat@0.4.6',
  '@firebase/app-check-interop-types@0.3.4',
  '@firebase/app-check-types@0.5.4',
  '@firebase/app-check@0.13.0',
  '@firebase/app-compat@0.5.16',
  '@firebase/app-types@0.9.5',
  '@firebase/app@0.16.0',
  '@firebase/auth-compat@0.6.9',
  '@firebase/auth-interop-types@0.2.5',
  '@firebase/auth-types@0.13.1',
  '@firebase/auth@1.13.4',
  '@firebase/component@0.7.4',
  '@firebase/data-connect@0.7.3',
  '@firebase/database-compat@2.1.6',
  '@firebase/database-types@1.0.21',
  '@firebase/database@1.1.4',
  '@firebase/firestore-compat@0.4.12',
  '@firebase/firestore-types@3.0.4',
  '@firebase/firestore@4.17.0',
  '@firebase/functions-compat@0.4.6',
  '@firebase/functions-types@0.6.4',
  '@firebase/functions@0.13.6',
  '@firebase/installations-compat@0.2.23',
  '@firebase/installations-types@0.5.4',
  '@firebase/installations@0.6.23',
  '@firebase/logger@0.5.1',
  '@firebase/messaging-compat@0.2.28',
  '@firebase/messaging-interop-types@0.2.5',
  '@firebase/messaging@0.13.1',
  '@firebase/performance-compat@0.2.26',
  '@firebase/performance-types@0.2.4',
  '@firebase/performance@0.7.13',
  '@firebase/remote-config-compat@0.2.28',
  '@firebase/remote-config-types@0.5.1',
  '@firebase/remote-config@0.9.1',
  '@firebase/storage-compat@0.4.4',
  '@firebase/storage-types@0.8.4',
  '@firebase/storage@0.14.4',
  '@firebase/util@1.15.2',
  '@firebase/webchannel-wrapper@1.0.6',
  '@expo/dom-webview@55.0.6',
  '@expo/log-box@55.0.13',
  '@expo/plist@0.5.4',
  '@expo/router-server@55.0.19',
  '@expo/sdk-runtime-versions@1.0.0',
  '@expo/ws-tunnel@1.0.6',
  '@react-native/assets-registry@0.83.10',
  '@react-native/babel-plugin-codegen@0.83.10',
  '@react-native/babel-preset@0.83.10',
  '@react-native/codegen@0.83.10',
  '@react-native/community-cli-plugin@0.83.10',
  '@react-native/debugger-shell@0.83.10',
  '@react-native/dev-middleware@0.83.10',
  '@react-native/gradle-plugin@0.83.10',
  '@react-native/js-polyfills@0.83.10',
  '@react-native/normalize-colors@0.83.10',
  '@react-native/virtualized-lists@0.83.10',
  '@sentry/cli-darwin@2.58.4',
  '@sentry/cli-linux-arm@2.58.4',
  '@sentry/cli-linux-arm64@2.58.4',
  '@sentry/cli-linux-i686@2.58.4',
  '@sentry/cli-linux-x64@2.58.4',
  '@sentry/cli-win32-arm64@2.58.4',
  '@sentry/cli-win32-i686@2.58.4',
  '@sentry/cli-win32-x64@2.58.4',
  'agent-base@6.0.2',
  'babel-plugin-react-compiler@1.0.0',
  'babel-preset-expo@55.0.25',
  'badgin@1.2.3',
  'boolbase@1.0.0',
  'bplist-parser@0.3.1',
  'bser@2.1.1',
  'combine-errors@3.0.3',
  'custom-error-instance@2.1.1',
  'expo-apple-authentication@55.0.17',
  'expo-application@55.0.19',
  'expo-asset@55.0.20',
  'expo-constants@55.0.17',
  'expo-crypto@55.0.19',
  'expo-document-picker@55.0.17',
  'expo-file-system@55.0.26',
  'expo-font@55.0.8',
  'expo-image@55.0.11',
  'expo-keep-awake@55.0.8',
  'expo-notifications@55.0.27',
  'expo-secure-store@55.0.18',
  'expo-server@55.0.12',
  'expo-splash-screen@55.0.25',
  'expo-web-browser@55.0.20',
  'fb-dotslash@0.5.8',
  'fb-watchman@2.0.2',
  'firebase@12.17.1',
  'hermes-compiler@0.14.1',
  'html-parse-stringify@3.0.1',
  'https-proxy-agent@5.0.1',
  'imurmurhash@0.1.4',
  'jimp-compact@0.16.1',
  'metro-babel-transformer@0.83.8',
  'metro-cache-key@0.83.8',
  'metro-cache@0.83.8',
  'metro-config@0.83.8',
  'metro-core@0.83.8',
  'metro-file-map@0.83.8',
  'metro-minify-terser@0.83.8',
  'metro-resolver@0.83.8',
  'metro-runtime@0.83.8',
  'metro-source-map@0.83.8',
  'metro-symbolicate@0.83.8',
  'metro-transform-plugins@0.83.8',
  'metro-transform-worker@0.83.8',
  'metro@0.83.8',
  'ob1@0.83.8',
  'react-devtools-core@6.1.5',
  'standard-navigation@0.0.8',
  'stream-buffers@2.2.0',
  'structured-headers@0.4.1',
  'tr46@0.0.3',
]);

const compareText = (left, right) => (left < right ? -1 : left > right ? 1 : 0);
const normalizeText = value => String(value).replace(/\r\n?/g, '\n').trim();
const sha256 = value =>
  crypto.createHash('sha256').update(value, 'utf8').digest('hex');

const decodeUtf8 = (buffer, label) => {
  let text;
  try {
    text = new TextDecoder('utf-8', {fatal: true}).decode(buffer);
  } catch {
    throw new Error(`Legal file is not valid UTF-8: ${label}.`);
  }
  const normalized = normalizeText(text);
  if (!normalized || normalized.includes('\0')) {
    throw new Error(`Legal file is empty or invalid: ${label}.`);
  }
  return normalized;
};

const packageNameFromLockPath = lockPath => {
  const marker = 'node_modules/';
  const index = lockPath.lastIndexOf(marker);
  if (index < 0) throw new Error(`Invalid package-lock path: ${lockPath}`);
  return lockPath.slice(index + marker.length);
};

const collectProductionPackagePaths = async directory => {
  const cli = path.join(path.dirname(require.resolve('@cyclonedx/cyclonedx-npm')), 'bin', 'cyclonedx-npm-cli.js');
  // npm ls includes installed optional peers. The mobile distribution only pulls them
  // in when a runtime dependency actually requires them.
  const lock = JSON.parse(fs.readFileSync(path.join(directory, 'package-lock.json'), 'utf8'));
  for (const manifest of Object.values(lock.packages)) {
    for (const [name, meta] of Object.entries(manifest.peerDependenciesMeta ?? {})) {
      if (meta.optional && manifest.peerDependencies) delete manifest.peerDependencies[name];
    }
  }
  const temp = fs.mkdtempSync(path.join(require('node:os').tmpdir(), 'rokn-distribution-'));
  let bom;
  try {
    fs.writeFileSync(path.join(temp, 'package-lock.json'), JSON.stringify(lock));
    const manifest = {...JSON.parse(fs.readFileSync(path.join(directory, 'package.json'), 'utf8')),
      peerDependencies: lock.packages[''].peerDependencies};
    fs.writeFileSync(path.join(temp, 'package.json'), JSON.stringify(manifest));
    const {stdout} = await runFile(process.execPath, [
      cli, '--package-lock-only', '--omit', 'dev', '--flatten-components',
      '--output-format', 'JSON', '--output-reproducible', '--', path.join(temp, 'package.json'),
    ], {cwd: temp, env: {...process.env, npm_config_offline: 'true'}, maxBuffer: 64 * 1024 * 1024, windowsHide: true});
    bom = JSON.parse(stdout);
  } finally {
    fs.rmSync(temp, {recursive: true, force: true});
  }
  if (bom.bomFormat !== 'CycloneDX' || !bom.metadata?.component) throw new Error('Missing npm dependency inventory.');
  const paths = new Set();
  for (const component of bom.components ?? []) {
    if (component.properties?.some(property => property.name === 'cdx:npm:package:extraneous' && property.value === 'true')) continue;
    const location = component.properties?.find(property => property.name === 'cdx:npm:package:path')?.value;
    if (!location?.startsWith('node_modules/')) throw new Error(`Missing npm installation path for ${component.name}.`);
    paths.add(location);
  }
  return [...paths].sort(compareText);
};

const selectLicense = ({name, version, declaredLicense}) => {
  if (name === 'text-encoding' && version === '0.7.0' && declaredLicense === '(Unlicense OR Apache-2.0)') {
    return 'Apache-2.0';
  }
  if (name === 'base-64' && version === '0.1.0' && !declaredLicense) {
    return 'MIT';
  }
  // tus-js-client's Node build dependency. Its npm tarball has no license
  // field and no legal file; its README states MIT (MatthewMueller/combine-errors).
  if (name === 'combine-errors' && version === '3.0.3' && !declaredLicense) {
    return 'MIT';
  }
  if (
    name === 'node-forge' &&
    version === '1.4.4' &&
    declaredLicense === '(BSD-3-Clause OR GPL-2.0)'
  ) {
    return 'BSD-3-Clause';
  }
  if (
    declaredLicense === '(MIT OR CC0-1.0)' ||
    declaredLicense === '(MIT OR Apache-2.0)'
  ) {
    return 'MIT';
  }
  return declaredLicense || '';
};

const npmPackageUrl = ({name, version}) =>
  `https://www.npmjs.com/package/${encodeURIComponent(
    name,
  )}/v/${encodeURIComponent(version)}`;

const canonicalRegistryTarballUrl = ({name, version}) => {
  const packageFileName = name.startsWith('@') ? name.split('/')[1] : name;
  if (!packageFileName) {
    throw new Error(`Invalid npm package name: ${name}.`);
  }
  return `https://registry.npmjs.org/${name}/-/${packageFileName}-${version}.tgz`;
};

const validateLockResolvedTarballs = lock => {
  const rootWorkspaces = Array.isArray(lock.packages?.['']?.workspaces)
    ? lock.packages[''].workspaces
    : [];
  const exactWorkspaces = new Set(
    rootWorkspaces.map(workspace => {
      const normalized = path.posix.normalize(
        String(workspace).replace(/\\/g, '/'),
      );
      if (
        normalized !== workspace ||
        normalized.startsWith('../') ||
        path.posix.isAbsolute(normalized) ||
        /[*?[\]{}]/.test(normalized)
      ) {
        throw new Error(
          `Only exact, repository-relative npm workspace paths are reviewed: ${workspace}.`,
        );
      }
      return normalized;
    }),
  );
  const linkedWorkspaces = new Set();
  for (const [lockPath, lockEntry] of Object.entries(lock.packages || {})) {
    if (lockEntry.link !== true) continue;
    if (
      !lockPath.startsWith('node_modules/') ||
      typeof lockEntry.resolved !== 'string' ||
      !exactWorkspaces.has(lockEntry.resolved)
    ) {
      throw new Error(`Unreviewed npm workspace link: ${lockPath}.`);
    }
    linkedWorkspaces.add(lockEntry.resolved);
  }
  for (const [lockPath, lockEntry] of Object.entries(lock.packages || {})) {
    if (
      !lockPath ||
      lockEntry.link === true ||
      linkedWorkspaces.has(lockPath)
    ) {
      continue;
    }
    const name = packageNameFromLockPath(lockPath);
    if (
      !lockEntry.version ||
      typeof lockEntry.resolved !== 'string' ||
      typeof lockEntry.integrity !== 'string' ||
      !lockEntry.integrity
    ) {
      throw new Error(`Incomplete resolved npm lock entry: ${lockPath}.`);
    }
    const expectedResolved = canonicalRegistryTarballUrl({
      name,
      version: lockEntry.version,
    });
    if (lockEntry.resolved !== expectedResolved) {
      throw new Error(
        `Non-canonical npm tarball URL for ${name}@${lockEntry.version}; expected the exact registry.npmjs.org HTTPS URL.`,
      );
    }
  }
};

const buildInventory = async (directory = ROOT) => {
  const lock = JSON.parse(
    fs.readFileSync(path.join(directory, 'package-lock.json'), 'utf8'),
  );
  if (lock.lockfileVersion !== 3 || !lock.packages?.[''])
    throw new Error('Expected an npm v3 lockfile.');
  validateLockResolvedTarballs(lock);
  const packagePaths = await collectProductionPackagePaths(directory);
  const packagesByCoordinate = new Map();
  for (const lockPath of packagePaths) {
    const lockEntry = lock.packages[lockPath];
    const name = packageNameFromLockPath(lockPath);
    const version = lockEntry.version;
    if (!version || !lockEntry.integrity || !lockEntry.resolved) {
      throw new Error(`Incomplete production lock entry: ${lockPath}.`);
    }
    const expectedResolved = canonicalRegistryTarballUrl({name, version});
    if (lockEntry.resolved !== expectedResolved) {
      throw new Error(
        `Non-canonical npm tarball URL for ${name}@${version}; expected the exact registry.npmjs.org HTTPS URL.`,
      );
    }
    const declaredLicense = lockEntry.license || null;
    const license = selectLicense({name, version, declaredLicense});
    if (!ALLOWED_LICENSES.has(license)) {
      throw new Error(
        `Unreviewed production license ${
          declaredLicense || '<missing>'
        } for ${name}@${version}.`,
      );
    }
    const coordinate = `${name}@${version}`;
    const candidate = {
      coordinate,
      name,
      version,
      license,
      declaredLicense,
      integrity: lockEntry.integrity,
      resolved: lockEntry.resolved,
      sourceUrl: npmPackageUrl({name, version}),
      lockPaths: [lockPath],
    };
    const existing = packagesByCoordinate.get(coordinate);
    if (existing) {
      for (const field of [
        'license',
        'declaredLicense',
        'integrity',
        'resolved',
      ]) {
        if (existing[field] !== candidate[field]) {
          throw new Error(`Conflicting ${field} for ${coordinate}.`);
        }
      }
      existing.lockPaths.push(lockPath);
    } else {
      packagesByCoordinate.set(coordinate, candidate);
    }
  }
  return {
    packagePathCount: packagePaths.length,
    packages: [...packagesByCoordinate.values()].sort((left, right) =>
      compareText(left.coordinate, right.coordinate),
    ),
  };
};

const isLegalFileName = fileName =>
  /^(?:licen[cs]e|copying|notice|copyright)(?:[._-].*)?$/i.test(fileName);

const collectLegalFilesFromDirectory = (directory, relative = '') => {
  const result = [];
  const current = path.join(directory, ...relative.split('/').filter(Boolean));
  for (const entry of fs
    .readdirSync(current, {withFileTypes: true})
    .sort((left, right) => compareText(left.name, right.name))) {
    const childRelative = path.posix.join(relative, entry.name);
    if (entry.isDirectory()) {
      if (entry.name !== 'node_modules') {
        result.push(
          ...collectLegalFilesFromDirectory(directory, childRelative),
        );
      }
    } else if (entry.isFile() && isLegalFileName(entry.name)) {
      const filePath = path.join(directory, ...childRelative.split('/'));
      const text = decodeUtf8(fs.readFileSync(filePath), childRelative);
      result.push({path: childRelative, sha256: sha256(text), text});
    }
  }
  return result.sort((left, right) => compareText(left.path, right.path));
};

const readManifest = (buffer, label) => {
  let manifest;
  try {
    manifest = JSON.parse(decodeUtf8(buffer, label));
  } catch (error) {
    throw new Error(
      `Invalid package manifest ${label}: ${
        error instanceof Error ? error.message : String(error)
      }`,
    );
  }
  return manifest;
};

const installedPackageSource = item => {
  const candidates = [...item.lockPaths, `node_modules/${item.name}`];
  const seen = new Set();
  let selected = null;
  for (const candidate of candidates) {
    const directory = path.join(ROOT, ...candidate.split('/'));
    if (
      seen.has(directory) ||
      !fs.existsSync(path.join(directory, 'package.json'))
    ) {
      continue;
    }
    seen.add(directory);
    const manifest = readManifest(
      fs.readFileSync(path.join(directory, 'package.json')),
      `${candidate}/package.json`,
    );
    if (`${manifest.name}@${manifest.version}` !== item.coordinate) continue;
    const files = collectLegalFilesFromDirectory(directory);
    const signature = JSON.stringify(files);
    if (selected && selected.signature !== signature) {
      throw new Error(`Installed legal files differ for ${item.coordinate}.`);
    }
    selected = {manifest, files, signature, reference: candidate};
  }
  return selected;
};

const extractPackageTarball = async (archive, coordinate) => {
  const entries = [];
  for await (const entry of tar.entries(archive, {strict: true})) {
    const file = entry.path.replace(/\\/g, '/');
    const basename = path.posix.basename(file);
    if (
      entry.type === 'File' &&
      !file.split('/').includes('..') &&
      (basename === 'package.json' || isLegalFileName(basename))
    ) {
      entries.push({path: file, data: Buffer.from(await entry.bytes())});
    }
  }

  const manifestCandidates = entries
    .filter(entry => path.posix.basename(entry.path) === 'package.json')
    .map(entry => {
      try {
        return {
          entry,
          manifest: readManifest(entry.data, `${coordinate}/${entry.path}`),
        };
      } catch {
        return null;
      }
    })
    .filter(Boolean)
    .filter(
      candidate =>
        `${candidate.manifest.name}@${candidate.manifest.version}` ===
        coordinate,
    )
    .sort(
      (left, right) =>
        left.entry.path.split('/').length -
          right.entry.path.split('/').length ||
        compareText(left.entry.path, right.entry.path),
    );
  if (!manifestCandidates.length) {
    throw new Error(`npm tarball lacks package.json: ${coordinate}.`);
  }
  const selectedManifest = manifestCandidates[0];
  const rootDirectory = path.posix.dirname(selectedManifest.entry.path);
  const rootPrefix = rootDirectory === '.' ? '' : `${rootDirectory}/`;
  const files = entries
    .filter(entry => entry.path.startsWith(rootPrefix))
    .map(entry => ({...entry, relative: entry.path.slice(rootPrefix.length)}))
    .filter(
      entry =>
        entry.relative &&
        !entry.relative.includes('/node_modules/') &&
        isLegalFileName(path.posix.basename(entry.relative)),
    )
    .map(entry => {
      const text = decodeUtf8(entry.data, `${coordinate}/${entry.relative}`);
      return {path: entry.relative, sha256: sha256(text), text};
    })
    .sort((left, right) => compareText(left.path, right.path));
  return {
    manifest: selectedManifest.manifest,
    files,
  };
};

const verifyIntegrity = (buffer, integrity, coordinate) => {
  if (!ssri.checkData(buffer, integrity))
    throw new Error(`Integrity mismatch for ${coordinate}.`);
};

const downloadPackageSource = async item => {
  let lastError;
  for (let attempt = 1; attempt <= 2; attempt += 1) {
    try {
      const response = await fetch(item.resolved, {
        headers: {'user-agent': 'rokn-license-inventory/1.0'},
      });
      if (!response.ok) {
        throw new Error(`HTTP ${response.status}`);
      }
      const archive = Buffer.from(await response.arrayBuffer());
      verifyIntegrity(archive, item.integrity, item.coordinate);
      const source = await extractPackageTarball(archive, item.coordinate);
      if (
        `${source.manifest.name}@${source.manifest.version}` !== item.coordinate
      ) {
        throw new Error(`Tarball identity mismatch for ${item.coordinate}.`);
      }
      return {...source, reference: item.resolved};
    } catch (error) {
      lastError = error;
    }
  }
  throw new Error(
    `Could not fetch verified tarball for ${item.coordinate}: ${
      lastError instanceof Error ? lastError.message : String(lastError)
    }`,
  );
};

const manifestValue = value => {
  if (!value) return null;
  if (typeof value === 'string') return value;
  if (typeof value === 'object') {
    return value.url || value.name || JSON.stringify(value);
  }
  return String(value);
};

const loadCanonicalLicenseTexts = inventory => {
  const productionCoordinates = new Set(
    inventory.packages.map(item => item.coordinate),
  );
  const result = {};
  for (const license of [...ALLOWED_LICENSES].sort(compareText)) {
    const [packagePath, fileName] = CANONICAL_LICENSE_SOURCES[license] || [];
    const directory = path.join(ROOT, ...packagePath.split('/'));
    const manifest = readManifest(
      fs.readFileSync(path.join(directory, 'package.json')),
      `${packagePath}/package.json`,
    );
    const coordinate = `${manifest.name}@${manifest.version}`;
    if (!productionCoordinates.has(coordinate)) {
      throw new Error(
        `Canonical license source is not production: ${coordinate}.`,
      );
    }
    const text = decodeUtf8(
      fs.readFileSync(path.join(directory, fileName)),
      `${packagePath}/${fileName}`,
    );
    result[license] = {coordinate, fileName, text};
  }
  return result;
};

const reviewedUpstreamLicense = (item, manifest = null) => {
  const review = UPSTREAM_LICENSE_SOURCES.get(item.coordinate);
  if (!review) return null;
  if (
    item.license !== (review.license || 'MIT') ||
    (review.integrity
      ? item.integrity !== review.integrity || (manifest?.gitHead && manifest.gitHead !== review.gitHead)
      : manifest && manifest.gitHead !== review.gitHead)
  ) {
    throw new Error(`Stale upstream license review for ${item.coordinate}.`);
  }
  const text = decodeUtf8(
    fs.readFileSync(path.join(ROOT, review.path)),
    review.path,
  );
  if (sha256(normalizeText(text)) !== review.sha256) {
    throw new Error(`Pinned upstream license changed for ${item.coordinate}.`);
  }
  return {...review, text};
};

const buildMetadataFallback = (item, manifest, canonical) => {
  if (!LEGAL_FILE_ABSENCE_ALLOWLIST.has(item.coordinate)) {
    throw new Error(
      `${item.coordinate} publishes no legal file. Review it and update the exact absence allowlist.`,
    );
  }
  const upstream = reviewedUpstreamLicense(item, manifest);
  const terms = upstream || canonical;
  const termsSource = upstream
    ? [
        `Upstream terms source: ${upstream.sourceUrl}`,
        `Retained upstream file: ${upstream.path}`,
        `Upstream SHA-256: ${upstream.sha256}`,
      ]
    : [`Standard terms source: ${canonical.coordinate}/${canonical.fileName}`];
  const metadata = [
    'UPSTREAM PACKAGE LEGAL-FILE ABSENCE RECORD',
    '',
    `Package: ${item.coordinate}`,
    `Exact npm tarball: ${item.resolved}`,
    `Tarball integrity: ${item.integrity}`,
    `Declared license: ${item.declaredLicense || '<legacy manifest field>'}`,
    `Selected license: ${item.license}`,
    `Author metadata: ${manifestValue(manifest.author) || '<not published>'}`,
    `Repository metadata: ${
      manifestValue(manifest.repository) || '<not published>'
    }`,
    `Homepage metadata: ${
      manifestValue(manifest.homepage) || '<not published>'
    }`,
    '',
    'The exact npm package root was inspected and did not publish a standalone',
    'LICENSE, LICENCE, COPYING, NOTICE, or COPYRIGHT file. This coordinate is',
    'therefore covered by an exact, reviewed absence exception. The package',
    'metadata above and the selected standard license terms are retained here;',
    'the exception does not apply to any other name or version.',
    '',
    ...termsSource,
    '',
    terms.text,
  ].join('\n');
  const text = normalizeText(metadata);
  return [
    {
      path: 'ROKN-REVIEWED-LEGAL-FILE-ABSENCE.txt',
      sha256: sha256(text),
      text,
    },
  ];
};

const apacheNoticeStatus = (item, publishedFiles) => {
  if (item.license !== 'Apache-2.0') return null;
  return publishedFiles.some(file =>
    /^notice(?:[._-].*)?$/i.test(path.posix.basename(file.path)),
  )
    ? 'included'
    : 'not-published';
};

const createSnapshotEntry = (item, source, canonicalTexts) => {
  if (
    `${source.manifest.name}@${source.manifest.version}` !== item.coordinate
  ) {
    throw new Error(`Package source identity mismatch for ${item.coordinate}.`);
  }
  const publishedFiles = source.files;
  const fallback = publishedFiles.length === 0;
  const files = fallback
    ? buildMetadataFallback(item, source.manifest, canonicalTexts[item.license])
    : publishedFiles;
  return {
    coordinate: item.coordinate,
    name: item.name,
    version: item.version,
    selectedLicense: item.license,
    declaredLicense: item.declaredLicense,
    integrity: item.integrity,
    resolved: item.resolved,
    legalSource: fallback ? 'reviewed-metadata-fallback' : 'package-root',
    // Bind output to the exact lockfile tarball rather than whichever hoisted
    // node_modules path happened to be present on the generating machine.
    sourceReference: item.resolved,
    publishedLegalFileCount: publishedFiles.length,
    apacheNotice: apacheNoticeStatus(item, publishedFiles),
    files,
  };
};

const refreshSnapshot = async inventory => {
  const canonicalTexts = loadCanonicalLicenseTexts(inventory);
  // Refresh always reads the exact registry tarballs named by the lockfile and
  // verifies their Subresource Integrity. node_modules is used only by the
  // offline --check comparison, never as the source of a regenerated notice.
  const sources = await pMap(inventory.packages, downloadPackageSource, {
    concurrency: 10,
  });
  const packages = inventory.packages.map((item, index) =>
    createSnapshotEntry(item, sources[index], canonicalTexts),
  );
  return {
    schemaVersion: 2,
    generatedFrom: 'verified package-lock.json production closure',
    packageCount: packages.length,
    packagePathCount: inventory.packagePathCount,
    packages,
  };
};

const validateSnapshot = (
  inventory,
  snapshot,
  {compareInstalled = true} = {},
) => {
  if (snapshot.schemaVersion !== 2 || !Array.isArray(snapshot.packages)) {
    throw new Error('Third-party legal snapshot has an unsupported schema.');
  }
  if (
    snapshot.packageCount !== inventory.packages.length ||
    snapshot.packagePathCount !== inventory.packagePathCount ||
    snapshot.packages.length !== inventory.packages.length
  ) {
    throw new Error(
      'Third-party legal snapshot does not match production closure counts.',
    );
  }
  const snapshotByCoordinate = new Map(
    snapshot.packages.map(entry => [entry.coordinate, entry]),
  );
  const canonicalTexts = compareInstalled
    ? loadCanonicalLicenseTexts(inventory)
    : null;

  for (const item of inventory.packages) {
    const entry = snapshotByCoordinate.get(item.coordinate);
    if (!entry) throw new Error(`Missing legal snapshot: ${item.coordinate}.`);
    for (const [snapshotField, inventoryField] of [
      ['name', 'name'],
      ['version', 'version'],
      ['selectedLicense', 'license'],
      ['declaredLicense', 'declaredLicense'],
      ['integrity', 'integrity'],
      ['resolved', 'resolved'],
    ]) {
      if (entry[snapshotField] !== item[inventoryField]) {
        throw new Error(`Stale ${snapshotField} for ${item.coordinate}.`);
      }
    }
    if (!Array.isArray(entry.files) || entry.files.length === 0) {
      throw new Error(`No retained legal text for ${item.coordinate}.`);
    }
    for (const file of entry.files) {
      if (
        !file.path ||
        !file.text ||
        file.sha256 !== sha256(normalizeText(file.text))
      ) {
        throw new Error(`Invalid retained legal file for ${item.coordinate}.`);
      }
    }
    if (entry.legalSource === 'reviewed-metadata-fallback') {
      if (
        !LEGAL_FILE_ABSENCE_ALLOWLIST.has(item.coordinate) ||
        entry.publishedLegalFileCount !== 0 ||
        entry.files.length !== 1 ||
        entry.files[0].path !== 'ROKN-REVIEWED-LEGAL-FILE-ABSENCE.txt'
      ) {
        throw new Error(
          `Invalid legal-file absence fallback: ${item.coordinate}.`,
        );
      }
      const upstream = reviewedUpstreamLicense(item);
      if (
        upstream &&
        (!entry.files[0].text.includes(
          `Upstream terms source: ${upstream.sourceUrl}`,
        ) ||
          !entry.files[0].text.includes(
            `Upstream SHA-256: ${upstream.sha256}`,
          ) ||
          !entry.files[0].text.endsWith(normalizeText(upstream.text)))
      ) {
        throw new Error(
          `Missing pinned upstream attribution for ${item.coordinate}.`,
        );
      }
    } else if (
      entry.legalSource !== 'package-root' ||
      entry.publishedLegalFileCount !== entry.files.length ||
      entry.files.some(file => !isLegalFileName(path.posix.basename(file.path)))
    ) {
      throw new Error(`Invalid package-root legal files: ${item.coordinate}.`);
    }
    const expectedApache =
      item.license === 'Apache-2.0'
        ? entry.legalSource === 'package-root' &&
          entry.files.some(file =>
            /^notice(?:[._-].*)?$/i.test(path.posix.basename(file.path)),
          )
          ? 'included'
          : 'not-published'
        : null;
    if (entry.apacheNotice !== expectedApache) {
      throw new Error(`Apache NOTICE status is stale for ${item.coordinate}.`);
    }

    if (compareInstalled) {
      const installed = installedPackageSource(item);
      if (installed) {
        const expected = createSnapshotEntry(item, installed, canonicalTexts);
        const comparable = value => ({
          legalSource: value.legalSource,
          publishedLegalFileCount: value.publishedLegalFileCount,
          apacheNotice: value.apacheNotice,
          files: value.files,
        });
        if (
          JSON.stringify(comparable(entry)) !==
          JSON.stringify(comparable(expected))
        ) {
          throw new Error(
            `Installed legal files changed for ${item.coordinate}.`,
          );
        }
      }
    }
  }
  for (const coordinate of LEGAL_FILE_ABSENCE_ALLOWLIST) {
    const entry = snapshotByCoordinate.get(coordinate);
    if (!entry || entry.legalSource !== 'reviewed-metadata-fallback') {
      throw new Error(
        `Stale legal-file absence allowlist entry: ${coordinate}.`,
      );
    }
  }
  return snapshot;
};

const escapeMarkdown = value => String(value).replace(/\|/g, '\\|');
const escapeCodeFence = text => text.replace(/```/g, '``\u200b`');

const renderMarkdown = (inventory, snapshot) => {
  const counts = new Map();
  for (const item of inventory.packages) {
    counts.set(item.license, (counts.get(item.license) || 0) + 1);
  }
  const fallbackCount = snapshot.packages.filter(
    item => item.legalSource === 'reviewed-metadata-fallback',
  ).length;
  const lines = [
    '# Third-Party Notices / إشعارات البرمجيات مفتوحة المصدر',
    '',
    '<!-- Generated by scripts/generate-third-party-notices.js. Do not edit manually. -->',
    '',
    'يحتفظ هذا الملف بنصوص الإشعارات القانونية المنشورة مع كل حزمة إنتاج، بما في ذلك ملفات NOTICE. الحزم التي لم تنشر ملفًا قانونيًا مستقلًا موثقة باستثناء دقيق مرتبط بالاسم والإصدار وسلامة ملف npm.',
    '',
    'This file retains the legal documents published with every production package, including NOTICE files. An exact name/version/integrity-bound review record is used only when an npm package publishes no standalone legal file.',
    '',
    `- Unique packages: ${inventory.packages.length}`,
    `- Resolved production package paths: ${inventory.packagePathCount}`,
    `- Exact package-root legal documents: ${
      inventory.packages.length - fallbackCount
    }`,
    `- Reviewed legal-file absence records: ${fallbackCount}`,
    '',
    '## Explicit license choices',
    '',
    '- `base-64@0.1.0`: MIT, based on its legacy manifest and `LICENSE-MIT.txt`.',
    '- `combine-errors@3.0.3`: MIT, based on the License section of its published README (no manifest license field or legal file).',
    '- `node-forge@1.4.4`: BSD-3-Clause is selected from its BSD-3-Clause/GPL-2.0 choice; the original package legal file is retained unmodified below.',
    '- Packages offering MIT or another listed license are used under MIT.',
    '',
    '## License summary',
    '',
    '| Selected license | Packages |',
    '| --- | ---: |',
    ...[...counts.entries()]
      .sort(([left], [right]) => compareText(left, right))
      .map(([license, count]) => `| ${escapeMarkdown(license)} | ${count} |`),
    '',
    '## Bluesky Social App — notification rows and permission prompts',
    '',
    'Adapted for Rokn from https://github.com/bluesky-social/social-app.',
    '',
    fs.readFileSync(path.join(ROOT, 'scripts/licenses/bluesky-LICENSE'), 'utf8').trim(),
    '',
    '## Mozilla PDF.js — Content-Disposition filename parsing',
    '',
    'Copyright 2017 Mozilla Foundation. The quoted parameter reader in attachmentMetadata.ts adapts the PDF.js parser for UTF-8 mobile downloads.',
    'Source: https://github.com/mozilla/pdf.js/blob/cd8c463ed968de8fe10e138fa73e982e11645acd/src/display/content_disposition.js',
    '',
    fs.readFileSync(path.join(ROOT, 'scripts/licenses/pdfjs-LICENSE'), 'utf8').trim(),
    '',
    '## Package notices',
    '',
  ];

  for (const entry of snapshot.packages) {
    lines.push(
      `### ${entry.coordinate}`,
      '',
      `- Selected license: \`${entry.selectedLicense}\``,
      `- Declared license: \`${
        entry.declaredLicense || 'legacy manifest field'
      }\``,
      `- Legal source: \`${entry.legalSource}\``,
      `- Exact source: [npm](${npmPackageUrl(entry)})`,
      `- Integrity: \`${entry.integrity}\``,
    );
    if (entry.apacheNotice) {
      lines.push(`- Apache NOTICE: \`${entry.apacheNotice}\``);
    }
    lines.push('');
    for (const file of entry.files) {
      lines.push(
        `#### ${file.path}`,
        '',
        `SHA-256: \`${file.sha256}\``,
        '',
        '```text',
        escapeCodeFence(file.text),
        '```',
        '',
      );
    }
  }
  return `${lines.join('\n').trimEnd()}\n`;
};

const renderAppData = (inventory, snapshot) => {
  const snapshotByCoordinate = new Map(
    snapshot.packages.map(entry => [entry.coordinate, entry]),
  );
  const packages = inventory.packages.map(item => {
    const legal = snapshotByCoordinate.get(item.coordinate);
    return {
      name: item.name,
      version: item.version,
      license: item.license,
      declaredLicense: item.declaredLicense,
      sourceUrl: item.sourceUrl,
      legalSource: legal.legalSource,
      legalFileCount: legal.files.length,
      apacheNotice: legal.apacheNotice,
    };
  });
  const header = {
    schemaVersion: 2,
    generatedFrom: 'package-lock.json production dependency closure',
    packageCount: packages.length,
    packagePathCount: inventory.packagePathCount,
    inventoryHash: sha256(JSON.stringify(packages)),
  };
  const entries = packages.map(item => JSON.stringify(item)).join(',\n');
  return JSON.stringify(header).slice(0, -1) + ',"packages":[\n' + entries + '\n]}\n';
};

const buildArtifacts = async (directory = ROOT, suppliedSnapshot = null) => {
  const inventory = await buildInventory(directory);
  const snapshot =
    suppliedSnapshot || JSON.parse(fs.readFileSync(SNAPSHOT_PATH, 'utf8'));
  validateSnapshot(inventory, snapshot);
  return {
    inventory,
    snapshot,
    markdown: renderMarkdown(inventory, snapshot),
    appData: renderAppData(inventory, snapshot),
  };
};

const writeOrCheck = (filePath, expected, check) => {
  if (check) {
    const actual = fs.existsSync(filePath)
      ? normalizeText(fs.readFileSync(filePath, 'utf8'))
      : null;
    if (actual !== normalizeText(expected)) {
      throw new Error(
        `${path.relative(
          ROOT,
          filePath,
        )} is stale. Run npm run notices:generate.`,
      );
    }
    return;
  }
  fs.mkdirSync(path.dirname(filePath), {recursive: true});
  fs.writeFileSync(filePath, expected, 'utf8');
};

const main = async () => {
  const check = process.argv.includes('--check');
  const inventory = await buildInventory();
  const snapshot = check
    ? JSON.parse(fs.readFileSync(SNAPSHOT_PATH, 'utf8'))
    : await refreshSnapshot(inventory);
  validateSnapshot(inventory, snapshot);
  const snapshotText = `${JSON.stringify(snapshot, null, 2)}\n`;
  const markdown = renderMarkdown(inventory, snapshot);
  const appData = renderAppData(inventory, snapshot);
  writeOrCheck(SNAPSHOT_PATH, snapshotText, check);
  writeOrCheck(MARKDOWN_PATH, markdown, check);
  writeOrCheck(APP_DATA_PATH, appData, check);
  writeOrCheck(ANDROID_NOTICE_PATH, markdown, check);
  writeOrCheck(IOS_NOTICE_PATH, markdown, check);
  const fallbackCount = snapshot.packages.filter(
    item => item.legalSource === 'reviewed-metadata-fallback',
  ).length;
  console.log(
    `Third-party legal gate passed for ${inventory.packages.length} packages: ${
      inventory.packages.length - fallbackCount
    } package-root notices and ${fallbackCount} reviewed absence records.`,
  );
};

if (require.main === module) {
  main().catch(error => {
    console.error(error instanceof Error ? error.message : String(error));
    process.exit(1);
  });
}

module.exports = {
  sliderLicense,
  ALLOWED_LICENSES,
  LEGAL_FILE_ABSENCE_ALLOWLIST,
  buildArtifacts,
  buildInventory,
  canonicalRegistryTarballUrl,
  collectLegalFilesFromDirectory,
  collectProductionPackagePaths,
  packageNameFromLockPath,
  refreshSnapshot,
  selectLicense,
  validateLockResolvedTarballs,
  validateSnapshot,
};
