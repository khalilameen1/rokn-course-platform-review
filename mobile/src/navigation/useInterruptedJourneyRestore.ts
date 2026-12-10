import {CommonActions} from '@react-navigation/native';
import React from 'react';
import {useSelector} from 'react-redux';

import {setNotificationNavigationReady} from '../services/pushNotificationNavigation';
import {sessionIdentityKey} from '../services/secureSession';
import type {RootState} from '../store/store';
import {
  acknowledgePendingLoginReturnTo,
  claimPendingLoginReturnTo,
  loginReturnResetState,
  safeLoginReturnToFromRoute,
  shouldPreserveVisibleJourneyAcrossSessionChange,
} from './authReturn';
import {
  acknowledgePendingCheckoutReturn,
  claimPendingCheckoutReturn,
} from './checkoutReturn';
import {parseRoknDestination} from './deepLinks';
import {settleWithin} from '../utils/settleWithin';
import {serverNowMs} from '../utils/serverClock';

import {resumeCourseCheckout} from '../services/api/courseCheckout';
import {externalNavigationVersion} from './externalNavigationTap';

import {navigationRef} from './rootNavigation';
import {rootResetState} from './rootRoutes';
import {
  getInitialAppUrl,
  isRoknNavigationReady,
  resetRoknLinking,
} from './roknLinking';

const navigationDeadline = <T>(operation: Promise<T>, fallback: T) =>
  settleWithin(operation, fallback, 1_500);

export const useInterruptedJourneyRestore = () => {
  const isLogin = useSelector((state: RootState) => state.auth.isLogin);
  const sessionData = useSelector((state: RootState) => state.auth.userData);
  const sessionKey = isLogin ? sessionIdentityKey(sessionData) : 'guest';
  const restoreFlightRef = React.useRef<{
    sessionKey: string;
    promise: Promise<boolean>;
  } | null>(null);
  const currentSessionKeyRef = React.useRef(sessionKey);
  currentSessionKeyRef.current = sessionKey;
  const previousSessionKeyRef = React.useRef(sessionKey);
  const passiveSessionReturnRef =
    React.useRef<ReturnType<typeof safeLoginReturnToFromRoute>>(undefined);

  if (previousSessionKeyRef.current !== sessionKey) {
    const previousSessionKey = previousSessionKeyRef.current;
    passiveSessionReturnRef.current =
      shouldPreserveVisibleJourneyAcrossSessionChange(
        previousSessionKey,
        sessionKey,
      ) && navigationRef.isReady()
        ? safeLoginReturnToFromRoute(navigationRef.getCurrentRoute())
        : undefined;
    previousSessionKeyRef.current = sessionKey;
  }

  React.useEffect(() => {
    resetRoknLinking();
    setNotificationNavigationReady(false);
    return () => {
      resetRoknLinking();
      setNotificationNavigationReady(false);
    };
  }, []);

  const restoreInterruptedJourney = React.useCallback(
    async (operationSessionKey: string) => {
      const startedAt = serverNowMs();

      const startingTap = externalNavigationVersion();
      const newerTap = () => externalNavigationVersion() !== startingTap;

      const initialUrl = await navigationDeadline(getInitialAppUrl(), null);
      if (currentSessionKeyRef.current !== operationSessionKey) return false;

      if (!isRoknNavigationReady() && parseRoknDestination(initialUrl)) {
        const staleLogin = await navigationDeadline(
          claimPendingLoginReturnTo(),
          undefined,
        );
        if (currentSessionKeyRef.current !== operationSessionKey) return false;
        if (staleLogin && staleLogin.createdAt < startedAt) {
          await acknowledgePendingLoginReturnTo(staleLogin.receipt).catch(
            () => undefined,
          );
        }
        if (isLogin) {
          const staleCheckoutClaim = await navigationDeadline(
            claimPendingCheckoutReturn(),
            undefined,
          );
          if (
            currentSessionKeyRef.current === operationSessionKey &&
            staleCheckoutClaim &&
            staleCheckoutClaim.createdAt < startedAt
          ) {
            await acknowledgePendingCheckoutReturn(staleCheckoutClaim).catch(
              () => undefined,
            );
          }
        }
        return false;
      }

      const loginClaim = await navigationDeadline(
        claimPendingLoginReturnTo(),
        undefined,
      );
      if (currentSessionKeyRef.current !== operationSessionKey) return false;

      if (loginClaim && navigationRef.isReady()) {
        if (newerTap()) {
          if (loginClaim.createdAt < startedAt) {
            await acknowledgePendingLoginReturnTo(loginClaim.receipt).catch(
              () => undefined,
            );
          }
          return false;
        }

        const returnTo = loginClaim.returnTo;
        navigationRef.dispatch(
          CommonActions.reset(
            isLogin
              ? loginReturnResetState(returnTo, 'authenticated')
              : rootResetState(
                  {name: 'Home'},
                  {name: 'Login', params: {returnTo}},
                ),
          ),
        );
        if (isLogin) {
          await acknowledgePendingLoginReturnTo(loginClaim.receipt).catch(
            () => undefined,
          );
        }
        return true;
      }

      if (!isLogin || !navigationRef.isReady()) return false;
      const checkoutClaim = await navigationDeadline(
        claimPendingCheckoutReturn(),
        undefined,
      );
      if (
        currentSessionKeyRef.current !== operationSessionKey ||
        !checkoutClaim ||
        !navigationRef.isReady()
      ) {
        return false;
      }

      if (newerTap()) {
        // A slow read can return a receipt written from the newly opened screen.
        if (checkoutClaim.createdAt < startedAt) {
          await acknowledgePendingCheckoutReturn(checkoutClaim).catch(
            () => undefined,
          );
        }
        return false;
      }

      // Session adoption keeps the course the learner already opened as a guest.
      if (passiveSessionReturnRef.current) {
        await acknowledgePendingCheckoutReturn(checkoutClaim).catch(
          () => undefined,
        );
        return false;
      }

      let returnTo = checkoutClaim.returnTo;
      if (checkoutClaim.checkoutId && returnTo.name === 'CourseDetails') {
        const checkout = await navigationDeadline(resumeCourseCheckout(checkoutClaim.checkoutId), null);
        if (currentSessionKeyRef.current !== operationSessionKey) return false;
        if (newerTap()) {
          if (checkoutClaim.createdAt < startedAt) await acknowledgePendingCheckoutReturn(checkoutClaim).catch(() => undefined);
          return false;
        }
        if (checkout && String(checkout.courseId) === String(returnTo.params.courseId) &&
          ['completed', 'cancelled', 'expired'].includes(checkout.status)) {
          returnTo = {name: 'CourseDetails', params: {courseId: checkout.courseId}};
        }
      }
      navigationRef.dispatch(CommonActions.reset(rootResetState(returnTo)));
      await acknowledgePendingCheckoutReturn(checkoutClaim).catch(
        () => undefined,
      );
      return true;
    },
    [isLogin],
  );

  const run = React.useCallback(() => {
    const operationSessionKey = sessionKey;
    if (restoreFlightRef.current?.sessionKey === operationSessionKey) {
      return restoreFlightRef.current.promise;
    }
    const flight = restoreInterruptedJourney(operationSessionKey).finally(
      () => {
        if (restoreFlightRef.current?.promise === flight) {
          restoreFlightRef.current = null;
        }
      },
    );
    restoreFlightRef.current = {
      sessionKey: operationSessionKey,
      promise: flight,
    };
    return flight;
  }, [restoreInterruptedJourney, sessionKey]);

  React.useEffect(() => {
    if (!isLogin || !navigationRef.isReady()) return;
    const operationSessionKey = sessionKey;
    const passiveReturn = passiveSessionReturnRef.current;
    const startingTap = externalNavigationVersion();

    void run().then(restored => {
      if (currentSessionKeyRef.current !== operationSessionKey) return;
      if (externalNavigationVersion() !== startingTap) {
        if (passiveSessionReturnRef.current === passiveReturn)
          passiveSessionReturnRef.current = undefined;
        return;
      }
      if (
        !restored &&
        passiveReturn &&
        passiveSessionReturnRef.current === passiveReturn &&
        navigationRef.isReady()
      ) {
        navigationRef.dispatch(
          CommonActions.reset(
            loginReturnResetState(passiveReturn, 'authenticated'),
          ),
        );
      }
      // Remounting Stacks under the same NavigationContainer can rehydrate
      // its current Login route. A plain Google login has no durable return,
      // so explicitly leave Login after the session has been adopted.
      const currentRoute = navigationRef.isReady()
        ? navigationRef.getCurrentRoute()
        : undefined;
      if (!restored && !passiveReturn && currentRoute?.name === 'Login') {
        navigationRef.dispatch(
          CommonActions.reset(
            loginReturnResetState(
              (currentRoute.params as {returnTo?: unknown} | undefined)
                ?.returnTo,
              'authenticated',
            ),
          ),
        );
      }
      if (passiveSessionReturnRef.current === passiveReturn) {
        passiveSessionReturnRef.current = undefined;
      }
    });
  }, [isLogin, run, sessionKey]);

  return {run, sessionKey};
};
