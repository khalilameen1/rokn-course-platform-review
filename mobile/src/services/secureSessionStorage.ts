import * as SecureStore from 'expo-secure-store';
import {NativeModules, Platform} from 'react-native';
import {sha256Hex} from '../utils/sha256';

const SECURE_TOKEN_KEY = 'rokn.auth.api-token.v2';
export const SECURE_SESSION_BINDING_KEY = 'rokn.auth.session-binding.v1';
const SECURE_STORAGE_PROBE_KEY = 'rokn.auth.storage-probe.v1';
export const PENDING_SOCIAL_AUTH_KEY = 'rokn.auth.pending-social.v1';

export const secureStoreOptionsForPlatform = (
  platform: string,
): SecureStore.SecureStoreOptions =>
  platform === 'ios'
    ? {keychainAccessible: SecureStore.WHEN_UNLOCKED_THIS_DEVICE_ONLY}
    : {};

const SECURE_OPTIONS = secureStoreOptionsForPlatform(Platform.OS);

type SessionImport = {
  read(): Promise<Record<string, string> | null>;
  finish(): Promise<void>;
};

let importing: Promise<void> | undefined;
const importExistingSession = (): Promise<void> | undefined => {
  if (Platform.OS !== 'android') return;
  const source: SessionImport | undefined = NativeModules.RoknSessionImport;
  if (!source) return;
  importing ??= (async () => {
    const entries = await source.read();
    if (entries === null) return;
    for (const [key, value] of Object.entries(entries)) {
      await SecureStore.setItemAsync(key, value, SECURE_OPTIONS);
    }
    // No reader or writer can pass this gate until all prior keys are committed.
    await source.finish();
  })().catch(error => {
    importing = undefined;
    throw error;
  });
  return importing;
};

const storageFailure = (stage: string, error?: unknown) => {
  const nativeCode =
    typeof error === 'object' &&
    error !== null &&
    'code' in error &&
    typeof error.code === 'string'
      ? error.code
          .toUpperCase()
          .replace(/[^A-Z0-9]+/g, '_')
          .replace(/^_+|_+$/g, '')
          .slice(0, 28)
      : '';
  return new Error(
    `SESSION_STORAGE_UNAVAILABLE_${stage}${nativeCode ? `_${nativeCode}` : ''}`,
  );
};

export const secureSetItem = async (key: string, value: string) => {
  const pending = importExistingSession();
  if (pending) await pending;
  return SecureStore.setItemAsync(key, value, SECURE_OPTIONS);
};

export const secureGetItem = async (key: string) => {
  const pending = importExistingSession();
  if (pending) await pending;
  return SecureStore.getItemAsync(key, SECURE_OPTIONS);
};

export const secureDeleteItem = async (key: string) => {
  const pending = importExistingSession();
  if (pending) await pending;
  return SecureStore.deleteItemAsync(key, SECURE_OPTIONS);
};

export type RotatingCredentials = {
  apiToken: string;
  refreshToken: string;
  expiresAt: number;
};

export type SecureCredential = {apiToken: string; bindingHash: string} & (
  | {rotation?: undefined}
  | {rotation: {refreshToken: string; expiresAt: number; exchangeId?: string}}
);

export const rotatingCredentialsFromResponse = (
  value: unknown,
): RotatingCredentials | null => {
  if (!value || typeof value !== 'object') return null;
  const body = value as Record<string, unknown>;
  const apiToken =
    typeof body.api_token === 'string' ? body.api_token.trim() : '';
  const refreshToken =
    typeof body.refresh_token === 'string' ? body.refresh_token.trim() : '';
  const expiresAt =
    typeof body.access_expires_at === 'string'
      ? Date.parse(body.access_expires_at)
      : NaN;
  return apiToken && refreshToken && Number.isFinite(expiresAt)
    ? {apiToken, refreshToken, expiresAt}
    : null;
};

export const readSecureCredential =
  async (): Promise<SecureCredential | null> => {
    const stored = (await secureGetItem(SECURE_TOKEN_KEY))?.trim();
    if (!stored) return null;
    if (!stored.startsWith('{')) {
      return {apiToken: stored, bindingHash: sha256Hex(stored)};
    }
    let record: SecureCredential;
    try {
      record = JSON.parse(stored) as SecureCredential;
    } catch {
      return null;
    }
    if (!record || typeof record !== 'object') return null;
    if (
      !record.apiToken ||
      !/^[a-f0-9]{64}$/.test(record.bindingHash) ||
      !record.rotation?.refreshToken ||
      !Number.isFinite(record.rotation.expiresAt)
    ) {
      return null;
    }
    return record;
  };

export const writeSecureCredential = (record: SecureCredential) =>
  secureSetItem(
    SECURE_TOKEN_KEY,
    record.rotation ? JSON.stringify(record) : record.apiToken,
  );

export const deleteSecureTokens = async () => {
  // A failed native delete must not release the session mutation queue while
  // its sibling can still remove a subsequently committed account's binding.
  const results = await Promise.allSettled(
    [SECURE_TOKEN_KEY, SECURE_SESSION_BINDING_KEY].map(key =>
      Promise.resolve().then(() => secureDeleteItem(key)),
    ),
  );
  if (results.some(result => result.status === 'rejected')) {
    throw storageFailure('DELETE');
  }
};

export const sessionBinding = (owner: string, bindingHash: string) =>
  JSON.stringify({owner, tokenHash: bindingHash});

export const bindingMatches = (
  rawBinding: string | null,
  owner: string,
  bindingHash: string,
) => {
  if (!rawBinding) return null;
  try {
    const binding = JSON.parse(rawBinding) as {
      owner?: unknown;
      tokenHash?: unknown;
    };
    return binding.owner === owner && binding.tokenHash === bindingHash;
  } catch {
    return false;
  }
};

let storageAvailabilityPromise: Promise<void> | null = null;

const performStorageAvailabilityCheck = async () => {
  if (!(await SecureStore.isAvailableAsync())) throw storageFailure('MODULE');
  const probe = `rokn-${Date.now()}`;
  try {
    await secureSetItem(SECURE_STORAGE_PROBE_KEY, probe);
  } catch (error) {
    throw storageFailure('WRITE', error);
  }

  try {
    const restored = await secureGetItem(SECURE_STORAGE_PROBE_KEY);
    if (restored !== probe) throw storageFailure('ROUNDTRIP');
  } catch (error) {
    if (
      error instanceof Error &&
      error.message.startsWith('SESSION_STORAGE_UNAVAILABLE_')
    ) {
      throw error;
    }
    throw storageFailure('READ', error);
  }

  try {
    await secureDeleteItem(SECURE_STORAGE_PROBE_KEY);
  } catch (error) {
    throw storageFailure('DELETE', error);
  }
};

export const assertSecureSessionStorageAvailable = async () => {
  if (!storageAvailabilityPromise) {
    storageAvailabilityPromise = performStorageAvailabilityCheck().catch(
      error => {
        storageAvailabilityPromise = null;
        throw error;
      },
    );
  }
  await storageAvailabilityPromise;
};

export const resetSecureSessionStorageForTests = () => {
  importing = undefined;
  storageAvailabilityPromise = null;
};
