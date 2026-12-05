import {Linking} from 'react-native';
import {openExternalUrlOnce} from '../src/services/systemActions';

beforeEach(() => {
  jest.clearAllMocks();
});

afterEach(() => {
  jest.restoreAllMocks();
});

it('allows reopening exactly 1500 ms after handoff even if the learner tapped again', async () => {
  const url = 'https://example.com/lesson';
  const clock = jest.spyOn(Date, 'now').mockReturnValue(10_000);
  const open = jest.spyOn(Linking, 'openURL').mockResolvedValue(undefined);
  await openExternalUrlOnce(url);
  clock.mockReturnValue(11_499);
  await openExternalUrlOnce(url);
  expect(open).toHaveBeenCalledTimes(1);
  clock.mockReturnValue(11_500);
  await openExternalUrlOnce(url);
  expect(open).toHaveBeenCalledTimes(2);
});

it('remembers a successful fallback under the same key and permits retry after failure', async () => {
  const url = 'https://example.com/download';
  const fallback = 'https://example.com/mirror';
  const open = jest
    .spyOn(Linking, 'openURL')
    .mockRejectedValueOnce(Error('offline'));
  await expect(openExternalUrlOnce(url)).rejects.toThrow('offline');
  open.mockRejectedValueOnce(Error('unavailable')).mockResolvedValue(undefined);
  await openExternalUrlOnce(url, fallback);
  await openExternalUrlOnce(url, fallback);
  expect(open.mock.calls).toEqual([[url], [url], [fallback]]);
});

it('keeps only the last 24 successful links', async () => {
  jest.spyOn(Date, 'now').mockReturnValue(30_000);
  const open = jest.spyOn(Linking, 'openURL').mockResolvedValue(undefined);
  const urls = Array.from(
    {length: 25},
    (_, i) => `https://example.com/file/${i}`,
  );
  for (const url of urls) await openExternalUrlOnce(url);
  await openExternalUrlOnce(urls[1]);
  await openExternalUrlOnce(urls[0]);
  expect(open).toHaveBeenCalledTimes(26);
  expect(open).toHaveBeenLastCalledWith(urls[0]);
});
