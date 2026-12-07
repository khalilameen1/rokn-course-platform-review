import {readCoinCheckoutAttempts} from '../src/services/coinCheckoutAttemptStore';
import {getItem} from '../src/services/accountStorage';

jest.mock('../src/services/accountStorage', () => ({
  accountScopedStorageKey: async (key: string, owner: {scope: string}) => key + ':' + owner.scope,
  assertAccountSessionBoundary: jest.fn(),
  getItem: jest.fn(),
}));

describe('historical payment recovery', () => {
  const receipt = {
    idempotencyKey: '11111111-1111-4111-8111-111111111111',
    packageId: 7,
    expectedPrice: 49,
    expectedCoins: 600,
    createdAt: '2026-09-15T10:00:00Z',
    orderRef: 'PKG-RECOVERY-01',
  };

  it('retains valid orders beside a damaged receipt', async () => {
    jest.mocked(getItem).mockResolvedValue({
      attempts: [
        {...receipt, expectedCoins: -5},
        receipt,
        {...receipt, orderRef: '../other-account', packageId: 9},
      ],
    });
    await expect(readCoinCheckoutAttempts({scope: 'student-a', epoch: 1})).resolves.toEqual([receipt]);
  });

  it('does not recover another account’s order', async () => {
    jest.mocked(getItem).mockImplementation(async key =>
      key.endsWith(':student-a') ? {attempts: [receipt]} : null,
    );
    await expect(readCoinCheckoutAttempts({scope: 'student-b', epoch: 2})).resolves.toEqual([]);
  });
});
