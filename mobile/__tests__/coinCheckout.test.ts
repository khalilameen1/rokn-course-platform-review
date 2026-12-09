jest.mock('expo-crypto', () => ({
  randomUUID: jest.fn(() => '11111111-1111-4111-8111-111111111111'),
}));
jest.mock('expo-web-browser', () => ({
  openAuthSessionAsync: jest.fn(),
}));
jest.mock('../src/constants/api', () => ({
  publicRequest: {get: jest.fn(), post: jest.fn()},
}));
let mockCoinAccountEpoch = 1;
let mockCoinAccountScope = 'user-a';
jest.mock('../src/services/accountStorage', () => ({
  accountScopedStorageKey: jest.fn(
    async (key: string, boundary?: {scope: string}) =>
      `${key}:${boundary?.scope ?? mockCoinAccountScope}`,
  ),
  captureAccountSessionBoundary: jest.fn(async () => ({
    epoch: mockCoinAccountEpoch,
    scope: mockCoinAccountScope,
  })),
  assertAccountSessionBoundary: jest.fn((boundary: {epoch: number}) => {
    if (boundary.epoch !== mockCoinAccountEpoch) {
      throw new Error('ACCOUNT_CHANGED_DURING_REQUEST');
    }
  }),
  getItem: jest.fn(async () => null),
  removeItem: jest.fn(async () => undefined),
  saveItem: jest.fn(async () => true),
}));
jest.mock('../src/constants/distribution', () => ({
  DISTRIBUTION_CHANNEL: 'direct',
  CAN_START_EXTERNAL_CHECKOUT: true,
  CAN_RECOVER_STORE_RECEIPTS: false,
}));
jest.mock('../src/services/operationalTelemetry', () => ({
  reportClientError: jest.fn(),
}));
jest.mock('../src/services/productFeatures', () => ({
  requireProductFeature: jest.fn(),
}));

describe('coin checkout boundary', () => {
  const originalProfile = process.env.EXPO_PUBLIC_BUILD_PROFILE;

  beforeEach(() => {
    jest.clearAllMocks();
    mockCoinAccountEpoch = 1;
    mockCoinAccountScope = 'user-a';
    const helpers = require('../src/services/accountStorage') as {
      getItem: jest.Mock;
      saveItem: jest.Mock;
    };
    helpers.getItem.mockResolvedValue(null);
    helpers.saveItem.mockResolvedValue(true);
  });

  afterAll(() => {
    if (originalProfile === undefined) {
      delete process.env.EXPO_PUBLIC_BUILD_PROFILE;
    } else {
      process.env.EXPO_PUBLIC_BUILD_PROFILE = originalProfile;
    }
    jest.resetModules();
  });

  it('notifies the mounted wallet/course after foreground reconciliation credits coins', async () => {
    process.env.EXPO_PUBLIC_BUILD_PROFILE = 'production';
    jest.resetModules();

    const {publicRequest} = require('../src/constants/api') as {
      publicRequest: {post: jest.Mock};
    };
    const helpers = require('../src/services/accountStorage') as {getItem: jest.Mock};
    const checkout = require('../src/services/coinCheckout') as {
      reconcilePendingCoinCheckout: () => Promise<unknown>;
    };
    const settlements = require('../src/services/walletSettlement') as {
      subscribeWalletSettlements: (listener: jest.Mock) => () => void;
    };
    helpers.getItem.mockResolvedValue({
      attempts: [
        {
          idempotencyKey: '11111111-1111-4111-8111-111111111111',
          packageId: 7,
          expectedPrice: 49,
          expectedCoins: 600,
          createdAt: new Date().toISOString(),
          orderRef: 'PKG-FOREGROUND-CREDIT',
        },
      ],
    });
    publicRequest.post.mockResolvedValue({
      data: {
        data: {
          status: 'approved',
          financial_status: 'settled',
          package: {coins: 600},
        },
      },
    });
    const listener = jest.fn();
    // Every balance reader listens to the one wallet settlement channel.
    const unsubscribe = settlements.subscribeWalletSettlements(listener);

    await expect(
      checkout.reconcilePendingCoinCheckout(),
    ).resolves.toMatchObject({
      credits: [
        {
          success: true,
          coinsAdded: 600,
          orderRef: 'PKG-FOREGROUND-CREDIT',
        },
      ],
      pending: false,
    });
    expect(listener).toHaveBeenCalledTimes(1);
    expect(listener).toHaveBeenCalledWith(
      expect.objectContaining({scope: 'user-a'}),
    );
    await checkout.reconcilePendingCoinCheckout();
    expect(listener).toHaveBeenCalledTimes(1);
    unsubscribe();
  });

  it.each([false, true])(
    'retains a settled receipt beside an older unresolved checkout (pending %s)',
    async pending => {
      process.env.EXPO_PUBLIC_BUILD_PROFILE = 'production';
      jest.resetModules();

      const {publicRequest} = require('../src/constants/api') as {
        publicRequest: {post: jest.Mock};
      };
      const helpers = require('../src/services/accountStorage') as {
        getItem: jest.Mock;
      };
      helpers.getItem.mockResolvedValue({
        attempts: [
          {
            idempotencyKey: '22222222-2222-4222-8222-222222222222',
            packageId: 2,
            expectedPrice: 99,
            expectedCoins: 1200,
            createdAt: new Date().toISOString(),
            orderRef: 'PKG-UNREADABLE-OLDER',
          },
          {
            idempotencyKey: '33333333-3333-4333-8333-333333333333',
            packageId: 3,
            expectedPrice: 149,
            expectedCoins: 2400,
            createdAt: new Date().toISOString(),
            orderRef: 'PKG-SETTLED-SIBLING',
          },
        ],
      });
      if (pending) {
        publicRequest.post.mockResolvedValueOnce({
          data: {data: {status: 'pending', financial_status: 'unverified'}},
        });
      } else {
        publicRequest.post.mockRejectedValueOnce({
          status: 422,
          data: {code: 'invalid_order_state'},
        });
      }
      publicRequest.post.mockResolvedValueOnce({
        data: {
          data: {
            status: 'approved',
            financial_status: 'settled',
            package: {coins: 2400},
          },
        },
      });

      const {reconcilePendingCoinCheckout} =
        require('../src/services/coinCheckout') as {
          reconcilePendingCoinCheckout: () => Promise<unknown>;
        };

      await expect(reconcilePendingCoinCheckout()).resolves.toMatchObject({
        credits: [
          {
            success: true,
            coinsAdded: 2400,
            orderRef: 'PKG-SETTLED-SIBLING',
          },
        ],
        pending,
      });
      expect(publicRequest.post.mock.calls.map(call => call[0])).toEqual([
        'payment/reconcile/PKG-UNREADABLE-OLDER',
        'payment/reconcile/PKG-SETTLED-SIBLING',
      ]);
      const {reportClientError} = jest.requireMock(
        '../src/services/operationalTelemetry',
      );
      if (pending) {
        expect(reportClientError).not.toHaveBeenCalled();
      } else {
        expect(reportClientError).toHaveBeenCalledWith(expect.any(Error), {
          source: 'coin_checkout_recovery',
          endpoint: 'payment/reconcile',
          orderRef: 'PKG-UNREADABLE-OLDER',
        });
      }
    },
  );

  it('does not manufacture a pending payment from a client-only intent during recovery', async () => {
    process.env.EXPO_PUBLIC_BUILD_PROFILE = 'production';
    jest.resetModules();

    const {publicRequest} = require('../src/constants/api') as {
      publicRequest: {post: jest.Mock};
    };
    const helpers = require('../src/services/accountStorage') as {
      getItem: jest.Mock;
      removeItem: jest.Mock;
    };
    helpers.getItem.mockResolvedValue({
      attempts: [
        {
          idempotencyKey: '11111111-1111-4111-8111-111111111111',
          packageId: 7,
          expectedPrice: 49,
          expectedCoins: 600,
          createdAt: new Date().toISOString(),
        },
      ],
    });

    const {reconcilePendingCoinCheckout} =
      require('../src/services/coinCheckout') as {
        reconcilePendingCoinCheckout: () => Promise<unknown>;
      };

    await expect(reconcilePendingCoinCheckout()).resolves.toMatchObject({
      pending: false,
      credits: [],
    });
    expect(publicRequest.post).not.toHaveBeenCalled();
    expect(helpers.removeItem).toHaveBeenCalled();
  });

});
