import {notificationContract} from './notificationContract';
import type {Notification as NotificationDto} from './notificationContract';
import {
  accountScopedStorageKey,
  assertAccountSessionBoundary,
  getItem,
  saveItem,
  type AccountSessionBoundary,
} from './accountStorage';
import {serverNowMs} from '../utils/serverClock';
import {createKeyedAsyncQueue} from '../utils/keyedAsyncQueue';

const NOTIFICATIONS_CACHE_KEY = '@rokn/notifications-cache/v2';
const withNotificationsCacheWrite = createKeyedAsyncQueue();

type NotificationsCache = {
  version: 2;
  savedAt: number;
  items: NotificationDto[];
};

export const notificationCacheKey = (boundary: AccountSessionBoundary) =>
  accountScopedStorageKey(NOTIFICATIONS_CACHE_KEY, boundary);

export const readCachedNotifications = async (
  key: string,
  boundary: AccountSessionBoundary,
) => {
  const cached = await getItem<Partial<NotificationsCache>>(key);
  assertAccountSessionBoundary(boundary);
  if (cached?.version !== 2 || !Array.isArray(cached.items)) {
    return [];
  }
  return cached.items.filter(
    (item): item is NotificationDto =>
      notificationContract.safeParse(item).success,
  );
};

export const saveCachedNotifications = async (
  key: string | null,
  items: NotificationDto[],
  boundary: AccountSessionBoundary | null,
) => {
  if (!key || !boundary) return false;
  return withNotificationsCacheWrite(key, async () => {
    assertAccountSessionBoundary(boundary);
    const cached = await readCachedNotifications(key, boundary);
    const readIds = new Set(
      cached.filter(item => item.read).map(item => item.id),
    );
    // A response fetched before a read receipt must not make it unread again.
    const saved = await saveItem(key, {
      version: 2,
      savedAt: serverNowMs(),
      items: items
        .slice(0, 120)
        .map(item =>
          readIds.has(item.id) && !item.read ? {...item, read: true} : item,
        ),
    } satisfies NotificationsCache);
    assertAccountSessionBoundary(boundary);
    return saved;
  });
};

export const acknowledgeCachedNotification = async (
  id: string,
  boundary: AccountSessionBoundary,
) => {
  const key = await notificationCacheKey(boundary);
  await withNotificationsCacheWrite(key, async () => {
    assertAccountSessionBoundary(boundary);
    const cached = await getItem<NotificationsCache>(key);
    assertAccountSessionBoundary(boundary);
    if (cached?.version !== 2 || !Array.isArray(cached.items)) return;
    if (!cached.items.some(item => item?.id === id && !item.read)) return;
    await saveItem(key, {
      ...cached,
      items: cached.items.map(item =>
        item?.id === id ? {...item, read: true} : item,
      ),
    });
  });
};
