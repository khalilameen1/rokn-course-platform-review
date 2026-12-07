jest.mock('../src/constants/api', () => ({
  publicRequest: {post: jest.fn()},
}));
jest.mock('../src/services/accountStorage', () => ({
  assertAccountSessionBoundary: jest.fn(),
}));

import {publicRequest} from '../src/constants/api';
import {roknApiUrl} from '../src/constants/apiBaseUrl';
import {
  reconcileCoinCheckoutOrder,
} from '../src/services/coinCheckoutHttp';

const boundary = {epoch: 1, scope: 'user-a'};
const request = {
  packageId: 7,
  expectedAmount: 49,
  expectedCoins: 600,
  idempotencyKey: '11111111-1111-4111-8111-111111111111',
};
const paidCheckout = {
  order_ref: 'PKG-OLDER-PAID',
  order_status: 'approved',
  checkout_state: 'paid',
  financial_status: 'settled',
  transaction_id: 'TXN-OLDER',
  coins_added: 300,
  package: {id: 2, name_ar: 'باقة سابقة', name_en: 'Older package', coins: 300},
};

const coursePaymentPage = (courseCheckoutId: string) => {
  const url = new URL(`../../course-payment/${courseCheckoutId}`, roknApiUrl);
  url.searchParams.set('order', '1');
  url.searchParams.set('expires', '1900000000');
  url.searchParams.set('signature', 'a'.repeat(64));
  return url.href;
};

describe('coin checkout HTTP contract', () => {
  beforeEach(() => jest.clearAllMocks());

  it('leaves a paid checkout pending while the server is cooling down', async () => {
    jest.mocked(publicRequest.post).mockRejectedValueOnce({
      response: {status: 503, headers: {'retry-after': '60'}},
    });
    await expect(reconcileCoinCheckoutOrder('PKG-RECOVERABLE', boundary)).resolves.toEqual({
      approved: false, pending: true, coinsAdded: 0,
    });
    expect(publicRequest.post).toHaveBeenCalledTimes(1);
  });

  it('retires an orphaned local attempt when the server has no order', async () => {
    (publicRequest.post as jest.Mock).mockRejectedValueOnce({
      status: 404,
      data: {code: 'order_not_found', data: null},
    });

    await expect(
      reconcileCoinCheckoutOrder('PKG-ORPHANED', boundary, 1),
    ).resolves.toEqual({approved: false, pending: false, coinsAdded: 0});
  });

  it('keeps an order recoverable when provider state cannot be confirmed', async () => {
    (publicRequest.post as jest.Mock).mockRejectedValueOnce({
      code: 'ERR_NETWORK',
    });

    await expect(
      reconcileCoinCheckoutOrder('PKG-RECOVERABLE', boundary, 1),
    ).resolves.toEqual({approved: false, pending: true, coinsAdded: 0});
  });

  it('keeps financially reviewed approval pending instead of opening a retry', async () => {
    (publicRequest.post as jest.Mock).mockResolvedValueOnce({
      data: {
        data: {
          status: 'approved',
          financial_status: 'review_required',
          package: {coins: 600},
        },
      },
    });

    await expect(
      reconcileCoinCheckoutOrder('PKG-UNDER-REVIEW', boundary, 1),
    ).resolves.toEqual({approved: false, pending: true, coinsAdded: 0});
  });
});
