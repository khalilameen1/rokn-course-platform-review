import {AxiosHeaders} from 'axios';
import AsyncStorage from '@react-native-async-storage/async-storage';

const mockGetItem = jest.fn();
const mockPeekSession = jest.fn();
const mockReportClientError = jest.fn();
const mockSecureRandomUuid = jest.fn(
  () => '11111111-1111-4111-8111-111111111111',
);

jest.mock('react-native', () => ({Platform: {OS: 'android'}}));
jest.mock('../src/services/accountStorage', () => ({
  AsyncKeys: {USER_DATA: 'USER_DATA'},
  extractApiToken: (value: unknown) =>
    typeof value === 'object' && value !== null && 'api_token' in value
      ? String((value as {api_token: unknown}).api_token)
      : null,
  getItem: (...args: unknown[]) => mockGetItem(...args),
  getCurrentAccountStorageScope: jest.fn(),
  getCurrentGuestJourneyScope: jest.fn(async () => 'guest-shared-device'),
  removeItem: jest.fn(),
  rotateGuestStorageScope: jest.fn(),
  captureAccountSessionBoundary: jest.fn(async () => ({
    epoch: 5,
    scope: 'user-deleted',
  })),
  assertAccountSessionBoundary: jest.fn(),
  clearAccountScopedStorage: jest.fn(async () => []),
}));
jest.mock('../src/services/secureSession', () => ({
  peekSecureSession: (...args: unknown[]) => mockPeekSession(...args),
  loadSecureSession: (...args: unknown[]) => mockGetItem(...args),
  deleteSecureSessionIfToken: jest.fn(),
}));
jest.mock('../src/navigation/rootNavigation', () => ({
  getLoginReturnToSnapshot: jest.fn(),
  navigate: jest.fn(),
  openRoknDestination: jest.fn(),
}));
jest.mock('../src/navigation/authReturn', () => ({
  savePendingLoginReturnTo: jest.fn(),
  clearPendingLoginReturnTo: jest.fn(async () => undefined),
}));
jest.mock('../src/store/store', () => ({store: {dispatch: jest.fn()}}));
jest.mock('../src/store/reducers/auth', () => ({LogOut: jest.fn()}));
jest.mock('../src/services/smartReminders', () => ({
  cancelLearningReminders: jest.fn(),
  setSmartRemindersEnabled: jest.fn(async () => undefined),
}));
jest.mock('../src/services/pushDeviceState', () => ({
  invalidateLocalPushDeviceRegistration: jest.fn(async () => undefined),
}));
jest.mock('../src/services/courseLearningApi', () => ({
  quiesceLearningRuntime: jest.fn(),
  clearCurrentAccountLearningFiles: jest.fn(async () => undefined),
}));
jest.mock('../src/utils/fileCache', () => ({
  clearTransientChatCache: jest.fn(async () => undefined),
}));
jest.mock('../src/components/VideoPlayer/courseChat/persistence', () => ({
  quiesceCourseChatPersistence: jest.fn(),
}));
jest.mock('../src/components/VideoPlayer/attachmentActions', () => ({
  quiescePrivateAttachmentDownloads: jest.fn(),
}));
jest.mock('../src/utils/serverClock', () => ({
  observeServerTime: jest.fn(),
  serverNowMs: () => Date.now(),
}));
jest.mock('../src/utils/secureRandom', () => ({
  secureRandomUuid: () => mockSecureRandomUuid(),
}));
jest.mock('../src/services/installationIdentity', () => ({
  getInstallationId: jest.fn(async () => null),
}));
jest.mock('../src/services/operationalTelemetry', () => ({
  reportClientError: (...args: unknown[]) => mockReportClientError(...args),
}));

import {
  ApiError,
  DEFAULT_READ_RECOVERY_BUDGET_MS,
  READ_RETRY_LIMIT,
  onFulfilledRequest,
  onRejectedResponse,
  publicRequest,
  readRetryDelayMs,
  responseConfig,
  type RoknRequestConfig,
} from '../src/constants/api';
import {getExceptionPayload} from '../src/constants/apiErrors';
import {
  cancelLearningReminders,
  setSmartRemindersEnabled,
} from '../src/services/smartReminders';

// The interceptor used to reject with the raw AxiosResponse. It now rejects
// with ApiError, which must still expose every field old callers probed.
const expectApiErrorFor = (rejected: unknown, response: {status: number}) => {
  expect(rejected).toBeInstanceOf(ApiError);
  expect(rejected).toBeInstanceOf(Error);
  expect(rejected).toMatchObject({
    name: 'ApiError',
    status: response.status,
    response,
  });
};
import {deleteSecureSessionIfToken} from '../src/services/secureSession';
import {
  getLoginReturnToSnapshot,
  navigate,
  openRoknDestination,
} from '../src/navigation/rootNavigation';
import {savePendingLoginReturnTo} from '../src/navigation/authReturn';
import {loginReturnStorageKey} from '../src/services/navigationReturnStorage';
import {invalidateLocalPushDeviceRegistration} from '../src/services/pushDeviceState';
import {quiesceLearningRuntime} from '../src/services/courseLearningApi';
import {
  clearAccountScopedStorage,
  getCurrentAccountStorageScope,
  rotateGuestStorageScope,
} from '../src/services/accountStorage';
import {store} from '../src/store/store';
import {deleteRemoteAccount} from '../src/services/accountDeletion';

describe('public request session boundary', () => {
  beforeEach(() => {
    jest.clearAllMocks();
    mockGetItem.mockResolvedValue(null);
    mockPeekSession.mockReturnValue({ready: false, session: null, epoch: 1});
    jest.mocked(rotateGuestStorageScope).mockResolvedValue(undefined as never);
    mockSecureRandomUuid.mockReturnValue(
      '11111111-1111-4111-8111-111111111111',
    );
  });

  it('does not wait for secure session storage on a public request', async () => {
    const config = {
      method: 'get',
      url: 'auth-methods',
      headers: new AxiosHeaders(),
      skipAuthorization: true,
    } as Parameters<typeof responseConfig>[0];

    await responseConfig(config);

    expect(mockGetItem).not.toHaveBeenCalled();
    expect(config.headers.has('Authorization')).toBe(false);
  });

  it('lets the server assign tracing identity when native UUID generation is unavailable', async () => {
    mockSecureRandomUuid.mockImplementationOnce(() => {
      throw new Error('SECURE_RANDOM_UUID_UNAVAILABLE');
    });
    const config = {
      method: 'get',
      url: 'courses/list',
      headers: new AxiosHeaders(),
      optionalAuthorization: true,
    } as Parameters<typeof responseConfig>[0];

    await expect(responseConfig(config)).resolves.toBe(config);
    expect(config.headers.has('X-Request-Id')).toBe(false);
  });

  it('gives ordinary reads one bounded logical deadline across retries', async () => {
    const now = jest.spyOn(Date, 'now').mockReturnValue(1_000_000);
    const config = {
      method: 'get',
      url: 'wallet',
      headers: new AxiosHeaders(),
    } as Parameters<typeof responseConfig>[0];

    await responseConfig(config);

    expect(
      (config as typeof config & {roknNetworkRetryDeadlineAt: number})
        .roknNetworkRetryDeadlineAt,
    ).toBe(1_012_000);
    expect(config.timeout).toBe(DEFAULT_READ_RECOVERY_BUDGET_MS);
    now.mockRestore();
  });

  it('preserves a shorter screen-owned read deadline', async () => {
    const now = jest.spyOn(Date, 'now').mockReturnValue(1_000_000);
    const config = {
      method: 'get',
      url: 'courses/list',
      headers: new AxiosHeaders(),
      timeout: 15_000,
      roknNetworkRetryDeadlineAt: 1_002_500,
    } as Parameters<typeof responseConfig>[0];

    await responseConfig(config);

    expect(
      (config as typeof config & {roknNetworkRetryDeadlineAt: number})
        .roknNetworkRetryDeadlineAt,
    ).toBe(1_002_500);
    expect(config.timeout).toBe(2_500);
    now.mockRestore();
  });

  it('uses only the ready memory snapshot for optional catalogue auth', async () => {
    mockPeekSession.mockReturnValue({
      ready: true,
      session: {api_token: 'memory-token'},
    });
    const config = {
      method: 'get',
      url: 'courses/list',
      headers: new AxiosHeaders(),
      optionalAuthorization: true,
    } as Parameters<typeof responseConfig>[0];

    await responseConfig(config);

    expect(mockGetItem).not.toHaveBeenCalledWith('USER_DATA');
    expect(config.headers.get('Authorization')).toBe('Bearer memory-token');
  });

  it('does not read or clear a session for a bearer-less public 401', async () => {
    const response = {status: 401, data: {code: 'gateway_unauthorized'}};

    const rejected = await onRejectedResponse({
      response,
      config: {method: 'get', headers: new AxiosHeaders()},
    }).catch(error => error);
    expectApiErrorFor(rejected, response);
    expect(rejected).toMatchObject({
      data: {code: 'gateway_unauthorized'},
      code: 'gateway_unauthorized',
      retryable: false,
    });
    expect(mockGetItem).not.toHaveBeenCalledWith('USER_DATA');
  });

  it('uses a durable deletion marker when a restored bearer first receives 401', async () => {
    const bearer = 'deleted-account-after-restart';
    const post = jest
      .spyOn(publicRequest, 'post')
      .mockRejectedValue(new Error('Network Error'));
    const get = jest
      .spyOn(publicRequest, 'get')
      .mockRejectedValueOnce(new Error('Network Error'))
      .mockRejectedValueOnce(new Error('Network Error'))
      .mockResolvedValueOnce({
        data: {success: true, data: {deletion_committed: true}},
      });
    mockPeekSession.mockReturnValue({
      ready: true,
      session: {api_token: bearer},
      epoch: 5,
    });
    jest.mocked(deleteSecureSessionIfToken).mockImplementationOnce(async () => {
      mockPeekSession.mockReturnValue({ready: true, session: null, epoch: 6});
      return true;
    });
    try {
      await expect(deleteRemoteAccount(bearer, 'user-deleted')).rejects.toThrow(
        'Network Error',
      );
      const pendingMarker = (await AsyncStorage.getAllKeys()).find(key =>
        key.startsWith('@rokn/account-deletion-pending/v1:'),
      );
      expect(pendingMarker).toBeDefined();
      expect(pendingMarker).not.toContain(bearer);
      await expect(AsyncStorage.getItem(pendingMarker!)).resolves.toMatch(
        /^[0-9a-f-]{36}$/,
      );

      const response = {status: 401};
      const failure = {
        response,
        config: {
          method: 'get',
          headers: new AxiosHeaders({Authorization: `Bearer ${bearer}`}),
        },
      };
      await expect(onRejectedResponse(failure)).rejects.toBeInstanceOf(
        ApiError,
      );
      expect(deleteSecureSessionIfToken).not.toHaveBeenCalled();
      expect(navigate).not.toHaveBeenCalled();

      const rejected = await onRejectedResponse(failure).catch(error => error);
      expectApiErrorFor(rejected, response);
      expect(get).toHaveBeenCalledTimes(3);
      expect(post).toHaveBeenCalledTimes(1);
      expect(clearAccountScopedStorage).toHaveBeenCalledWith('user-deleted');
      expect(
        jest.mocked(clearAccountScopedStorage).mock.invocationCallOrder[0],
      ).toBeLessThan(
        jest.mocked(deleteSecureSessionIfToken).mock.invocationCallOrder[0],
      );
      expect(openRoknDestination).toHaveBeenCalledTimes(1);
      expect(openRoknDestination).toHaveBeenCalledWith({name: 'Home'});
      expect(navigate).not.toHaveBeenCalled();
    } finally {
      get.mockRestore();
      post.mockRestore();
      await AsyncStorage.clear();
    }
  });

  it('does not log out on a failed durable 401 cleanup and retries the same bearer later', async () => {
    const response = {status: 401};
    const failure = {
      response,
      config: {
        headers: new AxiosHeaders({
          Authorization: 'Bearer expired-retry-token',
        }),
      },
    };
    mockPeekSession.mockReturnValue({
      ready: true,
      session: {api_token: 'expired-retry-token'},
      epoch: 5,
    });
    jest
      .mocked(deleteSecureSessionIfToken)
      .mockRejectedValueOnce(new Error('SESSION_STORAGE_UNAVAILABLE_DELETE'))
      .mockImplementationOnce(async () => {
        mockPeekSession.mockReturnValue({ready: true, session: null, epoch: 7});
        return true;
      });

    await expect(onRejectedResponse(failure)).rejects.toThrow(
      'SESSION_STORAGE_UNAVAILABLE_DELETE',
    );
    expect(navigate).not.toHaveBeenCalled();
    expect(store.dispatch).not.toHaveBeenCalled();
    expectApiErrorFor(
      await onRejectedResponse(failure).catch(error => error),
      response,
    );

    expect(deleteSecureSessionIfToken).toHaveBeenCalledTimes(2);
    expect(store.dispatch).toHaveBeenCalledTimes(1);
    expect(navigate).toHaveBeenCalledWith('Login', undefined);
  });

  it('leaves a newer login untouched when token guarded 401 deletion returns false', async () => {
    const response = {status: 401};
    mockPeekSession.mockReturnValue({
      ready: true,
      session: {api_token: 'superseded-token'},
      epoch: 10,
    });
    jest.mocked(deleteSecureSessionIfToken).mockImplementationOnce(async () => {
      mockPeekSession.mockReturnValue({
        ready: true,
        session: {api_token: 'new-token'},
        epoch: 11,
      });
      return false;
    });

    expectApiErrorFor(
      await onRejectedResponse({
        response,
        config: {
          headers: new AxiosHeaders({Authorization: 'Bearer superseded-token'}),
        },
      }).catch(error => error),
      response,
    );
    expect(navigate).not.toHaveBeenCalled();
    expect(store.dispatch).not.toHaveBeenCalled();
    expect(rotateGuestStorageScope).not.toHaveBeenCalled();
  });

  it('retires an expired session only while it owns the stored return route', async () => {
    const actualReturn = jest.requireActual<typeof import('../src/navigation/authReturn')>(
      '../src/navigation/authReturn',
    );
    const route = {name: 'Reels', params: {courseId: '42', reelId: '8'}} as const;
    const expired = {ready: true, session: {api_token: 'expired-course'}, epoch: 13};
    mockPeekSession.mockReturnValue(expired);
    jest.mocked(getLoginReturnToSnapshot).mockReturnValueOnce(route);
    jest.mocked(savePendingLoginReturnTo).mockImplementationOnce(
      actualReturn.savePendingLoginReturnTo,
    );
    jest.mocked(getCurrentAccountStorageScope).mockImplementationOnce(async () => {
      // The provider commits another sign-in before the pending route resolves
      // its storage owner. This is still the course from the expired session.
      mockPeekSession.mockReturnValue({
        ready: true,
        session: {api_token: 'new-course'},
        epoch: 14,
      });
      return 'user-replacement';
    });
    const response = {status: 401};
    try {
      expectApiErrorFor(
        await onRejectedResponse({
          response,
          config: {
            headers: new AxiosHeaders({Authorization: 'Bearer expired-course'}),
          },
        }).catch(error => error),
        response,
      );
      await expect(AsyncStorage.getItem(loginReturnStorageKey)).resolves.toBeNull();
      expect(cancelLearningReminders).not.toHaveBeenCalled();
      expect(invalidateLocalPushDeviceRegistration).not.toHaveBeenCalled();
      expect(quiesceLearningRuntime).not.toHaveBeenCalled();
      expect(deleteSecureSessionIfToken).not.toHaveBeenCalled();
      expect(navigate).not.toHaveBeenCalled();
    } finally {
      await AsyncStorage.removeItem(loginReturnStorageKey);
    }
  });

  it.each([
    [
      'guest to user',
      {ready: false, session: null, epoch: 10},
      {ready: true, session: {api_token: 'user-one'}, epoch: 11},
    ],
    [
      'user to user',
      {ready: true, session: {api_token: 'user-one'}, epoch: 20},
      {ready: true, session: {api_token: 'user-two'}, epoch: 21},
    ],
  ])(
    'rejects a %s response captured before the session epoch changed',
    async (_label, before, after) => {
      mockPeekSession.mockReturnValue(before);
      const config = {
        method: 'get',
        url: 'courses/list',
        headers: new AxiosHeaders(),
        optionalAuthorization: true,
      } as Parameters<typeof responseConfig>[0];
      await responseConfig(config);

      mockPeekSession.mockReturnValue(after);
      await expect(
        onFulfilledRequest({
          config,
          data: {},
          headers: {},
        } as never),
      ).rejects.toThrow('ACCOUNT_CHANGED_DURING_REQUEST');
    },
  );

  it('keeps a public guest response when slow storage settles to the same guest', async () => {
    mockPeekSession.mockReturnValue({ready: false, session: null, epoch: 10});
    const config = {
      method: 'get',
      url: 'auth-methods',
      headers: new AxiosHeaders(),
      skipAuthorization: true,
    } as Parameters<typeof responseConfig>[0];
    await responseConfig(config);

    mockPeekSession.mockReturnValue({ready: true, session: null, epoch: 11});
    await expect(
      onFulfilledRequest({config, data: {}, headers: {}} as never),
    ).resolves.toBeDefined();
  });

  it('keeps an account-neutral catalogue response when login commits in flight', async () => {
    mockPeekSession.mockReturnValue({ready: false, session: null, epoch: 10});
    const config = {
      method: 'get',
      url: 'courses/list',
      headers: new AxiosHeaders(),
      skipAuthorization: true,
    } as Parameters<typeof responseConfig>[0];
    await responseConfig(config);

    mockPeekSession.mockReturnValue({
      ready: true,
      session: {api_token: 'new-session'},
      epoch: 11,
    });
    await expect(
      onFulfilledRequest({config, data: {}, headers: {}} as never),
    ).resolves.toBeDefined();
    expect(config.headers.has('Authorization')).toBe(false);
  });

  it('does not resend a read-only network retry after the account epoch changes', async () => {
    mockPeekSession.mockReturnValue({
      ready: true,
      session: {api_token: 'user-one'},
      epoch: 30,
    });
    mockGetItem.mockResolvedValue({api_token: 'user-one'});
    const config = {
      method: 'get',
      url: 'profile',
      headers: new AxiosHeaders(),
    } as Parameters<typeof responseConfig>[0];
    await responseConfig(config);
    expect(config.headers.get('Authorization')).toBe('Bearer user-one');

    (
      config as typeof config & {roknNetworkRetryCount: number}
    ).roknNetworkRetryCount = 1;
    mockPeekSession.mockReturnValue({
      ready: true,
      session: {api_token: 'user-two'},
      epoch: 31,
    });
    mockGetItem.mockResolvedValue({api_token: 'user-two'});

    await expect(responseConfig(config)).rejects.toThrow(
      'ACCOUNT_CHANGED_DURING_REQUEST',
    );
    expect(config.headers.get('Authorization')).toBe('Bearer user-one');
  });

  it('keeps a same-owner retry on its captured bearer without rereading auth', async () => {
    mockPeekSession.mockReturnValue({
      ready: true,
      session: {api_token: 'user-one'},
      epoch: 40,
    });
    mockGetItem.mockResolvedValue({api_token: 'user-one'});
    const config = {
      method: 'get',
      url: 'profile',
      headers: new AxiosHeaders(),
    } as Parameters<typeof responseConfig>[0];
    await responseConfig(config);
    mockGetItem.mockClear();

    (
      config as typeof config & {roknNetworkRetryCount: number}
    ).roknNetworkRetryCount = 1;
    await responseConfig(config);

    expect(config.headers.get('Authorization')).toBe('Bearer user-one');
    // The in-memory secure-session snapshot owns this process. A retry must
    // not perform another native auth read that could stall or replace it.
    expect(
      mockGetItem.mock.calls.filter(([key]) => key === 'USER_DATA'),
    ).toHaveLength(0);
  });

  it('rejects an account write when the account changes before Axios intercepts it', async () => {
    mockPeekSession.mockReturnValue({
      ready: true,
      session: {api_token: 'user-one'},
      epoch: 50,
    });
    const adapter = jest.fn(async config => ({
      config,
      data: {ok: true},
      headers: {},
      status: 200,
      statusText: 'OK',
    }));

    const pending = publicRequest.post(
      'claim-coins',
      {task: 'daily'},
      {adapter},
    );
    // Axios request interceptors run in a later microtask. The API boundary
    // must already own user-one before this synchronous account replacement.
    mockPeekSession.mockReturnValue({
      ready: true,
      session: {api_token: 'user-two'},
      epoch: 51,
    });

    await expect(pending).rejects.toThrow('ACCOUNT_CHANGED_DURING_REQUEST');
    expect(adapter).not.toHaveBeenCalled();
  });

  it('dispatches a same-owner write with the bearer captured at invocation', async () => {
    mockPeekSession.mockReturnValue({
      ready: true,
      session: {api_token: 'user-one'},
      epoch: 60,
    });
    const adapter = jest.fn(async config => ({
      config,
      data: {ok: true},
      headers: {},
      status: 200,
      statusText: 'OK',
    }));

    await publicRequest.put('user/profile', {name: 'Rokn'}, {adapter});

    expect(adapter).toHaveBeenCalledTimes(1);
    expect(adapter.mock.calls[0][0].headers.get('Authorization')).toBe(
      'Bearer user-one',
    );
  });

  it('does not defer a write until an unknown cold-start session appears', async () => {
    mockPeekSession.mockReturnValue({ready: false, session: null, epoch: 70});
    const adapter = jest.fn();

    await expect(
      publicRequest.delete('saved-folders/12', {adapter}),
    ).rejects.toThrow('SESSION_NOT_READY_FOR_ACCOUNT_WRITE');
    expect(adapter).not.toHaveBeenCalled();
    expect(mockGetItem).not.toHaveBeenCalled();
  });

  it('keeps an explicitly public OAuth write account-neutral during bootstrap', async () => {
    mockPeekSession.mockReturnValue({ready: false, session: null, epoch: 75});
    const adapter = jest.fn(async config => ({
      config,
      data: {ok: true},
      headers: {},
      status: 200,
      statusText: 'OK',
    }));

    await publicRequest.post('social-auth/complete', {code: 'provider-code'}, {
      adapter,
      skipAuthorization: true,
    } as RoknRequestConfig);

    expect(adapter).toHaveBeenCalledTimes(1);
    expect(adapter.mock.calls[0][0].headers.has('Authorization')).toBe(false);
    expect(mockGetItem).not.toHaveBeenCalled();
  });

  it('binds direct axios mutations through the same request policy', async () => {
    mockPeekSession.mockReturnValue({
      ready: true,
      session: {api_token: 'user-one'},
      epoch: 80,
    });
    const adapter = jest.fn(async config => ({
      config,
      data: {ok: true},
      headers: {},
      status: 200,
      statusText: 'OK',
    }));
    await publicRequest.request({
      method: 'post',
      url: 'claim-coins',
      adapter,
    });

    expect(adapter).toHaveBeenCalledTimes(1);
    expect(adapter.mock.calls[0][0].headers.get('Authorization')).toBe(
      'Bearer user-one',
    );
  });

  it('retries a transient read once through the captured request policy', async () => {
    const requestResult = {data: {ok: true}};
    const request = jest
      .spyOn(publicRequest, 'request')
      .mockResolvedValueOnce(requestResult);
    const config = {
      method: 'get',
      url: 'wallet',
      headers: new AxiosHeaders(),
      roknSessionEpoch: 1,
      roknNetworkRetryDeadlineAt: Date.now() + 5_000,
    };

    await expect(
      onRejectedResponse({
        code: 'ERR_NETWORK',
        message: 'Network Error',
        config,
      }),
    ).resolves.toBe(requestResult);
    expect(request).toHaveBeenCalledTimes(1);
    expect(request.mock.calls[0][0]).toEqual(
      expect.objectContaining({roknNetworkRetryCount: 1}),
    );
    expect(mockReportClientError).not.toHaveBeenCalled();
    request.mockRestore();
  });

  it('never replays a write after an ambiguous transport failure', async () => {
    const request = jest.spyOn(publicRequest, 'request');
    const failure = {
      code: 'ERR_NETWORK',
      message: 'Network Error',
      config: {
        method: 'post',
        url: 'claim-coins',
        headers: new AxiosHeaders(),
        roknSessionEpoch: 1,
      },
    };

    await expect(onRejectedResponse(failure)).rejects.toBe(failure);
    expect(request).not.toHaveBeenCalled();
    request.mockRestore();
  });

  it('never invents a GET when an interceptor error has no request config', async () => {
    const request = jest.spyOn(publicRequest, 'request');
    const failure = {code: 'ERR_NETWORK', message: 'Network Error'};

    await expect(onRejectedResponse(failure)).rejects.toBe(failure);
    expect(request).not.toHaveBeenCalled();
    request.mockRestore();
  });

  it('does not start a second retry ladder after the shared ladder is spent', async () => {
    const request = jest.spyOn(publicRequest, 'request');
    const failure = {
      code: 'ERR_NETWORK',
      message: 'Network Error',
      config: {
        method: 'get',
        url: 'wallet',
        headers: new AxiosHeaders(),
        roknSessionEpoch: 1,
        roknNetworkRetryCount: 3,
        roknNetworkRetryDeadlineAt: Date.now() + 5_000,
      },
    };

    await expect(onRejectedResponse(failure)).rejects.toBe(failure);
    expect(request).not.toHaveBeenCalled();
    request.mockRestore();
  });

  it('cancels a scheduled read retry as soon as its screen aborts', async () => {
    const controller = new AbortController();
    const request = jest.spyOn(publicRequest, 'request');
    const retry = onRejectedResponse({
      code: 'ERR_NETWORK',
      message: 'Network Error',
      config: {
        method: 'get',
        url: 'notifications',
        headers: new AxiosHeaders(),
        signal: controller.signal,
        roknSessionEpoch: 1,
        roknNetworkRetryDeadlineAt: Date.now() + 5_000,
      },
    });
    controller.abort();

    await expect(retry).rejects.toMatchObject({code: 'ERR_CANCELED'});
    expect(request).not.toHaveBeenCalled();
    expect(mockReportClientError).not.toHaveBeenCalled();
    request.mockRestore();
  });

  it('keeps a recovery refusal visible without reporting it as an app failure', async () => {
    const message =
      'الإجراء ده مش متاح مؤقتًا بسبب الصيانة\nتقدر تتابع تصفح المحتوى';
    const request = jest.spyOn(publicRequest, 'request');
    const config = {
      method: 'post',
      url: 'course-codes/redeem',
      roknSessionEpoch: 1,
      headers: new AxiosHeaders(),
    };
    const recovery = {
      config,
      response: {
        status: 503,
        headers: {'retry-after': '300'},
        data: {status: 503, code: 'recovery_in_progress', message},
      },
    };
    try {
      const failure = await onRejectedResponse(recovery).catch(error => error);
      expect(getExceptionPayload(failure)).toMatchObject({
        message,
        code: 503,
        diagnostic_code: 'recovery_in_progress',
      });
      await new Promise(resolve => setImmediate(resolve));
      expect(request).not.toHaveBeenCalled();
      expect(mockReportClientError).not.toHaveBeenCalled();

      await expect(
        onRejectedResponse({config, response: {status: 503, data: {}}}),
      ).rejects.toMatchObject({status: 503});
      await new Promise(resolve => setImmediate(resolve));
      expect(mockReportClientError).toHaveBeenCalledTimes(1);
    } finally {
      request.mockRestore();
    }
  });

  it.each(['already spent', 'spent while waiting'])(
    'reports a terminal read when its deadline is %s',
    async stage => {
      jest.useFakeTimers();
      const now = jest.spyOn(Date, 'now').mockReturnValue(1000);
      const request = jest.spyOn(publicRequest, 'request');
      const failure = Object.assign(new Error('timeout'), {
        code: 'ETIMEDOUT',
        config: {
          method: 'get',
          url: 'courses/3/details',
          roknSessionEpoch: 1,
          roknNetworkRetryDeadlineAt: stage === 'already spent' ? 900 : 2000,
        },
      });
      try {
        const rejected = onRejectedResponse(failure).catch(error => error);
        await Promise.resolve();
        if (stage === 'spent while waiting') {
          now.mockReturnValue(2001);
          await jest.advanceTimersByTimeAsync(300);
        }
        expect(await rejected).toBe(failure);
        await jest.advanceTimersByTimeAsync(0);
        expect(request).not.toHaveBeenCalled();
        expect(mockReportClientError).toHaveBeenCalledTimes(1);
        expect(mockReportClientError).toHaveBeenCalledWith(failure, {
          source: 'api_transport',
        });
      } finally {
        request.mockRestore();
        now.mockRestore();
        jest.useRealTimers();
      }
    },
  );

  it('retires reminder timers on an expired bearer but keeps the stored opt-in', async () => {
    const response = {status: 401};
    mockPeekSession.mockReturnValue({
      ready: true,
      session: {api_token: 'expired-reminder-token'},
      epoch: 90,
    });
    jest.mocked(deleteSecureSessionIfToken).mockImplementationOnce(async () => {
      mockPeekSession.mockReturnValue({ready: true, session: null, epoch: 91});
      return true;
    });

    await onRejectedResponse({
      response,
      config: {
        headers: new AxiosHeaders({
          aUtHoRiZaTiOn: 'Bearer expired-reminder-token',
        }),
      },
    }).catch(() => undefined);

    expect(cancelLearningReminders).toHaveBeenCalledTimes(1);
    expect(setSmartRemindersEnabled).not.toHaveBeenCalled();
    expect(navigate).toHaveBeenCalledWith('Login', undefined);
  });

  it('keeps transport failures as the original Axios error', async () => {
    const failure = {code: 'ERR_BAD_OPTION', message: 'bad option'};
    await expect(onRejectedResponse(failure)).rejects.toBe(failure);
  });

  it('wraps an Axios HTTP error without leaking Axios codes as server codes', async () => {
    const response = {
      status: 404,
      statusText: 'Not Found',
      data: {status: 404, message: 'غير موجود'},
      headers: {'x-request-id': 'abc'},
    };
    const axiosError = Object.assign(
      new Error('Request failed with status code 404'),
      {code: 'ERR_BAD_REQUEST', response, config: {method: 'post'}},
    );
    const rejected = (await onRejectedResponse(axiosError).catch(
      error => error,
    )) as ApiError;

    expectApiErrorFor(rejected, response);
    expect(rejected.code).toBeUndefined();
    expect(rejected.axiosCode).toBe('ERR_BAD_REQUEST');
    expect(rejected.data).toBe(response.data);
    expect(rejected.headers).toBe(response.headers);
    expect(rejected.statusText).toBe('Not Found');
    expect(rejected.cause).toBe(axiosError);
    expect(rejected.message).toBe('Request failed with status code 404');
  });

  describe('read retry policy', () => {
    const readFailure = (
      status: number,
      extra: Record<string, unknown> = {},
      headers: Record<string, string> = {},
    ) => ({
      response: {status, data: {}, headers},
      config: {
        method: 'get',
        url: 'wallet',
        headers: new AxiosHeaders(),
        roknSessionEpoch: 1,
        roknNetworkRetryDeadlineAt: Date.now() + 10_000,
        ...extra,
      },
    });

    it('uses full-jitter exponential backoff bounded by the attempt window', () => {
      expect(readRetryDelayMs(0, () => 0)).toBe(0);
      expect(readRetryDelayMs(0, () => 0.999)).toBe(299);
      expect(readRetryDelayMs(1, () => 0.5)).toBe(300);
      expect(readRetryDelayMs(10, () => 1)).toBe(2_000);
      expect(READ_RETRY_LIMIT).toBeLessThanOrEqual(2);
    });

    it('does not replay a maintenance 503 or a long Retry-After', async () => {
      const request = jest.spyOn(publicRequest, 'request');
      try {
        await expect(
          onRejectedResponse(readFailure(503, {}, {'retry-after': '300'})),
        ).rejects.toMatchObject({status: 503, retryable: true});
        await expect(
          onRejectedResponse(readFailure(503)),
        ).rejects.toMatchObject({status: 503});
        await expect(
          onRejectedResponse(readFailure(502, {}, {'retry-after': '120'})),
        ).rejects.toMatchObject({status: 502});
        expect(request).not.toHaveBeenCalled();
      } finally {
        request.mockRestore();
      }
    });

    it.each([
      ['delay-seconds', () => '1'],
      ['HTTP-date', () => new Date(Date.now() + 1_000).toUTCString()],
    ])(
      'waits for a short %s Retry-After before replaying a 503 read',
      async (_label, retryAfter) => {
        jest.useFakeTimers({now: 1_700_000_000_000});
        const random = jest.spyOn(Math, 'random').mockReturnValue(0);
        const request = jest
          .spyOn(publicRequest, 'request')
          .mockResolvedValueOnce({data: {ok: true}} as never);
        try {
          const retried = onRejectedResponse(
            readFailure(503, {}, {'retry-after': retryAfter()}),
          );
          await jest.advanceTimersByTimeAsync(500);
          expect(request).not.toHaveBeenCalled();
          await jest.advanceTimersByTimeAsync(1_000);
          await expect(retried).resolves.toEqual({data: {ok: true}});
          expect(request).toHaveBeenCalledTimes(1);
        } finally {
          request.mockRestore();
          random.mockRestore();
          jest.useRealTimers();
        }
      },
    );

    it.each([
      ['retry: false', {retry: false}],
      [
        'the legacy exhausted counter',
        {roknNetworkRetryCount: Number.MAX_SAFE_INTEGER},
      ],
      ['a spent attempt budget', {roknNetworkRetryCount: READ_RETRY_LIMIT}],
    ])('does not retry a gateway failure with %s', async (_label, extra) => {
      const request = jest.spyOn(publicRequest, 'request');
      try {
        await expect(
          onRejectedResponse(readFailure(502, extra)),
        ).rejects.toMatchObject({status: 502});
        expect(request).not.toHaveBeenCalled();
      } finally {
        request.mockRestore();
      }
    });

    it('replays a gateway 502 read after a jittered delay', async () => {
      jest.useFakeTimers({now: 1_700_000_000_000});
      const random = jest.spyOn(Math, 'random').mockReturnValue(0.5);
      const request = jest
        .spyOn(publicRequest, 'request')
        .mockResolvedValueOnce({data: {ok: true}} as never);
      try {
        const retried = onRejectedResponse(
          readFailure(502, {roknNetworkRetryCount: 1}),
        );
        await jest.advanceTimersByTimeAsync(299);
        expect(request).not.toHaveBeenCalled();
        await jest.advanceTimersByTimeAsync(1);
        await expect(retried).resolves.toEqual({data: {ok: true}});
        expect(request.mock.calls[0][0]).toEqual(
          expect.objectContaining({roknNetworkRetryCount: 2}),
        );
      } finally {
        request.mockRestore();
        random.mockRestore();
        jest.useRealTimers();
      }
    });
  });
});
