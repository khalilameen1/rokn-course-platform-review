import {useNavigation, useRoute} from '@react-navigation/native';
import type {RouteProp} from '@react-navigation/native';
import type {RootNavigation} from '../../navigation/types';
import React, {useCallback, useEffect, useReducer, useRef} from 'react';
import {Alert} from 'react-native';
import {useDispatch, useSelector} from 'react-redux';
import {
  extractApiToken,
  getCurrentAccountStorageScope,
} from '../../services/accountStorage';
import {LogOut, saveLoginData} from '../../store/reducers/auth';
import {
  signInWithSocialProvider,
  onDeviceSocialAuthMethodsChanged,
  getSocialAuthMethods,
} from '../../services/socialAuth';
import type {
  SocialAuthMethods,
  SocialProvider,
} from '../../services/socialAuth';
import {
  socialAuthFailureCode,
  socialAuthMessage,
} from '../../services/socialAuthErrors';
import {
  assertSecureSessionStorageAvailable,
  deletePendingSocialAuthAttempt,
  loadPendingSocialAuthAttempt,
  peekSecureSession,
} from '../../services/secureSession';
import {reportClientError} from '../../services/operationalTelemetry';
import type {LoginRouteParams} from '../../navigation/types';
import type {RootState} from '../../store/store';
import {
  resumeCompleteGuestAccountMigration,
  stageGuestAccountMigration,
} from '../../services/guestAccountMigration';
import {
  acknowledgePendingLoginReturnTo,
  claimPendingLoginReturnTo,
  clearPendingLoginReturnTo,
  loginReturnResetState,
  savePendingLoginReturnTo,
} from '../../navigation/authReturn';
import {cleanUnicodeText} from '../../utils/unicodeText';
import {formatAuthoredDisplayText} from '../../constants/arabicFormatting';
import {serverNowMs} from '../../utils/serverClock';
import {settleWithin} from '../../utils/settleWithin';
import {openPublicContact} from '../../services/openPublicContact';
import SocialAuthView from './SocialAuthView';

type LoginRoute = RouteProp<{Login: LoginRouteParams}, 'Login'>;
type LoginAttempt = {
  phase:
    | 'preparing'
    | 'provider_started'
    | 'failed'
    | 'resuming'
    | 'committed'
    | 'retired';
  returnReceipt?: string;
};

type AuthFlowState =
  | {phase: 'discovering'; methods: null; provider: null}
  | {
      phase: 'discovery_failed';
      methods: null;
      provider: null;
      failureCode: string;
    }
  | {phase: 'ready'; methods: SocialAuthMethods; provider: null}
  | {
      phase: 'authorizing';
      methods: SocialAuthMethods;
      provider: SocialProvider;
    };

type AuthFlowEvent =
  | {type: 'discover'}
  | {type: 'discovered'; methods: SocialAuthMethods}
  | {type: 'discovery_failed'; failureCode: string}
  | {type: 'authorize'; provider: SocialProvider}
  | {type: 'authorization_finished'};

const authFlowReducer = (
  state: AuthFlowState,
  event: AuthFlowEvent,
): AuthFlowState => {
  switch (event.type) {
    case 'discover':
      return {phase: 'discovering', methods: null, provider: null};
    case 'discovered':
      return {phase: 'ready', methods: event.methods, provider: null};
    case 'discovery_failed':
      return {
        phase: 'discovery_failed',
        methods: null,
        provider: null,
        failureCode: event.failureCode,
      };
    case 'authorize':
      return state.phase === 'ready' &&
        state.methods.providers.includes(event.provider)
        ? {
            phase: 'authorizing',
            methods: state.methods,
            provider: event.provider,
          }
        : state;
    case 'authorization_finished':
      return state.phase === 'authorizing'
        ? {phase: 'ready', methods: state.methods, provider: null}
        : state;
  }
};

export default function SocialAuthShell() {
  const navigation = useNavigation<RootNavigation>();
  const route = useRoute<LoginRoute>();
  const dispatch = useDispatch();
  const currentSession = useSelector((state: RootState) => state.auth.userData);
  const [authFlow, sendAuthFlow] = useReducer(authFlowReducer, {
    phase: 'discovering',
    methods: null,
    provider: null,
  });
  const authMethods = authFlow.methods;
  const loading = authFlow.phase === 'authorizing' ? authFlow.provider : null;
  const authMethodsGenerationRef = useRef(0);
  const deferredDiscoveryRef = useRef<AuthFlowEvent | null>(null);
  const authMethodsRequestRef = useRef<Promise<SocialAuthMethods> | null>(null);
  const authIntentGenerationRef = useRef(0);
  const authAttemptInFlightRef = useRef<LoginAttempt | null>(null);
  const journeyAttemptRef = useRef<LoginAttempt | null>(null);
  const mountedRef = useRef(true);
  const focusedRef = useRef(true);
  const dismissingRef = useRef(false);

  const retirePreparation = useCallback(() => {
    authIntentGenerationRef.current += 1;
    const attempt = journeyAttemptRef.current;
    if (attempt?.phase === 'preparing' || attempt?.phase === 'failed') {
      attempt.phase = 'retired';
      if (attempt.returnReceipt) {
        void acknowledgePendingLoginReturnTo(attempt.returnReceipt).catch(
          () => undefined,
        );
      }
    }
  }, []);

  const loadAuthMethods = useCallback(async () => {
    const generation = ++authMethodsGenerationRef.current;
    sendAuthFlow({type: 'discover'});
    const request = authMethodsRequestRef.current ?? getSocialAuthMethods();
    authMethodsRequestRef.current = request;
    try {
      const methods = await request;
      if (generation === authMethodsGenerationRef.current) {
        sendAuthFlow({type: 'discovered', methods});
      }
      return methods;
    } catch (error) {
      if (generation === authMethodsGenerationRef.current) {
        sendAuthFlow({
          type: 'discovery_failed',
          failureCode: socialAuthFailureCode(error),
        });
      }
      throw error;
    } finally {
      if (authMethodsRequestRef.current === request) {
        authMethodsRequestRef.current = null;
      }
    }
  }, []);

  const finishExistingSessionNavigation = () => {
    navigation.reset(
      loginReturnResetState(route.params?.returnTo, 'authenticated'),
    );
    void clearPendingLoginReturnTo().catch(() => undefined);
  };

  const adoptExistingSession = () => {
    const snapshot = peekSecureSession();
    // Once secure storage has resolved, Redux cannot revive its old account.
    const session =
      snapshot.ready || extractApiToken(snapshot.session)
        ? snapshot.session
        : currentSession;
    if (!extractApiToken(session)) return false;
    dispatch(saveLoginData(session));
    finishExistingSessionNavigation();
    return true;
  };

  useEffect(() => {
    mountedRef.current = true;
    const unsubscribe = onDeviceSocialAuthMethodsChanged(live => {
      const generation = ++authMethodsGenerationRef.current;
      const apply = (event: AuthFlowEvent) => {
        if (generation !== authMethodsGenerationRef.current) return;
        if (authAttemptInFlightRef.current)
          deferredDiscoveryRef.current = event;
        else sendAuthFlow(event);
      };
      void live.then(
        methods => apply({type: 'discovered', methods}),
        error =>
          apply({
            type: 'discovery_failed',
            failureCode: socialAuthFailureCode(error),
          }),
      );
    });
    void loadAuthMethods().catch(() => undefined);
    return () => {
      unsubscribe();
      deferredDiscoveryRef.current = null;
      mountedRef.current = false;
      authMethodsGenerationRef.current += 1;
      retirePreparation();
    };
  }, [loadAuthMethods, retirePreparation]);

  useEffect(() => {
    const blur = navigation.addListener('blur', () => {
      focusedRef.current = false;
      retirePreparation();
    });
    const focus = navigation.addListener('focus', () => {
      focusedRef.current = true;
    });
    return () => {
      blur();
      focus();
    };
  }, [navigation, retirePreparation]);

  useEffect(
    () =>
      navigation.addListener('beforeRemove', () => {
        retirePreparation();
        // Only a window that has actually opened owns credential completion.
        // Preparation still belongs to this screen and retires on departure.
        if (authAttemptInFlightRef.current?.phase === 'provider_started') {
          return;
        }
        if (
          extractApiToken(currentSession) ||
          extractApiToken(peekSecureSession().session)
        ) {
          return;
        }
        // Explicit Back also abandons a recoverable browser wait that has not
        // committed a session. Merely opening Terms (blur) does not do so.
        const journey = journeyAttemptRef.current;
        if (journey?.phase === 'resuming') {
          journey.phase = 'retired';
          if (journey.returnReceipt) {
            void acknowledgePendingLoginReturnTo(journey.returnReceipt).catch(
              () => undefined,
            );
          }
        }
        // Back means the learner abandoned this login journey. Retaining its
        // route reopened Login on the next cold start, while retaining its
        // encrypted provider attempt allowed a late Android callback to sign
        // in after the learner had explicitly left the screen.
        const abandonedAt = serverNowMs();
        void claimPendingLoginReturnTo()
          .then(claim =>
            claim && claim.createdAt < abandonedAt
              ? acknowledgePendingLoginReturnTo(claim.receipt)
              : false,
          )
          .catch(() => undefined);
        void loadPendingSocialAuthAttempt()
          .then(pending => {
            const startedAt = Date.parse(pending?.startedAt || '');
            return pending &&
              (pending.purpose ?? 'login') === 'login' &&
              Number.isFinite(startedAt) &&
              startedAt < abandonedAt
              ? deletePendingSocialAuthAttempt(pending)
              : false;
          })
          .catch(() => undefined);
      }),
    [currentSession, navigation, retirePreparation],
  );

  const continueWith = async (provider: SocialProvider) => {
    if (
      dismissingRef.current ||
      !focusedRef.current ||
      authAttemptInFlightRef.current ||
      authFlow.phase !== 'ready' ||
      !authFlow.methods.providers.includes(provider)
    ) {
      return;
    }
    // Switching identities must pass through logout so push bindings, pending
    // writes and account-scoped caches are closed under their original owner.
    if (adoptExistingSession()) return;
    const intentGeneration = ++authIntentGenerationRef.current;
    const stillOwnsIntent = () =>
      mountedRef.current &&
      focusedRef.current &&
      intentGeneration === authIntentGenerationRef.current;
    const attempt: LoginAttempt = {phase: 'preparing'};
    const canStart = () => attempt.phase === 'preparing' && stillOwnsIntent();
    const canPersistJourney = () =>
      attempt.phase === 'provider_started' ||
      attempt.phase === 'committed' ||
      attempt.phase === 'resuming' ||
      ((attempt.phase === 'preparing' || attempt.phase === 'failed') &&
        stillOwnsIntent());
    authAttemptInFlightRef.current = attempt;
    journeyAttemptRef.current = attempt;
    sendAuthFlow({type: 'authorize', provider});
    try {
      const canPersistSession = await settleWithin(
        assertSecureSessionStorageAvailable().then(() => true),
        false,
        3_000,
      );
      if (!canStart()) return;
      if (!canPersistSession) {
        throw new Error('SESSION_STORAGE_UNAVAILABLE_DEADLINE');
      }
      // These two records preserve the interrupted guest journey, but neither
      // is part of the OAuth credential. A full AsyncStorage database must not
      // prevent a session that SecureStore can safely persist.
      const prepareGuestJourney = Promise.allSettled([
        savePendingLoginReturnTo(
          route.params?.returnTo,
          'login',
          canPersistJourney,
        ).then(receipt => {
          attempt.returnReceipt = receipt;
          if (receipt && !canPersistJourney()) {
            return acknowledgePendingLoginReturnTo(receipt);
          }
        }),
        getCurrentAccountStorageScope().then(scope =>
          canPersistJourney() ? stageGuestAccountMigration(scope) : undefined,
        ),
      ]).then(() => undefined);
      await settleWithin(prepareGuestJourney, undefined, 600);
      if (!canStart()) return;
      const authenticatedSession = await signInWithSocialProvider(
        provider,
        authFlow.methods,
        {
          canStart,
          onProviderStarted: () => {
            attempt.phase = 'provider_started';
          },
        },
      );
      const committedSession = peekSecureSession().session;
      if (
        extractApiToken(committedSession) !==
        extractApiToken(authenticatedSession)
      ) {
        throw new Error('SESSION_STORAGE_UNAVAILABLE');
      }
      // Secure storage is the credential commit. Once it succeeds, Redux must
      // adopt that exact session even if the Login screen was replaced while
      // the provider callback was finishing. Dropping the local adoption here
      // left the app visibly logged out until the next cold start.
      attempt.phase = 'committed';
      dispatch(saveLoginData(committedSession));
      void resumeCompleteGuestAccountMigration().catch(() => undefined);
      // Redux changes the navigator key from guest to this account. Keep the
      // durable return until the new navigator has mounted and acknowledged
      // its exact envelope. The navigator is the only owner of the return;
      // resetting here as well caused a visible double navigation and could
      // retire the route before the account-owned stack mounted.
    } catch (error) {
      const code = socialAuthFailureCode(error);
      if (code === 'LOGIN_CANCELLED') {
        attempt.phase = 'retired';
      } else {
        attempt.phase = code === 'LOGIN_RESUMING' ? 'resuming' : 'failed';
      }
      if (!canPersistJourney()) {
        if (attempt.returnReceipt) {
          await acknowledgePendingLoginReturnTo(attempt.returnReceipt).catch(
            () => undefined,
          );
        }
      }
      if (!stillOwnsIntent()) return;
      if (code !== 'LOGIN_CANCELLED' && code !== 'LOGIN_RESUMING') {
        void reportClientError(new Error(code), {
          source: `auth.${provider}`,
        });
      }
      const message = socialAuthMessage(code);
      if (message)
        Alert.alert('تعذّر تسجيل الدخول', message, [
          {text: 'إغلاق', style: 'cancel'},
          {text: 'تواصل معنا', onPress: openPublicContact},
        ]);
    } finally {
      if (authAttemptInFlightRef.current === attempt) {
        authAttemptInFlightRef.current = null;
        if (mountedRef.current) {
          sendAuthFlow(
            deferredDiscoveryRef.current ?? {type: 'authorization_finished'},
          );
          deferredDiscoveryRef.current = null;
        }
      }
    }
  };

  const retryAuthMethods = async () => {
    await loadAuthMethods().catch(() => undefined);
  };

  const enterFreePreview = async () => {
    if (authAttemptInFlightRef.current || dismissingRef.current) return;
    dismissingRef.current = true;
    authIntentGenerationRef.current += 1;
    authAttemptInFlightRef.current = null;
    sendAuthFlow({type: 'authorization_finished'});
    if (adoptExistingSession()) return;
    // Guest browsing never mutates the secure account store. Deleting a
    // keychain session here raced a late cold-start restore and could log out
    // an existing learner merely for backing out of the Login screen.
    const cleanupAbandonedLogin = Promise.allSettled([
      deletePendingSocialAuthAttempt(),
      clearPendingLoginReturnTo(),
    ]).then(() => undefined);
    await settleWithin(cleanupAbandonedLogin, undefined, 600);
    // Cold-start restore can finish while the abandoned attempt is removed.
    if (adoptExistingSession()) return;
    dispatch(LogOut());
    if (navigation.canGoBack()) {
      // Closing a sheet must reveal the same mounted page and scroll position.
      navigation.goBack();
    } else {
      navigation.reset(loginReturnResetState(route.params?.returnTo, 'guest'));
    }
  };

  const recommendedProvider = authMethods?.recommendedProvider;
  const recommendationText = authMethods?.recommendationText
    ? formatAuthoredDisplayText(
        cleanUnicodeText(authMethods.recommendationText),
      )
    : null;
  const providerOrder = [
    ...(recommendedProvider ? [recommendedProvider] : []),
    ...(authMethods?.providers ?? []),
  ].filter((value, index, list) => value && list.indexOf(value) === index);
  const orderedProviderIds = providerOrder.filter(provider =>
    authMethods?.providers.includes(provider),
  );

  return (
    <SocialAuthView
      failureCode={
        authFlow.phase === 'discovery_failed' ? authFlow.failureCode : undefined
      }
      loading={loading}
      methods={authMethods}
      onContinue={provider => void continueWith(provider)}
      onExplore={() => void enterFreePreview()}
      onOpenPrivacy={() => navigation.navigate('PrivacyPolicy')}
      onOpenTerms={() => navigation.navigate('TermsOfUse')}
      onRetry={() => void retryAuthMethods()}
      orderedProviderIds={orderedProviderIds}
      phase={authFlow.phase}
      recommendationText={recommendationText}
      recommendedProvider={recommendedProvider}
    />
  );
}
