import AsyncStorage from '@react-native-async-storage/async-storage';

let mockOwner = {epoch: 0, scope: 'user-a'};

jest.mock('../src/services/accountStorage', () => ({
  accountScopedStorageKey: jest.fn(
    async (key: string, owner = mockOwner) => `${key}:${owner.scope}`,
  ),
  assertAccountSessionBoundary: jest.fn((owner: typeof mockOwner) => {
    if (owner.epoch !== mockOwner.epoch || owner.scope !== mockOwner.scope)
      throw new Error('ACCOUNT_CHANGED_DURING_REQUEST');
  }),
  captureAccountSessionBoundary: jest.fn(async () => ({...mockOwner})),
}));

jest.mock('../src/services/operationalTelemetry', () => ({
  reportClientError: jest.fn(async () => undefined),
}));

import {
  acknowledgePendingCheckoutReturn,
  claimPendingCheckoutReturn,
  discardPendingCheckoutReturnBefore,
  savePendingCheckoutReturn,
} from '../src/navigation/checkoutReturn';
import {reportClientError} from '../src/services/operationalTelemetry';
import {serverNowMs} from '../src/utils/serverClock';

describe('checkout return recovery', () => {
  beforeEach(async () => {
    mockOwner = {epoch: 0, scope: 'user-a'};
    jest.mocked(reportClientError).mockClear();
    await AsyncStorage.clear();
  });

  it('reports failed reads, writes and acknowledgements without consuming a live receipt', async () => {
    const destination = {name: 'Wallet'};
    const failure = new Error('Native storage unavailable');
    jest.mocked(AsyncStorage.setItem).mockRejectedValueOnce(failure);
    await expect(savePendingCheckoutReturn(destination)).rejects.toBe(failure);

    const saved = (await savePendingCheckoutReturn(destination))!;
    jest.mocked(AsyncStorage.getItem).mockRejectedValueOnce(failure);
    await expect(claimPendingCheckoutReturn()).rejects.toBe(failure);
    jest.mocked(AsyncStorage.removeItem).mockRejectedValueOnce(failure);
    await expect(acknowledgePendingCheckoutReturn(saved)).rejects.toBe(failure);

    expect(await claimPendingCheckoutReturn()).toEqual(saved);
    expect(await acknowledgePendingCheckoutReturn(saved)).toBe(true);
    expect(reportClientError).toHaveBeenCalledTimes(3);
    expect(reportClientError).toHaveBeenNthCalledWith(1, failure, {
      source: 'checkout_return_write',
    });
    expect(reportClientError).toHaveBeenNthCalledWith(2, failure, {
      source: 'checkout_return_read',
    });
    expect(reportClientError).toHaveBeenNthCalledWith(3, failure, {
      source: 'checkout_return_remove',
    });
  });

  it('survives a killed caller and is acknowledged once after navigation', async () => {
    const saved = await savePendingCheckoutReturn({
      name: 'CourseDetails',
      params: {courseId: '52', openPurchase: true, providerUrl: 'hidden'},
    });
    const claimed = await claimPendingCheckoutReturn();

    expect(claimed?.returnTo).toEqual({
      name: 'CourseDetails',
      params: {
        courseId: '52',
        openCodeRedemption: false,
        openFullTrackUpgrade: false,
        openPurchase: true,
        resumeAfterPreview: false,
        resumeReelId: undefined,
      },
    });
    expect(await acknowledgePendingCheckoutReturn(claimed!)).toBe(true);
    expect(await claimPendingCheckoutReturn()).toBeUndefined();
    expect(saved?.receipt).toBe(claimed?.receipt);
  });

  it('does not block a new account behind an old account acknowledgement', async () => {
    const oldClaim = await savePendingCheckoutReturn({name: 'Wallet'});
    const originalRemoveItem = AsyncStorage.removeItem.bind(AsyncStorage);
    let release!: () => void;
    let signalStarted!: () => void;
    const started = new Promise<void>(resolve => (signalStarted = resolve));
    const gate = new Promise<void>(resolve => (release = resolve));
    jest.mocked(AsyncStorage.removeItem).mockImplementationOnce(async key => {
      signalStarted();
      await gate;
      await originalRemoveItem(key);
    });
    const oldOutcome = acknowledgePendingCheckoutReturn(oldClaim!).then(
      value => value,
      (error: unknown) => error,
    );
    let saved = false;
    let next: ReturnType<typeof savePendingCheckoutReturn> | undefined;
    try {
      await started;
      mockOwner = {epoch: 1, scope: 'user-b'};
      next = savePendingCheckoutReturn({
        name: 'CourseDetails',
        params: {courseId: '71'},
      }).then(value => {
        saved = true;
        return value;
      });
      for (let turn = 0; turn < 20; turn += 1) await Promise.resolve();
      expect(saved).toBe(true);
    } finally {
      release();
      await oldOutcome;
      await next;
    }
    await expect(oldOutcome).resolves.toEqual(
      new Error('ACCOUNT_CHANGED_DURING_REQUEST'),
    );
    const claimed = await claimPendingCheckoutReturn();
    expect(claimed?.accountBoundary.scope).toBe('user-b');
    expect(claimed?.returnTo).toMatchObject({
      name: 'CourseDetails',
      params: {courseId: '71'},
    });
  });

  it('retires a save already in flight when a newer destination opens', async () => {
    const originalSetItem = AsyncStorage.setItem.bind(AsyncStorage);
    let releaseWrite!: () => void;
    let markWriteStarted!: () => void;
    const writeStarted = new Promise<void>(resolve => {
      markWriteStarted = resolve;
    });
    const writeGate = new Promise<void>(resolve => {
      releaseWrite = resolve;
    });
    jest
      .mocked(AsyncStorage.setItem)
      .mockImplementationOnce(async (key, value) => {
        markWriteStarted();
        await writeGate;
        await originalSetItem(key, value);
      });
    const saved = savePendingCheckoutReturn({
      name: 'CourseDetails',
      params: {courseId: '52', openPurchase: true},
    });
    try {
      await writeStarted;
      const clearing = discardPendingCheckoutReturnBefore(serverNowMs() + 1);
      for (let turn = 0; turn < 20; turn += 1) await Promise.resolve();
      releaseWrite();

      await expect(saved).resolves.toBeDefined();
      await clearing;
      await expect(claimPendingCheckoutReturn()).resolves.toBeUndefined();

      const newer = (await savePendingCheckoutReturn({
        name: 'CourseDetails',
        params: {courseId: '71', openPurchase: true},
      }))!;
      await discardPendingCheckoutReturnBefore(newer.createdAt);
      await expect(claimPendingCheckoutReturn()).resolves.toEqual(newer);
    } finally {
      releaseWrite();
    }
  });

  it('does not let an older acknowledgement delete a newer checkout return', async () => {
    const older = await savePendingCheckoutReturn({name: 'Wallet'});
    expect(older).toBeDefined();

    const originalRemoveItem = AsyncStorage.removeItem.bind(AsyncStorage);
    let releaseRemove!: () => void;
    let markRemoveStarted!: () => void;
    const removeStarted = new Promise<void>(resolve => {
      markRemoveStarted = resolve;
    });
    const removeGate = new Promise<void>(resolve => {
      releaseRemove = resolve;
    });
    jest.mocked(AsyncStorage.removeItem).mockImplementationOnce(async key => {
      markRemoveStarted();
      await removeGate;
      await originalRemoveItem(key);
    });

    const acknowledgeOlder = acknowledgePendingCheckoutReturn(older!);
    await removeStarted;
    const saveNewer = savePendingCheckoutReturn({
      name: 'CourseDetails',
      params: {courseId: '71', openPurchase: true},
    });
    releaseRemove();
    await expect(acknowledgeOlder).resolves.toBe(true);
    const newer = await saveNewer;

    const claimed = await claimPendingCheckoutReturn();
    expect(claimed?.receipt).toBe(newer?.receipt);
    expect(claimed?.returnTo).toMatchObject({
      name: 'CourseDetails',
      params: {courseId: '71', openPurchase: true},
    });
  });
});
