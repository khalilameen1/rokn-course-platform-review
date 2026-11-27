import axios, {type AxiosInstance} from 'axios';
import {roknApiUrl} from '../constants/apiBaseUrl';
import {observeServerTime, serverNowMs} from '../utils/serverClock';
import {
  completeCredentialExchange,
  peekSecureSession,
  prepareCredentialExchange,
  readCurrentRotation,
} from './secureSession';
import {
  rotatingCredentialsFromResponse,
  secureDeleteItem,
  secureGetItem,
  secureSetItem,
} from './secureSessionStorage';

export const ROTATING_SESSION_HEADER = {
  'X-Rokn-Session-Protocol': 'rotating-v1',
};

let transport: AxiosInstance | undefined;
const refreshTransport = () =>
  (transport ??= axios.create({baseURL: roknApiUrl, timeout: 8_000}));
let flight: {bindingHash: string; promise: Promise<string>} | undefined;
const REVOCATION_KEY = 'rokn.auth.pending-session-revocations.v1';
const REVOCATION_LIFETIME_MS = 60 * 24 * 60 * 60_000;
type PendingRevocation = {token: string; queuedAt: number};
let revocationTail: Promise<unknown> = Promise.resolve();
let revocationFlush: Promise<void> | undefined;

const withRevocations = <T>(operation: () => Promise<T>): Promise<T> => {
  const result = revocationTail.then(operation, operation);
  revocationTail = result.catch(() => undefined);
  return result;
};

const readRevocations = async (): Promise<PendingRevocation[]> => {
  const raw = await secureGetItem(REVOCATION_KEY);
  if (!raw) return [];
  const records = JSON.parse(raw) as PendingRevocation[];
  return records.filter(
    record => record.queuedAt > serverNowMs() - REVOCATION_LIFETIME_MS,
  );
};

const saveRevocations = (records: PendingRevocation[]) =>
  records.length
    ? secureSetItem(REVOCATION_KEY, JSON.stringify(records))
    : secureDeleteItem(REVOCATION_KEY);

export const flushSessionRevocations = () => {
  if (revocationFlush) return revocationFlush;
  const flush = (async () => {
    const records = await withRevocations(readRevocations);
    for (const {token} of records) {
      try {
        const response = await refreshTransport().post('session/revoke', {
          refresh_token: token,
        });
        if (response.data?.success !== true) return;
      } catch {
        // The next connectivity event retries the securely persisted request.
        return;
      }
      await withRevocations(async () =>
        saveRevocations(
          (await readRevocations()).filter(record => record.token !== token),
        ),
      );
    }
  })().finally(() => {
    if (revocationFlush === flush) revocationFlush = undefined;
  });
  revocationFlush = flush;
  return flush;
};

export const refreshNativeSession = (
  bindingHash: string,
  requestBearer: string,
  force = false,
): Promise<string> => {
  const current = readCurrentRotation(bindingHash);
  const rotation = current?.rotation;
  if (!current || !rotation)
    return Promise.reject(new Error('ACCOUNT_CHANGED_DURING_REQUEST'));
  if (flight?.bindingHash === bindingHash) return flight.promise;
  if (
    rotation.expiresAt > serverNowMs() + 30_000 &&
    (!force || current.apiToken !== requestBearer)
  ) {
    return Promise.resolve(current.apiToken);
  }

  const promise = (async () => {
    const pending = await prepareCredentialExchange(
      bindingHash,
      current.apiToken,
    );
    if (!pending) throw new Error('ACCOUNT_CHANGED_DURING_REQUEST');
    let result;
    try {
      result = await refreshTransport().post('session/refresh', {
        refresh_token: pending.refreshToken,
        exchange_id: pending.exchangeId,
      });
    } catch (error: unknown) {
      // The original Axios error carries the refresh credential in config.data.
      // Keep it away from general transport diagnostics and error reporting.
      const failure = axios.isAxiosError(error) ? error : undefined;
      if (failure?.response?.status === 401)
        throw new Error('REFRESH_TOKEN_INVALID');
      throw Object.assign(new Error('SESSION_REFRESH_UNAVAILABLE'), {
        code: failure?.code,
        response: failure?.response
          ? {status: failure.response.status}
          : undefined,
      });
    }
    observeServerTime(result.data?.server_time ?? result.headers?.date);
    const updated = rotatingCredentialsFromResponse(result.data?.data);
    if (!updated) throw new Error('SESSION_REFRESH_INVALID_RESPONSE');
    const bearer = await completeCredentialExchange(
      bindingHash,
      pending.exchangeId,
      updated,
    );
    if (!bearer) throw new Error('ACCOUNT_CHANGED_DURING_REQUEST');
    return bearer;
  })().finally(() => {
    if (flight?.promise === promise) flight = undefined;
  });
  flight = {bindingHash, promise};
  return promise;
};

export const revokeRotatingNativeSession = async (expectedEpoch?: number) => {
  const snapshot = peekSecureSession();
  if (!snapshot.rotationKey) return false;
  if (expectedEpoch !== undefined && snapshot.epoch !== expectedEpoch) {
    throw new Error('ACCOUNT_CHANGED_DURING_REQUEST');
  }
  const current = readCurrentRotation(snapshot.rotationKey);
  if (!current || !current.rotation) return false;
  const token = current.rotation.refreshToken;
  await withRevocations(async () => {
    const pending = await readRevocations();
    if (pending.some(record => record.token === token)) return;
    await saveRevocations([...pending, {token, queuedAt: serverNowMs()}]);
  });
  await flushSessionRevocations().catch(() => undefined);
  return true;
};
