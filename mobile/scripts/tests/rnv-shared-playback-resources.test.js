'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

test('shares allocator, concrete RNV bandwidth meter and playback looper without replacing RNV load control', () => {
  const base = path.dirname(require.resolve('react-native-video/package.json'));
  const source = file =>
    fs.readFileSync(
      path.join(base, 'android/src/main/java/com/brentvatne', file),
      'utf8',
    );
  const plugin = source('exoplayer/RNVExoplayerPlugin.kt');
  const manager = source('react/ReactNativeVideoManager.kt');
  const view = source('exoplayer/ReactExoplayerView.java');
  assert.match(plugin, /val bandwidthMeter: DefaultBandwidthMeter/);
  assert.match(manager, /if \(resources != null\) return resources/);
  assert.match(view, /allocator = sharedResources\.getAllocator\(\)/);
  assert.match(
    view,
    /this\.bandwidthMeter = sharedResources\.getBandwidthMeter\(\)/,
  );
  assert.match(
    view,
    /RNVLoadControl loadControl = new RNVLoadControl\(allocator, source\.getBufferConfig\(\)\)/,
  );
  assert.match(
    view,
    /playerBuilder\.setPlaybackLooper\(sharedResources\.getPlaybackLooper\(\)\)/,
  );
  assert.ok(
    view.indexOf('this.bandwidthMeter = config.getBandwidthMeter();') <
      view.indexOf('overridePlaybackResources'),
  );
  assert.equal(view.match(/DefaultAllocator allocator =/g).length, 1);
});
