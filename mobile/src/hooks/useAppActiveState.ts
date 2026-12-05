import {Observable, share} from 'rxjs';
import {useSyncExternalStore} from 'react';
import {AppState, Platform, type AppStateStatus} from 'react-native';

let currentState: AppStateStatus = AppState.currentState;
let androidWindowFocused = true;
const isForeground = () => currentState === 'active';
const isInteractive = () =>
  isForeground() && (Platform.OS !== 'android' || androidWindowFocused);

const changes = new Observable<void>(subscriber => {
  currentState = AppState.currentState;
  androidWindowFocused = currentState === 'active';
  const stateSubscription = AppState.addEventListener('change', next => {
    if (currentState === next) return;
    currentState = next;
    if (Platform.OS === 'android') {
      // Some Android versions do not emit a separate focus event after a
      // full background transition. The AppState transition is still an
      // authoritative reset; blur/focus then refine active-only overlays.
      androidWindowFocused = next === 'active';
    }
    subscriber.next();
  });
  subscriber.add(() => stateSubscription.remove());
  if (Platform.OS === 'android') {
    // Android keeps AppState as `active` while the notification shade or
    // a native Modal takes focus. This gates playback, not foreground work
    // such as receiving a reply inside that Modal.
    const blur = AppState.addEventListener('blur', () => {
      if (!androidWindowFocused) return;
      androidWindowFocused = false;
      subscriber.next();
    });
    const focus = AppState.addEventListener('focus', () => {
      if (androidWindowFocused) return;
      androidWindowFocused = true;
      subscriber.next();
    });
    subscriber.add(() => blur.remove());
    subscriber.add(() => focus.remove());
  }
}).pipe(share());

const subscribe = (listener: () => void) => {
  const subscription = changes.subscribe(listener);
  return () => subscription.unsubscribe();
};

export const useAppActiveState = () =>
  useSyncExternalStore(subscribe, isInteractive, () => true);

/** Foreground data work continues inside native dialogs and sheets. */
export const useAppForegroundState = () =>
  useSyncExternalStore(subscribe, isForeground, () => true);
