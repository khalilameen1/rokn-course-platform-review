'use strict';

const fs = require('node:fs');
const path = require('node:path');

const androidBuildTool = (name, sdk = process.env.ANDROID_HOME || process.env.ANDROID_SDK_ROOT) => {
  const override = {apksigner: process.env.ROKN_APKSIGNER, aapt: process.env.ROKN_AAPT}[name];
  if (override) return override;
  if (!sdk) return name;

  const gradle = fs.readFileSync(path.join(__dirname, '../android/build.gradle'), 'utf8');
  const version = gradle.match(/^\s*buildToolsVersion\s*=\s*"([^"]+)"/m)?.[1];
  if (!version) throw new Error('Android Build Tools version is missing from android/build.gradle.');
  const extension = process.platform !== 'win32' ? '' : name === 'apksigner' ? '.bat' : '.exe';
  const tool = path.join(sdk, 'build-tools', version, name + extension);
  if (!fs.existsSync(tool)) {
    throw new Error(`Install Android SDK Build Tools ${version} to use ${name}.`);
  }
  return tool;
};

if (require.main === module) {
  const [name, sdk] = process.argv.slice(2);
  process.stdout.write(androidBuildTool(name, sdk));
}

module.exports = {androidBuildTool};
