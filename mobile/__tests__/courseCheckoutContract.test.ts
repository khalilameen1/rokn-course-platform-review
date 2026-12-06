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
  selectCheckoutPackage,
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
  channel: 'google',
  id: 'checkout-1',
  status: 'quoted',
  course_id: 3,
  access_plan_code: 'guided',
  course_revision: 4,
  expires_at: '2099-01-01T00:00:00Z',
  original_price: 500,
  discount_amount: 20,
  final_price: 480,
  allocation: {paid_coins: 400, reward_coins: 80},
  purchased_balance: 100,
  reward_balance: 200,
  deficit: 300,
  remaining_purchased_balance: 0,
  remaining_reward_balance: 120,
  recommended_packages: [],
  selected_package: null,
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
      'google';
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
  it('quotes Apple course access without negotiating external exact funding', async () => {
    require('../src/services/checkoutRouting').courseCheckoutTransport.apiChannel =
      'apple';
    mockPost.mockResolvedValue({
      data: {success: true, status: 200, data: {...data, channel: 'apple'}},
    });
    await expect(
      quoteCourseCheckout({
        courseId: '3',
        planCode: 'guided',
        mode: 'purchase',
      }),
    ).resolves.toMatchObject({channel: 'apple', fundingMode: 'package'});
    expect(mockPost).toHaveBeenCalledWith('course-checkouts', {
      course_id: 3,
      access_plan_code: 'guided',
      mode: 'purchase',
      channel: 'apple',
    });
  });
  it('negotiates exact funding and refuses a legacy whole-package response', async () => {
    require('../src/services/checkoutRouting').courseCheckoutTransport.apiChannel =
      'direct';
    mockPost.mockResolvedValue({
      data: {success: true, status: 200, data: {...data, channel: 'direct'}},
    });
    await expect(
      quoteCourseCheckout({
        courseId: '3',
        planCode: 'guided',
        mode: 'purchase',
      }),
    ).rejects.toThrow('API_UNSUPPORTED_EXACT_COURSE_FUNDING');
    expect(mockPost).toHaveBeenCalledWith(
      'course-checkouts',
      expect.objectContaining({
        channel: 'direct',
        funding_mode: 'exact_shortfall',
      }),
    );
  });
  it('maps exact direct funding from the issued quote instead of the full denomination', () => {
    const funding = {
      id: 5,
      coins: 300,
      price: 3.7,
      direct_price: 3.33,
      name_ar: 'الرصيد',
      funding_mode: 'exact_shortfall',
      pricing_basis: {coins: 900, price: 11.11, direct_price: 10},
      channels: {direct: true, google: false, apple: false},
      store_products: {},
    };
    expect(
      mapCourseCheckout({
        ...data,
        channel: 'direct',
        funding_mode: 'exact_shortfall',
        recommended_packages: [funding],
        selected_package: funding,
      }),
    ).toMatchObject({
      fundingMode: 'exact_shortfall',
      deficit: 300,
      rewardCoins: 80,
      selectedPackage: {id: '5', coins: 300, price: 3.33},
    });
    // A provider minimum charge funds more than the shortfall; the surplus
    // stays in the wallet. Fewer coins than the shortfall is still invalid.
    expect(
      mapCourseCheckout({
        ...data,
        channel: 'direct',
        funding_mode: 'exact_shortfall',
        recommended_packages: [funding],
        selected_package: {
          ...funding,
          coins: 450,
          shortfall_coins: 300,
          direct_price: 5,
        },
      }),
    ).toMatchObject({
      deficit: 300,
      selectedPackage: {id: '5', coins: 450, price: 5},
    });
    expect(() =>
      mapCourseCheckout({
        ...data,
        channel: 'direct',
        funding_mode: 'exact_shortfall',
        recommended_packages: [funding],
        selected_package: {...funding, coins: 299},
      }),
    ).toThrow('API_CONTRACT_INVALID_SELECTED_PACKAGE');
    expect(() =>
      mapCourseCheckout({...data, funding_mode: 'exact_shortfall'}),
    ).toThrow('API_CONTRACT_INVALID_COURSE_CHECKOUT');
  });
  it('maps a direct course package at its direct price without requiring a store product', () => {
    const quote = mapCourseCheckout({
      ...data,
      channel: 'direct',
      recommended_packages: [
        {
          id: 5,
          coins: 400,
          price: 100,
          direct_price: 90,
          name_ar: 'الرصيد',
          channels: {direct: true, google: false, apple: false},
          store_products: {},
        },
      ],
    });
    expect(quote.channel).toBe('direct');
    expect(quote.packages).toEqual([
      expect.objectContaining({id: '5', price: 90}),
    ]);
  });
  it('sends the required capability on both quotes including the store package binding', async () => {
    mockPost.mockResolvedValue({data: {success: true, status: 200, data}});
    await quoteCourseCheckout({
      courseId: '3',
      planCode: 'mentor',
      mode: 'upgrade',
      requiredFeature: 'chat',
    });
    await quoteCourseCheckout({
      courseId: '3',
      planCode: 'mentor',
      mode: 'upgrade',
      requiredFeature: 'chat',
      packageId: '5',
    });
    expect(mockPost).toHaveBeenNthCalledWith(
      1,
      'course-checkouts',
      expect.objectContaining({required_feature: 'chat', mode: 'upgrade'}),
    );
    expect(mockPost).toHaveBeenNthCalledWith(
      2,
      'course-checkouts',
      expect.objectContaining({required_feature: 'chat', package_id: 5}),
    );
  });
  it('keeps paid and rewarded value separate', () =>
    expect(mapCourseCheckout(data)).toMatchObject({
      paidCoins: 400,
      rewardCoins: 80,
      deficit: 300,
      remainingRewardCoins: 120,
    }));
  it.each([
    {...data, channel: undefined},
    {...data, channel: 'unknown'},
    {...data, final_price: 499},
    {...data, allocation: {paid_coins: 401, reward_coins: 80}},
    {...data, purchased_balance: null},
    {...data, expires_at: ''},
  ])(
    'rejects malformed pricing rather than inventing missing values',
    malformed =>
      expect(() => mapCourseCheckout(malformed)).toThrow(
        'API_CONTRACT_INVALID',
      ),
  );
  it('chooses lowest actual cash price first and least extra credit on ties', () => {
    const base = {label: 'coins', displayPrice: 'EGP'};
    expect(
      selectCheckoutPackage(
        [
          {...base, id: '1', coins: 500, price: 30},
          {...base, id: '2', coins: 700, price: 20},
          {...base, id: '3', coins: 400, price: 20},
        ],
        380,
      )?.id,
    ).toBe('3');
  });
});
