import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtemp, readFile, rm, rmdir, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const checker = fileURLToPath(new URL('../check-application-map.php', import.meta.url));
const source = new URL('../../../docs/APPLICATION-MAP.md', import.meta.url);

test('rejects a grant service in the chat journey even though its file exists', async () => {
  const folder = await mkdtemp(join(tmpdir(), 'rokn-map-test-'));
  const fixture = join(folder, 'map.md');
  try {
    const original = await readFile(source, 'utf8');
    const altered = original.replaceAll('CourseChatTurnService', 'CourseCodeEligibilityService');
    assert.notEqual(altered, original);
    await writeFile(fixture, altered);
    const result = spawnSync('php', [checker, fixture], {
      encoding: 'utf8',
      env: { ...process.env, APP_ENV: 'testing', DB_CONNECTION: 'sqlite', DB_DATABASE: ':memory:' },
    });
    if (result.error) throw result.error;
    assert.equal(result.status, 1, result.stderr);
    assert.match(result.stderr, /Unverified direct call: .*course-chat.*CourseCodeEligibilityService/);
  } finally {
    await rm(fixture, { force: true });
    await rmdir(folder);
  }
});
