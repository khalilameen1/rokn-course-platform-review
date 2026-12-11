import axios, {AxiosError} from 'axios';
import {probeVideoSource} from '../src/services/videoSourcePolicy';

const url = 'https://cdn.example.test/reel.mp4';

afterEach(() => jest.restoreAllMocks());

it.each([
  [200, 'video/mp4', 'reachable'],
  [200, 'text/html', 'server'],
  [403, '', 'expired'],
  [410, '', 'missing'],
  [503, '', 'server'],
] as const)('classifies a HEAD response with status %i and type %s', async (status, type, result) => {
  const head = jest.spyOn(axios, 'head').mockResolvedValue({status, headers: {'content-type': type}});
  await expect(probeVideoSource(url, 350)).resolves.toBe(result);
  expect(head).toHaveBeenCalledWith(url, expect.objectContaining({headers: {Range: 'bytes=0-1'}, timeout: 350}));
  expect(head.mock.calls[0][1]?.validateStatus?.(status)).toBe(true);
});

it('distinguishes expiry of the request deadline from loss of connectivity', async () => {
  jest.spyOn(axios, 'head')
    .mockRejectedValueOnce(new AxiosError('deadline exceeded', 'ETIMEDOUT'))
    .mockRejectedValueOnce(new AxiosError('Network Error', 'ERR_NETWORK'));
  await expect(probeVideoSource(url)).resolves.toBe('timeout');
  await expect(probeVideoSource(url)).resolves.toBe('offline');
});
