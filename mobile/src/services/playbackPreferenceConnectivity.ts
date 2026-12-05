import {onlineManager} from '@tanstack/react-query';
import {AppState} from 'react-native';

/** NetInfo reports several states while Wi-Fi and cellular hand over. */
export const CONNECTIVITY_RECOVERY_DEBOUNCE_MS = 1_500;

/**
 * Native connectivity recovery for durable offline work (pending account
 * writes, playback preferences, telemetry/analytics outboxes, learning
 * progress). Same model as TanStack Query's React Native `onlineManager`
 * recipe (`onlineManager.subscribe(next => setOnline(!!state.isConnected))`):
 * the state starts online and only an offline -> online edge resumes paused
 * work. Startup and foreground replays stay owned by the app lifecycle.
 *
 * The callback runs once per restored connection, after the network has been
 * stable for `debounceMs`, and only while the app is in the foreground.
 */
export const subscribeToConnectivityRecovery = (
  onRestored: () => void,
  {debounceMs = CONNECTIVITY_RECOVERY_DEBOUNCE_MS}: {debounceMs?: number} = {},
) => {
  let active = true;
  let online = onlineManager.isOnline();
  let timer: ReturnType<typeof setTimeout> | null = null;
  const cancelPending = () => {
    if (timer) clearTimeout(timer);
    timer = null;
  };
  const unsubscribe = onlineManager.subscribe(next => {
    if (!active) return;
    const restored = next && !online;
    online = next;
    if (!next) {
      cancelPending();
      return;
    }
    if (!restored) return;
    cancelPending();
    timer = setTimeout(() => {
      timer = null;
      if (active && online && AppState.currentState === 'active') onRestored();
    }, Math.max(0, debounceMs));
  });
  return () => {
    active = false;
    cancelPending();
    unsubscribe();
  };
};
