import {useCallback, useEffect, useRef, useState} from 'react';
import {
  checkAppUpdatePolicy,
  dismissAppUpdate,
  shouldPresentAppUpdate,
} from '../../services/appVersionCheck';
import {AppState} from 'react-native';
import {subscribeToConnectivityRecovery} from '../../services/playbackPreferenceConnectivity';
import type {AppUpdateNotice} from '../../services/appVersionPolicy';

const monotonicNow = () => {
  const value = globalThis.performance?.now?.();
  return Number.isFinite(value) ? Number(value) : Date.now();
};

export const useAppUpdateNotice = () => {
  const [notice, setNotice] = useState<AppUpdateNotice | null>(null);
  const lastCheckAt = useRef(Number.NEGATIVE_INFINITY);
  useEffect(() => {
    let active = true;
    let checking = false;
    let retryOnFailure = false;

    const refresh = async () => {
      if (!active || monotonicNow() - lastCheckAt.current < 15 * 60 * 1000)
        return;
      if (checking) {
        // The connection can recover before the offline request finishes.
        retryOnFailure = true;
        return;
      }
      checking = true;
      try {
        do {
          retryOnFailure = false;
          const result = await checkAppUpdatePolicy();
          if (!active) return;
          if (result.authoritative) {
            lastCheckAt.current = monotonicNow();
            const next =
              result.notice && (await shouldPresentAppUpdate(result.notice))
                ? result.notice
                : null;
            if (active) setNotice(next);
            return;
          }
        } while (retryOnFailure);
      } finally {
        checking = false;
      }
    };

    void refresh();
    const unsubscribe = subscribeToConnectivityRecovery(() => void refresh());
    const subscription = AppState.addEventListener('change', state => {
      if (state === 'active') void refresh();
    });
    return () => {
      active = false;
      unsubscribe();
      subscription.remove();
    };
  }, []);

  const dismiss = useCallback(() => {
    const current = notice;
    setNotice(null);
    if (current?.isBlocking) lastCheckAt.current = Number.NEGATIVE_INFINITY;
    else if (current) void dismissAppUpdate(current);
  }, [notice]);

  return {notice, dismiss};
};
