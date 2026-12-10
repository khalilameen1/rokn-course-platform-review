const mockGet = jest.fn();
const mockPost = jest.fn();
jest.mock('../src/constants/api', () => ({
  publicRequest: {
    get: (...args: unknown[]) => mockGet(...args),
    post: (...args: unknown[]) => mockPost(...args),
  },
}));
jest.mock('../src/services/accountStorage', () => ({
  captureAccountSessionBoundary: async () => ({scope: 'user-1', epoch: 1}),
  assertAccountSessionBoundary: jest.fn(),
}));
jest.mock('../src/constants/distribution', () => ({
  DISTRIBUTION_CHANNEL: 'play',
}));
jest.mock('../src/services/checkoutRouting', () => ({
  courseCheckoutTransport: {
    kind: 'native',
    apiChannel: 'google',
    channel: 'play',
  },
  checkoutPackageChannel: (channel: string) => {
    if (channel === 'direct') return 'direct';
    if (channel === 'google') return 'play';
    if (channel === 'apple') return 'appstore';
    throw new Error('API_CONTRACT_INVALID_COURSE_CHECKOUT');
  },
}));
import {QueryObserver} from '@tanstack/react-query';
import {
  authorizeCourseCheckout,
  getLatestCourseCheckout,
  mapCourseCheckout,
  resumeCourseCheckout,
  quoteCourseCheckout,
} from '../src/services/api/courseCheckout';
import {redeemCourseCode} from '../src/services/api/courseRedemption';
import {queryClient} from '../src/services/query/queryClient';
import {
  accountQueryKeys,
  publicQueryKeys,
} from '../src/services/query/queryKeys';

const data = {
  channel: 'direct',
  currency: 'EGP',
  funding_mode: 'course_payment',
  id: 'checkout-1',
  status: 'quoted',
  course_id: 3,
  access_plan_code: 'guided',
  course_revision: 4,
  expires_at: '2099-01-01T00:00:00Z',
  original_price: 500,
  discount_amount: 20,
  final_price: 480,
  reward_coin_piastres: 1,
  allocation: {paid_coins: 0, reward_coins: 20},
  purchased_balance: 100,
  reward_balance: 200,
  deficit: 0,
  remaining_purchased_balance: 100,
  remaining_reward_balance: 180,
};
describe('authoritative course checkout contract', () => {
  it('counts characters in a grant code before contacting the API', async () => {
    const atLimit = '𐐀'.repeat(50);
    await expect(redeemCourseCode(atLimit + 'A')).rejects.toThrow(
      'INVALID_COURSE_CODE',
    );
    expect(mockPost).not.toHaveBeenCalled();
    mockPost.mockResolvedValueOnce({data: {success: true, data: {}}});
    await expect(redeemCourseCode(atLimit)).resolves.toBeDefined();
    expect(mockPost).toHaveBeenCalledTimes(1);
  });

  beforeEach(() => {
    require('../src/services/checkoutRouting').courseCheckoutTransport.apiChannel =
      'direct';
    mockGet.mockReset();
    mockPost.mockReset();
  });
  it.each(['completed', 'pending_payment'])(
    'reads the %s checkout while recovery freezes writes',
    async status => {
      mockPost.mockRejectedValueOnce({
        response: {data: {code: 'recovery_in_progress'}},
      });
      mockGet.mockResolvedValueOnce({
        data: {
          success: true,
          data: {...data, status, payment: {can_resume: true}},
        },
      });
      await expect(resumeCourseCheckout(data.id)).resolves.toMatchObject({
        status,
        canResumePayment: false,
      });
      expect(mockGet).toHaveBeenCalledWith('course-checkouts/checkout-1');
      expect(mockPost).toHaveBeenCalledTimes(1);
    },
  );

  it.each([true, false, 'true', undefined] as const)(
    'preserves only an explicit boolean current-access verdict %s',
    access => {
      const checkout = mapCourseCheckout({
        ...data,
        status: 'completed',
        required_feature: 'chat',
        purchase: {access_active: access},
      });
      expect(checkout.purchaseAccessActive).toBe(
        typeof access === 'boolean' ? access : undefined,
      );
      expect(checkout.requiredFeature).toBe('chat');
    },
  );

  it.each(['resume', 'read-only resume', 'latest course'] as const)(
    'ignores a completed response for another checkout or course returned by %s',
    async request => {
      const response = {
        data: {
          success: true,
          data: {
            ...data,
            status: 'completed',
            ...(request === 'latest course'
              ? {course_id: 4}
              : {id: 'other-checkout'}),
          },
        },
      };
      if (request === 'read-only resume') {
        mockPost.mockRejectedValueOnce({
          response: {data: {code: 'recovery_in_progress'}},
        });
      }
      if (request === 'resume') mockPost.mockResolvedValueOnce(response);
      else mockGet.mockResolvedValueOnce(response);
      const queryKey = accountQueryKeys('user-1').courseDetails(
        request === 'latest course' ? '4' : '3',
      );
      queryClient.setQueryData(queryKey, {owned: false});
      try {
        await expect(
          request === 'latest course'
            ? getLatestCourseCheckout('3')
            : resumeCourseCheckout(data.id),
        ).rejects.toThrow('API_CONTRACT_INVALID_COURSE_CHECKOUT');
        expect(queryClient.getQueryState(queryKey)?.isInvalidated).toBe(false);
      } finally {
        queryClient.removeQueries({queryKey, exact: true});
      }
    },
  );

  it('refreshes the learning reads for the owner only after confirmed enrollment', async () => {
    const owner = accountQueryKeys('user-1');
    const other = accountQueryKeys('user-2');
    const owningKeys = [
      owner.learningCourses(),
      owner.learningDashboard(),
      owner.courseDetails('3'),
    ];
    const unrelatedKeys = [
      other.learningCourses(),
      other.courseDetails('3'),
      owner.courseDetails('4'),
      publicQueryKeys.cataloguePages(''),
    ];
    const keys = [...owningKeys, ...unrelatedKeys];
    keys.forEach(queryKey => queryClient.setQueryData(queryKey, []));
    const isStale = (queryKey: (typeof keys)[number]) =>
      queryClient.getQueryState(queryKey)?.isInvalidated;
    try {
      mockPost.mockResolvedValueOnce({
        data: {success: true, data: {...data, status: 'pending_payment'}},
      });
      await authorizeCourseCheckout(data.id);
      keys.forEach(queryKey => expect(isStale(queryKey)).toBe(false));

      mockPost.mockResolvedValueOnce({
        data: {success: true, data: {...data, status: 'completed'}},
      });
      await authorizeCourseCheckout(data.id);
      owningKeys.forEach(queryKey => expect(isStale(queryKey)).toBe(true));
      unrelatedKeys.forEach(queryKey => expect(isStale(queryKey)).toBe(false));
    } finally {
      keys.forEach(queryKey =>
        queryClient.removeQueries({queryKey, exact: true}),
      );
    }
  });
  it.each(['latest checkout', 'grant'] as const)(
    'reads fresh course access after a confirmed %s without a purchase screen callback',
    async source => {
      const queryKey = accountQueryKeys('user-1').courseDetails('3');
      const readCourse = jest.fn().mockResolvedValue({owned: true});
      queryClient.setQueryData(queryKey, {owned: false});
      const readDetails = () =>
        queryClient.fetchQuery({
          queryKey,
          queryFn: readCourse,
          staleTime: 60_000,
        });
      try {
        await expect(readDetails()).resolves.toEqual({owned: false});
        expect(readCourse).not.toHaveBeenCalled();

        if (source === 'latest checkout') {
          mockGet.mockResolvedValueOnce({data: {success: true, data: null}});
          await expect(getLatestCourseCheckout('3')).resolves.toBeNull();
          await expect(readDetails()).resolves.toEqual({owned: false});

          mockGet.mockResolvedValueOnce({
            data: {success: true, data: {...data, status: 'completed'}},
          });
          await expect(getLatestCourseCheckout('3')).resolves.toMatchObject({
            status: 'completed',
          });
        } else {
          mockPost.mockResolvedValueOnce({
            data: {
              success: true,
              data: {learning_access: true, course: {id: 3}},
            },
          });
          await expect(redeemCourseCode('1234567', '3')).resolves.toMatchObject(
            {
              learningAccess: true,
            },
          );
        }

        await expect(readDetails()).resolves.toEqual({owned: true});
        expect(readCourse).toHaveBeenCalledTimes(1);
      } finally {
        queryClient.removeQueries({queryKey, exact: true});
      }
    },
  );
  it.each([
    [
      'home access',
      accountQueryKeys('user-1').learningCourses(),
      [],
      [{id: '3'}],
    ],
    [
      'course details',
      accountQueryKeys('user-1').courseDetails('3'),
      {owned: false},
      {owned: true},
    ],
  ] as const)(
    'refreshes the first %s read when a purchase completes before it returns',
    async (_name, queryKey, beforePurchase, afterPurchase) => {
      let releaseFirstRead!: (data: typeof beforePurchase) => void;
      const firstRead = new Promise<typeof beforePurchase>(resolve => {
        releaseFirstRead = resolve;
      });
      const queryFn = jest
        .fn()
        .mockReturnValueOnce(firstRead)
        .mockResolvedValueOnce(afterPurchase);
      const observer = new QueryObserver(queryClient, {queryKey, queryFn});
      const unsubscribe = observer.subscribe(() => undefined);
      try {
        expect(queryFn).toHaveBeenCalledTimes(1);
        expect(observer.getCurrentResult().isLoading).toBe(true);
        mockPost.mockResolvedValueOnce({
          data: {success: true, data: {...data, status: 'completed'}},
        });
        await authorizeCourseCheckout(data.id);
        releaseFirstRead(beforePurchase);

        await new Promise<void>(resolve => setImmediate(resolve));
        expect(observer.getCurrentResult().data).toEqual(afterPurchase);
        expect(queryFn).toHaveBeenCalledTimes(2);
      } finally {
        releaseFirstRead(beforePurchase);
        unsubscribe();
        queryClient.removeQueries({queryKey, exact: true});
      }
    },
  );
  it.each(['apple', 'google'])('rejects a %s funding quote', channel => {
    expect(() =>
      mapCourseCheckout({...data, channel, funding_mode: 'package'}),
    ).toThrow('API_CONTRACT_INVALID_COURSE_CHECKOUT');
  });
  it('maps the cash due separately from the number of rewards redeemed', () => {
    const terms = {
      ...data,
      channel: 'direct',
      currency: 'EGP',
      funding_mode: 'course_payment',
      original_price: 30000,
      discount_amount: 6000,
      final_price: 24000,
      reward_coin_piastres: 10,
      allocation: {paid_coins: 0, reward_coins: 600},
      deficit: 0,
      reward_balance: 800,
      recommended_packages: [],
    };
    expect(mapCourseCheckout(terms)).toMatchObject({
      finalPrice: 24000,
      rewardCoins: 600,
    });
    expect(() =>
      mapCourseCheckout({...terms, original_price: 6000, final_price: 0}),
    ).toThrow();
  });
  it('rejects a top-up in place of payment for the course', () => {
    expect(() =>
      mapCourseCheckout({...data, funding_mode: 'exact_shortfall'}),
    ).toThrow('API_CONTRACT_INVALID_COURSE_CHECKOUT');
  });
  it('requests the selected upgrade capability with a single course quote', async () => {
    mockPost.mockResolvedValue({
      data: {
        success: true,
        status: 200,
        data: {
          ...data,
          channel: 'direct',
          currency: 'EGP',
          funding_mode: 'course_payment',
          allocation: {paid_coins: 0, reward_coins: 20},
          reward_coin_piastres: 1,
          deficit: 0,
        },
      },
    });
    await quoteCourseCheckout({
      courseId: '3',
      planCode: 'mentor',
      mode: 'upgrade',
      requiredFeature: 'chat',
    });
    expect(mockPost).toHaveBeenNthCalledWith(
      1,
      'course-checkouts',
      expect.objectContaining({required_feature: 'chat', mode: 'upgrade'}),
    );
    expect(mockPost).toHaveBeenCalledTimes(1);
  });
  it('accepts a cash course quote without legacy funding fields', () => {
    const quote = {
      ...data,
      allocation: {reward_coins: 20},
      purchased_balance: undefined,
      remaining_purchased_balance: undefined,
      deficit: undefined,
    };
    expect(mapCourseCheckout(quote)).toMatchObject({
      finalPrice: 480,
      remainingRewardCoins: 180,
    });
  });
  it('keeps paid and rewarded value separate', () =>
    expect(mapCourseCheckout(data)).toMatchObject({
      paidCoins: 0,
      rewardCoins: 20,
      deficit: 0,
      remainingRewardCoins: 180,
    }));
  it.each([
    {...data, channel: undefined},
    {...data, channel: 'unknown'},
    {...data, final_price: 499},
    {...data, allocation: {paid_coins: 401, reward_coins: 80}},
    {...data, reward_balance: null},
    {...data, expires_at: ''},
  ])(
    'rejects malformed pricing rather than inventing missing values',
    malformed =>
      expect(() => mapCourseCheckout(malformed)).toThrow(
        'API_CONTRACT_INVALID',
      ),
  );
});
