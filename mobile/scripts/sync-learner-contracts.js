const {readFileSync, readdirSync, mkdirSync, writeFileSync} = require('node:fs');
const path = require('node:path');
const {isDeepStrictEqual} = require('node:util');

const source = path.resolve(__dirname, '../../backend/resources/learner-contracts');
const target = path.resolve(__dirname, '../src/config/contracts');
const checking = process.argv.includes('--check');

if (!checking) mkdirSync(target, {recursive: true});
for (const name of readdirSync(source).filter(name => name.endsWith('.json'))) {
  const content = readFileSync(path.join(source, name), 'utf8');
  const destination = path.join(target, name);
  if (checking) {
    if (!isDeepStrictEqual(JSON.parse(readFileSync(destination, 'utf8')), JSON.parse(content))) {
      throw new Error('Refresh mobile contracts with node scripts/sync-learner-contracts.js');
    }
  } else {
    writeFileSync(destination, content);
  }
}
