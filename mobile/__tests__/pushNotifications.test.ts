import type {NotificationResponse} from 'expo-notifications';

const mockGetItem = jest.fn(async (_key: string): Promise<any> => null);
const mockSaveItem = jest.fn(async (_key: string, _value: unknown) => true);
const mockRemoveItem = jest.fn(async (_key: string) => true);
const mockPost = jest.fn(async (_url: string, _body: unknown) => ({data: {}}));
const mockDelete = jest.fn(async (_url: string, _config: unknown) => ({
  data: {},
}));
const mockGet = jest.fn(async (_url: string) => ({data: {}}));
const mockGetPermissions = jest.fn();
const mockRequestPermissions = jest.fn();
const mockGetDeviceToken = jest.fn();
const mockNavigate = jest.fn();
const mockTrackProductEvent = jest.fn();
jest.mock('../src/services/productAnalytics', () => ({
  trackProductEvent: (...args: unknown[]) => mockTrackProductEvent(...args),
}));
const mockDeleteNativeToken = jest.fn(async () => true);
const mockFirebaseRegister = jest.fn(async (_messaging?: unknown) => undefined);
const mockFirebaseGetToken = jest.fn(
  async (_messaging?: unknown) => 'ios-fcm-token',
);
const mockFirebaseDeleteToken = jest.fn(
  async (_messaging?: unknown) => undefined,
);
const mockFirebaseOnTokenRefresh = jest.fn(
  (_messaging?: unknown, _listener?: (token: string) => void) => jest.fn(),
);
const mockOpenUrl = jest.fn(async (_url?: unknown) => true);
let mockAccountScope = 'account-1';
let mockLastNativeResponse: NotificationResponse | null = null;
let mockSessionSnapshot: {ready: boolean; session: unknown} = {
  ready: true,
  session: {api_token: 'session-token'},
};

jest.mock('react-native', () => ({
  Platform: {OS: 'android'},
  Linking: {openURL: (url: unknown) => mockOpenUrl(url)},
}));

jest.mock('expo-notifications', () => ({
  unregisterForNotificationsAsync: () => mockDeleteNativeToken(),
  AndroidImportance: {DEFAULT: 3},
  SchedulableTriggerInputTypes: {DATE: 'date'},
  cancelScheduledNotificationAsync: jest.fn(async () => undefined),
  getAllScheduledNotificationsAsync: jest.fn(async () => []),
  getPresentedNotificationsAsync: jest.fn(async () => []),
  scheduleNotificationAsync: jest.fn(async () => 'scheduled-notification'),
  setNotificationHandler: jest.fn(),
  setNotificationChannelAsync: jest.fn(async () => null),
  getPermissionsAsync: () => mockGetPermissions(),
  requestPermissionsAsync: () => mockRequestPermissions(),
  getDevicePushTokenAsync: () => mockGetDeviceToken(),
  addPushTokenListener: jest.fn(() => ({remove: jest.fn()})),
  addNotificationResponseReceivedListener: jest.fn(() => ({
    remove: jest.fn(),
  })),
  getLastNotificationResponseAsync: jest.fn(async () => mockLastNativeResponse),
  getLastNotificationResponse: jest.fn(() => mockLastNativeResponse),
  clearLastNotificationResponse: jest.fn(() => {
    mockLastNativeResponse = null;
  }),
  clearLastNotificationResponseAsync: jest.fn(async () => {
    mockLastNativeResponse = null;
  }),
  dismissAllNotificationsAsync: jest.fn(async () => undefined),
  setBadgeCountAsync: jest.fn(async () => true),
}));

jest.mock('@react-native-firebase/messaging', () => ({
  getMessaging: jest.fn(() => ({kind: 'messaging'})),
  registerDeviceForRemoteMessages: (...args: unknown[]) =>
    mockFirebaseRegister(...args),
  getToken: (...args: unknown[]) => mockFirebaseGetToken(...args),
  deleteToken: (...args: unknown[]) => mockFirebaseDeleteToken(...args),
  onTokenRefresh: (...args: unknown[]) => mockFirebaseOnTokenRefresh(...args),
}));

jest.mock('../src/services/accountStorage', () => ({
  AsyncKeys: {USER_DATA: 'USER_DATA'},
  accountScopedStorageKey: jest.fn(async (key: string) => `${key}:account-1`),
  assertAccountSessionBoundary: jest.fn(),
  captureAccountSessionBoundary: jest.fn(async () => ({
    epoch: 0,
    scope: mockAccountScope,
  })),
  extractApiToken: (session: any) => session?.api_token || null,
  getCurrentAccountStorageScope: jest.fn(async () => mockAccountScope),
  getItem: (key: string) => mockGetItem(key),
  saveItem: (key: string, value: unknown) => mockSaveItem(key, value),
  removeItem: (key: string) => mockRemoveItem(key),
}));

jest.mock('../src/constants/api', () => ({
  publicRequest: {
    get: (url: string) => mockGet(url),
    post: (url: string, body: unknown) => mockPost(url, body),
    delete: (url: string, config: unknown) => mockDelete(url, config),
  },
}));

jest.mock('../src/services/secureSession', () => ({
  peekSecureSession: () => mockSessionSnapshot,
}));

jest.mock('../src/services/operationalTelemetry', () => ({
  reportClientError: jest.fn(),
}));

jest.mock('../src/navigation/rootNavigation', () => ({
  navigate: (...args: unknown[]) => mockNavigate(...args),
  openRoknDestination: (destination: {
    name: string;
    params?: Record<string, unknown>;
  }) => {
    mockNavigate(destination.name, destination.params);
    return true;
  },
}));

import {clearAccountPushState} from '../src/services/pushAccountCleanup';
import {
  flushPendingNotificationNavigation,
  openNotificationLink,
  setNotificationNavigationReady,
  subscribeToPushResponses,
} from '../src/services/pushNotificationNavigation';
import {
  reconcilePushRegistration,
  registerPushDeviceIfEligible,
  unregisterPushDevice,
} from '../src/services/pushDeviceRegistration';
import {
  invalidateLocalPushDeviceRegistration,
  PUSH_TOKEN_INVALIDATION_PENDING_KEY,
  retryPendingNativePushTokenInvalidation,
} from '../src/services/pushDeviceState';

describe('push notification opt-in', () => {
  beforeEach(() => {
    jest.clearAllMocks();
    mockAccountScope = 'account-1';
    (jest.requireMock('react-native').Platform as {OS: string}).OS = 'android';
    mockGetPermissions.mockResolvedValue({
      granted: true,
      status: 'granted',
      canAskAgain: true,
    });
    mockRequestPermissions.mockResolvedValue({
      granted: true,
      status: 'granted',
      canAskAgain: true,
    });
    mockGetDeviceToken.mockResolvedValue({type: 'fcm', data: 'fcm-token'});
  });

  it('never prompts or registers a guest', async () => {
    mockGetItem.mockResolvedValue(null);

    await expect(
      registerPushDeviceIfEligible({requestPermission: true}),
    ).resolves.toBe(false);
    expect(mockRequestPermissions).not.toHaveBeenCalled();
    expect(mockPost).not.toHaveBeenCalled();
  });

  it('registers the raw FCM token only after auth and stored opt-in', async () => {
    mockGetItem.mockImplementation(async (key: string) => {
      if (key === 'USER_DATA') return {api_token: 'session-token'};
      if (key.startsWith('PREF_NOTIFICATIONS')) return true;
      return null;
    });

    await expect(registerPushDeviceIfEligible()).resolves.toBe(true);
    expect(mockPost).toHaveBeenCalledWith('user/device-token', {
      device_id: '11111111-1111-4111-8111-111111111111',
      device_token: 'fcm-token',
      device_type: 'android',
      device_os: 'android',
    });
  });

  it('registers an iOS FCM token instead of sending a raw APNs token', async () => {
    (jest.requireMock('react-native').Platform as {OS: string}).OS = 'ios';
    mockGetItem.mockImplementation(async (key: string) => {
      if (key === 'USER_DATA') return {api_token: 'session-token'};
      if (key.startsWith('PREF_NOTIFICATIONS')) return true;
      return null;
    });

    await expect(registerPushDeviceIfEligible()).resolves.toBe(true);
    expect(mockFirebaseRegister).toHaveBeenCalledTimes(1);
    expect(mockFirebaseGetToken).toHaveBeenCalledTimes(1);
    expect(mockGetDeviceToken).not.toHaveBeenCalled();
    expect(mockPost).toHaveBeenCalledWith('user/device-token', {
      device_id: '11111111-1111-4111-8111-111111111111',
      device_token: 'ios-fcm-token',
      device_type: 'ios',
      device_os: 'ios',
    });
  });

  it('deletes the iOS FCM token when the account binding is removed', async () => {
    (jest.requireMock('react-native').Platform as {OS: string}).OS = 'ios';
    mockGetItem.mockImplementation(async (key: string) => {
      if (key === 'USER_DATA') return {api_token: 'session-token'};
      if (key.includes('@rokn/push-device-token')) return 'ios-fcm-token';
      return null;
    });

    await expect(unregisterPushDevice()).resolves.toBe(true);
    expect(mockFirebaseDeleteToken).toHaveBeenCalledTimes(1);
    expect(mockDeleteNativeToken).not.toHaveBeenCalled();
  });

  it('removes this installation token when notifications are disabled', async () => {
    mockGetItem.mockImplementation(async (key: string) => {
      if (key === 'USER_DATA') return {api_token: 'session-token'};
      if (key.includes('@rokn/push-device-token')) return 'fcm-token';
      return null;
    });

    await expect(unregisterPushDevice()).resolves.toBe(true);
    expect(mockDelete).toHaveBeenCalledWith('user/device-token', {
      data: {device_token: 'fcm-token'},
    });
    expect(mockDeleteNativeToken).toHaveBeenCalledTimes(1);
    expect(mockRemoveItem).toHaveBeenCalledWith(
      '@rokn/push-device-token/v1:account-1',
    );
  });

  it('invalidates native delivery offline and retries the current account removal on reconnect', async () => {
    mockGetItem.mockImplementation(async (key: string) => {
      if (key === 'USER_DATA') return {api_token: 'session-token'};
      if (key.includes('@rokn/push-device-token')) return 'fcm-token';
      return null;
    });
    mockDelete.mockRejectedValueOnce(new Error('offline'));

    await expect(unregisterPushDevice()).resolves.toBe(false);
    expect(mockDeleteNativeToken).toHaveBeenCalledTimes(1);
    expect(mockRemoveItem).not.toHaveBeenCalledWith(
      '@rokn/push-device-token/v1:account-1',
    );
    await expect(
      reconcilePushRegistration({retryOptOutOnly: true}),
    ).resolves.toBe(true);
    expect(mockDelete).toHaveBeenCalledTimes(2);
    expect(mockRemoveItem).toHaveBeenCalledWith(
      '@rokn/push-device-token/v1:account-1',
    );
  });

  it.each(['android', 'ios'] as const)(
    'retries a failed %s native deletion after restart without storing identity',
    async os => {
      require('react-native').Platform.OS = os;
      const removeToken =
        os === 'ios' ? mockFirebaseDeleteToken : mockDeleteNativeToken;
      removeToken.mockRejectedValueOnce(new Error('firebase offline'));
      await expect(invalidateLocalPushDeviceRegistration()).resolves.toBe(
        false,
      );
      expect(mockSaveItem).toHaveBeenCalledWith(
        PUSH_TOKEN_INVALIDATION_PENDING_KEY,
        true,
      );

      mockGetItem.mockImplementation(async (key: string) =>
        key === PUSH_TOKEN_INVALIDATION_PENDING_KEY ? true : null,
      );
      await expect(retryPendingNativePushTokenInvalidation()).resolves.toBe(
        true,
      );
      expect(removeToken).toHaveBeenCalledTimes(2);
      expect(mockRemoveItem).toHaveBeenCalledWith(
        '@rokn/push-device-token/v1:account-1',
      );
      expect(mockRemoveItem).toHaveBeenCalledWith(
        PUSH_TOKEN_INVALIDATION_PENDING_KEY,
      );
    },
  );

  it('fails closed when the native token module is missing', async () => {
    mockDeleteNativeToken.mockRejectedValueOnce(
      new Error('Expo native unregister is unavailable'),
    );

    await expect(invalidateLocalPushDeviceRegistration()).resolves.toBe(false);
    expect(mockSaveItem).toHaveBeenCalledWith(
      PUSH_TOKEN_INVALIDATION_PENDING_KEY,
      true,
    );
  });

  it('opens a local reminder destination inside the app', async () => {
    await openNotificationLink({
      notification: {
        request: {
          content: {
            data: {rokn_reminder_id: 'rokn-local-42', link: '/course/42'},
          },
        },
      },
    } as any);

    expect(mockNavigate).toHaveBeenCalledWith('CourseDetails', {
      courseId: '42',
    });
  });

  it.each(['enrolled_stalled', 'streak_reminder'])(
    'opens the player for %s without an explicit link',
    async kind => {
      await openNotificationLink({
        notification: {
          request: {
            content: {
              data: {
                rokn_reminder_id: 'rokn-local-72',
                notification_type: kind,
                course_id: '72',
              },
            },
          },
        },
      } as any);

      expect(mockNavigate).toHaveBeenCalledWith('Reels', {
        courseId: '72',
      });
    },
  );

  it('opens the owned inbox instead of trusting an id-less remote payload', async () => {
    await openNotificationLink({
      notification: {
        request: {
          content: {data: {link: 'https://attacker.example/login'}},
        },
      },
    } as any);

    expect(mockNavigate).toHaveBeenCalledWith('Notifications');
    expect(mockOpenUrl).not.toHaveBeenCalled();
  });

  it('opens the inbox for a delivered informational notice without a route', async () => {
    mockGetItem.mockImplementation(async (key: string) =>
      key === 'USER_DATA' ? {api_token: 'session-token'} : null,
    );
    mockGet.mockResolvedValue({
      data: {
        data: {
          id: 912,
          notification_type: 'service_notice',
          title_ar: 'تنبيه من ركن',
          message_ar: 'وصلت رسالة',
          link: null,
          action_label_ar: '',
          is_read: false,
          created_at: '2026-09-04T10:00:00+03:00',
        },
      },
    });
    await openNotificationLink({
      actionIdentifier: 'default',
      notification: {
        request: {
          identifier: 'notice-912',
          content: {data: {notification_id: '912'}},
        },
      },
    } as any);
    expect(mockNavigate).toHaveBeenCalledWith('Notifications');
    expect(mockTrackProductEvent).not.toHaveBeenCalled();
  });

  it.each([
    ['new_course', 909],
    ['new_course_lesson', 910],
    ['course_update', 911],
  ])(
    'opens fetched course details for an id-backed %s push',
    async (notificationType, id) => {
      mockGetItem.mockImplementation(async (key: string) =>
        key === 'USER_DATA' ? {api_token: 'session-token'} : null,
      );
      mockGet.mockResolvedValue({
        data: {
          data: {
            id,
            notification_type: notificationType,
            title_ar: 'جديد في كورسك',
            message_ar: 'شاهد التفاصيل',
            action_label_ar: 'افتح الكورس',
            link: '/course/42',
            campaign_id: 'launch-42',
            is_read: false,
            created_at: '2026-09-04T10:00:00+03:00',
          },
        },
      });

      await openNotificationLink({
        actionIdentifier: 'default',
        notification: {
          request: {
            identifier: `notification-${id}`,
            content: {data: {notification_id: String(id), course_id: '77'}},
          },
        },
      } as any);

      expect(mockTrackProductEvent.mock.calls.map(([event]) => event)).toEqual([
        {
          event_name: 'notification_opened',
          screen_key: 'notification',
          source: 'notification',
          campaign_key: 'launch-42',
          course_id: '42',
        },
        {
          event_name: 'course_opened',
          screen_key: 'course_details',
          source: 'notification',
          campaign_key: 'launch-42',
          course_id: '42',
        },
      ]);
      expect(mockGet).toHaveBeenCalledWith(`notifications/${id}`);
      expect(mockNavigate).toHaveBeenCalledWith('CourseDetails', {
        courseId: '42',
      });
    },
  );

  it('does not deduplicate a notification tap across two accounts', async () => {
    const response = {
      actionIdentifier: 'default',
      notification: {
        request: {
          identifier: 'same-native-id',
          content: {
            data: {rokn_reminder_id: 'rokn-local-42', link: '/course/42'},
          },
        },
      },
    } as any;

    await openNotificationLink(response);
    mockAccountScope = 'account-2';
    await openNotificationLink(response);

    expect(mockNavigate).toHaveBeenCalledTimes(2);
  });
});

describe('notification tap navigation ownership', () => {
  const response = (id: number) =>
    ({
      actionIdentifier: 'default',
      notification: {
        request: {
          identifier: `owned-${id}`,
          content: {data: {notification_id: String(id)}},
        },
      },
    } as any);
  const delivery = (id: number) => ({
    data: {
      data: {
        id,
        notification_type: 'new_course',
        title_ar: 'كورس جديد',
        message_ar: 'شاهد التفاصيل',
        action_label_ar: 'افتح الكورس',
        link: `/course/${id}`,
        is_read: false,
        created_at: '2026-09-04T10:00:00+03:00',
      },
    },
  });
  const drain = () => new Promise<void>(resolve => setImmediate(resolve));
  beforeEach(() => {
    jest.clearAllMocks();
    mockGet.mockReset();
    mockAccountScope = 'account-1';
    mockSessionSnapshot = {ready: true, session: {api_token: 'session-token'}};
    mockLastNativeResponse = null;
    mockGetItem.mockResolvedValue(null);
    mockSaveItem.mockResolvedValue(true);
    mockRemoveItem.mockResolvedValue(true);
    mockNavigate.mockReturnValue(true);
    setNotificationNavigationReady(true);
  });

  it.each(['resolve', 'reject'] as const)(
    'does not let an older %s replace the most recent tap',
    async outcome => {
      const latestId = outcome === 'resolve' ? 102 : 107;
      let resolve!: (value: ReturnType<typeof delivery>) => void;
      let reject!: (error: Error) => void;
      mockGet.mockImplementationOnce(
        () =>
          new Promise((yes, no) => {
            resolve = yes;
            reject = no;
          }),
      );
      mockGet.mockResolvedValueOnce(delivery(latestId));
      const old = openNotificationLink(
        response(outcome === 'resolve' ? 101 : 103),
      );
      await drain();
      await openNotificationLink(response(latestId));
      expect(mockNavigate).toHaveBeenLastCalledWith('CourseDetails', {
        courseId: String(latestId),
      });
      if (outcome === 'resolve') resolve(delivery(101));
      else reject(new Error('offline'));
      await old;
      expect(mockNavigate).toHaveBeenCalledTimes(1);
      expect(mockPost.mock.calls.map(call => call[0])).toEqual([
        `notifications/${latestId}/mark-read`,
      ]);
    },
  );

  it('keeps the external link open when an older push finishes fetching its course', async () => {
    const {recordLinkTap} = require('../src/navigation/externalNavigationTap');
    let finish!: (value: ReturnType<typeof delivery>) => void;
    mockGet.mockImplementationOnce(
      () =>
        new Promise(resolve => {
          finish = resolve;
        }),
    );
    const older = openNotificationLink(response(101));
    await drain();
    recordLinkTap();
    finish(delivery(101));
    await expect(older).resolves.toBe(false);
    expect(mockNavigate).not.toHaveBeenCalled();
    expect(mockPost).not.toHaveBeenCalled();
    mockGet.mockResolvedValueOnce(delivery(102));
    await expect(openNotificationLink(response(102))).resolves.toBe(true);
  });

  it('shares a pending read for repeated taps on the same notification', async () => {
    let finish!: (value: ReturnType<typeof delivery>) => void;
    mockGet.mockImplementationOnce(
      () =>
        new Promise(resolve => {
          finish = resolve;
        }),
    );
    const first = openNotificationLink(response(104));
    const second = openNotificationLink(response(104));
    await drain();
    expect(mockGet).toHaveBeenCalledTimes(1);
    finish(delivery(104));
    await Promise.all([first, second]);
    expect(mockNavigate).toHaveBeenCalledTimes(1);
  });

  it.each(['before', 'during'] as const)(
    'prefers the newest native tap arriving %s the startup marker read',
    async arrival => {
      await clearAccountPushState();
      jest.clearAllMocks();

      let finishMarkerRead!: (value: string) => void;
      mockGetItem.mockImplementation(async key => {
        if (!key.includes('push-open-pending')) return null;
        return arrival === 'before'
          ? '211'
          : new Promise<string>(resolve => {
              finishMarkerRead = resolve;
            });
      });
      mockGet.mockImplementation(async endpoint =>
        delivery(Number(endpoint.split('/').at(-1))),
      );

      // Navigation may become ready before the effect subscribes to native
      // notifications. Exercise that real entry point directly.
      if (arrival === 'before') mockLastNativeResponse = response(212);
      const opened = flushPendingNotificationNavigation();
      if (arrival === 'during') {
        await drain();
        mockLastNativeResponse = response(212);
        finishMarkerRead('211');
      }
      await expect(opened).resolves.toBe(true);

      expect(mockGet.mock.calls).toEqual([['notifications/212']]);
      expect(mockNavigate.mock.calls).toEqual([
        ['CourseDetails', {courseId: '212'}],
      ]);
      expect(mockLastNativeResponse).toBeNull();
    },
  );

  it('retries a durable cold-start identity after its first read cannot open navigation', async () => {
    await clearAccountPushState();
    jest.clearAllMocks();
    mockGetItem.mockImplementation(async key =>
      key.includes('push-open-pending') ? '113' : null,
    );
    mockGet.mockRejectedValueOnce(new Error('offline'));
    mockNavigate.mockReturnValueOnce(false);
    expect(await flushPendingNotificationNavigation()).toBe(false);
    expect(mockRemoveItem).not.toHaveBeenCalled();
    mockGet.mockResolvedValueOnce(delivery(113));
    expect(await flushPendingNotificationNavigation()).toBe(true);
    expect(mockGet.mock.calls).toEqual([
      ['notifications/113'],
      ['notifications/113'],
    ]);
    expect(mockNavigate).toHaveBeenLastCalledWith('CourseDetails', {
      courseId: '113',
    });
    expect(mockRemoveItem).toHaveBeenCalledWith(
      expect.stringContaining('push-open-pending'),
    );
  });

  it('treats a return to the first notification as a new choice after another tap', async () => {
    let finishOld!: (value: ReturnType<typeof delivery>) => void;
    mockGet.mockImplementationOnce(
      () =>
        new Promise(resolve => {
          finishOld = resolve;
        }),
    );
    mockGet.mockResolvedValueOnce(delivery(109));
    mockGet.mockResolvedValueOnce(delivery(108));
    const old = openNotificationLink(response(108));
    await drain();
    await openNotificationLink(response(109));
    await openNotificationLink(response(108));
    finishOld(delivery(108));
    await old;
    expect(mockNavigate.mock.calls).toEqual([
      ['CourseDetails', {courseId: '109'}],
      ['CourseDetails', {courseId: '108'}],
    ]);
  });

  it('does not reclaim an old durable marker after logout while its storage read is pending', async () => {
    await clearAccountPushState();
    let finishRead!: (value: string) => void;
    mockGetItem.mockImplementation(async key => {
      if (!key.includes('push-open-pending')) return null;
      return new Promise<string>(resolve => {
        finishRead = resolve;
      });
    });
    mockGet.mockRejectedValueOnce({status: 404});
    const oldRestore = flushPendingNotificationNavigation();
    await drain();
    expect(finishRead).toBeDefined();
    await clearAccountPushState();
    mockAccountScope = 'account-2';
    jest.clearAllMocks();
    finishRead('114');
    expect(await oldRestore).toBe(false);
    expect(mockGet).not.toHaveBeenCalled();
    expect(mockNavigate).not.toHaveBeenCalled();
    expect(mockRemoveItem).not.toHaveBeenCalled();
  });

  it('does not open an old account response when the account changes during its read', async () => {
    let finish!: (value: ReturnType<typeof delivery>) => void;
    mockGet.mockImplementationOnce(
      () =>
        new Promise(resolve => {
          finish = resolve;
        }),
    );
    const flight = openNotificationLink(response(110));
    await drain();
    mockAccountScope = 'account-2';
    finish(delivery(110));
    await flight;
    expect(mockNavigate).not.toHaveBeenCalled();
    expect(mockPost).not.toHaveBeenCalled();
  });

  it('discards a delayed native startup response after logout resets navigation ownership', async () => {
    await clearAccountPushState();
    const notifications = jest.requireMock('expo-notifications');
    let finishInitial!: (value: ReturnType<typeof response>) => void;
    notifications.getLastNotificationResponseAsync.mockImplementationOnce(
      () =>
        new Promise((resolve: typeof finishInitial) => {
          finishInitial = resolve;
        }),
    );
    mockGet.mockRejectedValueOnce({status: 404});
    const unsubscribe = subscribeToPushResponses();
    await drain();
    await clearAccountPushState();
    mockAccountScope = 'account-2';
    jest.clearAllMocks();
    finishInitial(response(115));
    await drain();
    expect(mockGet).not.toHaveBeenCalled();
    expect(mockNavigate).not.toHaveBeenCalled();
    expect(mockSaveItem).not.toHaveBeenCalled();
    unsubscribe();
  });

  it('does not let a delayed native startup response supersede a fresh notification tap', async () => {
    const notifications = jest.requireMock('expo-notifications');
    let finishInitial!: (value: ReturnType<typeof response>) => void;
    notifications.getLastNotificationResponseAsync.mockImplementationOnce(
      () =>
        new Promise((resolve: typeof finishInitial) => {
          finishInitial = resolve;
        }),
    );
    mockGet.mockResolvedValueOnce(delivery(112));
    const unsubscribe = subscribeToPushResponses();
    const listener =
      notifications.addNotificationResponseReceivedListener.mock.calls.at(
        -1,
      )[0];
    listener(response(112));
    await drain();
    finishInitial(response(111));
    await drain();
    expect(mockGet.mock.calls).toEqual([['notifications/112']]);
    expect(mockNavigate).toHaveBeenCalledTimes(1);
    unsubscribe();
  });

  it('consumes the live tap so a new listener cannot reopen it after deduplication expires', async () => {
    const notifications = jest.requireMock('expo-notifications');
    mockGet.mockResolvedValue(delivery(116));
    const stop = subscribeToPushResponses();
    await drain();
    const listener =
      notifications.addNotificationResponseReceivedListener.mock.calls.at(
        -1,
      )[0];
    mockLastNativeResponse = response(116);
    listener(mockLastNativeResponse);
    await drain();
    stop();
    expect(mockNavigate).toHaveBeenCalledTimes(1);
    expect(mockLastNativeResponse).toBeNull();

    const clock = jest.spyOn(Date, 'now').mockReturnValue(Date.now() + 9_000);
    const stopNewListener = subscribeToPushResponses();
    try {
      await drain();
      expect(mockNavigate).toHaveBeenCalledTimes(1);
    } finally {
      stopNewListener();
      clock.mockRestore();
    }
  });

  it('preserves a newer native tap that arrives while the previous inbox read is pending', async () => {
    const notifications = jest.requireMock('expo-notifications');
    let finish!: (value: ReturnType<typeof delivery>) => void;
    mockGet.mockImplementationOnce(
      () =>
        new Promise(resolve => {
          finish = resolve;
        }),
    );
    const stop = subscribeToPushResponses();
    try {
      await drain();
      const listener =
        notifications.addNotificationResponseReceivedListener.mock.calls.at(
          -1,
        )[0];
      mockLastNativeResponse = response(117);
      listener(mockLastNativeResponse);
      await drain();
      expect(finish).toBeDefined();

      const next = response(118);
      mockLastNativeResponse = next;
      finish(delivery(117));
      await drain();
      expect(mockNavigate).toHaveBeenCalledWith('CourseDetails', {
        courseId: '117',
      });
      expect(mockLastNativeResponse).toBe(next);
      expect(
        notifications.clearLastNotificationResponse,
      ).not.toHaveBeenCalled();
    } finally {
      stop();
    }
  });

  it('keeps the latest cold-start tap while an older marker write is delayed', async () => {
    const notifications = jest.requireMock('expo-notifications');
    setNotificationNavigationReady(false);
    let finishWrite!: (value: boolean) => void;
    mockSaveItem.mockImplementationOnce(
      () =>
        new Promise(resolve => {
          finishWrite = resolve;
        }),
    );
    const unsubscribe = subscribeToPushResponses();
    const listener =
      notifications.addNotificationResponseReceivedListener.mock.calls.at(
        -1,
      )[0];
    listener(response(105));
    await drain();
    listener(response(106));
    await drain();
    finishWrite(true);
    await drain();
    mockGet.mockResolvedValueOnce(delivery(106));
    setNotificationNavigationReady(true);
    await flushPendingNotificationNavigation();
    expect(mockGet).toHaveBeenCalledWith('notifications/106');
    expect(mockGet).not.toHaveBeenCalledWith('notifications/105');
    expect(mockNavigate).toHaveBeenCalledTimes(1);
    unsubscribe();
  });

  it('invalidates both owners immediately while old registration and inbox requests are in flight', async () => {
    mockGetItem.mockImplementation(async key => {
      if (key === 'USER_DATA') return {api_token: 'session-token'};
      if (key.startsWith('PREF_NOTIFICATIONS')) return true;
      return null;
    });
    let finishRegistration!: (value: {data: {}}) => void;
    let finishInbox!: (value: ReturnType<typeof delivery>) => void;
    let registrationStarted!: () => void;
    let inboxStarted!: () => void;
    const registrationReady = new Promise<void>(resolve => {
      registrationStarted = resolve;
    });
    const inboxReady = new Promise<void>(resolve => {
      inboxStarted = resolve;
    });
    mockPost.mockImplementationOnce(
      () =>
        new Promise(resolve => {
          finishRegistration = resolve;
          registrationStarted();
        }),
    );
    mockGet.mockImplementationOnce(
      () =>
        new Promise(resolve => {
          finishInbox = resolve;
          inboxStarted();
        }),
    );
    const registration = registerPushDeviceIfEligible();
    const tap = openNotificationLink(response(201));
    await Promise.all([registrationReady, inboxReady]);

    const cleanup = clearAccountPushState();
    finishInbox(delivery(201));
    await expect(tap).resolves.toBe(false);
    const notifications = jest.requireMock('expo-notifications');
    expect(notifications.dismissAllNotificationsAsync).toHaveBeenCalledTimes(1);
    expect(notifications.setBadgeCountAsync).toHaveBeenCalledWith(0);
    expect(mockDeleteNativeToken).not.toHaveBeenCalled();
    expect(mockNavigate).not.toHaveBeenCalled();

    finishRegistration({data: {}});
    await expect(registration).resolves.toBe(false);
    await expect(cleanup).resolves.toBe(true);
    expect(mockDeleteNativeToken).toHaveBeenCalledTimes(1);
    expect(mockSaveItem).not.toHaveBeenCalledWith(
      expect.stringContaining('push-device-token'),
      expect.anything(),
    );
    expect(mockDelete).toHaveBeenCalledWith('user/device-token', {
      data: {device_token: 'fcm-token'},
      headers: {Authorization: 'Bearer session-token'},
      skipPersistedSessionInvalidation: true,
    });
  });

  it('clears private notification presentation even when token retirement cannot be made durable', async () => {
    mockDeleteNativeToken.mockRejectedValueOnce(new Error('unregister failed'));
    mockSaveItem.mockResolvedValueOnce(false);
    await expect(clearAccountPushState()).rejects.toThrow(
      'PUSH_INVALIDATION_NOT_DURABLE',
    );
    const notifications = jest.requireMock('expo-notifications');
    expect(
      notifications.clearLastNotificationResponseAsync,
    ).toHaveBeenCalledTimes(1);
    expect(notifications.dismissAllNotificationsAsync).toHaveBeenCalledTimes(1);
    expect(notifications.setBadgeCountAsync).toHaveBeenCalledWith(0);
  });

  it('does not let an expired account teardown touch the current account', async () => {
    const helpers = jest.requireMock('../src/services/accountStorage');
    helpers.assertAccountSessionBoundary.mockImplementationOnce(() => {
      throw new Error('ACCOUNT_CHANGED');
    });
    await expect(
      clearAccountPushState({scope: 'account-previous', epoch: 1}),
    ).rejects.toThrow('ACCOUNT_CHANGED');
    expect(mockDeleteNativeToken).not.toHaveBeenCalled();
    expect(mockRemoveItem).not.toHaveBeenCalled();
    expect(
      jest.requireMock('expo-notifications').dismissAllNotificationsAsync,
    ).not.toHaveBeenCalled();
  });

  it('keeps a cold-start tap pending while secure storage has not resolved the session', async () => {
    await clearAccountPushState();
    jest.clearAllMocks();
    mockSessionSnapshot = {ready: false, session: null};
    const notifications = jest.requireMock('expo-notifications');
    mockLastNativeResponse = response(202);
    const unsubscribe = subscribeToPushResponses();
    await drain();
    expect(mockGet).not.toHaveBeenCalled();
    expect(mockNavigate).not.toHaveBeenCalled();
    expect(notifications.clearLastNotificationResponse).not.toHaveBeenCalled();

    mockSessionSnapshot = {ready: true, session: {api_token: 'session-token'}};
    mockGet.mockResolvedValueOnce(delivery(202));
    await expect(flushPendingNotificationNavigation()).resolves.toBe(true);
    expect(mockNavigate).toHaveBeenCalledWith('CourseDetails', {
      courseId: '202',
    });
    expect(notifications.clearLastNotificationResponse).toHaveBeenCalledTimes(
      1,
    );
    unsubscribe();
  });

  it('discards the pending remote tap when bootstrap confirms a guest', async () => {
    await clearAccountPushState();
    jest.clearAllMocks();
    mockSessionSnapshot = {ready: false, session: null};
    const notifications = jest.requireMock('expo-notifications');
    mockLastNativeResponse = response(203);
    const unsubscribe = subscribeToPushResponses();
    await drain();
    mockSessionSnapshot = {ready: true, session: null};
    await expect(flushPendingNotificationNavigation()).resolves.toBe(true);
    expect(mockGet).not.toHaveBeenCalled();
    expect(mockNavigate).not.toHaveBeenCalled();
    expect(notifications.clearLastNotificationResponse).toHaveBeenCalledTimes(
      1,
    );
    unsubscribe();
  });

  it('retires a durable tap only after an older marker write has finished', async () => {
    await clearAccountPushState();
    jest.clearAllMocks();
    setNotificationNavigationReady(false);
    let finishWrite!: (saved: boolean) => void;
    let writeStarted!: () => void;
    const started = new Promise<void>(resolve => {
      writeStarted = resolve;
    });
    mockSaveItem.mockImplementationOnce(
      () =>
        new Promise(resolve => {
          finishWrite = resolve;
          writeStarted();
        }),
    );
    const notifications = jest.requireMock('expo-notifications');
    const unsubscribe = subscribeToPushResponses();
    const listener =
      notifications.addNotificationResponseReceivedListener.mock.calls.at(
        -1,
      )[0];
    listener(response(204));
    await started;
    const cleanup = clearAccountPushState();
    try {
      await drain();
      expect(mockRemoveItem).not.toHaveBeenCalledWith(
        expect.stringContaining('push-open-pending'),
      );
    } finally {
      finishWrite(true);
      await cleanup;
      unsubscribe();
    }
    expect(mockRemoveItem).toHaveBeenCalledWith(
      expect.stringContaining('push-open-pending'),
    );
    expect(mockGet).not.toHaveBeenCalled();
    expect(mockNavigate).not.toHaveBeenCalled();
  });
});
