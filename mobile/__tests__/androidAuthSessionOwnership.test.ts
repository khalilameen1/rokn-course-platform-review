const mockLinkListeners = new Set<(event: {url: string}) => void>();
const mockAppStateListeners = new Set<(state: string) => void>();
const mockOpenBrowserAsync = jest.fn<
  Promise<{type: string}>,
  [string, Record<string, boolean>]
>(async () => ({type: 'opened'}));

jest.mock('expo-web-browser', () => ({
  openBrowserAsync: (url: string, options: Record<string, boolean>) =>
    mockOpenBrowserAsync(url, options),
}));

jest.mock('react-native', () => ({
  Linking: {
    addEventListener: (
      _event: string,
      listener: (event: {url: string}) => void,
    ) => {
      mockLinkListeners.add(listener);
      return {remove: () => mockLinkListeners.delete(listener)};
    },
    openURL: jest.fn(async () => undefined),
  },
  AppState: {
    addEventListener: (_event: string, listener: (state: string) => void) => {
      mockAppStateListeners.add(listener);
      return {remove: () => mockAppStateListeners.delete(listener)};
    },
  },
}));

import {
  androidAuthSessionOwnsCallback,
  openAndroidAuthSession,
} from '../src/services/androidAuthSession';

describe('Android OAuth callback ownership', () => {
  afterEach(() => {
    mockLinkListeners.clear();
    mockAppStateListeners.clear();
    mockOpenBrowserAsync.mockReset();
    mockOpenBrowserAsync.mockResolvedValue({type: 'opened'});
    jest.useRealTimers();
  });

  it('does not let a stale callback consume the active attempt', async () => {
    const currentAttempt = 'current-pkce-challenge';
    const session = openAndroidAuthSession(
      'https://identity.rokn.app/start',
      'rokn://auth',
      currentAttempt,
    );
    const oldCallback = 'rokn://auth?attempt=old-pkce-challenge&code=old';
    const currentCallback = `rokn://auth?attempt=${currentAttempt}&code=current`;

    expect(androidAuthSessionOwnsCallback(oldCallback)).toBe(false);
    expect(androidAuthSessionOwnsCallback(currentCallback)).toBe(true);

    for (const listener of mockLinkListeners) listener({url: oldCallback});
    expect(mockLinkListeners.size).toBe(1);

    for (const listener of [...mockLinkListeners]) {
      listener({url: currentCallback});
    }
    await expect(session).resolves.toEqual({
      type: 'success',
      url: currentCallback,
    });

    expect(androidAuthSessionOwnsCallback(oldCallback)).toBe(false);
    expect(androidAuthSessionOwnsCallback(currentCallback)).toBe(true);
  });

  it('opens the sign-in browser in the app task and accepts its callback', async () => {
    const attempt = 'fallback-pkce-challenge';
    const callback = `rokn://auth?attempt=${attempt}&code=done`;
    const session = openAndroidAuthSession(
      'https://identity.rokn.app/fallback',
      'rokn://auth',
      attempt,
    );

    expect(mockOpenBrowserAsync).toHaveBeenCalledWith(
      'https://identity.rokn.app/fallback',
      {
        createTask: false,
        showInRecents: false,
        showTitle: true,
        enableDefaultShareMenuItem: false,
      },
    );
    for (const listener of [...mockLinkListeners]) listener({url: callback});

    await expect(session).resolves.toEqual({type: 'success', url: callback});
  });

  it('releases callback listeners when the browser cannot open', async () => {
    mockOpenBrowserAsync.mockRejectedValueOnce(new Error('browser unavailable'));

    await expect(
      openAndroidAuthSession(
        'https://identity.rokn.app/unavailable',
        'rokn://auth',
        'native-failure',
      ),
    ).rejects.toThrow('LOGIN_BROWSER_UNAVAILABLE');
    expect(mockOpenBrowserAsync).toHaveBeenCalledTimes(1);
    expect(mockLinkListeners.size).toBe(0);
    expect(mockAppStateListeners.size).toBe(0);
  });

  it('releases guest login when the tab closes and lets the app handle a late callback', async () => {
    const attempt = 'guest-return';
    const session = openAndroidAuthSession('https://identity.rokn.app/start', 'rokn://auth', attempt);
    for (const listener of mockAppStateListeners) listener('background');
    for (const listener of mockAppStateListeners) listener('active');
    await expect(session).resolves.toEqual({type: 'cancel', recoverable: true});
    expect(androidAuthSessionOwnsCallback(`rokn://auth?attempt=${attempt}&code=deferred`)).toBe(false);
    expect(mockLinkListeners.size).toBe(0);
  });

  it('retains a reauthentication callback when Android delivers it after returning foreground', async () => {
    jest.useFakeTimers();
    const attempt = 'deferred-pkce-challenge';
    const callback = `rokn://auth?attempt=${attempt}&code=deferred`;
    const session = openAndroidAuthSession(
      'https://identity.rokn.app/deferred',
      'rokn://auth',
      attempt,
      'reauth',
    );

    for (const listener of mockAppStateListeners) listener('background');
    for (const listener of mockAppStateListeners) listener('active');
    jest.advanceTimersByTime(7000);
    for (const listener of [...mockLinkListeners]) listener({url: callback});

    await expect(session).resolves.toEqual({type: 'success', url: callback});
    expect(androidAuthSessionOwnsCallback(callback)).toBe(true);
  });
  it('cancels reauthentication only after the latest foreground grace period', async () => {
    jest.useFakeTimers();
    const session = openAndroidAuthSession('https://identity.rokn.app/start', 'rokn://auth', 'reauth-timeout', 'reauth');
    for (const state of ['background', 'active']) {
      for (const listener of mockAppStateListeners) listener(state);
    }
    jest.advanceTimersByTime(7000);
    for (const listener of mockAppStateListeners) listener('active');
    jest.advanceTimersByTime(7999);
    expect(mockLinkListeners.size).toBe(1);
    jest.advanceTimersByTime(1);
    await expect(session).resolves.toEqual({type: 'cancel'});
    expect(mockLinkListeners.size).toBe(0);
    expect(mockAppStateListeners.size).toBe(0);
  });

});
