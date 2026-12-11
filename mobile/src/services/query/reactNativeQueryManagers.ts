import NetInfo, {type NetInfoState} from '@react-native-community/netinfo';
import {focusManager, onlineManager} from '@tanstack/react-query';
import {AppState, Platform, type AppStateStatus} from 'react-native';
let playbackConnection: 'wifi' | 'cellular' | 'ethernet' | 'unknown' = 'unknown';
export const currentNetworkType = () => playbackConnection;

const isOnline = (
  state: Pick<NetInfoState, 'isConnected' | 'isInternetReachable'>,
) =>
  // `isInternetReachable` is null until NetInfo has probed; only a known
  // unreachable internet (captive portal, dead Wi-Fi) counts as offline.
  state.isConnected === true && state.isInternetReachable !== false;

/**
 * TanStack Query v5 React Native guide, "Online status management" and
 * "Refetch on App focus": focus follows AppState and online status follows the
 * NetInfo connection the app already uses for its offline outboxes (same
 * `isOnline` rule, so a captive portal counts as offline everywhere).
 *
 * The guide sets focus from a component effect; `setEventListener` is the
 * manager API that effect wraps, which lets the root provider install and
 * remove both listeners together.
 */
export const installReactNativeQueryManagers = () => {
  focusManager.setEventListener(setFocused => {
    const subscription = AppState.addEventListener(
      'change',
      (status: AppStateStatus) => {
        if (Platform.OS !== 'web') setFocused(status === 'active');
      },
    );
    return () => subscription.remove();
  });
  onlineManager.setEventListener(setOnline =>
    NetInfo.addEventListener(state => {
      const {type} = state;
      playbackConnection = type === 'wifi' || type === 'cellular' || type === 'ethernet' ? type : 'unknown';
      setOnline(isOnline(state));
    }),
  );
};
