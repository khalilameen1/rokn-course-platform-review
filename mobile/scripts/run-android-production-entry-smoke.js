'use strict';

/*
 * Exercises the public production entry journeys from the installed release
 * artifact. It intentionally needs no learner credentials: cold start, guest
 * catalogue, course details and the configured Google/TikTok browser hand-off
 * must work before a build is allowed to reach manual acceptance. App data is
 * cleared only when ROKN_SMOKE_DISPOSABLE_EMULATOR=1 and Android confirms QEMU.
 */
const {existsSync} = require('fs');
const {execFileSync, spawnSync} = require('child_process');
const path = require('node:path');

const appId = process.env.ROKN_SMOKE_APP_ID || 'com.rokn';
const serial = process.env.ANDROID_SERIAL || 'emulator-5554';
const timeoutMs = Number(process.env.ROKN_SMOKE_TIMEOUT_MS || 25_000);
const apk = process.env.ROKN_SMOKE_APK;
const maestro = process.env.ROKN_MAESTRO || 'maestro';

const fail = message => {
  const error = new Error(message);
  error.code = 1;
  throw error;
};

const findAdb = () => {
  const configured = String(process.env.ROKN_ADB || '').trim();
  if (configured) {
    if (!existsSync(configured)) fail(`ROKN_ADB does not exist: ${configured}`);
    return configured;
  }
  const resolver = process.platform === 'win32' ? 'where' : 'which';
  const result = spawnSync(resolver, ['adb'], {encoding: 'utf8'});
  const candidate = String(result.stdout || '').split(/\r?\n/).find(Boolean);
  if (!candidate) fail('adb was not found. Set ROKN_ADB to platform-tools/adb.');
  return candidate.trim();
};

let adbBinary;
const adb = (args, options = {}) =>
  execFileSync((adbBinary ??= findAdb()), ['-s', serial, ...args], {
    encoding: 'utf8',
    stdio: options.silent ? ['ignore', 'pipe', 'pipe'] : ['ignore', 'pipe', 'pipe'],
    timeout: options.timeout || 30_000,
  });

const shouldResetAppData = environment =>
  environment.ROKN_SMOKE_DISPOSABLE_EMULATOR === '1';

const isAndroidEmulator = qemuProperty =>
  String(qemuProperty || '').trim() === '1';

const resetDisposableEmulator = () => {
  if (!shouldResetAppData(process.env)) return;
  const qemuProperty = adb(['shell', 'getprop', 'ro.kernel.qemu'], {
    silent: true,
  });
  if (!isAndroidEmulator(qemuProperty)) {
    fail(
      'ROKN_SMOKE_DISPOSABLE_EMULATOR=1 may only clear an Android emulator.',
    );
  }
  const result = adb(['shell', 'pm', 'clear', appId], {silent: true}).trim();
  if (result !== 'Success') fail(`Could not clear ${appId} on the disposable emulator.`);
};

const main = async () => {
  adb(['get-state']);
  if (apk) {
    if (!existsSync(apk)) fail(`ROKN_SMOKE_APK does not exist: ${apk}`);
    adb(['install', '-r', apk], {timeout: 120_000});
  }
  if (!adb(['shell', 'pm', 'path', appId]).includes('package:')) {
    fail(`${appId} is not installed. Set ROKN_SMOKE_APK or install it first.`);
  }
  resetDisposableEmulator();
  const flowArguments = [
    '--device', serial, 'test',
    '-e', 'APP_ID=' + appId,
    '-e', 'ENTRY_TIMEOUT=' + timeoutMs,
    path.join(__dirname, '../e2e/production/entry.yaml'),
  ];
  if (process.platform === 'win32' && process.env.MAESTRO_HOME && !process.env.ROKN_MAESTRO) {
    // The Windows launcher expands every JAR path and can exceed cmd.exe's command limit.
    const java = process.env.JAVA_HOME ? path.join(process.env.JAVA_HOME, 'bin/java.exe') : 'java';
    execFileSync(java, ['-Dfile.encoding=UTF-8', '-cp', path.join(process.env.MAESTRO_HOME, 'lib/*'), 'maestro.cli.AppKt', ...flowArguments], {stdio: 'inherit'});
  } else {
    execFileSync(maestro, flowArguments, {stdio: 'inherit'});
  }
  process.stdout.write('Production Android entry smoke passed.\n');
};

if (require.main === module) {
  main().catch(error => {
    console.error(error.message);
    console.error('Do not hand off this APK as production-entry tested.');
    process.exitCode = Number.isInteger(error.code) ? error.code : 1;
  });
}

module.exports = {isAndroidEmulator, shouldResetAppData};
