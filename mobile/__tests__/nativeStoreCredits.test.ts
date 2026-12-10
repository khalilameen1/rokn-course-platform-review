const mockAssert = jest.fn();
const mockCapture = jest.fn();
jest.mock('../src/services/accountStorage', () => ({
  captureAccountSessionBoundary: (...args: unknown[]) => mockCapture(...args),
  assertAccountSessionBoundary: (...args: unknown[]) => mockAssert(...args),
}));
jest.mock('expo-iap', () => {
  throw new Error('Credit observers must not load the store bridge');
});

describe('native store credit delivery', () => {
  const credited = {
    success: true,
    pending: false,
    cancelled: false,
    coinsAdded: 600,
    orderRef: 'paid-receipt',
  };
  const boundary = {scope: 'scope-a', epoch: 1};

  beforeEach(() => {
    jest.resetModules();
    mockCapture.mockReset().mockResolvedValue(boundary);
    mockAssert.mockReset();
  });

  const load = () => ({
    ...(require('../src/services/nativeStoreCredits') as typeof import('../src/services/nativeStoreCredits')),
    ...(require('../src/services/walletSettlement') as typeof import('../src/services/walletSettlement')),
  });

  it('announces a verified receipt once on the wallet settlement channel and isolates a failing observer', async () => {
    const {emitNativeStoreCreditOnce, subscribeWalletSettlements} = load();
    const broken = jest.fn(() => {
      throw new Error('Screen no longer mounted');
    });
    const healthy = jest.fn();
    subscribeWalletSettlements(broken);
    subscribeWalletSettlements(healthy);

    await expect(
      emitNativeStoreCreditOnce('receipt-1', credited, boundary.scope),
    ).resolves.toBeUndefined();
    await emitNativeStoreCreditOnce('receipt-1', credited, boundary.scope);
    expect(broken).toHaveBeenCalledTimes(1);
    expect(healthy).toHaveBeenCalledTimes(1);
    expect(healthy).toHaveBeenCalledWith(boundary);
    expect(mockAssert).toHaveBeenCalledWith(boundary);
  });

  it('allows recovery to retry delivery after a local account lookup failure', async () => {
    const {emitNativeStoreCreditOnce, subscribeWalletSettlements} = load();
    const listener = jest.fn();
    subscribeWalletSettlements(listener);
    mockCapture.mockRejectedValueOnce(new Error('Storage unavailable'));
    await expect(
      emitNativeStoreCreditOnce('retry-receipt', credited, boundary.scope),
    ).resolves.toBeUndefined();
    expect(listener).not.toHaveBeenCalled();
    await emitNativeStoreCreditOnce('retry-receipt', credited, boundary.scope);
    expect(listener).toHaveBeenCalledTimes(1);
  });

  it('retries delivery after the account changes before the wallet receives it', async () => {
    const {emitNativeStoreCreditOnce, subscribeWalletSettlements} = load();
    const listener = jest.fn();
    subscribeWalletSettlements(listener);
    mockAssert.mockImplementationOnce(() => {
      throw new Error('ACCOUNT_CHANGED_DURING_REQUEST');
    });

    await emitNativeStoreCreditOnce('switched-receipt', credited, boundary.scope);
    expect(listener).not.toHaveBeenCalled();

    mockCapture.mockResolvedValueOnce({...boundary, epoch: 3});
    await emitNativeStoreCreditOnce('switched-receipt', credited, boundary.scope);
    expect(listener).toHaveBeenCalledWith({...boundary, epoch: 3});
  });

  it('coalesces concurrent delivery and respects unsubscription', async () => {
    const {emitNativeStoreCreditOnce, subscribeWalletSettlements} = load();
    const listener = jest.fn();
    const unsubscribe = subscribeWalletSettlements(listener);
    await Promise.all([
      emitNativeStoreCreditOnce('concurrent-receipt', credited, boundary.scope),
      emitNativeStoreCreditOnce('concurrent-receipt', credited, boundary.scope),
    ]);
    expect(listener).toHaveBeenCalledTimes(1);
    unsubscribe();
    await emitNativeStoreCreditOnce('later-receipt', credited, boundary.scope);
    expect(listener).toHaveBeenCalledTimes(1);
  });

  it('never emits pending or rejected outcomes and keeps deduplication memory bounded', async () => {
    const {emitNativeStoreCreditOnce, subscribeWalletSettlements} = load();
    const listener = jest.fn();
    subscribeWalletSettlements(listener);
    await emitNativeStoreCreditOnce(
      'pending',
      {...credited, success: false, pending: true},
      boundary.scope,
    );
    expect(mockCapture).not.toHaveBeenCalled();
    for (let index = 0; index < 129; index += 1) {
      await emitNativeStoreCreditOnce('bounded-' + index, credited, boundary.scope);
    }
    await emitNativeStoreCreditOnce('bounded-128', credited, boundary.scope);
    expect(listener).toHaveBeenCalledTimes(129);
    await emitNativeStoreCreditOnce('bounded-0', credited, boundary.scope);
    expect(listener).toHaveBeenCalledTimes(130);
  });
});
