import AsyncStorage from '@react-native-async-storage/async-storage';

const mockBinding = '22222222-2222-4222-8222-222222222222';
const mockCheckout = '11111111-1111-4111-8111-111111111111';
const mockSdk = {
  initConnection: jest.fn(),
  getAvailablePurchases: jest.fn(),
  fetchProducts: jest.fn(),
  requestPurchase: jest.fn(),
  purchaseUpdatedListener: jest.fn(),
  purchaseErrorListener: jest.fn(),
  finishTransaction: jest.fn(),
};
const mockApi = {get: jest.fn(), post: jest.fn()};
jest.mock('expo-iap', () => mockSdk);
jest.mock('../src/constants/api', () => ({publicRequest: mockApi}));
jest.mock('../src/services/accountStorage', () => ({
  captureAccountSessionBoundary: async () => ({scope: 'user-14', epoch: 1}),
  assertAccountSessionBoundary: jest.fn(),
  accountScopedStorageKey: async (key: string) => `${key}:user-14`,
}));
jest.mock('../src/constants/distribution', () => ({
  DISTRIBUTION_CHANNEL: 'appstore',
  IS_APP_STORE_DISTRIBUTION: true,
  IS_PLAY_DISTRIBUTION: false,
}));
jest.mock('../src/services/operationalTelemetry', () => ({
  reportClientError: jest.fn(),
}));

const purchase = {
  id: 'apple-transaction-1',
  transactionId: 'apple-transaction-1',
  store: 'apple',
  productId: 'rokn.coins.900',
  purchaseState: 'purchased',
  purchaseToken: 'signed-apple-jws',
  appAccountToken: mockBinding,
};

describe('Apple wallet receipt recovery', () => {
  beforeEach(async () => {
    await AsyncStorage.clear();
    jest.resetModules();
    Object.values(mockSdk).forEach(mock => mock.mockReset());
    Object.values(mockApi).forEach(mock => mock.mockReset());
    mockSdk.initConnection.mockResolvedValue(true);
    mockSdk.getAvailablePurchases.mockResolvedValue([purchase]);
    mockSdk.purchaseUpdatedListener.mockReturnValue({remove: jest.fn()});
    mockApi.get.mockResolvedValue({data: {data: {apple_app_account_token: mockBinding}}});
  });

  it('finishes the paid receipt for its account and removes its obsolete course hint', async () => {
    const oldKey = '@rokn/native-course-checkout/v1/rokn.coins.900:user-14';
    const store = require('@react-native-async-storage/async-storage');
    await store.setItem(oldKey, mockCheckout);
    mockApi.post.mockResolvedValue({data: {data: {credited: true, coins_added: 900, finalize_transaction: true}}});
    const {reconcileNativeStorePurchases} = require('../src/services/nativeStoreBilling');
    await expect(reconcileNativeStorePurchases()).resolves.toEqual({pending: false});
    expect(mockApi.post).toHaveBeenCalledWith('store-purchases/verify', {
      provider: 'apple', product_id: purchase.productId, purchase_token: purchase.purchaseToken,
      transaction_id: purchase.transactionId,
    });
    expect(mockSdk.finishTransaction).toHaveBeenCalledWith({purchase, isConsumable: true});
    expect(await store.getItem(oldKey)).toBeNull();
    expect(mockSdk.requestPurchase).not.toHaveBeenCalled();
  });

  it('leaves an unverified transaction in StoreKit for a later retry', async () => {
    mockApi.post.mockRejectedValue(new Error('verification unavailable'));
    const {reconcileNativeStorePurchases} = require('../src/services/nativeStoreBilling');
    await expect(reconcileNativeStorePurchases()).resolves.toEqual({pending: true});
    expect(mockSdk.finishTransaction).not.toHaveBeenCalled();
  });
});
