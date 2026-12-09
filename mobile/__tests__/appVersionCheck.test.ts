import {Platform} from 'react-native';
import {checkAppUpdatePolicy} from '../src/services/appVersionCheck';
import {publicRequest} from '../src/constants/api';

jest.mock('../src/constants/api', () => ({
  publicRequest: {post: jest.fn()},
}));
jest.mock('../src/constants/distribution', () => ({
  DISTRIBUTION_CHANNEL: 'direct',
}));
jest.mock('../src/services/accountStorage', () => ({
  getItem: jest.fn(),
  saveItem: jest.fn(),
}));
jest.mock('../src/utils/serverClock', () => ({serverNowMs: Date.now}));

const originalPlatform = Platform.OS;
beforeAll(() => Object.defineProperty(Platform, 'OS', {value: 'android'}));
afterAll(() => Object.defineProperty(Platform, 'OS', {value: originalPlatform}));
afterEach(() => {
  expect(publicRequest.post).toHaveBeenCalledTimes(1);
  jest.resetAllMocks();
});

it('keeps a required update and its authoritative status together through the API envelope', async () => {
  jest.mocked(publicRequest.post).mockResolvedValue({
    data: {
      data: {
        update_required: true,
        is_force_update: true,
        download_url: 'https://rokn.app/releases/rokn.apk',
        latest_version_code: 999,
      },
    },
  });

  await expect(checkAppUpdatePolicy()).resolves.toMatchObject({
    authoritative: true,
    notice: {isBlocking: true, latestVersionCode: 999},
  });
});

it.each([
  [{data: {update_required: false}}, true],
  [{data: {update_required: 'false'}}, false],
  [{data: null}, false],
])(
  'distinguishes an explicit no-update response from an unusable response',
  async (data, authoritative) => {
    jest.mocked(publicRequest.post).mockResolvedValue({data});
    await expect(checkAppUpdatePolicy()).resolves.toEqual({
      authoritative,
      notice: null,
    });
  },
);

it('leaves an interrupted check retryable', async () => {
  jest.mocked(publicRequest.post).mockRejectedValue(new Error('offline'));
  await expect(checkAppUpdatePolicy()).resolves.toEqual({
    authoritative: false,
    notice: null,
  });
});
