import AsyncStorage from '@react-native-async-storage/async-storage';
import {sha256Hex} from '../utils/sha256';
import {secureRandomUuid} from '../utils/secureRandom';
import {
  resetSecureSessionMutationForTests,
  serializeSecureSessionMutation as serializeSessionMutation,
} from './secureSessionMutation';
import {
  bindingMatches,
  deleteSecureTokens,
  PENDING_SOCIAL_AUTH_KEY,
  readSecureCredential,
  rotatingCredentialsFromResponse,
  resetSecureSessionStorageForTests,
  SECURE_SESSION_BINDING_KEY,
  secureDeleteItem,
  secureGetItem,
  secureSetItem,
  sessionBinding,
  writeSecureCredential,
  type RotatingCredentials,
  type SecureCredential,
} from './secureSessionStorage';
import {reportBackgroundWriteFailure} from './backgroundFailure';

export {
  assertSecureSessionStorageAvailable,
  secureStoreOptionsForPlatform,
} from './secureSessionStorage';
export {
  deletePendingSocialAuthAttempt,
  loadPendingSocialAuthAttempt,
  replacePendingSocialAuthAttempt,
  savePendingSocialAuthAttempt,
} from './pendingSocialAuthAttemptStore';
export type {PendingSocialAuthAttempt} from './pendingSocialAuthAttemptStore';

const USER_DATA_KEY = 'USER_DATA';

const SENSITIVE_SESSION_KEYS = new Set([
  'api_token',
  'access_token',
  'refresh_token',
  'id_token',
  'auth_token',
  'bearer_token',
  'authorization',
  'password',
  'secret',
]);

const isSensitiveSessionKey = (key: string) => {
  const lowerKey = key.toLowerCase();
  if (SENSITIVE_SESSION_KEYS.has(lowerKey)) return true;

  // Never let an unexpected credential-shaped provider field fall back to
  // plaintext AsyncStorage.
  const canonicalKey = lowerKey.replace(/[^a-z0-9]/g, '');
  return (
    canonicalKey === 'token' ||
    canonicalKey === 'jwt' ||
    canonicalKey.endsWith('token') ||
    canonicalKey.endsWith('secret') ||
    canonicalKey.includes('password') ||
    canonicalKey.endsWith('credential') ||
    canonicalKey.endsWith('credentials')
  );
};

const isRecord = (value: unknown): value is Record<string, unknown> =>
  typeof value === 'object' && value !== null && !Array.isArray(value);

const parseJson = (value: string | null): unknown => {
  if (value === null) return null;
  try {
    return JSON.parse(value);
  } catch {
    return null;
  }
};

export type SessionProfile = {
  [key: string]: unknown;
  id?: string | number;
  user_id?: string | number;
  email?: string;
  social_provider?: string;
  review?: boolean;
  name?: string;
  job_title?: string;
  portfolio_slug?: string;
  username?: string;
  avatar?: string;
  profile_image?: string;
  image?: string;
  profile_revision?: string | number;
  wallet_purchased_coins?: string | number;
};

export const extractApiToken = (value: unknown): string | null => {
  if (!isRecord(value) || typeof value.api_token !== 'string') return null;
  const token = value.api_token.trim();
  return token || null;
};

export const extractUserProfile = (value: unknown): SessionProfile => {
  if (!isRecord(value) || !isRecord(value.user)) return {};
  const clean = {...value.user} as SessionProfile;
  for (const key of ['avatar', 'profile_image', 'image'] as const) {
    const uri = clean[key];
    if (
      typeof uri === 'string' &&
      /\/images\/service\.jpg(?:\?|#|$)/i.test(uri.trim())
    ) {
      delete clean[key];
    }
  }
  return clean;
};

export const sessionAccountId = (value: unknown): string | null => {
  const profile = extractUserProfile(value);
  for (const identity of [profile.id, profile.user_id]) {
    if (typeof identity !== 'string' && typeof identity !== 'number') continue;
    const id = String(identity).trim();
    if (id) return id;
  }
  return null;
};

/**
 * Process-local UI/operation ownership key. Prefer the durable account id and
 * use a one-way bearer fingerprint only for valid sessions whose provider did
 * not return an id. The raw bearer must never become a React key, log field or
 * storage suffix, and two such authenticated accounts must not collapse into
 * the old shared `authenticated` bucket.
 */
export const sessionIdentityKey = (value: unknown): string => {
  const accountId = sessionAccountId(value);
  if (accountId) {
    return `account-${sha256Hex(`id:${accountId}`).slice(0, 32)}`;
  }
  const token = extractApiToken(value);
  return token
    ? `session-${sha256Hex(`token:${token}`).slice(0, 32)}`
    : 'guest';
};

/** Remove credentials recursively before the non-secret session is persisted. */
export const sanitizeSessionForStorage = (value: unknown): unknown => {
  if (Array.isArray(value)) {
    return value.map(sanitizeSessionForStorage);
  }
  if (!isRecord(value)) return value;

  return Object.fromEntries(
    Object.entries(value)
      .filter(([key]) => !isSensitiveSessionKey(key))
      .map(([key, childValue]) => [key, sanitizeSessionForStorage(childValue)]),
  );
};

const attachTokenInMemory = (
  storedProfile: unknown,
  apiToken: string | null,
) => {
  if (!apiToken) return storedProfile;
  if (!isRecord(storedProfile)) {
    return {api_token: apiToken};
  }
  return {...storedProfile, api_token: apiToken};
};

const sessionOwnerKey = (value: unknown): string => {
  const profile = extractUserProfile(value);
  const id = profile.id ?? profile.user_id;
  return id === undefined || id === null ? '' : String(id).trim();
};

/**
 * Login is normally preceded by logout, but deep links and shared devices can
 * replace one valid session directly. Quiesce the old account while its token
 * and profile are still current, then remove only its scoped local state.
 */
const clearPreviousAccountBeforeReplacement = async () => {
  const helpers = await import('./accountStorage');
  const accountScope = await helpers.getCurrentAccountStorageScope();
  const [reminders, pushState, pushCleanup, deviceSessions, learning, chat] =
    await Promise.all([
      import('./smartReminders'),
      import('./pushDeviceState'),
      import('./pushAccountCleanup'),
      import('./deviceSessions'),
      import('./courseLearningApi'),
      import('../utils/fileCache'),
    ]);

  // Retire device timers only. The old account's reminder opt-in lives in its
  // scoped storage, which clearAccountScopedStorage below removes on success;
  // if cleanup fails it must survive for that learner's next sign-in.
  reminders.cancelLearningReminders();
  const previousPushToken = await pushState
    .getStoredPushDeviceToken()
    .catch(() => null);
  // A direct account switch is also a logout from this installation. Close
  // the old bearer while it is still the active secure session; otherwise a
  // discarded token remains listed as a live device for up to its full TTL.
  await deviceSessions
    .revokeCurrentDeviceSession(previousPushToken, {
      // This call runs inside the serialized replacement transaction. A 401
      // belongs to the superseded bearer and must not queue deletion of the
      // very session mutation which is waiting for this request to finish.
      preservePersistedSessionOnUnauthorized: true,
    })
    .catch(reportBackgroundWriteFailure('auth_session_revoke'));
  await pushCleanup.clearAccountPushState();
  await learning.clearCurrentAccountLearningFiles(accountScope);
  await chat.clearTransientChatCache({accountBoundary: true});
  await helpers.clearAccountScopedStorage(accountScope, {
    preserveFinancialRecovery: true,
  });
};

const revokeReplacedBearerForSameAccount = async () => {
  const [push, deviceSessions] = await Promise.all([
    import('./pushDeviceState'),
    import('./deviceSessions'),
  ]);
  const pushToken = await push.getStoredPushDeviceToken().catch(() => null);
  await deviceSessions
    .revokeCurrentDeviceSession(pushToken, {
      preservePersistedSessionOnUnauthorized: true,
    })
    .catch(reportBackgroundWriteFailure('auth_session_revoke'));
};

let cachedSession: unknown = null;
let cachedCredential: SecureCredential | null = null;
let sessionCacheReady = false;
type SessionLoadFlight = {
  promise: Promise<unknown>;
  reading: boolean;
};

let sessionLoadFlight: SessionLoadFlight | null = null;
let sessionCacheEpoch = 0;

/**
 * Read the in-memory bootstrap result without starting or waiting for a native
 * keychain operation. Public guest journeys use this so a locked keychain
 * cannot hold catalogue or authentication discovery requests.
 */
export const peekSecureSession = () => ({
  ready: sessionCacheReady,
  session: sessionCacheReady ? cachedSession : null,
  epoch: sessionCacheEpoch,
  ...(cachedCredential?.rotation
    ? {rotationKey: cachedCredential.bindingHash}
    : {}),
});

const persistSecureSession = async (session: unknown) => {
  const apiToken = extractApiToken(session);
  if (!apiToken) {
    throw new Error('SESSION_STORAGE_UNAVAILABLE_MISSING_TOKEN');
  }
  const profile = extractUserProfile(session);
  if (profile.id === undefined && profile.user_id === undefined) {
    throw new Error('SESSION_STORAGE_UNAVAILABLE_INVALID_PROFILE');
  }
  const rawPreviousSession = parseJson(
    await AsyncStorage.getItem(USER_DATA_KEY),
  );
  const previousSession =
    sessionCacheReady && cachedSession ? cachedSession : rawPreviousSession;
  const previousOwner = sessionOwnerKey(previousSession);
  const nextOwner = sessionOwnerKey(session);
  if (previousOwner && nextOwner && previousOwner !== nextOwner) {
    await clearPreviousAccountBeforeReplacement();
  }
  const sanitized = sanitizeSessionForStorage(session);
  const previousCredential = await readSecureCredential();
  const previousToken = previousCredential?.apiToken;
  const tokenChanged = apiToken !== previousToken;
  const suppliedRotation = rotatingCredentialsFromResponse(session);
  if (isRecord(session) && 'refresh_token' in session && !suppliedRotation) {
    throw new Error('SESSION_STORAGE_UNAVAILABLE_INVALID_CREDENTIAL');
  }
  const credential: SecureCredential =
    !tokenChanged && previousCredential
      ? previousCredential
      : {
          apiToken,
          bindingHash: sha256Hex(apiToken),
          ...(suppliedRotation
            ? {
                rotation: {
                  refreshToken: suppliedRotation.refreshToken,
                  expiresAt: suppliedRotation.expiresAt,
                },
              }
            : {}),
        };

  if (
    tokenChanged &&
    previousToken &&
    previousOwner &&
    previousOwner === nextOwner
  ) {
    // Re-signing into the same account replaces this installation's bearer.
    // Revoke the superseded session instead of leaving an invisible duplicate
    // in the device list until server expiry.
    await revokeReplacedBearerForSameAccount();
  }

  if (tokenChanged) {
    await writeSecureCredential(credential);
  }

  try {
    await AsyncStorage.setItem(USER_DATA_KEY, JSON.stringify(sanitized));
  } catch (error) {
    // Avoid pairing a newly written token with another account's old profile.
    if (tokenChanged) {
      if (previousCredential) {
        await writeSecureCredential(previousCredential);
      } else {
        await deleteSecureTokens();
      }
    }
    throw error;
  }

  // This is the commit record for the two-store session. The token and the
  // non-secret profile cannot be written atomically across Keychain and
  // AsyncStorage; binding both after their writes lets cold start reject a
  // process-death mix of account A's profile and account B's bearer.
  await secureSetItem(
    SECURE_SESSION_BINDING_KEY,
    sessionBinding(nextOwner, credential.bindingHash),
  );

  // The credential and matching profile are now durable.
  sessionCacheEpoch += 1;
  cachedCredential = credential;
  cachedSession = attachTokenInMemory(sanitized, apiToken);
  sessionCacheReady = true;
  sessionLoadFlight = null;
};

export const saveSecureSession = (session: unknown) =>
  serializeSessionMutation(() => persistSecureSession(session));

/** Apply a profile mutation only while the same account still owns the session. */
export const updateSecureSessionForOwner = (
  expectedOwner: string,
  update: (session: unknown) => unknown,
) =>
  serializeSessionMutation(async () => {
    const normalizedOwner = expectedOwner.trim();
    const current = await loadSecureSession();
    if (!normalizedOwner || sessionOwnerKey(current) !== normalizedOwner) {
      throw new Error('ACCOUNT_CHANGED_DURING_SESSION_UPDATE');
    }
    const next = update(current);
    if (sessionOwnerKey(next) !== normalizedOwner) {
      throw new Error('SESSION_UPDATE_OWNER_MISMATCH');
    }
    await persistSecureSession(next);
    return next;
  });

export const loadSecureSession = async () => {
  if (sessionCacheReady) {
    return cachedSession;
  }
  if (sessionLoadFlight) {
    return sessionLoadFlight.promise;
  }

  const loadEpoch = sessionCacheEpoch;
  let flight: SessionLoadFlight;
  const load = async () => {
    const [rawProfile, credential, rawBinding] = await Promise.all([
      AsyncStorage.getItem(USER_DATA_KEY),
      readSecureCredential(),
      secureGetItem(SECURE_SESSION_BINDING_KEY),
    ]);
    if (loadEpoch !== sessionCacheEpoch) {
      return sessionCacheReady ? cachedSession : null;
    }
    flight.reading = false;
    const storedProfile = parseJson(rawProfile);

    let restoredSession: unknown = null;
    if (rawProfile === null || !isRecord(storedProfile)) {
      // A secure token without its profile can only be a partially completed
      // logout. Remove it instead of resurrecting an ownerless session.
      if (credential) {
        await deleteSecureTokens();
      }
      if (rawProfile !== null) {
        await AsyncStorage.removeItem(USER_DATA_KEY);
      }
    } else if (!credential) {
      // A profile is not a session. Android backup/key rotation or an
      // interrupted logout can leave the non-secret half behind; keeping it
      // would make guest caches use the previous learner's account scope.
      await AsyncStorage.removeItem(USER_DATA_KEY);
    } else {
      restoredSession = attachTokenInMemory(storedProfile, credential.apiToken);
      const owner = sessionOwnerKey(restoredSession);
      const bindingValid = bindingMatches(
        rawBinding,
        owner,
        credential.bindingHash,
      );
      if (!owner) {
        await Promise.all([
          deleteSecureTokens(),
          AsyncStorage.removeItem(USER_DATA_KEY),
        ]);
        restoredSession = null;
      } else if (bindingValid !== true) {
        await Promise.all([
          deleteSecureTokens(),
          AsyncStorage.removeItem(USER_DATA_KEY),
        ]);
        restoredSession = null;
      }
    }

    // A logout or account switch may finish while the keychain read is in
    // flight. Never let that older read resurrect the previous account.
    if (loadEpoch !== sessionCacheEpoch) {
      return sessionCacheReady ? cachedSession : null;
    }
    cachedSession = restoredSession;
    cachedCredential = restoredSession ? credential : null;
    sessionCacheReady = true;
    sessionCacheEpoch += 1;
    return restoredSession;
  };
  flight = {
    reading: true,
    promise: load().finally(() => {
      if (sessionLoadFlight === flight) sessionLoadFlight = null;
    }),
  };
  sessionLoadFlight = flight;
  return flight.promise;
};

/**
 * Let a foreground retry replace a native keychain read that never settled.
 * Only a read can be retired. Once storage cleanup starts, its writes have
 * to finish before another read can inspect the same keys.
 */
export const abandonPendingSecureSessionRestore = () => {
  if (sessionCacheReady || !sessionLoadFlight?.reading) return false;
  sessionCacheEpoch += 1;
  sessionLoadFlight = null;
  return true;
};

/** Single source of truth for cold-start Redux hydration. */
export const restoreSecureAuthState = async () => {
  const session = await loadSecureSession();
  return {
    session,
    isAuthenticated: Boolean(extractApiToken(session)),
  };
};

const performDeleteSecureSession = async () => {
  sessionCacheEpoch += 1;
  // Keep the current in-process owner until durable deletion succeeds. A
  // partial failure must allow the same token-guarded logout to be retried,
  // even when its token or profile has already been removed from storage.
  sessionCacheReady = true;
  sessionLoadFlight = null;
  const results = await Promise.allSettled([
    Promise.resolve().then(deleteSecureTokens),
    Promise.resolve().then(() => secureDeleteItem(PENDING_SOCIAL_AUTH_KEY)),
    Promise.resolve().then(() => AsyncStorage.removeItem(USER_DATA_KEY)),
  ]);
  if (results.some(result => result.status === 'rejected')) return false;
  // Invalidate requests which started while deletion was in progress too.
  sessionCacheEpoch += 1;
  cachedSession = null;
  cachedCredential = null;
  return true;
};

export const deleteSecureSession = () =>
  serializeSessionMutation(performDeleteSecureSession);

/**
 * Expire only the bearer which actually received a terminal 401. Social auth
 * may commit a replacement while the old request is still unwinding; keeping
 * the comparison inside the session mutation queue prevents that old response
 * from deleting the newly authenticated owner.
 * False means the bearer no longer owns this session. Storage failure rejects
 * so callers keep their retry path instead of treating it as an account switch.
 */
export const deleteSecureSessionIfToken = (
  expectedToken: string,
  expectedRotationKey?: string,
) =>
  serializeSessionMutation(async () => {
    const normalized = expectedToken.trim();
    const current = await loadSecureSession();
    const sameRotation =
      expectedRotationKey &&
      expectedRotationKey === cachedCredential?.bindingHash &&
      cachedCredential.rotation;
    if (
      !normalized ||
      (!sameRotation && extractApiToken(current) !== normalized)
    )
      return false;
    if (!(await performDeleteSecureSession())) {
      throw new Error('SESSION_STORAGE_UNAVAILABLE_DELETE');
    }
    return true;
  });

export const readCurrentRotation = (bindingHash: string) =>
  cachedCredential?.bindingHash === bindingHash && cachedCredential.rotation
    ? cachedCredential
    : null;

export const prepareCredentialExchange = (
  bindingHash: string,
  bearer: string,
) =>
  serializeSessionMutation(async () => {
    const current = readCurrentRotation(bindingHash);
    if (current?.apiToken !== bearer || !current.rotation) return null;
    const rotation = current.rotation;
    const exchangeId = rotation.exchangeId ?? secureRandomUuid();
    if (!rotation.exchangeId) {
      const next = {...current, rotation: {...rotation, exchangeId}};
      await writeSecureCredential(next);
      cachedCredential = next;
    }
    return {refreshToken: rotation.refreshToken, exchangeId};
  });

export const completeCredentialExchange = (
  bindingHash: string,
  exchangeId: string,
  credentials: RotatingCredentials,
) =>
  serializeSessionMutation(async () => {
    const current = readCurrentRotation(bindingHash);
    if (!current || current.rotation?.exchangeId !== exchangeId) return null;
    const updated = {
      bindingHash,
      apiToken: credentials.apiToken,
      rotation: {
        refreshToken: credentials.refreshToken,
        expiresAt: credentials.expiresAt,
      },
    };
    await writeSecureCredential(updated);
    cachedCredential = updated;
    cachedSession = attachTokenInMemory(cachedSession, updated.apiToken);
    return updated.apiToken;
  });

/** Reset module-level session state between isolated tests. */
export const resetSecureSessionForTests = () => {
  cachedSession = null;
  cachedCredential = null;
  sessionCacheReady = false;
  sessionLoadFlight = null;
  sessionCacheEpoch = 0;
  resetSecureSessionStorageForTests();
  resetSecureSessionMutationForTests();
};
