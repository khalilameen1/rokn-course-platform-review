const {
  readFileSync,
  readdirSync,
  mkdirSync,
  writeFileSync,
} = require('node:fs');
const path = require('node:path');
const {isDeepStrictEqual} = require('node:util');

const source = path.resolve(
  __dirname,
  '../../backend/resources/learner-contracts',
);
const target = path.resolve(__dirname, '../src/config/contracts');
const checking = process.argv.includes('--check');

if (!checking) mkdirSync(target, {recursive: true});
for (const name of readdirSync(source).filter(entry => entry.endsWith('.json'))) {
  const content = readFileSync(path.join(source, name), 'utf8');
  const destination = path.join(target, name);
  if (checking) {
    if (
      !isDeepStrictEqual(
        JSON.parse(readFileSync(destination, 'utf8')),
        JSON.parse(content),
      )
    ) {
      throw new Error(
        'Refresh mobile contracts with node scripts/sync-learner-contracts.js',
      );
    }
  } else {
    writeFileSync(destination, content);
  }
}

// Native metadata and Expo prebuild must name a channel created by the runtime.
const channels = JSON.parse(
  readFileSync(path.join(source, 'notification_channels.json'), 'utf8'),
);
const appPath = path.resolve(__dirname, '../app.json');
const app = JSON.parse(readFileSync(appPath, 'utf8'));
const notificationPlugin = app.expo.plugins.find(
  plugin => Array.isArray(plugin) && plugin[0] === 'expo-notifications',
);
if (!notificationPlugin?.[1])
  throw new Error('Expo notification configuration is missing');
const manifestPath = path.resolve(
  __dirname,
  '../android/app/src/main/AndroidManifest.xml',
);
const manifest = readFileSync(manifestPath, 'utf8');
const channelMetadata =
  /(android:name="com\.google\.firebase\.messaging\.default_notification_channel_id"\s+android:value=")[^"]*(")/;
if (!channelMetadata.test(manifest))
  throw new Error('Android default notification channel is missing');
const nextManifest = manifest.replace(
  channelMetadata,
  `$1${channels.updates}$2`,
);
if (checking) {
  if (
    notificationPlugin[1].defaultChannel !== channels.updates ||
    nextManifest !== manifest
  ) {
    throw new Error(
      'Refresh native notification defaults with node scripts/sync-learner-contracts.js',
    );
  }
} else {
  if (notificationPlugin[1].defaultChannel !== channels.updates) {
    notificationPlugin[1].defaultChannel = channels.updates;
    writeFileSync(appPath, JSON.stringify(app, null, 2) + '\n');
  }
  if (nextManifest !== manifest) writeFileSync(manifestPath, nextManifest);
}
