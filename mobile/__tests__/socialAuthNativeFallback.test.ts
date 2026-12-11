const mockChooseAccount = jest.fn();
const mockOpenAndroidAuthSession = jest.fn();
const mockPost = jest.fn();
const mockSaveSession = jest.fn();
let mockPendingAttempt: Record<string, unknown> | null = null;
let mockCommittedSession: Record<string, unknown> | null = null;

jest.mock('react-native', () => ({
  Platform: {OS: 'android'},
  NativeModules: {RoknGoogleSignIn: {signIn: (...args: unknown[]) => mockChooseAccount(...args)}},
}));

jest.mock('expo-crypto', () => ({
  randomUUID: jest.fn(() => '11111111-1111-4111-8111-111111111111'),
  getRandomBytesAsync: jest.fn(),
}));

jest.mock('expo-apple-authentication', () => ({
  AppleAuthenticationScope: {FULL_NAME: 0, EMAIL: 1},
  isAvailableAsync: jest.fn(),
  signInAsync: jest.fn(),
}));

jest.mock('expo-web-browser', () => ({
  maybeCompleteAuthSession: jest.fn(),
  openAuthSessionAsync: jest.fn(),
}));


jest.mock('../src/services/androidAuthSession', () => ({
  openAndroidAuthSession: (...args: unknown[]) =>
    mockOpenAndroidAuthSession(...args),
}));

jest.mock('../src/constants/api', () => ({
  publicRequest: {
    get: jest.fn(),
    post: (...args: unknown[]) => mockPost(...args),
  },
}));

jest.mock('../src/services/installationIdentity', () => ({
  getRequiredInstallationId: jest.fn(
    async () => '11111111-1111-4111-8111-111111111111',
  ),
}));

jest.mock('../src/services/pendingWelcomeBonus', () => ({
  savePendingWelcomeBonus: jest.fn(async () => undefined),
}));

jest.mock('../src/services/secureSession', () => ({
  extractApiToken: (value: {api_token?: string} | null) =>
    value?.api_token || null,
  loadSecureSession: jest.fn(async () => null),
  peekSecureSession: () => ({session: mockCommittedSession}),
  saveSecureSession: (...args: unknown[]) => mockSaveSession(...args),
  savePendingSocialAuthAttempt: jest.fn(
    async (attempt: Record<string, unknown>) => {
      mockPendingAttempt = attempt;
    },
  ),
  replacePendingSocialAuthAttempt: jest.fn(
    async (
      _expected: Record<string, unknown>,
      replacement: Record<string, unknown>,
    ) => {
      mockPendingAttempt = replacement;
      return true;
    },
  ),
  loadPendingSocialAuthAttempt: jest.fn(async () => mockPendingAttempt),
  deletePendingSocialAuthAttempt: jest.fn(async () => {
    mockPendingAttempt = null;
    return true;
  }),
}));

import {
  signInWithSocialProvider,
  type SocialAuthMethods,
} from '../src/services/socialAuth';

const methods: SocialAuthMethods = {
  providers: ['google'],
  authorizationUrls: {
    google: 'https://rokn.app/api/v1/social-auth/google/start',
  },
  authorizationApiUrl: 'https://rokn.app/api/v1',
  welcomeBonus: 20,
  recommendedProvider: 'google',
  recommendationText: null,
};

describe('canonical browser social transport', () => {
  beforeEach(() => {
    jest.clearAllMocks();
    mockPendingAttempt = null;
    mockCommittedSession = null;
    mockSaveSession.mockImplementation(async session => {
      mockCommittedSession = session;
    });
  });

  it('cancels account selection and signs in on the next tap with a fresh server nonce', async () => {
    const nativeMethods = {...methods, googleAndroid: true};
    const first = {nonce: 'A'.repeat(64), code: 'a'.repeat(72), client_id: 'web-client'};
    const second = {nonce: 'B'.repeat(64), code: 'b'.repeat(72), client_id: 'web-client'};
    mockPost.mockResolvedValueOnce({data: {data: first}})
      .mockResolvedValueOnce({data: {data: second}})
      .mockResolvedValueOnce({data: {status: 200, success: true, data: {
        api_token: 'rokn-session-token',
        user: {id: 7, name: 'Learner', email: null, social_provider: 'google'},
      }}});
    mockChooseAccount.mockRejectedValueOnce({code: 'LOGIN_CANCELLED'})
      .mockResolvedValueOnce('header.payload.signature');
    await expect(signInWithSocialProvider('google', nativeMethods)).rejects.toThrow('LOGIN_CANCELLED');
    expect(mockPendingAttempt).toBeNull();
    expect(mockSaveSession).not.toHaveBeenCalled();
    await expect(signInWithSocialProvider('google', nativeMethods)).resolves.toMatchObject({api_token: 'rokn-session-token'});
    expect(mockChooseAccount).toHaveBeenLastCalledWith(second.client_id, second.nonce);
    expect(mockPost).toHaveBeenLastCalledWith('social-auth/complete',
      expect.objectContaining({id_token: 'header.payload.signature', code: second.code}), expect.anything());
    expect(mockOpenAndroidAuthSession).not.toHaveBeenCalled();
    expect(mockSaveSession).toHaveBeenCalledTimes(1);
  });

  it('uses browser PKCE when the server only offers browser login', async () => {
    mockOpenAndroidAuthSession.mockImplementation(
      async (_url: string, _returnUrl: string, challenge: string) => ({
        type: 'success',
        url: `rokn://auth?code=browser-code&attempt=${challenge}`,
      }),
    );
    mockPost.mockResolvedValue({
      data: {
        status: 200,
        success: true,
        data: {
          api_token: 'rokn-session-token',
          user: {
            id: 7,
            name: 'Rokn Learner',
            email: 'learner@example.com',
            social_provider: 'google',
          },
        },
      },
    });

    await expect(
      signInWithSocialProvider('google', methods),
    ).resolves.toMatchObject({api_token: 'rokn-session-token'});

    expect(mockPost).toHaveBeenCalledWith(
      'social-auth/complete',
      expect.objectContaining({
        code: 'browser-code',
        code_verifier: expect.any(String),
      }),
      expect.objectContaining({skipAuthorization: true}),
    );
    expect(mockSaveSession).toHaveBeenCalledWith(
      expect.objectContaining({api_token: 'rokn-session-token'}),
    );
  });

  it('reports a cancelled browser PKCE attempt without saving a session', async () => {
    mockOpenAndroidAuthSession.mockResolvedValue({type: 'cancel'});

    await expect(signInWithSocialProvider('google', methods)).rejects.toThrow(
      'LOGIN_CANCELLED',
    );

    expect(mockOpenAndroidAuthSession).toHaveBeenCalledWith(
      expect.stringMatching(
        /^https:\/\/rokn\.app\/api\/v1\/social-auth\/google\/start\?return_to=rokn%3A%2F%2Fauth&code_challenge=[A-Za-z0-9_-]{43}&code_challenge_method=S256$/,
      ),
      'rokn://auth',
      expect.stringMatching(/^[A-Za-z0-9_-]{43}$/),
      'login',
    );
    expect(mockPost).not.toHaveBeenCalled();
    expect(mockSaveSession).not.toHaveBeenCalled();
  });

  it('keeps browser PKCE recoverable when Android delivers its callback late', async () => {
    mockOpenAndroidAuthSession.mockResolvedValue({
      type: 'cancel',
      recoverable: true,
    });

    await expect(signInWithSocialProvider('google', methods)).rejects.toThrow(
      'LOGIN_RESUMING',
    );

    expect(mockPendingAttempt).toMatchObject({
      provider: 'google',
      purpose: 'login',
      flow: 'browser',
    });
  });
});
