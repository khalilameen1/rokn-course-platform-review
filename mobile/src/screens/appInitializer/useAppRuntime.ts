import {useEffect} from 'react';
import {AppState, Linking, Platform} from 'react-native';
import {extractUserProfile, sessionIdentityKey} from '../../services/accountStorage';
import {
  abandonPendingSecureSessionRestore,
  extractApiToken,
  restoreSecureAuthState,
} from '../../services/secureSession';
import {
  flushPendingNotificationNavigation,
  subscribeToPushResponses,
} from '../../services/pushNotificationNavigation';
import {prepareNotificationChannels} from '../../services/notificationPresentation';
import {
  reconcilePushRegistration,
  subscribeToPushTokenRefresh,
} from '../../services/pushDeviceRegistration';
import {
  retryPendingPlaybackPositions,
  retryPendingProjectSubmissions,
  retryPendingSectionCompletions,
} from '../../components/VideoPlayer/courseLearningApi';
import {CAN_START_NATIVE_CHECKOUT} from '../../constants/distribution';
import {reconcilePendingCoinCheckout} from '../../services/coinCheckout';
import {flushSessionRevocations} from '../../services/nativeSessionRefresh';
import {flushProductEvents} from '../../services/productAnalytics';
import {flushPendingAccountWrites} from '../../services/pendingAccountWrites';
import {subscribeToConnectivityRecovery} from '../../services/playbackPreferenceConnectivity';
import {flushOperationalTelemetry} from '../../services/operationalTelemetry';
import {replayPendingPortfolioMediaUploads} from '../../services/portfolioMediaDelivery';
import {isTransientAvailabilityFailure} from '../../services/networkExperience';
import {setSentryUserId} from '../../services/sentryTelemetry';
import {androidAuthSessionOwnsCallback} from '../../services/androidAuthSession';
import {resumeCompleteGuestAccountMigration} from '../../services/guestAccountMigration';

type RuntimeInput = {
  sessionReady: boolean;
  storedUser: unknown;
  refreshUpdateNotice: (force?: boolean) => Promise<void>;
  adoptAuthenticatedSession: (session: unknown) => Promise<boolean>;
  resumePendingAuthentication: (url?: string | null) => Promise<void>;
};

export const useAppRuntime = ({
  sessionReady,
  storedUser,
  refreshUpdateNotice,
  adoptAuthenticatedSession,
  resumePendingAuthentication,
}: RuntimeInput) => {
  const hasSession = Boolean(extractApiToken(storedUser));
  const accountKey = hasSession ? sessionIdentityKey(storedUser) : 'guest';

  useEffect(() => {
    void prepareNotificationChannels().catch(() => undefined);
  }, []);

  useEffect(() => {
    if (!sessionReady) return undefined;
    const unsubscribeResponses = subscribeToPushResponses();
    const unsubscribeTokenRefresh = subscribeToPushTokenRefresh();
    return () => {
      unsubscribeResponses();
      unsubscribeTokenRefresh();
    };
  }, [sessionReady]);

  useEffect(() => {
    if (!sessionReady) return;
    void refreshUpdateNotice(true);
  }, [refreshUpdateNotice, sessionReady]);

  useEffect(() => {
    if (!sessionReady) return;
    void reconcilePushRegistration();
    void flushPendingNotificationNavigation().catch(() => undefined);
    void flushPendingAccountWrites().catch(() => undefined);
  }, [sessionReady, storedUser]);

  useEffect(() => {
    const profile = hasSession ? extractUserProfile(storedUser) : null;
    setSentryUserId(profile?.id ?? profile?.user_id ?? null);
  }, [hasSession, storedUser]);

  useEffect(() => {
    if (!sessionReady || !hasSession) return;
    void replayPendingPortfolioMediaUploads().catch(() => undefined);
  }, [accountKey, hasSession, sessionReady]);

  useEffect(() => {
    if (!sessionReady) return undefined;
    let active = true;
    let learningFlight: Promise<unknown> | null = null;
    let learningReplayPending = false;
    let sessionFlight: Promise<void> | null = null;
    let storeFlight: Promise<void> | null = null;
    let storeReplayPending = false;
    let storeTimer: ReturnType<typeof setTimeout> | null = null;
    let storeAttempt = 0;
    let lastLearningAt = 0;
    let wasBackgrounded = AppState.currentState === 'background';

    const reconcileLearning = (force = false) => {
      if (!active) return;
      if (learningFlight) {
        learningReplayPending ||= force;
        return;
      }
      const now = Date.now();
      if (!force && !learningReplayPending && now - lastLearningAt < 60_000)
        return;
      learningReplayPending = false;
      lastLearningAt = now;
      learningFlight = Promise.allSettled([
        retryPendingProjectSubmissions(),
        retryPendingPlaybackPositions().then(retryPendingSectionCompletions),
      ]).finally(() => {
        learningFlight = null;
        if (learningReplayPending && AppState.currentState === 'active') {
          reconcileLearning(true);
        }
      });
    };

    const clearStoreTimer = () => {
      if (storeTimer) clearTimeout(storeTimer);
      storeTimer = null;
    };

    const reconcileStore = (force = false) => {
      if (!active || !hasSession) return;
      if (force) {
        clearStoreTimer();
        storeAttempt = 0;
      }
      if (storeFlight) {
        storeReplayPending ||= force;
        return;
      }
      storeReplayPending = false;
      const external = reconcilePendingCoinCheckout();
      const native = CAN_START_NATIVE_CHECKOUT
        ? import('../../services/nativeStoreBilling').then(store =>
            store.reconcileNativeStorePurchases(),
          )
        : Promise.resolve(null);
      storeFlight = Promise.allSettled([external, native])
        .then(results => {
          if (!active || storeReplayPending) return;
          const pending = results.some(
            result =>
              result.status === 'fulfilled' && Boolean(result.value?.pending),
          );
          const retryableFailure = results.some(
            result =>
              result.status === 'rejected' &&
              isTransientAvailabilityFailure(result.reason),
          );
          clearStoreTimer();
          if (
            (!pending && !retryableFailure) ||
            AppState.currentState !== 'active'
          ) {
            storeAttempt = 0;
            return;
          }
          const delays = [4_000, 10_000, 20_000, 40_000, 60_000];
          if (storeAttempt >= delays.length) return;
          storeTimer = setTimeout(() => {
            storeTimer = null;
            reconcileStore();
          }, delays[storeAttempt++]);
        })
        .finally(() => {
          storeFlight = null;
          if (storeReplayPending && AppState.currentState === 'active') {
            reconcileStore(true);
          }
        });
    };

    const restoreAfterUnlock = () => {
      if (hasSession || sessionFlight) return;
      abandonPendingSecureSessionRestore();
      sessionFlight = (async () => {
        const result = await restoreSecureAuthState();
        if (result.isAuthenticated) {
          if (
            active &&
            (await adoptAuthenticatedSession(result.session)) &&
            active
          ) {
            void resumeCompleteGuestAccountMigration().catch(() => undefined);
          }
          return;
        }
        // A durable account always wins over an abandoned provider attempt.
        // Resume OAuth only after the secure store has confirmed this device
        // is still a guest, so a stale callback cannot switch an account.
        await resumePendingAuthentication();
      })()
        .catch(() => undefined)
        .finally(() => {
          sessionFlight = null;
        });
    };

    const resumePendingWork = ({
      networkRestored = false,
      returnedFromBackground = false,
    }: {networkRestored?: boolean; returnedFromBackground?: boolean}) => {
      if (!active) return;
      const forceReplay = networkRestored || returnedFromBackground;
      reconcileLearning(forceReplay);
      reconcileStore(forceReplay);
      void flushSessionRevocations().catch(() => undefined);
      if (hasSession) {
        void replayPendingPortfolioMediaUploads().catch(() => undefined);
      }
      void flushProductEvents().catch(() => undefined);
      void flushOperationalTelemetry().catch(() => undefined);
      void flushPendingAccountWrites().catch(() => undefined);
    };

    const authLinkSubscription =
      Platform.OS === 'android' && !hasSession
        ? Linking.addEventListener('url', ({url}) => {
            if (androidAuthSessionOwnsCallback(url)) return;
            void resumePendingAuthentication(url);
          })
        : null;

    reconcileLearning(true);
    reconcileStore();
    if (sessionReady) void flushSessionRevocations().catch(() => undefined);
    // Offline intents also replay when the network returns while the app stays
    // open, not only on the next foreground (TanStack Query onlineManager
    // model; debounced inside the subscription). Each flush is single-flight.
    const unsubscribeConnectivity = subscribeToConnectivityRecovery(() =>
      resumePendingWork({networkRestored: true}),
    );
    const appStateSubscription = AppState.addEventListener('change', state => {
      if (state === 'background') wasBackgrounded = true;
      if (state !== 'active') {
        clearStoreTimer();
        return;
      }
      const returnedFromBackground = wasBackgrounded;
      wasBackgrounded = false;
      // iOS can miss the connectivity transition while suspended. Replay
      // pending learning work on a real background return even within a minute.
      resumePendingWork({returnedFromBackground});
      void reconcilePushRegistration();
      void refreshUpdateNotice();
      void flushPendingNotificationNavigation().catch(() => undefined);
      restoreAfterUnlock();
    });

    return () => {
      active = false;
      clearStoreTimer();
      authLinkSubscription?.remove();
      appStateSubscription.remove();
      unsubscribeConnectivity();
    };
  }, [
    accountKey,
    adoptAuthenticatedSession,
    hasSession,
    refreshUpdateNotice,
    resumePendingAuthentication,
    sessionReady,
  ]);
};
