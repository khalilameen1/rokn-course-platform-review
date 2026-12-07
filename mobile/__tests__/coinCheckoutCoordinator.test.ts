jest.mock('../src/services/accountStorage', () => ({
  assertAccountSessionBoundary: (boundary: {epoch: number}) => {
    if (boundary.epoch < 0) throw new Error('ACCOUNT_CHANGED_DURING_REQUEST');
  },
}));
import {
  emitCoinCheckoutCreditOnce,
  runCoinCheckoutReconciliationSingleFlight,
} from '../src/services/coinCheckoutCoordinator';
import {subscribeWalletSettlements} from '../src/services/walletSettlement';
import type {
  CoinCheckoutResult,
} from '../src/services/coinCheckoutTypes';

describe('coin checkout operation ownership', () => {
  const credited = (orderRef: string): CoinCheckoutResult => ({
    success: true,
    pending: false,
    cancelled: false,
    coinsAdded: 200,
    orderRef,
  });

  it('joins concurrent recovery and releases its lock after failure', async () => {
    let failRecovery!: (error: Error) => void;
    const recovery = runCoinCheckoutReconciliationSingleFlight(
      'owner-recovery-retry',
      () => new Promise((_resolve, reject) => (failRecovery = reject)),
    );
    const duplicateOperation = jest.fn(async () => null);
    const duplicate = runCoinCheckoutReconciliationSingleFlight(
      'owner-recovery-retry',
      duplicateOperation,
    );
    expect(duplicate).toBe(recovery);
    const failure = new Error('Status temporarily unavailable');
    failRecovery(failure);
    await expect(recovery).rejects.toBe(failure);
    expect(duplicateOperation).not.toHaveBeenCalled();

    const batch = {credits: [credited('recovery-retry')], pending: false};
    const retryOperation = jest.fn(async () => batch);
    await expect(
      runCoinCheckoutReconciliationSingleFlight(
        'owner-recovery-retry',
        retryOperation,
      ),
    ).resolves.toBe(batch);
    expect(retryOperation).toHaveBeenCalledTimes(1);
  });

  it('announces a credit once per account and order on the wallet settlement channel', () => {
    const listener = jest.fn();
    const unsubscribe = subscribeWalletSettlements(listener);
    const result = credited('notification-receipt');
    const sibling = credited('sibling-notification-receipt');
    const owner1 = {scope: 'notification-owner-1', epoch: 1};
    const owner2 = {scope: 'notification-owner-2', epoch: 2};
    try {
      emitCoinCheckoutCreditOnce(owner1, result, sibling);
      emitCoinCheckoutCreditOnce(owner1, result, sibling);
      emitCoinCheckoutCreditOnce(owner2, result);
      expect(listener.mock.calls).toEqual([[owner1], [owner2]]);
    } finally {
      unsubscribe();
    }
    emitCoinCheckoutCreditOnce(owner1, credited('after-unsubscribe'));
    expect(listener).toHaveBeenCalledTimes(2);
  });

  it('does not announce pending payments or let a broken observer or account change hide credit', () => {
    const observerFailure = subscribeWalletSettlements(() => {
      throw new Error('Screen unmounted');
    });
    const listener = jest.fn();
    const unsubscribe = subscribeWalletSettlements(listener);
    const owner = {scope: 'observer-owner', epoch: 1};
    try {
      const result = credited('observer-receipt');
      emitCoinCheckoutCreditOnce(owner, {
        ...result,
        success: false,
        pending: true,
        coinsAdded: 0,
      });
      emitCoinCheckoutCreditOnce(owner, {...result, orderRef: undefined});
      expect(listener).not.toHaveBeenCalled();
      expect(() =>
        emitCoinCheckoutCreditOnce(
          {scope: 'switched-owner', epoch: -1},
          credited('switched-receipt'),
        ),
      ).not.toThrow();
      expect(listener).not.toHaveBeenCalled();
      emitCoinCheckoutCreditOnce(owner, result);
      expect(listener).toHaveBeenCalledTimes(1);
      expect(listener).toHaveBeenCalledWith(owner);
    } finally {
      observerFailure();
      unsubscribe();
    }
  });

});
