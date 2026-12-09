import {trackNotificationOpen} from '../../services/notificationOpenAnalytics';
import {filter, interval, take} from 'rxjs';
import {useFocusEffect} from '@react-navigation/native';
import {
  infiniteQueryOptions,
  type InfiniteData,
  useInfiniteQuery,
  useQueryClient,
} from '@tanstack/react-query';
import {useCallback, useEffect, useMemo, useRef, useState} from 'react';
import {
  AccessibilityInfo,
  AppState,
  type ImageSourcePropType,
} from 'react-native';
import {
  getNotificationsPage,
  hasSession,
  markAllNotificationsRead,
  markNotificationRead,
  type Notification as NotificationDto,
} from '../../services/roknApi';
import {parseRoknDestination} from '../../navigation/deepLinks';
import {openRoknDestination} from '../../navigation/rootNavigation';
import {
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
  type AccountSessionBoundary,
} from '../../services/accountStorage';
import {networkFailureKind} from '../../services/networkExperience';
import type {NotificationsPage} from '../../services/api/notifications';
import {accountQueryKeys} from '../../services/query/queryKeys';
import {knownCatalogueCourses} from '../../services/query/catalogueQueries';
import {formatRoknRelativeDate} from '../../utils/dateTime';
import {settleWithin} from '../../utils/settleWithin';
import {
  acknowledgeCachedNotification,
  notificationCacheKey,
  readCachedNotifications,
  saveCachedNotifications,
} from './cache';
import {notificationImageKey, type NotificationItem} from './model';
import {learnerCopy} from '../../constants/learnerCopy';

const inboxPages = (boundary: AccountSessionBoundary | null) =>
  infiniteQueryOptions({
    queryKey: accountQueryKeys(boundary?.scope ?? null).notifications(
      boundary?.epoch,
    ),
    initialPageParam: null as string | null,
    queryFn: ({pageParam, signal}) => {
      if (!boundary) throw new Error('INBOX_OWNER_UNAVAILABLE');
      assertAccountSessionBoundary(boundary);
      return getNotificationsPage({
        cursor: pageParam,
        signal,
        ownerBoundary: boundary,
      });
    },
    getNextPageParam: page =>
      page.hasMore ? page.nextCursor ?? undefined : undefined,
  });

type InboxData = InfiniteData<NotificationsPage, string | null>;

function visibleRows(data?: Pick<InboxData, 'pages'>) {
  const rows = new Map<string, NotificationDto>();
  for (const page of data?.pages ?? []) {
    for (const row of page.notifications) {
      const alreadyRead = rows.get(row.id)?.read;
      rows.set(row.id, alreadyRead && !row.read ? {...row, read: true} : row);
    }
  }
  return Array.from(rows.values());
}

export function useNotificationsInbox() {
  const [serverSession, setServerSession] = useState<boolean | null>(null);
  const [notificationError, setNotificationError] = useState('');
  const [loading, setLoading] = useState(true);
  const [failedImages, setFailedImages] = useState<Record<string, string>>({});
  const [owner, setOwner] = useState<AccountSessionBoundary | null>(null);
  const {
    data: pageData,
    fetchNextPage,
    hasNextPage,
    isFetchingNextPage: loadingMore,
  } = useInfiniteQuery({...inboxPages(owner), enabled: false});
  const hasMoreNotifications = Boolean(serverSession && owner && hasNextPage);
  const [hasOlderUnread, setHasOlderUnread] = useState(false);
  const [screenReaderEnabled, setScreenReaderEnabled] = useState(false);
  const [courseImages, setCourseImages] = useState<
    Record<string, ImageSourcePropType>
  >({});
  const queryClient = useQueryClient();
  const notificationGenerationRef = useRef(0);
  const authoritativePageGenerationRef = useRef(0);
  const locallyReadNotificationIdsRef = useRef(new Set<string>());
  const notificationReadScopeRef = useRef<string | null>(null);
  const refreshingRef = useRef(false);
  const notificationCacheKeyRef = useRef<string | null>(null);
  const notificationCacheBoundaryRef = useRef<AccountSessionBoundary | null>(
    null,
  );
  const markAllRevisionRef = useRef(0);
  const markAllFlightRef = useRef<symbol | null>(null);
  const readFlightsRef = useRef(new Map<string, symbol>());
  const lastRefreshAtRef = useRef(0);
  const notificationErrorRef = useRef('');
  notificationErrorRef.current = notificationError;
  const serverNotifications = useMemo(() => visibleRows(pageData), [pageData]);
  const serverNotificationsRef = useRef(serverNotifications);
  serverNotificationsRef.current = serverNotifications;

  useEffect(() => {
    let active = true;
    void AccessibilityInfo.isScreenReaderEnabled().then(enabled => {
      if (active) setScreenReaderEnabled(enabled);
    });
    const subscription = AccessibilityInfo.addEventListener(
      'screenReaderChanged',
      setScreenReaderEnabled,
    );
    return () => {
      active = false;
      subscription.remove();
    };
  }, []);

  const cancelPageRead = useCallback(() => {
    const boundary = notificationCacheBoundaryRef.current;
    if (boundary) {
      void queryClient.cancelQueries({
        queryKey: inboxPages(boundary).queryKey,
        exact: true,
      });
    }
  }, [queryClient]);

  const applyReadReceipts = useCallback(
    (boundary: AccountSessionBoundary, readIds = locallyReadNotificationIdsRef.current) => {
      const key = inboxPages(boundary).queryKey;
      if (readIds.size) {
        queryClient.setQueryData<InboxData>(
          key,
          data =>
            data && {
              ...data,
              pages: data.pages.map(page => ({
                ...page,
                notifications: page.notifications.map(row =>
                  !row.read && readIds.has(row.id) ? {...row, read: true} : row,
                ),
              })),
            },
        );
      }
      return visibleRows(queryClient.getQueryData<InboxData>(key));
    },
    [queryClient],
  );

  const refreshNotifications = useCallback(async () => {
    cancelPageRead();
    refreshingRef.current = true;
    lastRefreshAtRef.current = Date.now();
    const requestGeneration = ++notificationGenerationRef.current;
    const markAllRevision = markAllRevisionRef.current;
    setLoading(true);
    try {
      const boundary = await captureAccountSessionBoundary();
      const scopedCacheKey = await notificationCacheKey(boundary);
      assertAccountSessionBoundary(boundary);
      if (requestGeneration !== notificationGenerationRef.current) return;
      if (notificationReadScopeRef.current !== scopedCacheKey) {
        locallyReadNotificationIdsRef.current.clear();
        setHasOlderUnread(false);
        notificationReadScopeRef.current = scopedCacheKey;
      }
      if (
        notificationCacheKeyRef.current !== null &&
        notificationCacheKeyRef.current !== scopedCacheKey
      ) {
        // Never leave the previous account's inbox visible or let one of its
        // mark-read flights block a notification with the same id.
        readFlightsRef.current.clear();
        markAllFlightRef.current = null;
        setCourseImages({});
        setOwner(null);
        setNotificationError('');
      }
      notificationCacheKeyRef.current = scopedCacheKey;
      notificationCacheBoundaryRef.current = boundary;
      const sessionAvailable = await hasSession();
      assertAccountSessionBoundary(boundary);
      if (requestGeneration !== notificationGenerationRef.current) return;
      setServerSession(sessionAvailable);
      if (!sessionAvailable) {
        readFlightsRef.current.clear();
        markAllFlightRef.current = null;
        notificationCacheKeyRef.current = null;
        notificationCacheBoundaryRef.current = null;
        setCourseImages({});
        setOwner(null);
        setHasOlderUnread(false);
        setNotificationError('');
        return;
      }
      // The page, optional inbox cache and artwork settle independently. A
      // server page (including an empty one) always supersedes device cache;
      // failure still allows cached rows without hiding the refresh error.
      const ownsRead = () => {
        if (requestGeneration !== notificationGenerationRef.current)
          return false;
        try {
          assertAccountSessionBoundary(boundary);
          return true;
        } catch {
          return false;
        }
      };
      setOwner(boundary);
      const freshNotificationsRequest = queryClient.fetchInfiniteQuery({
        ...inboxPages(boundary),
        pages: 1,
        staleTime: 0,
      });
      // Course artwork comes from the catalogue already loaded or restored.
      setCourseImages(
        Object.fromEntries(
          knownCatalogueCourses(queryClient).map(course => [
            course.id,
            course.image,
          ]),
        ),
      );
      void settleWithin(
        readCachedNotifications(scopedCacheKey, boundary),
        [],
      ).then(cachedNotifications => {
        if (
          !ownsRead() ||
          authoritativePageGenerationRef.current === requestGeneration ||
          !cachedNotifications.length
        )
          return;
        queryClient.setQueryData<InboxData>(
          inboxPages(boundary).queryKey,
          current =>
            current ?? {
              pages: [
                {
                  page: 1,
                  notifications: cachedNotifications,
                  hasMore: false,
                  nextCursor: null,
                },
              ],
              pageParams: [null],
            },
        );
        applyReadReceipts(boundary);
        setLoading(false);
      });
      const {
        pages: [page],
      } = await freshNotificationsRequest;
      assertAccountSessionBoundary(boundary);
      if (requestGeneration !== notificationGenerationRef.current) return;
      authoritativePageGenerationRef.current = requestGeneration;
      void saveCachedNotifications(
        scopedCacheKey,
        applyReadReceipts(boundary),
        boundary,
      ).catch(() => undefined);
      if (markAllRevision === markAllRevisionRef.current) {
        setHasOlderUnread(page.hasOlderUnread === true);
      }
      setNotificationError('');
    } catch (error) {
      if (
        error instanceof Error &&
        error.message === 'ACCOUNT_CHANGED_DURING_REQUEST'
      )
        return;
      if (networkFailureKind(error) === 'cancelled') return;
      if (requestGeneration === notificationGenerationRef.current) {
        setNotificationError(`تعذّر تحديث الإشعارات\n${learnerCopy.retry}`);
      }
    } finally {
      if (requestGeneration === notificationGenerationRef.current) {
        refreshingRef.current = false;
        setLoading(false);
      }
    }
  }, [queryClient, cancelPageRead, applyReadReceipts]);

  const loadMoreNotifications = useCallback(async () => {
    const boundary = notificationCacheBoundaryRef.current;
    if (
      !boundary ||
      !owner ||
      owner.epoch !== boundary.epoch ||
      owner.scope !== boundary.scope ||
      loading ||
      refreshingRef.current ||
      !hasMoreNotifications ||
      queryClient.isFetching({
        queryKey: inboxPages(boundary).queryKey,
        exact: true,
      })
    )
      return;
    const requestGeneration = notificationGenerationRef.current;
    const markAllRevision = markAllRevisionRef.current;
    try {
      assertAccountSessionBoundary(boundary);
      const result = await fetchNextPage({
        cancelRefetch: false,
        throwOnError: true,
      });
      assertAccountSessionBoundary(boundary);
      const page = result.data?.pages.at(-1);
      if (
        !page ||
        markAllRevision !== markAllRevisionRef.current ||
        requestGeneration !== notificationGenerationRef.current
      )
        return;
      // Accepted older rows also supersede this refresh's optional cache.
      // Otherwise a late fallback could erase rows while advancing the cursor.
      authoritativePageGenerationRef.current = requestGeneration;
      void saveCachedNotifications(
        notificationCacheKeyRef.current,
        applyReadReceipts(boundary),
        boundary,
      ).catch(() => undefined);
      setHasOlderUnread(page.hasOlderUnread === true);
      setNotificationError('');
    } catch (error) {
      if (
        markAllRevision !== markAllRevisionRef.current ||
        networkFailureKind(error) === 'cancelled'
      )
        return;
      if (requestGeneration === notificationGenerationRef.current) {
        setNotificationError(
          `تعذّر تحميل الإشعارات الأقدم\n${learnerCopy.retry}`,
        );
      }
    }
  }, [
    fetchNextPage,
    hasMoreNotifications,
    loading,
    owner,
    queryClient,
    applyReadReceipts,
  ]);

  useFocusEffect(
    useCallback(() => {
      void refreshNotifications();
      let previousState = AppState.currentState;
      const appStateSubscription = AppState.addEventListener(
        'change',
        state => {
          const returnedToForeground =
            state === 'active' && previousState !== 'active';
          previousState = state;
          if (
            returnedToForeground &&
            Date.now() - lastRefreshAtRef.current >= 15_000
          ) {
            void refreshNotifications();
          }
        },
      );
      const retries = interval(20_000)
        .pipe(
          filter(
            () =>
              Boolean(notificationErrorRef.current) &&
              !refreshingRef.current &&
              AppState.currentState === 'active',
          ),
          take(3),
        )
        .subscribe(() => void refreshNotifications());
      return () => {
        cancelPageRead();
        refreshingRef.current = false;
        appStateSubscription.remove();
        notificationGenerationRef.current += 1;
        notificationCacheKeyRef.current = null;
        notificationCacheBoundaryRef.current = null;
        markAllFlightRef.current = null;
        readFlightsRef.current.clear();
        retries.unsubscribe();
      };
    }, [cancelPageRead, refreshNotifications]),
  );

  const source = useMemo<NotificationItem[]>(() => {
    if (serverSession !== true) {
      return [];
    }
    return serverNotifications.map(item => ({
      id: item.id,
      title: item.title,
      description: item.description,
      time: formatRoknRelativeDate(item.createdAt),
      read: item.read,
      tone: item.tone,
      campaignId: item.campaignId,
      link: item.link,
      image: item.imageUrl
        ? {uri: item.imageUrl}
        : item.courseId
        ? courseImages[item.courseId]
        : undefined,
      actionLabel: item.actionLabel,
    }));
  }, [courseImages, serverNotifications, serverSession]);

  useEffect(() => {
    const activeImages = new Map(
      source.map(item => [item.id, notificationImageKey(item.image)]),
    );
    setFailedImages(current => {
      const entries = Object.entries(current).filter(
        ([id, failedSource]) => activeImages.get(id) === failedSource,
      );
      return entries.length === Object.keys(current).length
        ? current
        : Object.fromEntries(entries);
    });
  }, [source]);

  const hasUnread = hasOlderUnread || source.some(item => !item.read);

  const markAllRead = async () => {
    if (serverSession === true) {
      if (markAllFlightRef.current) return;
      const flight = Symbol('notifications-mark-all-read');
      markAllFlightRef.current = flight;
      const requestGeneration = notificationGenerationRef.current;
      const refreshAlreadyStarted = refreshingRef.current;
      const boundary = notificationCacheBoundaryRef.current;
      if (!boundary) {
        markAllFlightRef.current = null;
        return;
      }
      const acknowledgedIds = new Set(
        serverNotificationsRef.current.map(item => item.id),
      );
      try {
        assertAccountSessionBoundary(boundary);
        await markAllNotificationsRead(boundary);
        assertAccountSessionBoundary(boundary);
        if (markAllFlightRef.current === flight) {
          markAllRevisionRef.current += 1;
          if (!refreshingRef.current) cancelPageRead();
          setHasOlderUnread(false);
          // Pages appended to the same snapshot contain older deliveries.
          // A refreshed head may also contain messages delivered after the POST.
          const overlappingRefresh =
            refreshAlreadyStarted ||
            requestGeneration !== notificationGenerationRef.current;
          if (!overlappingRefresh) {
            serverNotificationsRef.current.forEach(item =>
              acknowledgedIds.add(item.id),
            );
          }
          // A newer delivery can appear during this request. Its read state
          // belongs to the server response, not this earlier action's ACK.
          acknowledgedIds.forEach(id =>
            locallyReadNotificationIdsRef.current.add(id),
          );
          void saveCachedNotifications(
            notificationCacheKeyRef.current,
            applyReadReceipts(boundary),
            boundary,
          ).catch(() => undefined);
          if (overlappingRefresh) await refreshNotifications();
        }
      } catch (error) {
        if (
          error instanceof Error &&
          error.message === 'ACCOUNT_CHANGED_DURING_REQUEST'
        )
          return;
        if (requestGeneration === notificationGenerationRef.current) {
          setNotificationError(
            `تعذّر تحديث حالة القراءة\n${learnerCopy.retry}`,
          );
          void refreshNotifications();
        }
      } finally {
        if (markAllFlightRef.current === flight) {
          markAllFlightRef.current = null;
        }
      }
    }
  };

  const openNotification = useCallback(
    async (item: NotificationItem, read: boolean) => {
      const requestGeneration = notificationGenerationRef.current;
      const boundary = notificationCacheBoundaryRef.current;
      const cacheKey = notificationCacheKeyRef.current;
      if (!read) {
        if (serverSession === true) {
          if (boundary && !readFlightsRef.current.has(item.id)) {
            const flight = Symbol(`notification-read-${item.id}`);
            readFlightsRef.current.set(item.id, flight);
            void markNotificationRead(item.id, boundary)
              .then(() => {
                assertAccountSessionBoundary(boundary);
                // A linked tap can leave the inbox before the server replies.
                // Update that account's latest cache without restoring an old page.
                void acknowledgeCachedNotification(
                  cacheKey,
                  item.id,
                  boundary,
                ).catch(() => undefined);
                if (readFlightsRef.current.get(item.id) !== flight) {
                  applyReadReceipts(boundary, new Set([item.id]));
                  return;
                }
                locallyReadNotificationIdsRef.current.add(item.id);
                applyReadReceipts(boundary);
              })
              .catch(error => {
                if (
                  error instanceof Error &&
                  error.message === 'ACCOUNT_CHANGED_DURING_REQUEST'
                ) {
                  return;
                }
                if (requestGeneration === notificationGenerationRef.current) {
                  setNotificationError('تعذّر تحديث حالة القراءة');
                }
              })
              .finally(() => {
                if (readFlightsRef.current.get(item.id) === flight) {
                  readFlightsRef.current.delete(item.id);
                }
              });
          }
        }
      }
      if (item.link) {
        const destination = parseRoknDestination(item.link);
        if (destination) {
          if (openRoknDestination(destination)) {
            trackNotificationOpen(item.campaignId, 'notification', destination);
          }
          return;
        }
        setNotificationError(
          `هذا الإشعار لم يعد متاحًا\nحدّث الصفحة و${learnerCopy.retry}`,
        );
      }
    },
    [serverSession, applyReadReceipts],
  );

  const markImageFailed = useCallback((id: string, imageKey: string) => {
    setFailedImages(current =>
      current[id] === imageKey ? current : {...current, [id]: imageKey},
    );
  }, []);

  return {
    failedImages,
    hasMoreNotifications,
    hasUnread,
    loadMoreNotifications,
    loading,
    loadingMore,
    markAllRead,
    markImageFailed,
    notificationError,
    openNotification,
    refreshNotifications,
    screenReaderEnabled,
    serverSession,
    source,
  };
}
