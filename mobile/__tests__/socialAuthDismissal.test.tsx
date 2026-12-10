import React from 'react';
import TestRenderer, {act} from 'react-test-renderer';

const mockDispatch = jest.fn();
const mockWatchMethods = jest.fn(
  (_listener: (methods: Promise<unknown>) => void) => () => undefined,
);
const mockReadMethods = jest.fn(async () => ({providers: ['google']}));
const mockDeleteAttempt = jest.fn(async (): Promise<void> => undefined);
const mockClearReturn = jest.fn(async () => undefined);
type TestSession = {token: string} | null;
let mockCurrentSession: TestSession = null;
const mockPeek = jest.fn((): {ready?: boolean; session: TestSession} => ({
  session: null,
}));
const mockNavigation = {
  addListener: jest.fn(() => () => undefined),
  canGoBack: jest.fn(() => true),
  goBack: jest.fn(),
  reset: jest.fn(),
  navigate: jest.fn(),
};
const mockReturnTo = {name: 'CourseDetails', params: {courseId: '3'}};
const mockResetState = jest.fn((returnTo, mode) => ({returnTo, mode}));

jest.mock('@react-navigation/native', () => ({
  useNavigation: () => mockNavigation,
  useRoute: () => ({params: {returnTo: mockReturnTo}}),
}));
jest.mock('react-redux', () => ({
  useDispatch: () => mockDispatch,
  useSelector: () => mockCurrentSession,
}));
jest.mock('../src/services/accountStorage', () => ({
  extractApiToken: (session: {token?: string} | null) => session?.token || '',
}));
jest.mock('../src/store/reducers/auth', () => ({
  LogOut: () => ({type: 'logout'}),
  saveLoginData: (session: unknown) => ({type: 'login', payload: session}),
}));
jest.mock('../src/services/socialAuth', () => ({
  onDeviceSocialAuthMethodsChanged: (
    listener: (methods: Promise<unknown>) => void,
  ) => mockWatchMethods(listener),
  getSocialAuthMethods: () => mockReadMethods(),
  signInWithSocialProvider: jest.fn(),
}));
jest.mock('../src/services/secureSession', () => ({
  peekSecureSession: () => mockPeek(),
  deletePendingSocialAuthAttempt: () => mockDeleteAttempt(),
}));
jest.mock('../src/services/operationalTelemetry', () => ({
  reportClientError: jest.fn(),
}));
jest.mock('../src/services/guestAccountMigration', () => ({}));
jest.mock('../src/navigation/authReturn', () => ({
  clearPendingLoginReturnTo: () => mockClearReturn(),
  loginReturnResetState: (returnTo: unknown, mode: string) =>
    mockResetState(returnTo, mode),
}));
jest.mock('../src/components/auth/SocialAuthView', () => () => null);

import SocialAuthShell from '../src/components/auth/SocialAuthShell';
import SocialAuthView from '../src/components/auth/SocialAuthView';

describe('login sheet dismissal', () => {
  let renderer: TestRenderer.ReactTestRenderer;

  beforeEach(async () => {
    jest.clearAllMocks();
    mockCurrentSession = null;
    mockPeek.mockReturnValue({session: null});
    mockNavigation.canGoBack.mockReturnValue(true);
    await act(async () => {
      renderer = TestRenderer.create(<SocialAuthShell />);
    });
  });

  afterEach(() => act(() => renderer.unmount()));

  const dismiss = () =>
    act(async () => renderer.root.findByType(SocialAuthView).props.onExplore());

  it('uses the live methods even when the original cache read finishes later', async () => {
    act(() => renderer.unmount());
    let finishCache!: (value: {providers: string[]}) => void;
    mockReadMethods.mockReturnValueOnce(
      new Promise(resolve => {
        finishCache = resolve;
      }),
    );
    await act(async () => {
      renderer = TestRenderer.create(<SocialAuthShell />);
    });
    const onLive =
      mockWatchMethods.mock.calls[mockWatchMethods.mock.calls.length - 1][0];
    await act(async () => onLive(Promise.resolve({providers: ['tiktok']})));
    await act(async () => finishCache({providers: ['google']}));

    expect(
      renderer.root.findByType(SocialAuthView).props.orderedProviderIds,
    ).toEqual(['tiktok']);
    await act(async () =>
      onLive(Promise.reject(new Error('SOCIAL_AUTH_METHODS_CONTRACT_INVALID'))),
    );
    expect(
      renderer.root.findByType(SocialAuthView).props.orderedProviderIds,
    ).toEqual([]);
  });

  it('reveals the mounted page without resetting its scroll or course state', async () => {
    await dismiss();

    expect(mockDeleteAttempt).toHaveBeenCalledTimes(1);
    expect(mockClearReturn).toHaveBeenCalledTimes(1);
    expect(mockNavigation.goBack).toHaveBeenCalledTimes(1);
    expect(mockNavigation.reset).not.toHaveBeenCalled();
  });

  it('uses the existing guest destination policy when there is no page behind it', async () => {
    mockNavigation.canGoBack.mockReturnValue(false);
    await dismiss();

    expect(mockNavigation.goBack).not.toHaveBeenCalled();
    expect(mockResetState).toHaveBeenCalledWith(mockReturnTo, 'guest');
    expect(mockNavigation.reset).toHaveBeenCalledWith({
      returnTo: mockReturnTo,
      mode: 'guest',
    });
  });

  it('closes only one route when the close button and backdrop are tapped together', async () => {
    await act(async () => {
      const {onExplore} = renderer.root.findByType(SocialAuthView).props;
      onExplore();
      onExplore();
    });

    expect(mockDeleteAttempt).toHaveBeenCalledTimes(1);
    expect(mockNavigation.goBack).toHaveBeenCalledTimes(1);
  });

  it('adopts a concurrently restored account instead of logging it out on close', async () => {
    mockPeek.mockReturnValue({session: {token: 'restored-session'}});
    await dismiss();

    expect(mockDispatch).toHaveBeenCalledWith({
      type: 'login',
      payload: {token: 'restored-session'},
    });
    expect(mockDispatch).not.toHaveBeenCalledWith({type: 'logout'});
    expect(mockDeleteAttempt).not.toHaveBeenCalled();
    expect(mockResetState).toHaveBeenCalledWith(mockReturnTo, 'authenticated');
  });
  it('keeps an account restored while closing instead of replacing it with guest state', async () => {
    let finishCleanup!: () => void;
    mockDeleteAttempt.mockReturnValueOnce(
      new Promise<void>(resolve => {
        finishCleanup = resolve;
      }),
    );
    let closing!: Promise<void>;
    await act(async () => {
      closing = renderer.root.findByType(SocialAuthView).props.onExplore();
      await Promise.resolve();
    });
    expect(mockDispatch).not.toHaveBeenCalled();
    mockPeek.mockReturnValue({
      ready: true,
      session: {token: 'restored-during-close'},
    });
    await act(async () => {
      finishCleanup();
      await closing;
    });
    expect(mockDispatch).toHaveBeenCalledWith({
      type: 'login',
      payload: {token: 'restored-during-close'},
    });
    expect(mockDispatch).not.toHaveBeenCalledWith({type: 'logout'});
    expect(mockNavigation.goBack).not.toHaveBeenCalled();
    expect(mockResetState).toHaveBeenCalledWith(mockReturnTo, 'authenticated');
  });

  it('uses the durable replacement instead of an older rendered account', async () => {
    mockCurrentSession = {token: 'old-rendered-session'};
    mockPeek.mockReturnValue({
      ready: true,
      session: {token: 'current-session'},
    });
    await act(async () => renderer.update(<SocialAuthShell />));
    await dismiss();
    expect(mockDispatch).toHaveBeenCalledWith({
      type: 'login',
      payload: {token: 'current-session'},
    });
    expect(mockDispatch).not.toHaveBeenCalledWith({
      type: 'login',
      payload: mockCurrentSession,
    });
  });

  it('does not resurrect a rendered account after secure logout has completed', async () => {
    mockCurrentSession = {token: 'signed-out-session'};
    mockPeek.mockReturnValue({ready: true, session: null});
    await act(async () => renderer.update(<SocialAuthShell />));
    await dismiss();
    expect(mockDispatch).toHaveBeenCalledWith({type: 'logout'});
    expect(mockDispatch).not.toHaveBeenCalledWith({
      type: 'login',
      payload: mockCurrentSession,
    });
    expect(mockNavigation.goBack).toHaveBeenCalledTimes(1);
  });
});
