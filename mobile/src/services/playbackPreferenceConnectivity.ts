import {onlineManager} from '@tanstack/react-query';
import debounce from 'lodash/debounce';
import {AppState} from 'react-native';

/** NetInfo reports several states while Wi-Fi and cellular hand over. */
export const CONNECTIVITY_RECOVERY_DEBOUNCE_MS = 1_500;

// Startup and foreground replays are handled separately by the app lifecycle.
export const subscribeToConnectivityRecovery = (
  onRestored: () => void,
  {debounceMs = CONNECTIVITY_RECOVERY_DEBOUNCE_MS}: {debounceMs?: number} = {},
) => {
  const resume = debounce(() => {
    if (AppState.currentState === 'active') onRestored();
  }, debounceMs);
  const unsubscribe = onlineManager.subscribe(online => {
    if (online) resume();
    else resume.cancel();
  });
  return () => {
    unsubscribe();
    resume.cancel();
  };
};
