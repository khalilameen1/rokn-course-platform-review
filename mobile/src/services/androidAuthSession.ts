import {
  Observable,
  catchError,
  defer,
  filter,
  finalize,
  firstValueFrom,
  ignoreElements,
  map,
  merge,
  of,
  skipWhile,
  switchMap,
  throwError,
  timer,
} from 'rxjs';
import type {AppStateStatus} from 'react-native';
import {callbackQueryValue} from './callbackQuery';
import type {SocialAuthPurpose} from './socialAuthContract';
import * as WebBrowser from 'expo-web-browser';
import {AppState, Linking} from 'react-native';

export type AndroidAuthSessionResult =
  | {type: 'success'; url: string}
  | {type: 'cancel'; recoverable?: boolean};

const AUTH_SESSION_TIMEOUT_MS = 10 * 60 * 1000;
const DEEP_LINK_DELIVERY_GRACE_MS = 8000;
const RECENT_CALLBACK_OWNERSHIP_MS = 5000;

type CallbackOwner = {
  returnUrl: string;
  attempt: string | null;
};

let activeCallbackOwner: CallbackOwner | null = null;
let recentlyHandledCallback: (CallbackOwner & {until: number}) | null = null;

const openAuthBrowser = (url: string) =>
  WebBrowser.openBrowserAsync(url, {
    createTask: false,
    showInRecents: false,
    showTitle: true,
    enableDefaultShareMenuItem: false,
  });

const matchesCallbackOwner = (candidate: string, owner: CallbackOwner) =>
  (candidate === owner.returnUrl ||
    candidate.startsWith(`${owner.returnUrl}?`)) &&
  (!owner.attempt ||
    callbackQueryValue(candidate, 'attempt') === owner.attempt);

/** Prevent the durable late-callback listener from racing the live session. */
export const androidAuthSessionOwnsCallback = (url: string) => {
  if (activeCallbackOwner && matchesCallbackOwner(url, activeCallbackOwner)) {
    return true;
  }
  if (
    recentlyHandledCallback &&
    Date.now() <= recentlyHandledCallback.until &&
    matchesCallbackOwner(url, recentlyHandledCallback)
  ) {
    return true;
  }
  return false;
};

export const openAndroidAuthSession = (
  startUrl: string,
  returnUrl: string,
  expectedAttempt: string | null = null,
  purpose: SocialAuthPurpose = 'login',
): Promise<AndroidAuthSessionResult> => {
  const owner = {returnUrl, attempt: expectedAttempt};
  activeCallbackOwner = owner;
  const redirect = new Observable<AndroidAuthSessionResult>(subscriber => {
    const listener = Linking.addEventListener('url', ({url}) => {
      if (!matchesCallbackOwner(url, owner)) return;
      recentlyHandledCallback = {
        ...owner,
        until: Date.now() + RECENT_CALLBACK_OWNERSHIP_MS,
      };
      subscriber.next({type: 'success', url});
    });
    return () => listener.remove();
  });
  const appState = new Observable<AppStateStatus>(subscriber => {
    const listener = AppState.addEventListener('change', state =>
      subscriber.next(state),
    );
    return () => listener.remove();
  });
  const foreground = appState.pipe(
    skipWhile(state => state !== 'inactive' && state !== 'background'),
    filter(state => state === 'active'),
    // Only guest login has a second listener for links delivered after returning.
    switchMap(() =>
      purpose === 'login'
        ? of({type: 'cancel', recoverable: true} as const)
        : timer(DEEP_LINK_DELIVERY_GRACE_MS).pipe(
            map(() => ({type: 'cancel'} as const)),
          ),
    ),
  );
  const unavailable = () =>
    throwError(() => new Error('LOGIN_BROWSER_UNAVAILABLE'));
  return firstValueFrom(
    merge(
      redirect,
      foreground,
      timer(AUTH_SESSION_TIMEOUT_MS).pipe(switchMap(unavailable)),
      defer(() => openAuthBrowser(startUrl)).pipe(
        ignoreElements(),
        catchError(unavailable),
      ),
    ).pipe(
      finalize(() => {
        if (activeCallbackOwner === owner) activeCallbackOwner = null;
      }),
    ),
  );
};
