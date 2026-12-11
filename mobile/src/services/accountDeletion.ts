import AsyncStorage from '@react-native-async-storage/async-storage';
import {publicRequest, type RoknRequestConfig} from '../constants/api';
import {httpFailureOf} from '../constants/apiHttpError';
import {secureRandomUuid} from '../utils/secureRandom';
import {sha256Hex} from '../utils/sha256';
import {reportBackgroundWriteFailure} from './backgroundFailure';
import {networkFailureKind} from './networkExperience';

export type AccountDeletionResult = {
  cleanupPending: boolean;
  message?: string;
};

const isRecord = (value: unknown): value is Record<string, unknown> =>
  typeof value === 'object' && value !== null;

export const deletionBlockedByProvider = (code: unknown) =>
  code === 'apple_revocation_unavailable' || code === 'account_deletion_unavailable';

const pendingDeletionKey = (bearer: string, scope: string) =>
  `@rokn/account-deletion-pending/v1:${sha256Hex(bearer)}:${scope}`;

const deletionRequestConfig = (bearer: string, recoveryKey: string): RoknRequestConfig => ({
  headers: {Authorization: `Bearer ${bearer}`, ...(recoveryKey === '1' ? {} : {'X-Deletion-Recovery': recoveryKey})},
  skipPersistedSessionInvalidation: true,
});

const readDeletionReceipt = async (
  requestConfig: RoknRequestConfig,
): Promise<'confirmed' | 'none' | 'unavailable'> => {
  try {
    const receipt = await publicRequest.get('account-deletion/receipt', {
      ...requestConfig,
      timeout: 4_000,
    });
    return receipt.data?.success === true &&
      receipt.data.data?.deletion_committed === true
      ? 'confirmed'
      : 'unavailable';
  } catch (error) {
    return httpFailureOf(error).status === 404 ? 'none' : 'unavailable';
  }
};

export const recoverPendingAccountDeletion = async (
  bearer: string,
  scope: string,
) => {
  const key = pendingDeletionKey(bearer, scope);
  const recoveryKey = await AsyncStorage.getItem(key);
  if (!recoveryKey) return 'none';
  const result = await readDeletionReceipt(deletionRequestConfig(bearer, recoveryKey));
  if (result === 'none') {
    await AsyncStorage.removeItem(key).catch(
      reportBackgroundWriteFailure('account_deletion_receipt_marker'),
    );
  }
  return result;
};

export const deleteRemoteAccount = async (
  reauthToken: string,
  scope: string,
): Promise<AccountDeletionResult> => {
  const pendingKey = pendingDeletionKey(reauthToken, scope);
  const existing = await AsyncStorage.getItem(pendingKey);
  const recoveryKey = existing && existing !== '1' ? existing : secureRandomUuid();
  await AsyncStorage.setItem(pendingKey, recoveryKey);
  const requestConfig = deletionRequestConfig(reauthToken, recoveryKey);
  try {
    const response = await publicRequest.post<{data?: unknown}>(
      'delete-account',
      {},
      requestConfig,
    );
    return deletionResult(response.data);
  } catch (error) {
    const {status, data} = httpFailureOf(error);
    if (
      networkFailureKind(error) === 'cancelled' ||
      deletionBlockedByProvider(data.code) ||
      (status > 0 && status < 500 && status !== 408)
    ) {
      await AsyncStorage.removeItem(pendingKey).catch(
        reportBackgroundWriteFailure('account_deletion_receipt_marker'),
      );
      throw error;
    }
    // Read the original operation's receipt. The deleted bearer never
    // authorizes another mutation, even if the first response was lost.
    if ((await readDeletionReceipt(requestConfig)) === 'confirmed') {
      return {cleanupPending: true};
    }
    throw error;
  }
};

const deletionResult = (responseData: {
  data?: unknown;
}): AccountDeletionResult => {
  const nested = responseData?.data;
  const body: Record<string, unknown> = isRecord(nested)
    ? nested
    : isRecord(responseData)
    ? responseData
    : {};
  const deletionStatus = String(body.deletion_status || '').trim();
  if (
    body.success !== true ||
    !['completed', 'cleanup_pending'].includes(deletionStatus)
  ) {
    throw new Error('INVALID_ACCOUNT_DELETION_RESPONSE');
  }
  return {
    cleanupPending: deletionStatus === 'cleanup_pending',
    message: typeof body.message === 'string' ? body.message : undefined,
  };
};

/** Close a short-lived reauthentication session when deletion did not run. */
export const revokeReauthenticationSession = async (token: string) => {
  const sessionToken = token.trim();
  if (!sessionToken) return;
  await publicRequest.post('logout', {}, {
    headers: {Authorization: `Bearer ${sessionToken}`},
    skipPersistedSessionInvalidation: true,
  } as RoknRequestConfig);
};
