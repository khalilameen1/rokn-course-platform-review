import {notificationContract} from '../../services/notificationContract';
import type {Notification as NotificationDto} from '../../services/roknApi';
import {
  accountScopedStorageKey,
  assertAccountSessionBoundary,
  getItem,
  saveItem,
  type AccountSessionBoundary,
} from '../../services/accountStorage';
import {serverNowMs} from '../../utils/serverClock';
import {createKeyedAsyncQueue} from '../../utils/keyedAsyncQueue';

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
    const saved = await saveItem(key, {
      version: 2,
      savedAt: serverNowMs(),
      items: items.slice(0, 120),
    } satisfies NotificationsCache);
    assertAccountSessionBoundary(boundary);
    return saved;
  });
};

export const acknowledgeCachedNotification = async (
  key: string | null,
  id: string,
  boundary: AccountSessionBoundary,
) => {
  if (!key) return;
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
