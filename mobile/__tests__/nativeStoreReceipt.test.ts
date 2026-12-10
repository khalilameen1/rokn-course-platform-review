import type {Purchase} from 'expo-iap';

const mockFinish = jest.fn();
const mockVerify = jest.fn();
const mockScope = jest.fn();
const mockAssert = jest.fn();
const mockClearBinding = jest.fn();
let mockPlay = true;

jest.mock('expo-iap', () => ({finishTransaction: (...args: unknown[]) => mockFinish(...args)}));
jest.mock('../src/constants/api', () => ({
  publicRequest: {post: (...args: unknown[]) => mockVerify(...args)},
}));
jest.mock('../src/services/accountStorage', () => ({
  accountScopedStorageKey: (...args: unknown[]) => mockScope(...args),
  assertAccountSessionBoundary: (...args: unknown[]) => mockAssert(...args),
}));
jest.mock('../src/constants/distribution', () => ({
  get IS_PLAY_DISTRIBUTION() { return mockPlay; },
  get IS_APP_STORE_DISTRIBUTION() { return !mockPlay; },
}));
jest.mock('@react-native-async-storage/async-storage', () => ({
  removeItem: (...args: unknown[]) => mockClearBinding(...args),
}))

describe('native receipt verification ownership', () => {
  const purchase = {
    id: 'purchase', store: 'google', productId: 'coins.600',
    purchaseState: 'purchased', purchaseToken: 'signed-token', transactionId: 'transaction-1',
  } as unknown as Purchase;
  const owner = {scope: 'owner-a', epoch: 1};
  const accepted = {
    data: {data: {coins_added: 600, credited: true, finalize_transaction: true}},
  };

  beforeEach(() => {
    jest.resetModules();
    mockPlay = true;
    mockFinish.mockReset().mockResolvedValue(undefined);
    mockVerify.mockReset().mockResolvedValue(accepted);
    mockScope.mockReset().mockResolvedValue('obsolete-course-key');
    mockAssert.mockReset();
    mockClearBinding.mockReset().mockResolvedValue(undefined);
  });

  it('leaves pending purchases in the store without verification or finalization', async () => {
    const {verifyAndFinishNativePurchase} = require('../src/services/nativeStoreReceipt');
    await expect(verifyAndFinishNativePurchase(
      {...purchase, purchaseState: 'pending'}, owner,
    )).rejects.toThrow('STORE_PURCHASE_NOT_COMPLETED');
    expect(mockVerify).not.toHaveBeenCalled();
    expect(mockFinish).not.toHaveBeenCalled();
  });

  it('joins one receipt verification and rejects a different account trying to join it', async () => {
    const {verifyAndFinishNativePurchase} = require('../src/services/nativeStoreReceipt');
    let accept!: (value: typeof accepted) => void;
    let posted!: () => void;
    const posting = new Promise<void>(resolve => (posted = resolve));
    mockVerify.mockImplementationOnce(() => {
      posted();
      return new Promise(resolve => (accept = resolve));
    });
    const first = verifyAndFinishNativePurchase(purchase, owner);
    const duplicate = verifyAndFinishNativePurchase(purchase, owner);
    await posting;
    await expect(verifyAndFinishNativePurchase(purchase, {scope: 'owner-b', epoch: 2}))
      .rejects.toThrow('STORE_PURCHASE_ACCOUNT_CHANGED');
    expect(mockFinish).not.toHaveBeenCalled();
    accept(accepted);
    await expect(first).resolves.toMatchObject({success: true});
    await expect(duplicate).resolves.toMatchObject({success: true});
    expect(mockVerify).toHaveBeenCalledTimes(1);
    expect(mockFinish).toHaveBeenCalledTimes(1);
  });

  it('releases a failed verification for retry without finishing or clearing its binding', async () => {
    const {verifyAndFinishNativePurchase} = require('../src/services/nativeStoreReceipt');
    mockVerify.mockRejectedValueOnce(new Error('Server unavailable'));
    await expect(verifyAndFinishNativePurchase(purchase, owner))
      .rejects.toThrow('Server unavailable');
    expect(mockFinish).not.toHaveBeenCalled();
    expect(mockClearBinding).not.toHaveBeenCalled();
    await expect(verifyAndFinishNativePurchase(purchase, owner))
      .resolves.toMatchObject({success: true, coinsAdded: 600});
    expect(mockVerify).toHaveBeenCalledTimes(2);
  });

  it.each([
    {finalize_transaction: false, coins_added: 600},
    {finalize_transaction: true, coins_added: -1},
    {finalize_transaction: true, coins_added: 0, credited: true},
    {finalize_transaction: true, coins_added: 1.5},
  ])('never finishes an unauthorized or malformed server result %j', async data => {
    const {verifyAndFinishNativePurchase} = require('../src/services/nativeStoreReceipt');
    mockVerify.mockResolvedValue({data: {data}});
    await expect(verifyAndFinishNativePurchase(purchase, owner)).rejects.toThrow();
    expect(mockFinish).not.toHaveBeenCalled();
    expect(mockClearBinding).not.toHaveBeenCalled();
  });

  it.each([true, false])('respects server finalization for Google only (play=%s)', async play => {
    mockPlay = play;
    const {verifyAndFinishNativePurchase} = require('../src/services/nativeStoreReceipt');
    mockVerify.mockResolvedValue({
      data: {data: {...accepted.data.data, store_finalized: true}},
    });
    await verifyAndFinishNativePurchase(purchase, owner);
    expect(mockFinish).toHaveBeenCalledTimes(play ? 0 : 1);
    expect(mockVerify).toHaveBeenCalledWith(
      'store-purchases/verify', expect.objectContaining({provider: play ? 'google' : 'apple'}),
    );
  });

  it('discards the obsolete course hint after finishing a wallet-only receipt', async () => {
    const {verifyAndFinishNativePurchase} = require('../src/services/nativeStoreReceipt');
    mockFinish.mockRejectedValueOnce(new Error('Store temporarily unavailable'));
    await expect(verifyAndFinishNativePurchase(purchase, owner)).rejects.toThrow();
    expect(mockClearBinding).not.toHaveBeenCalled();
    await verifyAndFinishNativePurchase(purchase, owner);
    expect(mockClearBinding).toHaveBeenCalledTimes(1);
    expect(mockVerify.mock.calls[1][1]).not.toHaveProperty('checkout_id');
  });
});
