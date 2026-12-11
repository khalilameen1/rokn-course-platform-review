import {useEffect, useRef} from 'react';
import {onlineManager} from '@tanstack/react-query';
import {captureAccountSessionBoundary} from '../../services/accountStorage';
import {claimDailyReward} from '../../services/api/walletEconomy';
import {millisecondsToNextRoknDay, roknCalendarDay} from '../../constants/roknCalendar';
import {serverNowMs} from '../../utils/serverClock';

export const useDailyCheckin = (
  active: boolean,
  identityKey: string | null,
) => {
  const rewardFlightRef = useRef<{
    identityKey: string;
    promise: Promise<void>;
  } | null>(null);
  const rewardAttemptRef = useRef('');

  // Daily credit stays automatic and idempotent. Presentation never grants coins.
  useEffect(() => {
    if (!active || !identityKey) return;
    let current = true;
    let midnight: ReturnType<typeof setTimeout>;
    const scheduleMidnight = () => {
      clearTimeout(midnight);
      midnight = setTimeout(() => {
        scheduleMidnight();
        onEntry();
      }, millisecondsToNextRoknDay(serverNowMs()));
    };
    const claimForCurrentDay = () => {
      if (!current) return;
      const attempt = `${identityKey}:${roknCalendarDay(
        new Date(serverNowMs()),
      )}`;
      if (rewardAttemptRef.current === attempt) return;
      rewardAttemptRef.current = attempt;
      const promise = captureAccountSessionBoundary()
        .then(boundary => claimDailyReward(boundary))
        .then(
          result => {
            if (result?.activityDate && rewardFlightRef.current?.promise === promise) {
              rewardAttemptRef.current = `${identityKey}:${result.activityDate}`;
            }
            if (current) scheduleMidnight();
          },
          () => {
            if (rewardAttemptRef.current === attempt)
              rewardAttemptRef.current = '';
          },
        )
        .finally(() => {
          if (rewardFlightRef.current?.promise === promise)
            rewardFlightRef.current = null;
        });
      rewardFlightRef.current = {identityKey, promise};
    };
    const onEntry = () => {
      const pending = rewardFlightRef.current;
      if (pending?.identityKey === identityKey) {
        // Foreground may have returned on the next Cairo day while this reply
        // was pending. Re-evaluate the day once the shared request settles.
        void pending.promise.then(claimForCurrentDay);
      } else {
        claimForCurrentDay();
      }
    };
    scheduleMidnight();
    onEntry();
    const unsubscribe = onlineManager.subscribe(online => {
      if (online) onEntry();
    });
    return () => {
      clearTimeout(midnight);
      unsubscribe();
      current = false;
    };
  }, [active, identityKey]);
};
