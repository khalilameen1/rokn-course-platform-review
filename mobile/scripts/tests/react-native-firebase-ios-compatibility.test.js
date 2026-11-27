'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

// Backport https://github.com/invertase/react-native-firebase/pull/9225.
test('Firebase Objective-C++ modules use the SDK-qualified constants type', () => {
  for (const [file, symbol] of [
    ['app/ios/RNFBApp/RNFBAppModule.mm', 'NativeRNFBTurboApp'],
    ['app/ios/RNFBApp/RNFBUtilsModule.mm', 'NativeRNFBTurboUtils'],
    [
      'messaging/ios/RNFBMessaging/RNFBMessagingModule.mm',
      'NativeRNFBTurboMessaging',
    ],
  ]) {
    const source = fs.readFileSync(
      path.resolve(
        __dirname,
        '../../node_modules/@react-native-firebase',
        file,
      ),
      'utf8',
    );
    assert.equal(
      source.split('ModuleConstants<JS::' + symbol + '::Constants>').length - 1,
      2,
    );
  }
});
