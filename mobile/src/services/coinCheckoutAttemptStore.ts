import {z} from 'zod';
import {numeric} from './api/responseDecoding';
import * as Crypto from 'expo-crypto';
import {
  accountScopedStorageKey,
  assertAccountSessionBoundary,
  getItem,
  removeItem,
  saveItem,
} from './accountStorage';
import type {AccountSessionBoundary} from './accountStorage';
import type {CoinCheckoutAttempt} from './coinCheckoutTypes';
import {settleWithin} from '../utils/settleWithin';
import {createKeyedAsyncQueue} from '../utils/keyedAsyncQueue';

type CoinCheckoutLedger = {
  attempts: CoinCheckoutAttempt[];
};

const CHECKOUT_ATTEMPT_KEY = '@rokn/coin-checkout-attempt/v2';
const ORDER_REFERENCE_PATTERN = /^[a-zA-Z0-9_-]{8,100}$/;
const serializeLedgerMutation = createKeyedAsyncQueue();

export const coinCheckoutOwnerKey = (boundary: AccountSessionBoundary) =>
  accountScopedStorageKey(CHECKOUT_ATTEMPT_KEY, boundary);

const withStorageLock = async <T>(
  boundary: AccountSessionBoundary,
  operation: (storageKey: string) => Promise<T>,
): Promise<T> => {
  assertAccountSessionBoundary(boundary);
  const storageKey = await coinCheckoutOwnerKey(boundary);
  // All packages share this account's ledger, but another account must not
  // wait for a stalled cleanup belonging to the previous session.
  return serializeLedgerMutation(storageKey, async () => {
    assertAccountSessionBoundary(boundary);
    return operation(storageKey);
  });
};

const positiveInteger = numeric.pipe(z.int().positive());
const attemptSchema = z
  .object({
    idempotencyKey: z.uuidv4().toLowerCase(),
    packageId: positiveInteger,
    expectedPrice: numeric.pipe(z.number().positive()),
    expectedCoins: positiveInteger,
    createdAt: z
      .string()
      .trim()
      .refine(value => Number.isFinite(Date.parse(value))),
    orderRef: z
      .string()
      .trim()
      .pipe(z.union([z.literal(''), z.string().regex(ORDER_REFERENCE_PATTERN)]))
      .nullish(),
  })
  .transform(({orderRef, ...attempt}) =>
    orderRef ? {...attempt, orderRef} : attempt,
  );

const normalizeLedger = (value: unknown): CoinCheckoutAttempt[] => {
  if (!value || typeof value !== 'object') return [];
  const rawAttempts = (value as Partial<CoinCheckoutLedger>).attempts;
  if (!Array.isArray(rawAttempts)) return [];

  const byPackage = new Map<number, CoinCheckoutAttempt>();
  rawAttempts.forEach(raw => {
    const attempt = attemptSchema.safeParse(raw);
    if (attempt.success) byPackage.set(attempt.data.packageId, attempt.data);
  });
  return [...byPackage.values()];
};

const saveAttempts = async (
  storageKey: string,
  attempts: CoinCheckoutAttempt[],
) => {
  if (attempts.length === 0) {
    await removeItem(storageKey);
    return true;
  }
  return saveItem(storageKey, {attempts} satisfies CoinCheckoutLedger);
};

export const readCoinCheckoutAttempts = async (
  boundary: AccountSessionBoundary,
) => {
  assertAccountSessionBoundary(boundary);
  const attempts = normalizeLedger(
    await getItem(await coinCheckoutOwnerKey(boundary)),
  );
  assertAccountSessionBoundary(boundary);
  return attempts;
};

export const readCoinCheckoutAttempt = async (
  packageId: number,
  boundary: AccountSessionBoundary,
) => {
  const attempts = await readCoinCheckoutAttempts(boundary);
  return attempts.find(attempt => attempt.packageId === packageId) ?? null;
};

export const getOrCreateCoinCheckoutAttempt = async (
  packageId: number,
  expectedPrice: number,
  expectedCoins: number,
  boundary: AccountSessionBoundary,
): Promise<CoinCheckoutAttempt> =>
  withStorageLock(boundary, async storageKey => {
    const attempts = normalizeLedger(await getItem(storageKey));
    assertAccountSessionBoundary(boundary);
    const stored = attempts.find(attempt => attempt.packageId === packageId);
    if (stored) return stored;

    const attempt = {
      idempotencyKey: Crypto.randomUUID().toLowerCase(),
      packageId,
      expectedPrice,
      expectedCoins,
      createdAt: new Date().toISOString(),
    } satisfies CoinCheckoutAttempt;
    const persisted = await saveAttempts(storageKey, [...attempts, attempt]);
    if (!persisted) throw new Error('CHECKOUT_IDEMPOTENCY_UNAVAILABLE');
    return attempt;
  });

export const rememberCoinCheckoutOrder = async (
  attempt: CoinCheckoutAttempt,
  orderRef: string,
  boundary: AccountSessionBoundary,
) =>
  withStorageLock(boundary, async storageKey => {
    const attempts = normalizeLedger(await getItem(storageKey));
    assertAccountSessionBoundary(boundary);
    const current = attempts.find(
      candidate => candidate.idempotencyKey === attempt.idempotencyKey,
    );
    if (!current) {
      return saveAttempts(storageKey, [
        ...attempts.filter(
          candidate => candidate.packageId !== attempt.packageId,
        ),
        {...attempt, orderRef},
      ]);
    }
    return saveAttempts(
      storageKey,
      attempts.map(candidate =>
        candidate.idempotencyKey === attempt.idempotencyKey
          ? {...candidate, orderRef}
          : candidate,
      ),
    );
  });

export const reassociateCoinCheckoutAttempt = async (
  attempt: CoinCheckoutAttempt,
  serverAttempt: {
    packageId: number;
    orderRef: string;
    expectedPrice: number;
    expectedCoins: number;
  },
  boundary: AccountSessionBoundary,
) =>
  withStorageLock(boundary, async storageKey => {
    const attempts = normalizeLedger(await getItem(storageKey));
    assertAccountSessionBoundary(boundary);
    const replacement = attemptSchema.safeParse({
      idempotencyKey: attempt.idempotencyKey,
      packageId: serverAttempt.packageId,
      expectedPrice: serverAttempt.expectedPrice,
      expectedCoins: serverAttempt.expectedCoins,
      createdAt: attempt.createdAt,
      orderRef: serverAttempt.orderRef,
    });
    if (!replacement.success)
      throw new Error('CHECKOUT_RECOVERY_RECORD_INVALID');

    return saveAttempts(storageKey, [
      ...attempts.filter(
        candidate =>
          candidate.idempotencyKey !== attempt.idempotencyKey &&
          candidate.packageId !== serverAttempt.packageId,
      ),
      replacement.data,
    ]);
  });

export const clearCoinCheckoutAttempt = async (
  expectedIdempotencyKey: string,
  boundary: AccountSessionBoundary,
) => {
  // Terminal server truth can be delivered while this optional cleanup waits
  // for native storage. Keep the raw operation in the existing queue so a
  // later required intent write cannot overtake its removal.
  const cleanup = withStorageLock(boundary, async storageKey => {
    const attempts = normalizeLedger(await getItem(storageKey));
    assertAccountSessionBoundary(boundary);
    await saveAttempts(
      storageKey,
      attempts.filter(
        attempt => attempt.idempotencyKey !== expectedIdempotencyKey,
      ),
    );
  });
  await settleWithin(cleanup, undefined);
  assertAccountSessionBoundary(boundary);
};
