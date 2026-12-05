'use strict';

const YAML = require('yaml');

const readPodVersions = text => {
  const lock = YAML.parse(text, {schema: 'failsafe'});
  const pods = new Map();
  for (const entry of lock.PODS) {
    const spec = typeof entry === 'string' ? entry : Object.keys(entry)[0];
    const match = /^([^\s/]+)(?:\/[^\s]+)? \(([^ )]+)(?: [^)]*)?\)$/.exec(spec);
    if (!match) throw new Error('Invalid locked pod: ' + spec);
    const [, name, version] = match;
    if (pods.has(name) && pods.get(name) !== version)
      throw new Error('Conflicting Pod versions for ' + name);
    pods.set(name, version);
  }
  return {lock, pods};
};

module.exports = {readPodVersions};
