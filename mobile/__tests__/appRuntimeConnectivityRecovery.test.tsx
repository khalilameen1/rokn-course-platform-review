import React from 'react';
import {AppState, type AppStateStatus} from 'react-native';
import TestRenderer, {act} from 'react-test-renderer';
type StoreRecovery = {pending: boolean};

const mockFlushAccountWrites = jest.fn(async () => undefined);
const mockReconcilePush = jest.fn(
  async (_options?: {retryOptOutOnly?: boolean}) => undefined,
);
const mockFlushProductEvents = jest.fn(async () => undefined);
const mockFlushTelemetry = jest.fn(async () => undefined);
const mockRetryPositions = jest.fn(async () => undefined);
const mockRecoverPayment = jest.fn<Promise<StoreRecovery | null>, []>(
  async () => null,
);
const mockReplayPortfolio = jest.fn(async () => undefined);
const mockStopConnectivity = jest.fn();
let mockOnRestored: (() => void) | null = null;

jest.mock('../src/services/playbackPreferenceConnectivity', () => ({
  subscribeToConnectivityRecovery: (callback: () => void) => {
    mockOnRestored = callback;
    return mockStopConnectivity;
  },
}));
jest.mock('../src/services/accountStorage', () => ({
  extractUserProfile: () => ({id: 52}),
  sessionIdentityKey: jest.requireActual('../src/services/secureSession')
    .sessionIdentityKey,
}));
jest.mock('../src/constants/distribution', () => ({
  CAN_RECOVER_STORE_RECEIPTS: true,
}));
jest.mock('../src/services/secureSession', () => ({
  abandonPendingSecureSessionRestore: jest.fn(),
  extractApiToken: () => 'authenticated',
  restoreSecureAuthState: async () => ({session: null, isAuthenticated: false}),
}));
jest.mock('../src/services/nativeStoreBilling', () => ({
  reconcileNativeStorePurchases: () => mockRecoverPayment(),
}));
jest.mock('../src/services/notificationPresentation', () => ({
  prepareNotificationChannels: async () => undefined,
}));
jest.mock('../src/services/pushDeviceRegistration', () => ({
  reconcilePushRegistration: (options?: {retryOptOutOnly?: boolean}) =>
    mockReconcilePush(options),
  subscribeToPushTokenRefresh: () => () => undefined,
}));
jest.mock('../src/services/pushNotificationNavigation', () => ({
  flushPendingNotificationNavigation: async () => undefined,
  subscribeToPushResponses: () => () => undefined,
}));
jest.mock('../src/services/courseLearningApi', () => ({
  retryPendingPlaybackPositions: () => mockRetryPositions(),
  retryPendingProjectSubmissions: async () => undefined,
  retryPendingSectionCompletions: async () => undefined,
}));
jest.mock('../src/services/productAnalytics', () => ({
  flushProductEvents: () => mockFlushProductEvents(),
}));
jest.mock('../src/services/pendingAccountWrites', () => ({
  flushPendingAccountWrites: () => mockFlushAccountWrites(),
}));
jest.mock('../src/services/operationalTelemetry', () => ({
  flushOperationalTelemetry: () => mockFlushTelemetry(),
}));
jest.mock('../src/services/portfolioMediaDelivery', () => ({
  replayPendingPortfolioMediaUploads: () => mockReplayPortfolio(),
}));
jest.mock('../src/services/sentryTelemetry', () => ({
  setSentryUserId: jest.fn(),
}));
jest.mock('../src/services/androidAuthSession', () => ({
  androidAuthSessionOwnsCallback: () => false,
}));
jest.mock('../src/services/guestAccountMigration', () => ({
  resumeCompleteGuestAccountMigration: async () => undefined,
}));

import {useAppRuntime} from '../src/screens/appInitializer/useAppRuntime';

describe('app runtime offline replay', () => {
  it.each([true, false])(
    'only retries native receipts when supported %s',
    async supported => {
      jest.useFakeTimers();
      jest.clearAllMocks();
      const distribution = require('../src/constants/distribution');
      distribution.CAN_RECOVER_STORE_RECEIPTS = supported;
      const previousState = AppState.currentState;
      AppState.currentState = 'active';
      mockRecoverPayment
        .mockResolvedValueOnce({pending: true})
        .mockResolvedValue(null);
      function Harness() {
        useAppRuntime({
          sessionReady: true,
          storedUser: {id: 52},
          adoptAuthenticatedSession: async () => true,
          resumePendingAuthentication: async () => undefined,
        });
        return null;
      }
      let view: TestRenderer.ReactTestRenderer | undefined;
      try {
        await act(async () => {
          view = TestRenderer.create(<Harness />);
        });
        expect(mockRecoverPayment).toHaveBeenCalledTimes(supported ? 1 : 0);
        await act(async () => {
          jest.advanceTimersByTime(4_000);
        });
        expect(mockRecoverPayment).toHaveBeenCalledTimes(supported ? 2 : 0);
        await act(async () => {
          jest.advanceTimersByTime(60_000);
        });
        expect(mockRecoverPayment).toHaveBeenCalledTimes(supported ? 2 : 0);
      } finally {
        if (view) await act(async () => view!.unmount());
        mockRecoverPayment.mockReset().mockResolvedValue(null);
        distribution.CAN_RECOVER_STORE_RECEIPTS = true;
        AppState.currentState = previousState;
        jest.useRealTimers();
      }
    },
  );

  it('starts payment recovery for a replacement account without restarting on token rotation', async () => {
    jest.useFakeTimers();
    jest.clearAllMocks();
    const previousAppState = AppState.currentState;
    AppState.currentState = 'active';
    let finishFirst!: (result: StoreRecovery | null) => void;
    mockRecoverPayment.mockImplementationOnce(
      () =>
        new Promise(resolve => {
          finishFirst = resolve;
        }),
    );
    const runtimeInput = {
      sessionReady: true,
      adoptAuthenticatedSession: async () => true,
      resumePendingAuthentication: async () => undefined,
    };
    const Harness = ({id, token}: {id: number; token: string}) => {
      useAppRuntime({
        ...runtimeInput,
        storedUser: {user: {id}, api_token: token},
      });
      return null;
    };
    let renderer: TestRenderer.ReactTestRenderer | undefined;
    try {
      await act(async () => {
        renderer = TestRenderer.create(<Harness id={52} token="before" />);
      });
      const oldConnectivityCallback = mockOnRestored;
      expect(mockRecoverPayment).toHaveBeenCalledTimes(1);
      expect(mockReplayPortfolio).toHaveBeenCalledTimes(1);
      await act(async () =>
        renderer!.update(<Harness id={52} token="rotated" />),
      );
      expect(mockRecoverPayment).toHaveBeenCalledTimes(1);
      expect(mockReplayPortfolio).toHaveBeenCalledTimes(1);
      expect(mockStopConnectivity).not.toHaveBeenCalled();

      await act(async () => {
        renderer!.update(<Harness id={71} token="replacement" />);
      });
      expect(mockRecoverPayment).toHaveBeenCalledTimes(2);
      expect(mockReplayPortfolio).toHaveBeenCalledTimes(2);
      expect(mockStopConnectivity).toHaveBeenCalledTimes(1);
      mockReconcilePush.mockClear();
      await act(async () => {
        oldConnectivityCallback?.();
        finishFirst({pending: true});
      });
      await act(async () => {
        jest.advanceTimersByTime(60_000);
      });
      expect(mockRecoverPayment).toHaveBeenCalledTimes(2);
      expect(mockReconcilePush).not.toHaveBeenCalled();
    } finally {
      if (renderer) await act(async () => renderer!.unmount());
      finishFirst?.(null);
      AppState.currentState = previousAppState;
      jest.useRealTimers();
    }
  });

  it.each([
    ['reconnect', 'settled'],
    ['reconnect', 'in flight'],
    ['background return', 'settled'],
    ['background return', 'in flight'],
  ] as const)(
    'resumes pending work after %s with startup recovery %s',
    async (trigger, startupRecovery) => {
      jest.clearAllMocks();
      const previousAppState = AppState.currentState;
      AppState.currentState = 'active';
      let finishStartupLearning: (() => void) | undefined;
      let finishStartupPayment: (() => void) | undefined;
      if (startupRecovery === 'in flight') {
        mockRetryPositions.mockImplementationOnce(
          () =>
            new Promise(resolve => {
              finishStartupLearning = () => resolve(undefined);
            }),
        );
        mockRecoverPayment.mockImplementationOnce(
          () =>
            new Promise(resolve => {
              finishStartupPayment = () => resolve(null);
            }),
        );
      }
      let appStateChanged: ((state: AppStateStatus) => void) | undefined;
      const subscription = jest
        .spyOn(AppState, 'addEventListener')
        .mockImplementation((_event, listener) => {
          appStateChanged = listener;
          return {remove: jest.fn()};
        });
      const Harness = () => {
        useAppRuntime({
          sessionReady: true,
          storedUser: {id: 52},
          adoptAuthenticatedSession: async () => true,
          resumePendingAuthentication: async () => undefined,
        });
        return null;
      };
      let renderer: TestRenderer.ReactTestRenderer | undefined;
      try {
        await act(async () => {
          renderer = TestRenderer.create(<Harness />);
        });
        expect(mockOnRestored).toEqual(expect.any(Function));
        const startupFlushes = mockFlushAccountWrites.mock.calls.length;
        expect(mockRetryPositions).toHaveBeenCalledTimes(1);
        mockFlushProductEvents.mockClear();
        mockFlushTelemetry.mockClear();
        mockRecoverPayment.mockClear();
        mockReplayPortfolio.mockClear();
        mockReconcilePush.mockClear();

        await act(async () => {
          if (trigger === 'reconnect') {
            mockOnRestored?.();
          } else {
            // iOS can return through inactive without a NetInfo callback.
            for (const state of ['background', 'inactive', 'active'] as const) {
              AppState.currentState = state;
              appStateChanged?.(state);
            }
          }
        });

        expect(mockFlushAccountWrites).toHaveBeenCalledTimes(
          startupFlushes + 1,
        );
        expect(mockFlushProductEvents).toHaveBeenCalledTimes(1);
        expect(mockFlushTelemetry).toHaveBeenCalledTimes(1);
        expect(mockReplayPortfolio).toHaveBeenCalledTimes(1);
        expect(mockReconcilePush).toHaveBeenCalledWith(
          trigger === 'reconnect' ? {retryOptOutOnly: true} : undefined,
        );

        if (startupRecovery === 'in flight') {
          expect(mockRetryPositions).toHaveBeenCalledTimes(1);
          // A network handover can deliver another restored edge while the
          // earlier request is still winding down. It needs only one follow-up.
          await act(async () => {
            mockOnRestored?.();
          });
          expect(mockRecoverPayment).not.toHaveBeenCalled();
          await act(async () => {
            finishStartupLearning?.();
            finishStartupPayment?.();
          });
        }
        expect(mockRetryPositions).toHaveBeenCalledTimes(2);
        expect(mockRecoverPayment).toHaveBeenCalledTimes(1);
      } finally {
        if (renderer) await act(async () => renderer!.unmount());
        finishStartupLearning?.();
        finishStartupPayment?.();
        subscription.mockRestore();
        AppState.currentState = previousAppState;
      }
      expect(mockStopConnectivity).toHaveBeenCalled();
    },
  );
});
