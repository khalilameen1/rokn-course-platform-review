import React from 'react';
import * as serverClock from '../src/utils/serverClock';
import TestRenderer, {act} from 'react-test-renderer';
import {useCourseSubscriptionCheckout} from '../src/hooks/useCourseSubscriptionCheckout';
import type {
  CourseCheckout,
  CourseCheckoutFeature,
} from '../src/services/api/courseCheckout';

const mockQuote = jest.fn();
const mockAuthorize = jest.fn();
const mockGet = jest.fn();
const mockLatest = jest.fn();
const mockResume = jest.fn();
const mockCancel = jest.fn();
const mockPayment = jest.fn();
const mockPackages = jest.fn();
const mockTrack = jest.fn();
const mockRelease = jest.fn();
jest.mock('../src/services/productAnalytics', () => ({
  trackProductEvent: (...args: unknown[]) => mockTrack(...args),
}));
jest.mock('../src/services/checkoutRouting', () => ({
  courseCheckoutTransport: {
    kind: 'native',
    channel: 'play',
    apiChannel: 'google',
  },
}));
jest.mock('../src/services/accountStorage', () => ({
  captureAccountSessionBoundary: async () => ({scope: 'user-1', epoch: 1}),
  assertAccountSessionBoundary: jest.fn(),
}));
jest.mock('../src/constants/distribution', () => ({
  CAN_START_COIN_CHECKOUT: true,
  IS_STORE_DISTRIBUTION: true,
}));
jest.mock('../src/services/roknApi', () => ({
  getCoinPackages: (...args: unknown[]) => mockPackages(...args),
}));
jest.mock('../src/services/coinCheckout', () => ({
  openCoinCheckout: (...args: unknown[]) => mockPayment(...args),
  releaseCoinCheckoutPackage: (...args: unknown[]) => mockRelease(...args),
}));
import {
  notifyWalletSettlement,
  subscribeWalletSettlements,
} from '../src/services/walletSettlement';
import {learnerCopy} from '../src/constants/learnerCopy';
jest.mock('../src/services/api/courseCheckout', () => ({
  quoteCourseCheckout: (...args: unknown[]) => mockQuote(...args),
  authorizeCourseCheckout: (...args: unknown[]) => mockAuthorize(...args),
  getCourseCheckout: (...args: unknown[]) => mockGet(...args),
  getLatestCourseCheckout: (...args: unknown[]) => mockLatest(...args),
  resumeCourseCheckout: (...args: unknown[]) => mockResume(...args),
  cancelCourseCheckout: (...args: unknown[]) => mockCancel(...args),
  selectCheckoutPackage: (
    items: Array<{coins: number; price: number}>,
    deficit: number,
  ) =>
    items
      .filter(item => item.coins >= deficit)
      .sort((a, b) => a.price - b.price)[0],
}));

const coinPackage = {
  id: '1',
  coins: 400,
  price: 20,
  label: '400',
  displayPrice: '٢٠ ج م',
};
const base: CourseCheckout = {
  channel: 'google',
  id: 'checkout-1',
  status: 'quoted',
  courseId: '3',
  planCode: 'guided',
  courseRevision: 9,
  originalPrice: 500,
  discountAmount: 0,
  finalPrice: 500,
  paidCoins: 400,
  rewardCoins: 100,
  paidBalance: 0,
  rewardBalance: 100,
  deficit: 400,
  remainingPaidCoins: 0,
  remainingRewardCoins: 0,
  expiresAt: '2099-01-01T00:00:00Z',
  packages: [coinPackage],
  selectedPackageId: '1',
};
const deferred = <T,>() => {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>(done => {
    resolve = done;
  });
  return {promise, resolve};
};

describe('same-sheet course checkout authorization', () => {
  beforeEach(() => {
    require('../src/services/checkoutRouting').courseCheckoutTransport = {
      kind: 'native',
      channel: 'play',
      apiChannel: 'google',
    };
    jest.clearAllMocks();
    [
      mockLatest,
      mockQuote,
      mockPackages,
      mockAuthorize,
      mockResume,
      mockGet,
      mockCancel,
      mockPayment,
      mockRelease,
    ].forEach(mock => mock.mockReset());
    mockRelease.mockResolvedValue(null);
    mockLatest.mockResolvedValue(null);
    mockQuote.mockResolvedValue(base);
    mockPackages.mockResolvedValue([coinPackage]);
    mockAuthorize.mockResolvedValue({...base, status: 'pending_payment'});
    mockResume.mockResolvedValue({...base, status: 'completed'});
    mockGet.mockResolvedValue({...base, status: 'pending_payment'});
    mockCancel.mockResolvedValue({...base, status: 'cancelled'});
    mockPayment.mockResolvedValue({
      success: true,
      pending: false,
      cancelled: false,
      coinsAdded: 400,
    });
  });

  async function mount(
    onPaymentRecovery?: () => void,
    mode: 'purchase' | 'upgrade' = 'purchase',
    requiredFeature?: CourseCheckoutFeature,
  ) {
    let current!: ReturnType<typeof useCourseSubscriptionCheckout>;
    const complete = jest.fn();
    function Probe({
      plan = 'guided',
      visible = true,
    }: {
      plan?: string;
      visible?: boolean;
    }) {
      current = useCourseSubscriptionCheckout({
        courseId: '3',
        mode,
        planCode: plan,
        requiredFeature,
        visible,
        onCompleted: complete,
        onPaymentRecovery,
      });
      return null;
    }
    let renderer!: TestRenderer.ReactTestRenderer;
    await act(async () => {
      renderer = TestRenderer.create(<Probe />);
    });
    return {current: () => current, complete, renderer, Probe};
  }

  it('authorizes a valid server quote when the phone clock is an hour ahead', async () => {
    const phoneTime = Date.now();
    const serverTime = phoneTime - 3600000;
    const clock = jest.spyOn(serverClock, 'serverNowMs').mockReturnValue(serverTime);
    mockQuote.mockResolvedValue({...base, expiresAt: new Date(serverTime + 60000).toISOString()});
    try {
      const view = await mount();
      await act(async () => {
        await view.current().confirm();
      });
      expect(mockAuthorize).toHaveBeenCalledTimes(1);
      await act(async () => view.renderer.unmount());
    } finally {
      clock.mockRestore();
    }
  });

  it('tracks only sheet visibility and leaves committed purchase events to the server', async () => {
    const view = await mount();
    expect(mockTrack.mock.calls.map(([event]) => event.event_name)).toEqual([
      'paywall_viewed',
    ]);
    await act(async () => {
      await view.current().confirm();
    });
    expect(mockTrack.mock.calls.map(([event]) => event.event_name)).toEqual([
      'paywall_viewed',
    ]);
    expect(
      mockTrack.mock.calls.every(([event]) => event.course_id === '3'),
    ).toBe(true);
    await act(async () => view.renderer.unmount());
  });

  it('does not report a top-up pending confirmation as a completed course purchase', async () => {
    mockResume.mockResolvedValue({...base, status: 'pending_payment'});
    const view = await mount();
    await act(async () => {
      await view.current().confirm();
    });
    expect(mockTrack.mock.calls.map(([event]) => event.event_name)).toEqual([
      'paywall_viewed',
    ]);
    mockResume.mockResolvedValue({...base, status: 'completed'});
    await act(async () => {
      await view.current().confirm();
    });
    expect(
      mockTrack.mock.calls.filter(
        ([event]) => event.event_name === 'purchase_completed',
      ),
    ).toHaveLength(0);
    await act(async () => view.renderer.unmount());
  });

  it('keeps upgrades out of the first course purchase funnel', async () => {
    const view = await mount(undefined, 'upgrade');
    await act(async () => {
      await view.current().confirm();
    });
    expect(view.complete).toHaveBeenCalledTimes(1);
    expect(mockTrack).not.toHaveBeenCalled();
    await act(async () => view.renderer.unmount());
  });

  it.each(['cancelled', 'reconfirm_required'] as const)(
    'reports restored payment before resume yields %s and no pending UI is published',
    async status => {
      const recovery = jest.fn();
      mockLatest.mockResolvedValue({...base, status: 'pending_payment'});
      mockResume.mockImplementation(async () => {
        expect(recovery).toHaveBeenCalledTimes(1);
        return {...base, status};
      });
      const view = await mount(recovery);
      expect(recovery).toHaveBeenCalledTimes(1);
      expect(view.current().pending).toBe(false);
      expect(view.current().quote?.status).toBe('quoted');
      expect(mockAuthorize).not.toHaveBeenCalled();
      expect(mockPayment).not.toHaveBeenCalled();
      await act(async () => view.renderer.unmount());
    },
  );

  it('uses the direct quote on Android and resumes the same intent after returning without payment', async () => {
    require('../src/services/checkoutRouting').courseCheckoutTransport = {
      kind: 'external',
      channel: 'direct',
      apiChannel: 'direct',
      surface: 'browser',
    };
    const directPackage = {...coinPackage, price: 18, displayPrice: undefined};
    const direct: CourseCheckout = {
      ...base,
      channel: 'direct',
      canResumePayment: true,
      packages: [directPackage],
      fundingMode: 'exact_shortfall',
      selectedPackage: directPackage,
    };
    mockQuote.mockResolvedValue(direct);
    mockAuthorize.mockResolvedValue({...direct, status: 'pending_payment'});
    mockResume.mockResolvedValue({...direct, status: 'pending_payment'});
    mockPayment.mockResolvedValue({
      success: false,
      pending: true,
      cancelled: false,
      coinsAdded: 0,
    });
    const view = await mount();
    expect(mockPackages).not.toHaveBeenCalled();
    expect(view.current().coinPackage?.price).toBe(18);
    await act(async () => {
      await view.current().confirm();
    });
    expect(view.complete).not.toHaveBeenCalled();
    expect(mockCancel).not.toHaveBeenCalled();
    expect(view.current().canResumePayment).toBe(true);
    mockResume.mockResolvedValue({...direct, status: 'completed'});
    mockPayment.mockResolvedValue({
      success: true,
      pending: false,
      cancelled: false,
      coinsAdded: 400,
    });
    await act(async () => {
      await view.current().confirm();
    });
    expect(mockPayment).toHaveBeenCalledTimes(2);
    for (const call of mockPayment.mock.calls) {
      expect(call[1].courseCheckoutId).toBe(base.id);
    }
    expect(mockQuote).toHaveBeenCalledTimes(1); // already bound server quote, same intent on return
    expect(view.complete).toHaveBeenCalledTimes(1);
    await act(async () => {
      view.renderer.unmount();
    });
  });

  describe('leaving the hosted payment page', () => {
    const directPackage = {...coinPackage, price: 18, displayPrice: undefined};
    const direct: CourseCheckout = {
      ...base,
      channel: 'direct',
      canResumePayment: true,
      packages: [directPackage],
      fundingMode: 'exact_shortfall',
      selectedPackage: directPackage,
    };
    const unpaid = {
      success: false,
      pending: true,
      cancelled: false,
      coinsAdded: 0,
      paymentReported: false,
    };
    const conflictWithOlder = {
      status: 409,
      data: {
        code: 'checkout_already_pending',
        data: {active_checkout: {id: 'older-checkout', course_id: 8}},
      },
    };
    const UNPAID = 'تقدر تكمّل من صفحة الدفع';
    beforeEach(() => {
      require('../src/services/checkoutRouting').courseCheckoutTransport = {
        kind: 'external',
        channel: 'direct',
        apiChannel: 'direct',
        surface: 'browser',
      };
      mockQuote.mockResolvedValue(direct);
      mockAuthorize.mockResolvedValue({...direct, status: 'pending_payment'});
      mockResume.mockResolvedValue({...direct, status: 'pending_payment'});
    });

    it('treats a return without a callback as not paid yet and offers resume', async () => {
      mockPayment.mockResolvedValue(unpaid);
      const view = await mount();
      await act(async () => {
        await view.current().confirm();
      });
      expect(view.current().awaitingPayment).toBe(true);
      expect(view.current().canResumePayment).toBe(true);
      expect(view.current().notice).toBe(UNPAID);
      // One tap reopens the same open order; still nothing captured.
      await act(async () => {
        await view.current().confirm();
      });
      expect(mockPayment).toHaveBeenCalledTimes(2);
      expect(view.current().notice).toBe(UNPAID);
      expect(mockCancel).not.toHaveBeenCalled();
      await act(async () => view.renderer.unmount());
    });

    it('releases the unpaid provider order before cancelling when the learner picks another way', async () => {
      mockPayment.mockResolvedValue(unpaid);
      const view = await mount();
      await act(async () => {
        await view.current().confirm();
      });
      mockRelease.mockResolvedValueOnce({
        success: false,
        pending: false,
        cancelled: true,
        coinsAdded: 0,
      });
      await act(async () => {
        await view.current().cancelPending();
      });
      expect(mockRelease).toHaveBeenCalledWith(directPackage);
      expect(mockCancel).toHaveBeenCalledWith(base.id);
      expect(mockQuote).toHaveBeenCalledTimes(2);
      expect(view.current().awaitingPayment).toBe(false);
      await act(async () => view.renderer.unmount());
    });

    it('resumes instead of cancelling when the release finds a racing capture', async () => {
      mockPayment.mockResolvedValue(unpaid);
      const view = await mount();
      await act(async () => {
        await view.current().confirm();
      });
      mockRelease.mockResolvedValueOnce({
        success: true,
        pending: false,
        cancelled: false,
        coinsAdded: 400,
        orderRef: 'PKG-RACE-1',
      });
      mockResume.mockResolvedValueOnce({...direct, status: 'completed'});
      await act(async () => {
        await view.current().cancelPending();
      });
      expect(mockCancel).not.toHaveBeenCalled();
      expect(view.complete).toHaveBeenCalledTimes(1);
      await act(async () => view.renderer.unmount());
    });

    it('keeps the course authorization until the unresolved provider payment settles', async () => {
      mockPayment.mockResolvedValue(unpaid);
      mockRelease.mockResolvedValueOnce({...unpaid, orderRef: 'PKG-PENDING-1'});
      const view = await mount();
      try {
        await act(async () => {
          await view.current().confirm();
        });
        await act(async () => {
          await view.current().cancelPending();
        });

        expect(mockRelease).toHaveBeenCalledWith(directPackage);
        expect(mockCancel).not.toHaveBeenCalled();
        expect(view.current().quote).toMatchObject({
          id: direct.id,
          status: 'pending_payment',
        });
        expect(view.complete).not.toHaveBeenCalled();

        mockResume.mockResolvedValue({...direct, status: 'completed'});
        await act(async () => {
          notifyWalletSettlement({scope: 'user-1', epoch: 1});
        });

        expect(view.complete).toHaveBeenCalledTimes(1);
        expect(mockQuote).toHaveBeenCalledTimes(1);
        expect(mockAuthorize).toHaveBeenCalledTimes(1);
        expect(mockPayment).toHaveBeenCalledTimes(1);
      } finally {
        await act(() => view.renderer.unmount());
      }
    });

    it('checks the same order after a reported payment without reopening the browser', async () => {
      mockPayment.mockResolvedValue({...unpaid, paymentReported: true});
      const view = await mount();
      await act(async () => {
        await view.current().confirm();
      });
      expect(view.current().awaitingPayment).toBe(false);
      expect(view.current().notice).toBe(
        'سيُفعّل الاشتراك بعد التأكيد',
      );
      const couldReopenPayment = view.current().canResumePayment;
      mockResume.mockResolvedValue({...direct, status: 'completed'});
      await act(async () => {
        await view.current().confirm();
      });
      expect(mockPayment).toHaveBeenCalledTimes(1);
      expect(mockAuthorize).toHaveBeenCalledTimes(1);
      expect(mockResume.mock.calls).toEqual([[direct.id], [direct.id]]);
      expect(couldReopenPayment).toBe(false);
      expect(view.complete).toHaveBeenCalledTimes(1);
      await act(async () => view.renderer.unmount());
    });

    it.each(['on return', 'after an unpaid return'] as const)(
      'uses the server payment window when it closes %s',
      async timing => {
        const closedWindow: CourseCheckout = {
          ...direct,
          status: 'pending_payment',
          canResumePayment: false,
        };
        mockPayment.mockResolvedValue(unpaid);
        if (timing === 'on return') mockResume.mockResolvedValue(closedWindow);
        const view = await mount();
        try {
          await act(async () => view.current().confirm());
          if (timing === 'after an unpaid return') {
            expect(view.current().awaitingPayment).toBe(true);
            mockResume.mockResolvedValue(closedWindow);
            await act(async () => {
              notifyWalletSettlement({scope: 'user-1', epoch: 1});
            });
          }

          expect(view.current().awaitingPayment).toBe(false);
          expect(view.current().canResumePayment).toBe(false);
          expect(view.current().notice).toBe(
            'لا تدفع مرة أخرى',
          );
          expect(mockPayment).toHaveBeenCalledTimes(1);
        } finally {
          await act(async () => view.renderer.unmount());
        }
      },
    );

    it('shows the calm state when reopening an uncaptured hosted order', async () => {
      mockLatest.mockResolvedValue({...direct, status: 'pending_payment'});
      const view = await mount();
      expect(view.current().pending).toBe(true);
      expect(view.current().awaitingPayment).toBe(true);
      expect(view.current().notice).toBe(UNPAID);
      await act(async () => view.renderer.unmount());
    });

    it('releases an older unpaid order in the same tap instead of asking the learner to cancel it', async () => {
      const older: CourseCheckout = {
        ...direct,
        id: 'older-checkout',
        courseId: '8',
        status: 'pending_payment',
      };
      mockAuthorize
        .mockRejectedValueOnce(conflictWithOlder)
        .mockResolvedValueOnce({...direct, status: 'pending_payment'});
      mockResume
        .mockResolvedValueOnce(older)
        .mockResolvedValue({...direct, status: 'completed'});
      mockCancel.mockResolvedValueOnce({...older, status: 'cancelled'});
      mockPayment.mockResolvedValue({
        success: true,
        pending: false,
        cancelled: false,
        coinsAdded: 400,
        paymentReported: true,
      });
      const view = await mount();
      await act(async () => {
        await view.current().confirm();
      });
      expect(mockRelease).toHaveBeenCalledWith(directPackage);
      expect(mockCancel).toHaveBeenCalledWith('older-checkout');
      expect(mockAuthorize).toHaveBeenCalledTimes(2);
      expect(mockPayment).toHaveBeenCalledTimes(1);
      expect(view.current().blockedByPreviousCheckout).toBe(false);
      expect(view.complete).toHaveBeenCalledTimes(1);
      await act(async () => view.renderer.unmount());
    });

    it('keeps a possibly captured older order blocking instead of releasing it', async () => {
      mockAuthorize.mockRejectedValueOnce(conflictWithOlder);
      mockResume.mockResolvedValueOnce({
        ...direct,
        id: 'older-checkout',
        courseId: '8',
        status: 'pending_payment',
        canResumePayment: false,
      });
      const view = await mount();
      await act(async () => {
        await view.current().confirm();
      });
      expect(mockCancel).not.toHaveBeenCalled();
      expect(mockRelease).not.toHaveBeenCalled();
      expect(view.current().blockedByPreviousCheckout).toBe(true);
      expect(mockPayment).not.toHaveBeenCalled();
      await act(async () => view.renderer.unmount());
    });
  });

  it('tells the learner a store charge will activate when the network returns', async () => {
    mockPayment.mockResolvedValue({
      success: false,
      pending: true,
      cancelled: false,
      coinsAdded: 0,
      paymentReported: true,
      activationDeferred: true,
    });
    const view = await mount();
    await act(async () => {
      await view.current().confirm();
    });
    expect(mockResume).not.toHaveBeenCalled();
    expect(view.current().notice).toBe(
      'الدفع وصل وهنكمّل تفعيله أول ما النت يرجع',
    );
    expect(view.current().pending).toBe(true);
    await act(async () => view.renderer.unmount());
  });

  it('announces a completed course purchase once on the wallet settlement channel', async () => {
    const wallet = jest.fn();
    const unsubscribe = subscribeWalletSettlements(wallet);
    try {
      const view = await mount();
      await act(async () => {
        await view.current().confirm();
      });
      expect(view.complete).toHaveBeenCalledTimes(1);
      expect(wallet).toHaveBeenCalledTimes(1);
      expect(wallet).toHaveBeenCalledWith({scope: 'user-1', epoch: 1});
      await act(async () => view.renderer.unmount());
    } finally {
      unsubscribe();
    }
  });

  it('binds an older unbound direct quote before allowing authorization', async () => {
    require('../src/services/checkoutRouting').courseCheckoutTransport = {
      kind: 'external',
      channel: 'direct',
      apiChannel: 'direct',
      surface: 'browser',
    };
    const directPackage = {...coinPackage, price: 18, displayPrice: undefined};
    const direct: CourseCheckout = {
      ...base,
      channel: 'direct',
      fundingMode: 'exact_shortfall',
      packages: [directPackage],
      selectedPackageId: undefined,
    };
    mockQuote.mockResolvedValueOnce(direct).mockResolvedValueOnce({
      ...direct,
      selectedPackageId: directPackage.id,
      selectedPackage: directPackage,
    });
    const view = await mount();
    try {
      expect(mockPackages).not.toHaveBeenCalled();
      expect(mockQuote).toHaveBeenCalledTimes(2);
      expect(mockQuote).toHaveBeenLastCalledWith(
        expect.objectContaining({packageId: directPackage.id}),
      );
      expect(view.current().coinPackage).toEqual(directPackage);
      expect(mockAuthorize).not.toHaveBeenCalled();
      expect(mockPayment).not.toHaveBeenCalled();
    } finally {
      await act(async () => view.renderer.unmount());
    }
  });

  it('authorizes once then pays and fulfills under that same consent without a second purchase tap', async () => {
    const view = await mount();
    expect(mockQuote).toHaveBeenLastCalledWith(
      expect.objectContaining({packageId: '1'}),
    );
    const hold = deferred<{
      success: boolean;
      pending: boolean;
      cancelled: boolean;
      coinsAdded: number;
    }>();
    mockPayment.mockReturnValue(hold.promise);
    let request!: Promise<void>;
    await act(async () => {
      request = view.current().confirm();
      await view.current().confirm();
    });
    expect(mockAuthorize).toHaveBeenCalledTimes(1);
    expect(mockPayment).toHaveBeenCalledTimes(1);
    expect(mockPayment).toHaveBeenCalledWith(
      coinPackage,
      expect.objectContaining({courseCheckoutId: 'checkout-1'}),
    );
    await act(async () => {
      hold.resolve({
        success: true,
        pending: false,
        cancelled: false,
        coinsAdded: 400,
      });
      await request;
    });
    expect(mockResume).toHaveBeenCalledWith('checkout-1');
    expect(view.complete).toHaveBeenCalledTimes(1);
    await act(() => view.renderer.unmount());
  });

  it('resumes an issued direct payment after quote expiry without creating a new quote', async () => {
    require('../src/services/checkoutRouting').courseCheckoutTransport = {
      kind: 'external',
      channel: 'direct',
      apiChannel: 'direct',
      surface: 'browser',
    };
    const pending: CourseCheckout = {
      ...base,
      channel: 'direct',
      status: 'pending_payment',
      expiresAt: '2000-01-01T00:00:00Z',
      canResumePayment: true,
    };
    mockLatest.mockResolvedValue(pending);
    mockResume.mockResolvedValue(pending);
    mockAuthorize.mockResolvedValue(pending);
    const view = await mount();
    expect(view.current().canResumePayment).toBe(true);
    await act(async () => {
      await view.current().confirm();
    });
    expect(mockQuote).not.toHaveBeenCalled();
    expect(mockPayment).toHaveBeenCalledTimes(1);
    expect(mockPayment.mock.calls[0][1]).toMatchObject({
      courseCheckoutId: base.id,
      transport: {kind: 'external', surface: 'browser'},
    });
    await act(() => view.renderer.unmount());
  });

  it('checks rather than reopens a payment when the server says its payment window is closed', async () => {
    require('../src/services/checkoutRouting').courseCheckoutTransport = {
      kind: 'external',
      channel: 'direct',
      apiChannel: 'direct',
      surface: 'browser',
    };
    const pending: CourseCheckout = {
      ...base,
      channel: 'direct',
      status: 'pending_payment',
      expiresAt: '2000-01-01T00:00:00Z',
      canResumePayment: false,
    };
    mockLatest.mockResolvedValue(pending);
    mockResume.mockResolvedValue(pending);
    const view = await mount();
    expect(view.current().canResumePayment).toBe(false);
    await act(async () => {
      await view.current().confirm();
    });
    expect(mockResume).toHaveBeenCalledWith(base.id);
    expect(mockPayment).not.toHaveBeenCalled();
    expect(mockAuthorize).not.toHaveBeenCalled();
    expect(mockQuote).not.toHaveBeenCalled();
    // An expired payment URL is not an inescapable purchase lock. The sheet
    // still exposes cancellation for pending requests, even without resume.
    mockLatest.mockResolvedValue({...pending, status: 'cancelled'});
    mockQuote.mockResolvedValue({...base, channel: 'direct'});
    await act(async () => {
      await view.current().cancelPending();
    });
    expect(mockCancel).toHaveBeenCalledWith(pending.id);
    expect(mockQuote).toHaveBeenCalled();
    expect(view.current().pending).toBe(false);
    await act(() => view.renderer.unmount());
  });

  it('uses wallet funds without opening a payment surface', async () => {
    mockQuote.mockResolvedValue({
      ...base,
      deficit: 0,
      paidBalance: 400,
      packages: [],
      selectedPackageId: undefined,
    });
    mockAuthorize.mockResolvedValue({...base, status: 'completed', deficit: 0});
    const view = await mount();
    await act(async () => {
      await view.current().confirm();
    });
    expect(mockPayment).not.toHaveBeenCalled();
    expect(mockPackages).not.toHaveBeenCalled();
    expect(view.complete).toHaveBeenCalledTimes(1);
    await act(() => view.renderer.unmount());
  });

  const conflict = {
    status: 409,
    data: {
      code: 'checkout_already_pending',
      data: {active_checkout: {id: 'older-checkout', course_id: 8}},
    },
  };
  it.each(['resume', 'cancel'] as const)(
    'resolves a different course checkout via %s without buying the current course',
    async action => {
      mockAuthorize.mockRejectedValueOnce(conflict);
      const view = await mount();
      await act(async () => {
        await view.current().confirm();
      });
      expect(view.current().blockedByPreviousCheckout).toBe(true);
      expect(mockGet).not.toHaveBeenCalled();
      const previous = {
        ...base,
        id: 'older-checkout',
        courseId: '8',
        status: 'completed',
      };
      mockResume.mockResolvedValueOnce(previous);
      mockCancel.mockResolvedValueOnce(previous);
      await act(async () => {
        if (action === 'cancel') await view.current().cancelPending();
        else await view.current().confirm();
      });
      expect(
        action === 'cancel' ? mockCancel : mockResume,
      ).toHaveBeenCalledWith('older-checkout');
      expect(view.current().blockedByPreviousCheckout).toBe(false);
      expect(view.current().quote?.courseId).toBe('3');
      expect(view.current().quote?.status).toBe('quoted');
      expect(view.complete).not.toHaveBeenCalled();
      expect(mockPayment).not.toHaveBeenCalled();
      expect(mockAuthorize).toHaveBeenCalledTimes(1);
      await act(() => view.renderer.unmount());
    },
  );

  it('keeps recovery actionable across pending results and network failures without charging again', async () => {
    mockAuthorize.mockRejectedValueOnce(conflict);
    const view = await mount();
    await act(async () => {
      await view.current().confirm();
    });
    mockResume.mockResolvedValueOnce({
      ...base,
      id: 'older-checkout',
      courseId: '8',
      status: 'pending_payment',
    });
    await act(async () => {
      await view.current().confirm();
    });
    expect(view.current().blockedByPreviousCheckout).toBe(true);
    mockCancel.mockRejectedValueOnce(new Error('offline'));
    await act(async () => {
      await view.current().cancelPending();
    });
    expect(view.current().blockedByPreviousCheckout).toBe(true);
    expect(view.current().notice).toContain(learnerCopy.retry);
    mockCancel.mockResolvedValueOnce({
      ...base,
      id: 'older-checkout',
      courseId: '8',
      status: 'cancelled',
    });
    await act(async () => {
      await view.current().cancelPending();
    });
    expect(view.current().blockedByPreviousCheckout).toBe(false);
    expect(view.complete).not.toHaveBeenCalled();
    expect(mockPayment).not.toHaveBeenCalled();
    await act(() => view.renderer.unmount());
  });

  it('never activates an unpaid cancellation', async () => {
    mockPayment.mockResolvedValue({
      cancelled: true,
      success: false,
      pending: false,
    });
    const view = await mount();
    await act(async () => {
      await view.current().confirm();
    });
    expect(mockCancel).toHaveBeenCalledWith('checkout-1');
    expect(mockResume).not.toHaveBeenCalled();
    expect(view.complete).not.toHaveBeenCalled();
    await act(() => view.renderer.unmount());
  });

  it('restores a pending authorization after restart and only checks that payment', async () => {
    mockLatest.mockResolvedValue({...base, status: 'pending_payment'});
    mockResume.mockResolvedValue({...base, status: 'pending_payment'});
    const view = await mount();
    expect(view.current().pending).toBe(true);
    expect(mockQuote).not.toHaveBeenCalled();
    await act(async () => {
      await view.current().confirm();
    });
    expect(mockResume).toHaveBeenCalledWith('checkout-1');
    expect(mockAuthorize).not.toHaveBeenCalled();
    expect(mockPayment).not.toHaveBeenCalled();
    expect(view.complete).not.toHaveBeenCalled();
    await act(() => view.renderer.unmount());
  });

  it('recovers the saved order when settlement arrives after the opening check timed out', async () => {
    mockLatest.mockResolvedValue({...base, status: 'pending_payment'});
    mockResume
      .mockRejectedValueOnce(new Error('timeout'))
      .mockResolvedValueOnce({...base, status: 'completed'});
    const view = await mount();
    try {
      expect(view.current().quote).toBeNull();
      expect(view.complete).not.toHaveBeenCalled();
      await act(async () => {
        notifyWalletSettlement({scope: 'user-1', epoch: 1});
      });

      expect(mockResume.mock.calls).toEqual([[base.id], [base.id]]);
      expect(view.complete).toHaveBeenCalledTimes(1);
      expect(mockQuote).not.toHaveBeenCalled();
      expect(mockAuthorize).not.toHaveBeenCalled();
      expect(mockPayment).not.toHaveBeenCalled();
    } finally {
      await act(() => view.renderer.unmount());
    }
  });

  it('keeps manual retry on the same browser order until its unpaid status is verified', async () => {
    require('../src/services/checkoutRouting').courseCheckoutTransport = {
      kind: 'external',
      channel: 'direct',
      apiChannel: 'direct',
      surface: 'browser',
    };
    const directPackage = {...coinPackage, price: 18, displayPrice: undefined};
    const pendingDirect: CourseCheckout = {
      ...base,
      channel: 'direct',
      status: 'pending_payment',
      fundingMode: 'exact_shortfall',
      packages: [directPackage],
      selectedPackage: directPackage,
      canResumePayment: true,
    };
    mockLatest.mockResolvedValue(pendingDirect);
    mockResume
      .mockRejectedValueOnce(new Error('timeout'))
      .mockResolvedValueOnce(pendingDirect);
    const view = await mount();
    try {
      expect(view.current().canResumePayment).toBe(false);
      await act(async () => {
        view.current().retry();
      });

      expect(mockLatest).toHaveBeenCalledTimes(1);
      expect(mockResume.mock.calls).toEqual([[base.id], [base.id]]);
      expect(view.current().canResumePayment).toBe(true);
      expect(view.current().coinPackage?.price).toBe(18);
      expect(view.complete).not.toHaveBeenCalled();
      expect(mockAuthorize).not.toHaveBeenCalled();
      expect(mockPayment).not.toHaveBeenCalled();
    } finally {
      await act(() => view.renderer.unmount());
    }
  });

  it('continues a settled browser purchase whose receipt still owns the selected plan', async () => {
    mockLatest.mockResolvedValue({
      ...base,
      status: 'completed',
      channel: 'direct',
      purchaseAccessActive: true,
    });
    mockQuote.mockRejectedValueOnce({
      response: {status: 409, data: {code: 'course_access_changed'}},
    });
    const view = await mount();
    try {
      expect(view.current().quote?.status).toBe('completed');
      expect(view.complete).toHaveBeenCalledTimes(1);
      expect(mockQuote).not.toHaveBeenCalled();
      expect(mockResume).not.toHaveBeenCalled();
      expect(mockAuthorize).not.toHaveBeenCalled();
      expect(mockPayment).not.toHaveBeenCalled();
    } finally {
      await act(() => view.renderer.unmount());
    }
  });

  it.each([
    ['a refunded receipt', {purchaseAccessActive: false}, undefined],
    ['a receipt from an older backend', {}, undefined],
    ['a different plan', {purchaseAccessActive: true, planCode: 'basic'}, undefined],
    [
      'a different upgrade feature',
      {purchaseAccessActive: true, requiredFeature: 'project_discussion'},
      'chat',
    ],
  ] as const)(
    'still obtains a current quote for %s',
    async (_kind, oldReceipt, requiredFeature) => {
      mockLatest.mockResolvedValue({
        ...base,
        status: 'completed',
        ...oldReceipt,
      });
      const view = await mount(
        undefined,
        requiredFeature ? 'upgrade' : 'purchase',
        requiredFeature,
      );
      try {
        expect(view.complete).not.toHaveBeenCalled();
        expect(view.current().quote).toMatchObject({
          status: 'quoted',
          planCode: 'guided',
        });
        expect(mockQuote).toHaveBeenCalled();
        expect(mockAuthorize).not.toHaveBeenCalled();
        expect(mockPayment).not.toHaveBeenCalled();
      } finally {
        await act(() => view.renderer.unmount());
      }
    },
  );

  it('recovers a lost authorization response without a duplicate payment or debit', async () => {
    mockAuthorize.mockRejectedValue(new Error('timeout'));
    mockGet.mockResolvedValue({...base, status: 'completed'});
    const view = await mount();
    await act(async () => {
      await view.current().confirm();
    });
    expect(mockPayment).not.toHaveBeenCalled();
    expect(view.complete).toHaveBeenCalledTimes(1);
    await act(() => view.renderer.unmount());
  });

  it('lets the learner cancel an authorized request that never opened payment and start a fresh quote', async () => {
    mockLatest.mockResolvedValue({...base, status: 'pending_payment'});
    mockResume.mockResolvedValue({...base, status: 'pending_payment'});
    const view = await mount();
    mockLatest.mockResolvedValue({...base, status: 'cancelled'});
    await act(async () => {
      await view.current().cancelPending();
    });
    expect(mockCancel).toHaveBeenCalledWith('checkout-1');
    expect(view.current().quote?.status).toBe('quoted');
    expect(mockPayment).not.toHaveBeenCalled();
    await act(() => view.renderer.unmount());
  });

  it('expires a stale pending request before preparing a new quote on reopen', async () => {
    mockLatest.mockResolvedValue({...base, status: 'pending_payment'});
    mockResume.mockResolvedValue({...base, status: 'expired'});
    const view = await mount();
    expect(mockResume).toHaveBeenCalledWith('checkout-1');
    expect(view.current().quote?.status).toBe('quoted');
    expect(mockPayment).not.toHaveBeenCalled();
    await act(() => view.renderer.unmount());
  });

  it('will not fabricate a store price when no eligible localized product exists', async () => {
    mockPackages.mockResolvedValue([{...coinPackage, displayPrice: undefined}]);
    const view = await mount();
    expect(view.current().coinPackage).toBeUndefined();
    await act(async () => {
      await view.current().confirm();
    });
    expect(mockAuthorize).not.toHaveBeenCalled();
    expect(mockPayment).not.toHaveBeenCalled();
    await act(() => view.renderer.unmount());
  });

  it('does not open payment or update the removed screen after it closes during authorization', async () => {
    const hold = deferred<CourseCheckout>();
    mockAuthorize.mockReturnValue(hold.promise);
    const view = await mount();
    let request!: Promise<void>;
    await act(async () => {
      request = view.current().confirm();
    });
    await act(() => view.renderer.update(<view.Probe visible={false} />));
    await act(async () => {
      hold.resolve({...base, status: 'pending_payment'});
      await request;
    });
    expect(mockPayment).not.toHaveBeenCalled();
    expect(view.complete).not.toHaveBeenCalled();
    await act(() => view.renderer.unmount());
  });

  it.each(['on reopen', 'after checking the pending payment'])(
    'quotes the selected upgrade when the previous plan settles %s',
    async completion => {
      const view = await mount(undefined, 'upgrade');
      const previous = {...base, status: 'pending_payment'} as const;
      const settled = {...previous, status: 'completed'} as const;
      const upgrade = {...base, id: 'checkout-2', planCode: 'full', deficit: 0};
      try {
        await act(() => view.renderer.update(<view.Probe visible={false} />));
        mockLatest.mockResolvedValueOnce(previous).mockResolvedValue(settled);
        mockQuote.mockResolvedValue(upgrade);
        mockResume.mockReset();
        if (completion !== 'on reopen')
          mockResume.mockResolvedValueOnce(previous);
        mockResume.mockResolvedValueOnce(settled);

        await act(() => view.renderer.update(<view.Probe plan="full" />));
        if (completion !== 'on reopen') {
          expect(view.current().pending).toBe(true);
          await act(async () => view.current().confirm());
        }

        expect(view.complete).not.toHaveBeenCalled();
        expect(view.current().quote).toMatchObject({
          id: 'checkout-2',
          status: 'quoted',
          planCode: 'full',
        });
        expect(mockAuthorize).not.toHaveBeenCalled();
        expect(mockPayment).not.toHaveBeenCalled();
        expect(mockCancel).not.toHaveBeenCalled();
      } finally {
        await act(() => view.renderer.unmount());
      }
    },
  );
});
