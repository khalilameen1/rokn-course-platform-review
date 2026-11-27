import React, {useEffect} from 'react';
import {AppState, type AppStateStatus} from 'react-native';
import TestRenderer, {act} from 'react-test-renderer';

const mockRecoverAttempts = jest.fn();
const mockBoundary = {scope: 'foreground-learner', epoch: 1};
const mockNavigation = {setParams: jest.fn(), dispatch: jest.fn()};

jest.mock('@react-navigation/native', () => {
  const core = jest.requireActual('@react-navigation/core');
  return {
    CommonActions: core.CommonActions,
    createNavigationContainerRef: core.createNavigationContainerRef,
    useIsFocused: () => true,
    useNavigation: () => mockNavigation,
    useRoute: () => ({params: {}}),
  };
});

jest.mock('../src/services/accountStorage', () => ({
  extractUserProfile: () => ({id: 52}),
  sessionIdentityKey: jest.requireActual('../src/services/secureSession')
    .sessionIdentityKey,
  captureAccountSessionBoundary: async () => mockBoundary,
  assertAccountSessionBoundary: jest.fn(),
}));
jest.mock('../src/constants/distribution', () => ({
  DISTRIBUTION_CHANNEL: 'direct',
  CAN_START_EXTERNAL_CHECKOUT: true,
  CAN_START_NATIVE_CHECKOUT: false,
}));
jest.mock('../src/services/secureSession', () => ({
  extractApiToken: () => 'authenticated',
}));
jest.mock('../src/services/coinCheckoutAttemptStore', () => ({
  coinCheckoutOwnerKey: async () => 'foreground-owner',
}));
jest.mock('../src/services/coinCheckoutRecovery', () => ({
  reconcilePendingCoinCheckoutAttempts: (...args: unknown[]) =>
    mockRecoverAttempts(...args),
}));
jest.mock('../src/services/coinCheckoutHttp', () => ({}));
jest.mock('../src/services/coinCheckoutProvider', () => ({}));
jest.mock('../src/services/productFeatures', () => ({}));
jest.mock('../src/navigation/checkoutReturn', () => ({}));
jest.mock('../src/services/notificationPresentation', () => ({
  prepareNotificationChannels: async () => undefined,
}));
jest.mock('../src/services/pushDeviceRegistration', () => ({
  reconcilePushRegistration: async () => undefined,
  subscribeToPushTokenRefresh: () => () => undefined,
}));
jest.mock('../src/services/pushNotificationNavigation', () => ({
  flushPendingNotificationNavigation: async () => undefined,
  subscribeToPushResponses: () => () => undefined,
}));
jest.mock('../src/components/VideoPlayer/courseLearningApi', () => ({
  retryPendingPlaybackPositions: async () => undefined,
  retryPendingProjectSubmissions: async () => undefined,
  retryPendingSectionCompletions: async () => undefined,
}));
jest.mock('../src/services/productAnalytics', () => ({
  flushProductEvents: async () => undefined,
}));
jest.mock('../src/services/pendingAccountWrites', () => ({
  flushPendingAccountWrites: async () => undefined,
}));
jest.mock('../src/services/operationalTelemetry', () => ({
  flushOperationalTelemetry: async () => undefined,
}));
jest.mock('../src/services/portfolioMediaDelivery', () => ({
  replayPendingPortfolioMediaUploads: async () => undefined,
}));
jest.mock('../src/services/sentryTelemetry', () => ({
  setSentryUserId: jest.fn(),
}));
jest.mock('../src/services/androidAuthSession', () => ({}));
jest.mock('../src/services/guestAccountMigration', () => ({}));

import {useAppRuntime} from '../src/screens/appInitializer/useAppRuntime';
import {subscribeWalletSettlements} from '../src/services/walletSettlement';
import {runCoinCheckoutSingleFlight} from '../src/services/coinCheckoutCoordinator';
import type {CoinCheckoutResult} from '../src/services/coinCheckoutTypes';

const runtimeInput = {
  sessionReady: true,
  storedUser: {user: {id: 52}, api_token: 'authenticated'},
  refreshUpdateNotice: async () => undefined,
  adoptAuthenticatedSession: async () => true,
  resumePendingAuthentication: async () => undefined,
};

describe('foreground checkout handoff to runtime recovery', () => {
  it.each([
    ['pending', false],
    ['pending', true],
    ['paid', false],
    ['cancelled', true],
  ] as const)(
    'recovers a sibling after a %s browser return (still pending %s)',
    async (checkoutOutcome, pendingSibling) => {
      const orderRef = `PKG-FOREGROUND-${checkoutOutcome}-${pendingSibling}`;
      jest.useFakeTimers();
      mockRecoverAttempts.mockReset().mockResolvedValue(null);
      mockNavigation.setParams.mockClear();
      mockNavigation.dispatch.mockClear();
      let appStateChanged!: (state: AppStateStatus) => void;
      const subscription = jest
        .spyOn(AppState, 'addEventListener')
        .mockImplementation((_event, listener) => {
          appStateChanged = listener;
          return {remove: jest.fn()};
        });
      const previousAppState = AppState.currentState;
      AppState.currentState = 'active';
      const refreshAfterCurrent = jest.fn(async () => undefined);
      // The production balance readers (Wallet, CourseDetails, the course
      // sheet) all listen to this one settlement channel.
      const Harness = () => {
        useAppRuntime(runtimeInput);
        useEffect(
          () =>
            subscribeWalletSettlements(boundary => {
              if (boundary === mockBoundary) void refreshAfterCurrent();
            }),
          [],
        );
        return null;
      };
      let renderer!: TestRenderer.ReactTestRenderer;
      try {
        await act(async () => {
          renderer = TestRenderer.create(<Harness />);
        });
        expect(mockRecoverAttempts).toHaveBeenCalledTimes(1);
        mockRecoverAttempts.mockClear();

        let finishCheckout!: (result: CoinCheckoutResult) => void;
        const providerCheckout = jest.fn(
          () =>
            new Promise<CoinCheckoutResult>(resolve => {
              finishCheckout = resolve;
            }),
        );
        const checkout = runCoinCheckoutSingleFlight(
          'foreground-owner:1',
          'course-52',
          providerCheckout,
        );
        await act(async () => {
          AppState.currentState = 'background';
          appStateChanged('background');
          AppState.currentState = 'active';
          appStateChanged('active');
        });
        expect(mockRecoverAttempts).not.toHaveBeenCalled();
        mockRecoverAttempts.mockResolvedValueOnce({
          pending: pendingSibling,
          credits: [
            {
              success: true,
              pending: false,
              cancelled: false,
              coinsAdded: 600,
              orderRef,
            },
          ],
        });
        await act(async () => {
          finishCheckout({
            success: checkoutOutcome === 'paid',
            pending: checkoutOutcome === 'pending',
            cancelled: checkoutOutcome === 'cancelled',
            coinsAdded: checkoutOutcome === 'paid' ? 400 : 0,
            orderRef: `PKG-OPEN-CHECKOUT-${checkoutOutcome}`,
          });
          await checkout;
        });
        if (checkoutOutcome === 'pending') {
          expect(refreshAfterCurrent).not.toHaveBeenCalled();
          await act(async () => {
            jest.advanceTimersByTime(4_000);
          });
        }
        expect(mockRecoverAttempts).toHaveBeenCalledTimes(1);
        expect(refreshAfterCurrent).toHaveBeenCalledTimes(1);
        await act(async () => {
          jest.advanceTimersByTime(60_000);
        });
        expect(mockRecoverAttempts).toHaveBeenCalledTimes(
          pendingSibling ? 2 : 1,
        );
        expect(providerCheckout).toHaveBeenCalledTimes(1);
        expect(refreshAfterCurrent).toHaveBeenCalledTimes(1);
        expect(mockNavigation.dispatch).not.toHaveBeenCalled();
        expect(mockNavigation.setParams).not.toHaveBeenCalled();
      } finally {
        if (renderer) await act(async () => renderer.unmount());
        subscription.mockRestore();
        AppState.currentState = previousAppState;
        jest.useRealTimers();
      }
    },
  );
});
