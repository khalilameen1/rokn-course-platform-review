import AsyncStorage from '@react-native-async-storage/async-storage';
import {
  acknowledgePendingLoginReturnTo,
  claimPendingLoginReturnTo,
  loginReturnResetState,
  resolveLoginReturnDestination,
  safeLoginReturnToFromRoute,
  savePendingLoginReturnTo,
  shouldPreserveVisibleJourneyAcrossSessionChange,
} from '../authReturn';

beforeEach(async () => {
  await AsyncStorage.clear();
});

describe('safeLoginReturnToFromRoute', () => {
  it('returns to the exact course certificate without arbitrary parameters', () => {
    const certificateRoute = {
      name: 'CourseCertificate',
      params: {courseId: ' 52 ', holderName: 'must-not-persist'},
    };
    expect(safeLoginReturnToFromRoute(certificateRoute)).toEqual({
      name: 'CourseCertificate',
      params: {courseId: '52'},
    });
    expect(resolveLoginReturnDestination(certificateRoute, 'authenticated')).toEqual({
      name: 'CourseCertificate',
      params: {courseId: '52'},
    });
    expect(resolveLoginReturnDestination(certificateRoute, 'guest')).toEqual({name: 'Home'});
    expect(safeLoginReturnToFromRoute({
      name: 'CourseCertificate', params: {courseId: '../52'},
    })).toBeUndefined();
  });
  it('preserves the exact course position without copying arbitrary params', () => {
    expect(
      safeLoginReturnToFromRoute({
        name: 'Reels',
        params: {
          courseId: ' 42 ',
          reelId: ' 9 ',
          preview: false,
          secret: 'must-not-leak',
        },
      }),
    ).toEqual({
      name: 'Reels',
      params: {
        courseId: '42',
        reelId: '9',
        lessonId: undefined,
        projectId: undefined,
        preview: false,
        previewCount: undefined,
      },
    });
  });

  it('preserves a reviewed project through social login', () => {
    expect(
      safeLoginReturnToFromRoute({
        name: 'Reels',
        params: {courseId: '42', projectId: '17'},
      }),
    ).toEqual({
      name: 'Reels',
      params: {
        courseId: '42',
        reelId: undefined,
        lessonId: undefined,
        projectId: '17',
        preview: false,
        previewCount: undefined,
      },
    });
  });

  it.each([
    ['certificate', 'certificate'],
    ['chat', 'chat'],
    [true, true],
    ['unknown', false],
  ])('restores the requested upgrade feature %s', (intent, expected) => {
    const route = {
      name: 'CourseDetails',
      params: {courseId: '7', openFullTrackUpgrade: intent},
    };
    for (const restored of [
      safeLoginReturnToFromRoute(route),
      resolveLoginReturnDestination(route, 'authenticated'),
    ]) {
      expect(restored).toMatchObject({params: {openFullTrackUpgrade: expected}});
    }
  });

  it('preserves course detail intent without forcing purchase', () => {
    expect(
      safeLoginReturnToFromRoute({
        name: 'CourseDetails',
        params: {courseId: '7', resumeReelId: '21'},
      }),
    ).toEqual({
      name: 'CourseDetails',
      params: {
        courseId: '7',
        openCodeRedemption: false,
        openFullTrackUpgrade: false,
        openPurchase: false,
        resumeAfterPreview: false,
        resumeReelId: '21',
      },
    });
  });

  it('keeps the selected plan and drops retired discount codes from stored returns', () => {
    const restored = safeLoginReturnToFromRoute({
      name: 'CourseDetails',
      params: {
        courseId: '7',
        openPurchase: true,
        purchasePlanCode: 'guided',
        purchaseCouponCode: 'OLD',
      },
    });
    expect(restored).toMatchObject({
      params: {openPurchase: true, purchasePlanCode: 'guided'},
    });
    expect(restored).not.toHaveProperty('params.purchaseCouponCode');
  });

  it('preserves only the explicit course-code redemption intent', () => {
    expect(
      safeLoginReturnToFromRoute({
        name: 'CourseDetails',
        params: {
          courseId: '7',
          openCodeRedemption: true,
          purchaseUrl: 'https://example.test/checkout',
        },
      }),
    ).toEqual({
      name: 'CourseDetails',
      params: {
        courseId: '7',
        openCodeRedemption: true,
        openFullTrackUpgrade: false,
        openPurchase: false,
        resumeAfterPreview: false,
        resumeReelId: undefined,
      },
    });
  });

  it('rejects unsupported or incomplete routes', () => {
    expect(
      safeLoginReturnToFromRoute({
        name: 'NotAllowed',
        params: {redirect: 'Wallet'},
      }),
    ).toBeUndefined();
    expect(
      safeLoginReturnToFromRoute({name: 'Reels', params: {courseId: ' '}}),
    ).toBeUndefined();
  });

  it.each(['Wallet', 'MyCorner', 'Profile', 'Settings'])(
    'keeps the safe parameterless destination %s and drops arbitrary params',
    name => {
      expect(
        safeLoginReturnToFromRoute({
          name,
          params: {secret: 'must-not-leak'},
        }),
      ).toEqual({name});
    },
  );
});

describe('saved library return', () => {
  it('returns to the saved library screen instead of the removed أنا tab', () => {
    expect(
      safeLoginReturnToFromRoute({name: 'SavedLibrary', params: {x: 1}}),
    ).toEqual({name: 'SavedLibrary'});
    expect(
      safeLoginReturnToFromRoute({name: 'Profile', params: {tab: 'saved'}}),
    ).toEqual({name: 'SavedLibrary'});
    expect(
      resolveLoginReturnDestination(
        {name: 'Profile', params: {tab: 'saved'}},
        'authenticated',
      ),
    ).toEqual({name: 'SavedLibrary'});
    expect(
      resolveLoginReturnDestination({name: 'SavedLibrary'}, 'guest'),
    ).toEqual({name: 'Home'});
    expect(
      resolveLoginReturnDestination(
        {name: 'Profile', params: {tab: 'certificates'}},
        'authenticated',
      ),
    ).toEqual({name: 'Profile', params: {tab: 'certificates'}});
    expect(
      resolveLoginReturnDestination(
        {name: 'Profile', params: {tab: 'unknown'}},
        'authenticated',
      ),
    ).toEqual({name: 'Home'});
  });

  it('reads a return persisted before the move as the saved library', async () => {
    await savePendingLoginReturnTo({name: 'Wallet'});
    const key = '@rokn/pending-login-return/v1';
    const envelope = JSON.parse((await AsyncStorage.getItem(key)) || '{}');
    // The exact envelope an older build wrote for the أنا saved tab.
    await AsyncStorage.setItem(
      key,
      JSON.stringify({
        ...envelope,
        returnTo: {name: 'Profile', params: {tab: 'saved'}},
      }),
    );

    const claim = await claimPendingLoginReturnTo();
    expect(claim?.returnTo).toEqual({name: 'SavedLibrary'});
    expect(loginReturnResetState(claim?.returnTo, 'authenticated')).toEqual({
      index: 1,
      routes: [{name: 'Tabs'}, {name: 'SavedLibrary'}],
    });
  });
});

describe('login return navigation policy', () => {
  it('preserves a visible journey only while a guest session becomes authenticated', () => {
    expect(
      shouldPreserveVisibleJourneyAcrossSessionChange('guest', 'user:42'),
    ).toBe(true);
    expect(
      shouldPreserveVisibleJourneyAcrossSessionChange('user:7', 'user:42'),
    ).toBe(false);
    expect(
      shouldPreserveVisibleJourneyAcrossSessionChange('user:42', 'guest'),
    ).toBe(false);
  });

  it('preserves the authenticated destination exactly once', () => {
    const returnTo = safeLoginReturnToFromRoute({
      name: 'CourseDetails',
      params: {courseId: '42', openPurchase: true},
    });

    expect(loginReturnResetState(returnTo, 'authenticated')).toEqual({
      index: 1,
      routes: [{name: 'Tabs'}, returnTo],
    });
  });

  it('returns a learner to the chosen bottom tab, with Home behind it', () => {
    expect(loginReturnResetState({name: 'Wallet'}, 'authenticated')).toEqual({
      index: 0,
      routes: [{name: 'Tabs', state: {index: 0, routes: [{name: 'Wallet'}]}}],
    });
    expect(
      loginReturnResetState(
        {name: 'Profile', params: {tab: 'certificates'}},
        'authenticated',
      ),
    ).toEqual({
      index: 0,
      routes: [
        {
          name: 'Tabs',
          state: {
            index: 0,
            routes: [{name: 'Profile', params: {tab: 'certificates'}}],
          },
        },
      ],
    });
    // A guest who dismisses login stays on the public Home tab.
    expect(loginReturnResetState({name: 'MyCorner'}, 'guest')).toEqual({
      index: 0,
      routes: [{name: 'Tabs'}],
    });
  });

  it('keeps a guest in public course context after a purchase return', () => {
    expect(
      resolveLoginReturnDestination(
        {
          name: 'CourseDetails',
          params: {
            courseId: '42',
            openPurchase: true,
            openCodeRedemption: true,
            purchasePlanCode: 'advanced',
          },
        },
        'guest',
      ),
    ).toEqual({
      name: 'CourseDetails',
      params: {courseId: '42', resumeReelId: undefined},
    });
  });

  it('keeps the course position from an old chat return', () => {
    const oldReturn = {
      name: 'Reels',
      params: {courseId: '42', reelId: '7', openCourseChatUpgrade: true},
    };

    for (const mode of ['guest', 'authenticated'] as const) {
      const destination = resolveLoginReturnDestination(oldReturn, mode);
      expect(destination).toMatchObject({
        name: 'Reels',
        params: {courseId: '42', reelId: '7', preview: mode === 'guest'},
      });
      expect(destination).not.toHaveProperty('params.openCourseChatUpgrade');
    }
  });

  it.each([
    'Wallet',
    'MyCorner',
    'Profile',
    'EditAccount',
    'DeviceSessions',
    'Notifications',
    'SavedLibrary',
  ] as const)('does not return a guest to protected route %s', name => {
    expect(resolveLoginReturnDestination({name}, 'guest')).toEqual({
      name: 'Home',
    });
  });
});

describe('durable login return hand-off', () => {
  it('does not overwrite a newer journey when an abandoned preparation reaches storage', async () => {
    await savePendingLoginReturnTo({name: 'Wallet'});
    await savePendingLoginReturnTo({name: 'Profile'}, 'login', () => false);
    expect((await claimPendingLoginReturnTo())?.returnTo).toEqual({
      name: 'Wallet',
    });
  });

  it('keeps the route until navigation acknowledges the exact receipt', async () => {
    await savePendingLoginReturnTo({
      name: 'CourseDetails',
      params: {courseId: '42', openPurchase: true},
    });
    const claim = await claimPendingLoginReturnTo();
    expect(claim?.returnTo).toMatchObject({
      name: 'CourseDetails',
      params: {courseId: '42', openPurchase: true},
    });
    expect((await claimPendingLoginReturnTo())?.receipt).toBe(claim?.receipt);

    await savePendingLoginReturnTo({name: 'Wallet'});
    expect(await acknowledgePendingLoginReturnTo(claim?.receipt || '')).toBe(
      false,
    );
    expect((await claimPendingLoginReturnTo())?.returnTo).toEqual({
      name: 'Wallet',
    });
  });
});
