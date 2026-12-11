'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const {parseAllDocuments} = require('yaml');
const {
  isAndroidEmulator,
  shouldResetAppData,
} = require('../run-android-production-entry-smoke');

test('accepts every Arabic course-duration shape rendered by the app', () => {
  const file = join(__dirname, '../../e2e/production/guest-course.yaml');
  const commands = parseAllDocuments(readFileSync(file, 'utf8'))[1].toJS();
  const assertion = commands.find(step => step.assertVisible?.text?.includes('دقيقة'));
  const duration = new RegExp(assertion.assertVisible.text);
  for (const value of ['دقيقة', 'دقيقتان', '٨ دقائق', '٦٢ دقيقة']) {
    assert.equal(duration.test(value), true, value);
  }
  for (const value of ['', 'دقائق', 'لا توجد مدة', '٦٢ طالبًا']) {
    assert.equal(duration.test(value), false, value);
  }
});

test('never authorizes app-data deletion without an explicit disposable emulator', () => {
  assert.equal(shouldResetAppData({}), false);
  assert.equal(
    shouldResetAppData({ROKN_SMOKE_DISPOSABLE_EMULATOR: 'true'}),
    false,
  );
  assert.equal(
    shouldResetAppData({ROKN_SMOKE_DISPOSABLE_EMULATOR: '1'}),
    true,
  );
  assert.equal(isAndroidEmulator('0'), false);
  assert.equal(isAndroidEmulator('1\n'), true);
});
