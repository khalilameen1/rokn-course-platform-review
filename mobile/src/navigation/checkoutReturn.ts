import {
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
  type AccountSessionBoundary,
} from '../services/accountStorage';
import {serverNowMs} from '../utils/serverClock';
import {nextNavigationIntentTime} from './externalNavigationTap';
import {createKeyedAsyncQueue} from '../utils/keyedAsyncQueue';
import {
  checkoutReturnStorageKey,
  readCheckoutReturn,
  removeCheckoutReturn,
  writeCheckoutReturn,
} from '../services/navigationReturnStorage';
import {safeLoginReturnTo} from './authReturn';
import type {LoginReturnTo} from './types';

const CHECKOUT_RETURN_TTL_MS = 30 * 60 * 1000;
const withCheckoutReturnWrite = createKeyedAsyncQueue();

type CheckoutReturnEnvelope = {
  returnTo: LoginReturnTo;
  createdAt: number;
  checkoutId?: string;
};

export type PendingCheckoutReturnClaim = CheckoutReturnEnvelope & {
  accountBoundary: AccountSessionBoundary;
  receipt: string;
  storageKey: string;
};

const asRecord = (value: unknown): Record<string, unknown> | null =>
  typeof value === 'object' && value !== null && !Array.isArray(value)
    ? (value as Record<string, unknown>)
    : null;

const removeCheckoutReturnIfUnchanged = (
  storageKey: string,
  receipt: string,
  accountBoundary: AccountSessionBoundary,
) =>
  withCheckoutReturnWrite(storageKey, async () => {
    assertAccountSessionBoundary(accountBoundary);
    const current = await readCheckoutReturn(storageKey);
    assertAccountSessionBoundary(accountBoundary);
    if (current !== receipt) return false;
    await removeCheckoutReturn(storageKey);
    assertAccountSessionBoundary(accountBoundary);
    return true;
  });

/** Persist only a canonical in-app destination, never provider/browser data. */
export const savePendingCheckoutReturn = async (
  value: unknown,
  boundary?: AccountSessionBoundary,
  checkoutId?: string,
) => {
  const returnTo = safeLoginReturnTo(value);
  if (!returnTo) return undefined;
  const owner = boundary || (await captureAccountSessionBoundary());
  assertAccountSessionBoundary(owner);
  const envelope: CheckoutReturnEnvelope = {
    returnTo,
    createdAt: nextNavigationIntentTime(),
    checkoutId,
  };
  const receipt = JSON.stringify(envelope);
  const storageKey = await checkoutReturnStorageKey(owner);
  await withCheckoutReturnWrite(storageKey, async () => {
    assertAccountSessionBoundary(owner);
    await writeCheckoutReturn(storageKey, receipt);
    assertAccountSessionBoundary(owner);
  });
  return {
    accountBoundary: owner,
    ...envelope,
    receipt,
    storageKey,
  } satisfies PendingCheckoutReturnClaim;
};

export const claimPendingCheckoutReturn = async (): Promise<
  PendingCheckoutReturnClaim | undefined
> => {
  const accountBoundary = await captureAccountSessionBoundary();
  const storageKey = await checkoutReturnStorageKey(accountBoundary);
  await withCheckoutReturnWrite.waitForPending(storageKey);
  assertAccountSessionBoundary(accountBoundary);
  const receipt = await readCheckoutReturn(storageKey);
  assertAccountSessionBoundary(accountBoundary);
  if (!receipt) return undefined;
  let envelope: Record<string, unknown> | null;
  try {
    envelope = asRecord(JSON.parse(receipt));
  } catch {
    await removeCheckoutReturnIfUnchanged(storageKey, receipt, accountBoundary);
    return undefined;
  }
  const createdAt = Number(envelope?.createdAt);
  const age = serverNowMs() - createdAt;
  const returnTo = safeLoginReturnTo(envelope?.returnTo);
  if (
    !returnTo ||
    !Number.isFinite(createdAt) ||
    age < -60_000 ||
    age > CHECKOUT_RETURN_TTL_MS
  ) {
    await removeCheckoutReturnIfUnchanged(storageKey, receipt, accountBoundary);
    return undefined;
  }
  const checkoutId = typeof envelope?.checkoutId === 'string' ? envelope.checkoutId : undefined;
  return {accountBoundary, returnTo, createdAt, receipt, storageKey, checkoutId};
};

export const acknowledgePendingCheckoutReturn = async (
  claim: PendingCheckoutReturnClaim,
) =>
  removeCheckoutReturnIfUnchanged(
    claim.storageKey,
    claim.receipt,
    claim.accountBoundary,
  );

export const discardPendingCheckoutReturnBefore = async (openedAt: number) => {
  const claim = await claimPendingCheckoutReturn();
  if (claim && claim.createdAt < openedAt) {
    await acknowledgePendingCheckoutReturn(claim);
  }
};
