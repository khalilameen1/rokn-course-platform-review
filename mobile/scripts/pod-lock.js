'use strict';

const {execFileSync} = require('node:child_process');
const {createHash} = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const YAML = require('yaml');

const lockPath = path.resolve(__dirname, '../ios/Podfile.lock');
const coordinates = path.join(__dirname, 'licenses/ios-pod-coordinates.json');
const digest = text => createHash('sha256').update(text.replace(/\r\n?/g, '\n')).digest('hex');

function readPodVersions(text) {
  const snapshot = JSON.parse(fs.readFileSync(coordinates, 'utf8'));
  if (snapshot.lockSha256 !== digest(text)) {
    throw new Error('Podfile.lock changed. Regenerate the pod inventory with npm run notices:pods:resolve.');
  }
  return {lock: YAML.parse(text, {schema: 'failsafe'}), pods: new Map(Object.entries(snapshot.pods))};
}

if (require.main === module) {
  const lib = path.join(process.env.ORT_HOME || '', 'lib');
  const parser = path.join(lib, 'cocoapods-package-manager-100.0.0.jar');
  if (!fs.existsSync(parser) || createHash('sha256').update(fs.readFileSync(parser)).digest('hex') !==
    '04319178f438f72cd8632669402b1d1a6d37ed3d77b9984d074509ffb3c37130') {
    throw new Error('Set ORT_HOME to the extracted ORT 100.0.0 distribution');
  }
  const javaHome = process.env.ORT_JAVA_HOME || process.env.JAVA_HOME;
  const java = javaHome ? path.join(javaHome, 'bin', 'java') : 'java';
  const output = execFileSync(java, ['-Dfile.encoding=UTF-8', '-cp', path.join(lib, '*'),
    path.join(__dirname, 'licenses/PodCoordinates.java'), lockPath], {encoding: 'utf8'});
  const pods = Object.fromEntries(output.trim().split(/\r?\n/).map(line => {
    const fields = line.split('\t');
    if (fields.length !== 2 || !fields.every(Boolean)) throw new Error('Invalid ORT pod coordinate');
    return fields;
  }));
  const snapshot = {lockSha256: digest(fs.readFileSync(lockPath, 'utf8')), pods};
  const json = JSON.stringify(snapshot, null, 2) + '\n';
  if (process.argv.includes('--check')) {
    if (json !== fs.readFileSync(coordinates, 'utf8').replace(/\r\n/g, '\n')) {
      throw new Error('Committed pod coordinates differ from the ORT analysis of Podfile.lock');
    }
  } else {
    fs.writeFileSync(coordinates, json);
  }
}

module.exports = {readPodVersions};
