jest.mock('react-native-fs', () => ({}));

import {
  PROJECT_SUBMISSION_MAX_BYTES,
  validatedProjectFileSize,
} from '../src/config/projects';

describe('project attachment size', () => {

  it('accepts the same 25 MiB per-file ceiling as the server', async () => {
    await expect(
      validatedProjectFileSize({
        uri: 'file:///project.pdf',
        size: PROJECT_SUBMISSION_MAX_BYTES,
      }),
    ).resolves.toBe(PROJECT_SUBMISSION_MAX_BYTES);
    await expect(
      validatedProjectFileSize({
        uri: 'file:///too-large.pdf',
        size: PROJECT_SUBMISSION_MAX_BYTES + 1,
      }),
    ).rejects.toThrow('PROJECT_FILE_TOO_LARGE');
  });
});
