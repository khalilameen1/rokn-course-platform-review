import AsyncStorage from '@react-native-async-storage/async-storage';

const mockExpoIap = {
  fetchProducts: jest.fn(),
  finishTransaction: jest.fn(),
  getAvailablePurchases: jest.fn(),
  initConnection: jest.fn(),
  purchaseErrorListener: jest.fn(),
  purchaseUpdatedListener: jest.fn(),
  requestPurchase: jest.fn(),
};
const mockApi = {
  get: jest.fn(),
  post: jest.fn(),
};
let mockAccountScope = 'user-a';
let mockAccountEpoch = 1;
let mockScopeUnavailable = false;

jest.mock('expo-iap', () => mockExpoIap);
jest.mock('../src/constants/api', () => ({publicRequest: mockApi}));
jest.mock('../src/services/accountStorage', () => ({
  captureAccountSessionBoundary: async () => {
    if (mockScopeUnavailable) throw new Error('Account storage unavailable');
    return {scope: mockAccountScope, epoch: mockAccountEpoch};
  },
  assertAccountSessionBoundary: (boundary: {scope: string; epoch: number}) => {
    if (boundary.scope !== mockAccountScope || boundary.epoch !== mockAccountEpoch)
      throw new Error('ACCOUNT_CHANGED_DURING_REQUEST');
  },
  accountScopedStorageKey: async (key: string, boundary: {scope: string}) =>
    `${key}:${boundary.scope}`,
}));
jest.mock('../src/constants/distribution', () => ({
  DISTRIBUTION_CHANNEL: 'play',
  IS_APP_STORE_DISTRIBUTION: false,
  IS_PLAY_DISTRIBUTION: true,
}));
jest.mock('../src/services/operationalTelemetry', () => ({
  reportClientError: jest.fn(),
}));

describe('native store billing', () => {
  let purchaseUpdate: (purchase: Record<string, unknown>) => void;

  beforeEach(async () => {
    await AsyncStorage.clear();
    jest.resetModules();
    Object.values(mockExpoIap).forEach(mock => mock.mockReset());
    mockApi.get.mockReset();
    mockApi.post.mockReset();
    mockAccountScope = 'user-a';
    mockAccountEpoch = 1;
    mockScopeUnavailable = false;
    mockExpoIap.initConnection.mockResolvedValue(true);
    mockExpoIap.getAvailablePurchases.mockResolvedValue([]);
    mockExpoIap.purchaseUpdatedListener.mockImplementation(listener => {
      purchaseUpdate = listener;
      return {remove: jest.fn()};
    });

  });

  it('leaves receipts for recovery when the local account cannot be read', async () => {
    const {reconcileNativeStorePurchases} = require('../src/services/nativeStoreBilling');
    mockScopeUnavailable = true;
    await expect(reconcileNativeStorePurchases()).resolves.toEqual({
      pending: false,
    });
    expect(mockApi.get).not.toHaveBeenCalled();
    expect(mockApi.post).not.toHaveBeenCalled();
    expect(mockExpoIap.getAvailablePurchases).not.toHaveBeenCalled();
    expect(mockExpoIap.finishTransaction).not.toHaveBeenCalled();
  });

  it('leaves store receipts untouched while Rokn is in guest mode', async () => {
    mockAccountScope = 'guest-recovery';
    mockExpoIap.getAvailablePurchases.mockResolvedValue([
      {
        id: 'guest-visible-receipt',
        store: 'google',
        productId: 'rokn.coins.600',
        purchaseState: 'purchased',
        purchaseToken: 'receipt-owned-by-user-a',
        obfuscatedAccountIdAndroid: 'binding-user-a',
      },
    ]);
    const {
      reconcileNativeStorePurchases,
    } = require('../src/services/nativeStoreBilling');

    await expect(reconcileNativeStorePurchases()).resolves.toEqual({
      pending: false,
    });
    expect(mockApi.get).not.toHaveBeenCalled();
    expect(mockApi.post).not.toHaveBeenCalled();
    expect(mockExpoIap.finishTransaction).not.toHaveBeenCalled();
  });

  it('keeps a foreign receipt for its owner without blocking or finishing it under the current account', async () => {
    mockAccountScope = 'user-b';
    mockApi.get.mockImplementation(async () => ({
      data: {
        data: {google_obfuscated_account_id: `binding-${mockAccountScope}`},
      },
    }));
    mockApi.post.mockResolvedValue({
      data: {data: {coins_added: 600, finalize_transaction: true}},
    });
    mockExpoIap.getAvailablePurchases.mockResolvedValue([
      {
        id: 'foreign-receipt',
        store: 'google',
        productId: 'rokn.coins.600',
        purchaseState: 'purchased',
        purchaseToken: 'token-user-a',
        transactionId: 'GPA.A',
        obfuscatedAccountIdAndroid: 'binding-user-a',
      },
    ]);
    const {
      reconcileNativeStorePurchases,
    } = require('../src/services/nativeStoreBilling');

    await expect(reconcileNativeStorePurchases()).resolves.toEqual({
      pending: false,
    });
    expect(mockApi.post).not.toHaveBeenCalled();
    expect(mockExpoIap.finishTransaction).not.toHaveBeenCalled();

    mockAccountScope = 'user-a';
    await expect(reconcileNativeStorePurchases()).resolves.toMatchObject({
      pending: false,
    });
    expect(mockApi.post).toHaveBeenCalledTimes(1);
    expect(mockExpoIap.finishTransaction).toHaveBeenCalledTimes(1);
  });
  it('starts a fresh store scan after a replacement session for the same account', async () => {
    mockApi.get.mockResolvedValue({
      data: {data: {google_obfuscated_account_id: 'binding-user-a'}},
    });
    mockApi.post.mockResolvedValue({
      data: {data: {coins_added: 600, finalize_transaction: true}},
    });
    const purchase = {
      id: 'current-purchase',
      store: 'google',
      productId: 'rokn.coins.600',
      purchaseState: 'purchased',
      purchaseToken: 'current-receipt',
      obfuscatedAccountIdAndroid: 'binding-user-a',
    };
    let started!: () => void;
    const reading = new Promise<void>(resolve => (started = resolve));
    let completeOldScan!: (purchases: Array<typeof purchase>) => void;
    mockExpoIap.getAvailablePurchases
      .mockImplementationOnce(() => {
        started();
        return new Promise(resolve => (completeOldScan = resolve));
      })
      .mockResolvedValueOnce([purchase]);
    const {reconcileNativeStorePurchases} = require('../src/services/nativeStoreBilling');

    const prior = reconcileNativeStorePurchases();
    await reading;
    mockAccountEpoch += 1;
    const resumed = reconcileNativeStorePurchases();
    completeOldScan([{...purchase, id: 'previous-purchase', purchaseToken: 'previous-receipt'}]);

    await Promise.all([
      expect(prior).rejects.toThrow('ACCOUNT_CHANGED_DURING_REQUEST'),
      expect(resumed).resolves.toEqual({pending: false}),
    ]);
    expect(mockExpoIap.getAvailablePurchases).toHaveBeenCalledTimes(2);
    expect(mockApi.post).toHaveBeenCalledTimes(1);
    expect(mockApi.post).toHaveBeenCalledWith(
      'store-purchases/verify',
      expect.objectContaining({purchase_token: 'current-receipt'}),
    );
    expect(mockExpoIap.finishTransaction).toHaveBeenCalledWith({purchase, isConsumable: true});
  });

  it('processes a later purchased receipt through the store listener', async () => {
    mockApi.get.mockResolvedValue({data: {data: {google_obfuscated_account_id: 'owner'}}});
    mockApi.post.mockResolvedValue({data: {data: {coins_added: 10, finalize_transaction: true}}});
    const {reconcileNativeStorePurchases} = require('../src/services/nativeStoreBilling');
    await reconcileNativeStorePurchases();
    purchaseUpdate({id: 'received', store: 'google', productId: 'coins.10', purchaseState: 'purchased', purchaseToken: 'token', transactionId: 'GPA.1'});
    await new Promise(resolve => setTimeout(resolve, 0));
    expect(mockExpoIap.finishTransaction).toHaveBeenCalledTimes(1);
    expect(mockExpoIap.requestPurchase).not.toHaveBeenCalled();
  });

});
