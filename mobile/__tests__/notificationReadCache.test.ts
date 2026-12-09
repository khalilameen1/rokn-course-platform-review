import type {Notification} from '../src/services/notificationContract';

const mockPost = jest.fn();
const mockRead = jest.fn();
const mockSave = jest.fn();
let mockBoundary = {scope: 'account-a', epoch: 1};

jest.mock('../src/constants/api', () => ({
  publicRequest: {post: (...args: unknown[]) => mockPost(...args)},
}));
jest.mock('../src/services/accountStorage', () => ({
  captureAccountSessionBoundary: async () => ({...mockBoundary}),
  accountScopedStorageKey: async (key: string, boundary: typeof mockBoundary) =>
    `${key}:${boundary.scope}`,
  assertAccountSessionBoundary: (boundary: typeof mockBoundary) => {
    if (
      boundary.scope !== mockBoundary.scope ||
      boundary.epoch !== mockBoundary.epoch
    ) {
      throw new Error('ACCOUNT_CHANGED_DURING_REQUEST');
    }
  },
  getItem: (...args: unknown[]) => mockRead(...args),
  saveItem: (...args: unknown[]) => mockSave(...args),
}));

import {markNotificationRead} from '../src/services/api/notifications';
import {
  notificationCacheKey,
  readCachedNotifications,
  saveCachedNotifications,
} from '../src/services/notificationCache';

const disk = new Map<string, unknown>();
const flush = () => new Promise<void>(done => setImmediate(done));
const deferred = <T>() => {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>(done => {
    resolve = done;
  });
  return {promise, resolve};
};
const notification = (id: string): Notification => ({
  id,
  type: 'admin_message',
  kind: 'account_update',
  title: 'رسالة من ركن',
  description: 'تفاصيل الرسالة',
  actionLabel: '',
  createdAt: '2026-12-10T08:00:00.000Z',
  tone: 'learning',
  read: false,
});
const cache = async () =>
  readCachedNotifications(
    await notificationCacheKey(mockBoundary),
    mockBoundary,
  );

beforeEach(async () => {
  jest.clearAllMocks();
  mockBoundary = {scope: 'account-a', epoch: mockBoundary.epoch + 1};
  disk.clear();
  mockPost.mockResolvedValue({data: {success: true}});
  mockRead.mockImplementation(async (key: string) => disk.get(key) ?? null);
  mockSave.mockImplementation(async (key: string, value: unknown) => {
    disk.set(key, value);
    return true;
  });
  await saveCachedNotifications(
    await notificationCacheKey(mockBoundary),
    [notification('1'), notification('2')],
    mockBoundary,
  );
});

it('persists a server-confirmed read without an inbox screen callback', async () => {
  await markNotificationRead('1');
  await flush();
  expect(mockPost).toHaveBeenCalledWith('notifications/1/mark-read');
  expect(await cache()).toEqual([
    {...notification('1'), read: true},
    notification('2'),
  ]);
});

it('does not mark a notification read while the server is pending or rejects it', async () => {
  const response = deferred<unknown>();
  mockPost.mockReturnValueOnce(response.promise);
  const pending = markNotificationRead('1');
  await flush();
  expect((await cache())[0].read).toBe(false);
  response.resolve({data: {success: true}});
  await pending;
  await flush();
  mockPost.mockRejectedValueOnce(new Error('offline'));
  await expect(markNotificationRead('2')).rejects.toThrow('offline');
  expect((await cache()).map(item => item.read)).toEqual([true, false]);
});

it('rejects an old account receipt without writing to either account', async () => {
  const response = deferred<unknown>();
  mockPost.mockReturnValueOnce(response.promise);
  const pending = markNotificationRead('1').catch(error => error);
  await flush();
  const savedBefore = new Map(disk);
  const writesBefore = mockSave.mock.calls.length;
  mockBoundary = {scope: 'account-b', epoch: mockBoundary.epoch + 1};
  response.resolve({data: {success: true}});
  await expect(pending).resolves.toMatchObject({
    message: 'ACCOUNT_CHANGED_DURING_REQUEST',
  });
  await flush();
  expect(mockSave).toHaveBeenCalledTimes(writesBefore);
  expect(disk).toEqual(savedBefore);
  expect(await cache()).toEqual([]);
});

it('returns the server receipt while optional disk storage is suspended', async () => {
  const storage = deferred<unknown>();
  mockRead.mockReturnValueOnce(storage.promise);
  const receipt = {data: {success: true}};
  mockPost.mockResolvedValueOnce(receipt);
  let result: unknown;
  const pending = markNotificationRead('1').then(value => {
    result = value;
  });
  try {
    await flush();
    expect(result).toBe(receipt);
  } finally {
    storage.resolve(null);
    await pending;
    await flush();
  }
});

it('does not turn a confirmed read into a failed request when the disk fails', async () => {
  mockSave.mockRejectedValueOnce(new Error('disk unavailable'));
  await expect(markNotificationRead('1')).resolves.toEqual({
    data: {success: true},
  });
  await flush();
  expect((await cache())[0].read).toBe(false);
});

it('preserves confirmed reads when saving an older response without reading new arrivals', async () => {
  const stalePage = await cache();
  await markNotificationRead('1');
  await flush();
  await saveCachedNotifications(
    await notificationCacheKey(mockBoundary),
    [...stalePage, notification('3')],
    mockBoundary,
  );
  expect((await cache()).map(item => [item.id, item.read])).toEqual([
    ['1', true],
    ['2', false],
    ['3', false],
  ]);
  await saveCachedNotifications(
    await notificationCacheKey(mockBoundary),
    [],
    mockBoundary,
  );
  expect(await cache()).toEqual([]);
});

it('abandons a receipt if the account changes while reading its cached page', async () => {
  const storage = deferred<unknown>();
  const key = await notificationCacheKey(mockBoundary);
  const cachedPage = disk.get(key);
  const writesBefore = mockSave.mock.calls.length;
  mockRead.mockReturnValueOnce(storage.promise);
  await markNotificationRead('1');
  await flush();
  mockBoundary = {...mockBoundary, epoch: mockBoundary.epoch + 1};
  storage.resolve(cachedPage);
  await flush();
  expect(mockSave).toHaveBeenCalledTimes(writesBefore);
  expect(disk.get(key)).toEqual(cachedPage);
});
