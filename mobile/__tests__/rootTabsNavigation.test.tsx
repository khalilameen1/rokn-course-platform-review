import React from 'react';
import {BackHandler, Linking} from 'react-native';
import TestRenderer, {act} from 'react-test-renderer';
import {configureStore} from '@reduxjs/toolkit';
import {Provider} from 'react-redux';
import {hide} from 'expo-splash-screen';
import AsyncStorage from '@react-native-async-storage/async-storage';
import * as loginReturns from '../src/navigation/authReturn';
import * as checkoutReturns from '../src/navigation/checkoutReturn';
import {serverNowMs} from '../src/utils/serverClock';

import authReducer, {saveLoginData} from '../src/store/reducers/auth';
import fc from 'fast-check';
import type {RootNavigation} from '../src/navigation/types';
import {reportClientError} from '../src/services/operationalTelemetry';

let mockInitialUrl: string | null = null;
let mockSessionEpoch = 1;
let mockRenderFault: string | null = null;
const mockMounts: Record<string, number> = {};
const mockUnmounts: Record<string, number> = {};
const mockParams: Record<string, unknown> = {};
const mockEvaluatedScreens: string[] = [];

jest.mock('react-redux', () =>
  jest.requireActual(
    '../node_modules/react-redux/dist/cjs/react-redux.development.cjs',
  ),
);
jest.mock('../src/services/pushNotificationNavigation', () => ({
  flushPendingNotificationNavigation: async () => undefined,
  setNotificationNavigationReady: jest.fn(),
}));
jest.mock('../src/services/operationalTelemetry', () => ({
  reportClientError: jest.fn(),
}));
jest.mock('../src/services/secureSession', () => ({
  peekSecureSession: () => ({epoch: mockSessionEpoch, ready: true}),
  sessionIdentityKey: (value: {user?: {id?: number}}) =>
    value?.user?.id ? `account-${value.user.id}` : 'guest',
}));
jest.mock('../src/services/accountStorage', () => ({
  captureAccountSessionBoundary: async () => ({
    scope: 'user-7',
    epoch: mockSessionEpoch,
  }),
  accountScopedStorageKey: async (key: string, owner: {scope: string}) =>
    `${key}:${owner.scope}`,
  assertAccountSessionBoundary: jest.requireActual(
    '../src/services/accountStorage',
  ).assertAccountSessionBoundary,
  extractApiToken: (value: {api_token?: string}) => value?.api_token || '',
  getCurrentAccountStorageScope: async () => 'guest-test',
  getCurrentGuestJourneyScope: async () => 'guest-test',
}));
jest.mock('../src/navigation/checkoutReturn', () => ({
  ...jest.requireActual('../src/navigation/checkoutReturn'),
  claimPendingCheckoutReturn: jest.fn(async () => undefined),
  acknowledgePendingCheckoutReturn: jest.fn(async () => true),
}));
// Real deep-link parsing and React Navigation state; only the native
// URL source is replaced by the URL each test opens the app with.
jest.mock('../src/navigation/roknLinking', () => {
  const actual = jest.requireActual('../src/navigation/roknLinking');
  return {
    ...actual,
    roknLinking: {
      ...actual.roknLinking,
      getInitialURL: async () => mockInitialUrl,
      subscribe: () => () => undefined,
    },
    getInitialAppUrl: async () => null,
    isRoknNavigationReady: () => true,
    resetRoknLinking: actual.resetRoknLinking,
    markRoknNavigationReady: jest.fn(),
    flushLateInitialDestination: jest.fn(),
  };
});
jest.mock('../src/hooks/useReducedMotion', () => ({
  useReducedMotion: () => true,
}));
// Keep the real router/container and the real bottom-tab navigator; replace
// only the native stack host, which is unavailable in Jest.
jest.mock('@react-navigation/native-stack', () => {
  const ReactModule = require('react');
  const {
    createNavigatorFactory,
    useNavigationBuilder,
    StackRouter,
  } = require('@react-navigation/native');
  const Navigator = (props: any) => {
    const {state, descriptors, NavigationContent} = useNavigationBuilder(
      StackRouter,
      props,
    );
    return ReactModule.createElement(
      NavigationContent,
      null,
      descriptors[state.routes[state.index].key].render(),
    );
  };
  return {createNativeStackNavigator: createNavigatorFactory(Navigator)};
});

const tabScreen = (name: string) => () => {
  mockEvaluatedScreens.push(name);
  const ReactModule = require('react');
  const {useRoute} = require('@react-navigation/native');
  const MockTabScreen = () => {
    const route = useRoute();
    mockParams[name] = route.params;
    ReactModule.useEffect(() => {
      mockMounts[name] = (mockMounts[name] || 0) + 1;
      return () => {
        mockUnmounts[name] = (mockUnmounts[name] || 0) + 1;
      };
    }, []);
    if (mockRenderFault === name) throw new Error('screen render fixture');
    return null;
  };
  return {__esModule: true, default: MockTabScreen};
};
for (const screen of ['Home', 'MyCorner', 'Wallet', 'Profile']) {
  jest.doMock(`../src/screens/${screen}`, tabScreen(screen));
}
for (const screen of [
  'Reels',
  'Login',
  'CourseDetails',
  'CourseCertificate',
  'Settings',
  'Informations/AboutUs',
  'Informations/PrivacyPolicy',
  'Informations/TermsOfUse',
  'Informations/ReturnsPolicy',
  'Notifications',
  'EditAccount',
  'Feedback',
  'DeviceSessions',
  'SavedLibrary',
]) {
  jest.doMock(`../src/screens/${screen}`, () => {
    mockEvaluatedScreens.push(screen);
    return {
      __esModule: true,
      default: () => {
        if (mockRenderFault === screen)
          throw new Error('screen render fixture');
        return null;
      },
    };
  });
}
const Navigation = require('../src/navigation/Navigation').default;
const mockScreensEvaluatedAtImport = [...mockEvaluatedScreens];
const {
  navigationRef,
  openRoknDestination,
} = require('../src/navigation/rootNavigation');
const {openRootTab} = require('../src/navigation/rootRoutes');

const signedIn = () => {
  const store = configureStore({reducer: {auth: authReducer}});
  store.dispatch(saveLoginData({api_token: 'tabs-token', user: {id: 7}}));
  return store;
};

const currentRoute = () => navigationRef.getCurrentRoute();
const rootRoutes = () =>
  navigationRef
    .getRootState()
    .routes.map((route: {name: string}) => route.name);

describe('root bottom tabs', () => {
  let renderer: TestRenderer.ReactTestRenderer | undefined;
  let hardwareBack: (() => boolean | null | undefined) | undefined;

  const open = async (store = signedIn()) => {
    await act(async () => {
      renderer = TestRenderer.create(
        <Provider store={store}>
          <Navigation sessionReady />
        </Provider>,
      );
    });
    return store;
  };
  const tabs = () =>
    renderer!.root.findAll(
      node =>
        node.props.accessibilityRole === 'tab' &&
        typeof node.props.onPress === 'function' &&
        typeof node.type !== 'string',
      {deep: false},
    );
  const tab = (label: string) =>
    tabs().find(node => node.props.accessibilityLabel === label)!;
  const pressTab = async (label: string) => {
    await act(async () => tab(label).props.onPress());
  };

  beforeEach(async () => {
    await AsyncStorage.clear();
    mockInitialUrl = null;
    mockSessionEpoch = 1;
    mockRenderFault = null;
    jest.mocked(reportClientError).mockClear();
    for (const record of [mockMounts, mockUnmounts, mockParams]) {
      for (const key of Object.keys(record)) delete record[key];
    }
    hardwareBack = undefined;
    jest
      .spyOn(BackHandler, 'addEventListener')
      .mockImplementation((_event, handler) => {
        hardwareBack = handler;
        return {remove: jest.fn()};
      });
  });

  afterEach(async () => {
    if (renderer) await act(async () => renderer!.unmount());
    renderer = undefined;
    jest.restoreAllMocks();
  });

  it('does not evaluate offscreen screen modules during startup', async () => {
    expect(mockScreensEvaluatedAtImport).toEqual(['Home']);
    await open();
    expect(mockEvaluatedScreens).toEqual(['Home']);
    await pressTab('Wallet');
    expect(mockEvaluatedScreens).toEqual(['Home', 'Wallet']);
    await act(async () => {
      navigationRef.navigate('CourseDetails', {courseId: 'startup-course'});
    });
    expect(mockEvaluatedScreens).toEqual(['Home', 'Wallet', 'CourseDetails']);
    expect(currentRoute()?.name).toBe('CourseDetails');
  });

  it('keeps the last valid course tap across repeated and unrelated links', async () => {
    await open();
    const native = jest
      .spyOn(Linking, 'addEventListener')
      .mockReturnValue({remove: jest.fn()} as unknown as ReturnType<
        typeof Linking.addEventListener
      >);
    const {roknLinking} = jest.requireActual<
      typeof import('../src/navigation/roknLinking')
    >('../src/navigation/roknLinking');
    const unsubscribe = roknLinking.subscribe!(jest.fn());
    const deliver = native.mock.lastCall![1];
    const actions = fc.array(fc.constantFrom('11', '72', '99', 'unrelated'), {
      minLength: 1,
      maxLength: 6,
    });
    try {
      await fc.assert(
        fc.asyncProperty(actions, async taps => {
          let expected = '18';
          await act(async () => deliver({url: 'https://rokn.app/course/18'}));
          for (const tap of taps) {
            const url =
              tap === 'unrelated'
                ? 'https://example.org/other'
                : 'https://rokn.app/course/' + tap;
            if (tap !== 'unrelated') expected = tap;
            await act(async () => deliver({url}));
            expect(currentRoute()?.name).toBe('CourseDetails');
            expect(currentRoute()?.params).toMatchObject({courseId: expected});
          }
        }),
        {numRuns: 12},
      );
    } finally {
      unsubscribe?.();
      native.mockRestore();
    }
  });

  it('renders one RTL tab bar with the approved order and selected state', async () => {
    await open();
    expect(tabs().map(node => node.props.accessibilityLabel)).toEqual([
      'Home',
      'My Corner',
      'Wallet',
      'Me',
    ]);
    expect(tabs().map(node => node.props.accessibilityState)).toEqual([
      {selected: true},
      {selected: false},
      {selected: false},
      {selected: false},
    ]);
    await pressTab('Wallet');
    expect(tab('Wallet').props.accessibilityState).toEqual({selected: true});
    expect(tab('Home').props.accessibilityState).toEqual({selected: false});
  });

  it('keeps every visited tab mounted across switches', async () => {
    await open();
    expect(currentRoute()?.name).toBe('Home');
    // Lazy: an unvisited tab is not mounted.
    expect(mockMounts).toEqual({Home: 1});

    await pressTab('Wallet');
    await pressTab('My Corner');
    await pressTab('Wallet');
    await pressTab('Me');
    await pressTab('Home');
    await pressTab('My Corner');

    expect(currentRoute()?.name).toBe('MyCorner');
    expect(mockMounts).toEqual({Home: 1, Wallet: 1, MyCorner: 1, Profile: 1});
    expect(mockUnmounts).toEqual({});
    // Tab switches never push or replace root-stack screens.
    expect(rootRoutes()).toEqual(['Tabs']);
  });

  it.each(['Wallet', 'CourseDetails'] as const)(
    'keeps the navigator usable after a %s render error',
    async screen => {
      jest.spyOn(console, 'error').mockImplementation(() => {});
      await open();
      const tabsKey = navigationRef.getRootState().routes[0].key;
      mockRenderFault = screen;

      if (screen === 'Wallet') {
        await pressTab('Wallet');
      } else {
        await act(async () => {
          navigationRef.navigate('CourseDetails', {courseId: '12'});
        });
      }

      expect(currentRoute()?.name).toBe(screen);
      expect(reportClientError).toHaveBeenCalledWith(
        expect.any(Error),
        expect.objectContaining({
          source: `react_screen_boundary.${screen}`,
          fatal: false,
        }),
      );
      const backButton = renderer!.root.findAll(
        node =>
          node.props.accessibilityRole === 'button' &&
          node.props.accessibilityLabel === 'رجوع' &&
          typeof node.props.onPress === 'function' &&
          typeof node.type !== 'string',
        {deep: false},
      )[0];
      expect(backButton).toBeDefined();
      await act(async () => backButton!.props.onPress());

      expect(currentRoute()?.name).toBe('Home');
      expect(navigationRef.getRootState().routes[0].key).toBe(tabsKey);
      if (screen === 'Wallet') expect(mockMounts.Home).toBe(1);
    },
  );

  it.each([
    {name: 'Feedback'},
    {name: 'EditAccount'},
    {name: 'CourseCertificate', params: {courseId: '52'}},
    {name: 'Notifications'},
    {name: 'DeviceSessions'},
    {name: 'SavedLibrary'},
  ] as const)('returns a guest from $name to Home when login is cancelled', async destination => {
    await open(configureStore({reducer: {auth: authReducer}}));
    await act(async () => {
      navigationRef.navigate(destination.name, 'params' in destination ? destination.params : undefined);
    });
    expect(currentRoute()?.name).toBe('Login');
    const returnTo = currentRoute()?.params?.returnTo;
    expect(returnTo).toMatchObject(destination);
    await act(async () => {
      navigationRef.reset(loginReturns.loginReturnResetState(returnTo, 'guest'));
    });
    expect(currentRoute()?.name).toBe('Home');
    expect(rootRoutes()).toEqual(['Tabs']);
  });

  it('opens a support notification for the account after sign-in', async () => {
    const store = await open(configureStore({reducer: {auth: authReducer}}));
    const caseId = '01JD2GMG7DH05TZN3FWA1DXC4N';
    await act(async () => {
      navigationRef.navigate('Feedback', {caseId});
    });
    expect(currentRoute()?.name).toBe('Login');
    expect(currentRoute()?.params).toEqual({
      returnTo: {name: 'Feedback', params: {caseId}},
    });
    expect(mockMounts.Feedback).toBeUndefined();

    await act(async () => {
      store.dispatch(saveLoginData({api_token: 'signed-in', user: {id: 9}}));
    });
    expect(currentRoute()?.name).toBe('Feedback');
    expect(currentRoute()?.params).toMatchObject({caseId});
  });

  it('opens guest login from a private tab and returns to it after login', async () => {
    const store = await open(configureStore({reducer: {auth: authReducer}}));
    const tabsKey = navigationRef.getRootState().routes[0].key;

    await pressTab('Wallet');

    // The tabPress listener opened Login over the same tab navigator; a
    // focused private tab would have been reset away by its boundary.
    expect(rootRoutes()).toEqual(['Tabs', 'Login']);
    expect(navigationRef.getRootState().routes[0].key).toBe(tabsKey);
    expect(currentRoute()?.name).toBe('Login');
    expect(currentRoute()?.params).toEqual({returnTo: {name: 'Wallet'}});
    expect(mockMounts.Wallet).toBeUndefined();

    await act(async () => {
      store.dispatch(saveLoginData({api_token: 'guest-now-in', user: {id: 9}}));
    });

    expect(currentRoute()?.name).toBe('Wallet');
    expect(rootRoutes()).toEqual(['Tabs']);
  });

  it.each([
    ['rokn://wallet', 'Wallet', undefined],
    ['https://rokn.app/profile/certificates', 'Profile', {tab: 'certificates'}],
  ])(
    'lands a cold-start link %s in its tab with Home behind it',
    async (url, name, params) => {
      mockInitialUrl = url;
      await open();

      expect(currentRoute()?.name).toBe(name);
      expect(mockParams[name]).toEqual(params);
      expect(rootRoutes()).toEqual(['Tabs']);

      let handled: boolean | null | undefined;
      act(() => {
        handled = hardwareBack?.();
      });
      expect(handled).toBe(true);
      expect(currentRoute()?.name).toBe('Home');
    },
  );

  it.each([
    ['https://rokn.app/course/42', 'CourseDetails', {courseId: '42'}],
    ['rokn://course/42/watch/7', 'Reels', {courseId: '42', reelId: '7'}],
    [
      'rokn://course/42/watch?lesson_id=9',
      'Reels',
      {courseId: '42', lessonId: '9'},
    ],
    [
      'https://rokn.app/course/42/project/8',
      'Reels',
      {courseId: '42', projectId: '8'},
    ],
    ['rokn://profile/saved', 'SavedLibrary', undefined],
  ])(
    'opens %s above Home with the same target on cold and warm entry',
    async (url, name, params) => {
      mockInitialUrl = url as string;
      await open();
      expect(currentRoute()?.name).toBe(name);
      expect(currentRoute()?.params).toEqual(params);
      expect(rootRoutes()).toEqual(['Tabs', name]);
      act(() => navigationRef.goBack());
      expect(currentRoute()?.name).toBe('Home');

      const {parseRoknDestination} = require('../src/navigation/deepLinks');
      act(() => openRoknDestination(parseRoknDestination(url)));
      expect(currentRoute()?.name).toBe(name);
      expect(currentRoute()?.params).toEqual(params);
      expect(rootRoutes()).toEqual(['Tabs', name]);
      act(() => navigationRef.goBack());
      expect(currentRoute()?.name).toBe('Home');
    },
  );

  it('sends Android Back from any tab to Home, then lets the app exit', async () => {
    await open();
    await pressTab('My Corner');
    await pressTab('Wallet');

    let handled: boolean | null | undefined;
    act(() => {
      handled = hardwareBack?.();
    });
    expect(handled).toBe(true);
    expect(currentRoute()?.name).toBe('Home');

    act(() => {
      handled = hardwareBack?.();
    });
    expect(handled).toBe(false);
    expect(currentRoute()?.name).toBe('Home');
  });

  it('opens a tab with params from a pushed screen without a second tab navigator', async () => {
    await open();
    await act(async () => {
      navigationRef.navigate('CourseDetails', {courseId: '12'});
    });
    expect(rootRoutes()).toEqual(['Tabs', 'CourseDetails']);

    await act(async () => {
      openRootTab(navigationRef as unknown as RootNavigation, 'Profile', {
        tab: 'portfolio',
        addPortfolioProjectId: '55',
      });
    });

    expect(currentRoute()?.name).toBe('Profile');
    expect(mockParams.Profile).toEqual({
      tab: 'portfolio',
      addPortfolioProjectId: '55',
    });
    expect(rootRoutes()).toEqual(['Tabs']);
    expect(mockMounts.Home).toBe(1);

    await act(async () => {
      openRootTab(navigationRef as unknown as RootNavigation, 'Wallet');
    });
    expect(currentRoute()?.name).toBe('Wallet');
  });

  it('reopens the linked reel after a swipe and preserves it on duplicate delivery', async () => {
    await open();
    const destination = {
      name: 'Reels',
      params: {courseId: '12', reelId: '7'},
    } as const;
    await act(async () => {
      openRoknDestination(destination);
    });
    const firstKey = currentRoute()!.key;
    const {registerVisibleReel} = require('../src/navigation/rootNavigation');
    let visible = '7';
    const release = registerVisibleReel(
      firstKey,
      (target: {reelId?: string}) => target.reelId === visible,
    );
    try {
      await act(async () => {
        openRoknDestination(destination);
      });
      expect(currentRoute()!.key).toBe(firstKey);
      visible = '8';
      await act(async () => {
        openRoknDestination(destination);
      });
      expect(currentRoute()!.key).not.toBe(firstKey);
      expect(currentRoute()!.params).toEqual(destination.params);
    } finally {
      release();
    }
  });

  it('opens the course without offering an upgrade again after a completed browser payment', async () => {
    const checkouts = require('../src/services/api/courseCheckout');
    const resume = jest
      .spyOn(checkouts, 'resumeCourseCheckout')
      .mockResolvedValueOnce({
        id: 'settled',
        courseId: '11',
        status: 'completed',
      });
    const claim = {
      returnTo: {
        name: 'CourseDetails' as const,
        params: {courseId: '11', openFullTrackUpgrade: true},
      },
      checkoutId: 'settled',
      receipt: 'stored-return',
      createdAt: serverNowMs(),
      storageKey: 'checkout-return',
      accountBoundary: {scope: 'user-7', epoch: 1},
    };
    jest
      .spyOn(checkoutReturns, 'claimPendingCheckoutReturn')
      .mockResolvedValueOnce(claim);
    try {
      await open();
      expect(resume).toHaveBeenCalledWith('settled');
      expect(currentRoute()?.params).toEqual({courseId: '11'});
    } finally {
      resume.mockRestore();
    }
  });

  it.each(
    (['login', 'checkout'] as const).flatMap(kind =>
      (['no tap', 'tap after receipt', 'tap before receipt'] as const).map(
        order => ({kind, order}),
      ),
    ),
  )(
    'restores $kind only while it owns the destination ($order)',
    async ({kind, order}) => {
      const time = serverNowMs();
      const claim = {
        returnTo: {name: 'CourseDetails' as const, params: {courseId: '11'}},
        receipt: 'stored-return',
        createdAt:
          order === 'tap before receipt' ? time + 10_000 : time - 10_000,
        storageKey: 'checkout-return',
        accountBoundary: {scope: 'user-7', epoch: 1},
      };
      let finish!: (value: typeof claim) => void;
      const read = new Promise<typeof claim>(resolve => {
        finish = resolve;
      });
      const pending =
        kind === 'checkout'
          ? jest.spyOn(checkoutReturns, 'claimPendingCheckoutReturn')
          : jest.spyOn(loginReturns, 'claimPendingLoginReturnTo');
      pending.mockClear().mockReturnValueOnce(read);
      const acknowledge =
        kind === 'checkout'
          ? jest.spyOn(checkoutReturns, 'acknowledgePendingCheckoutReturn')
          : jest.spyOn(loginReturns, 'acknowledgePendingLoginReturnTo');
      acknowledge.mockClear();

      await open();
      expect(pending).toHaveBeenCalledTimes(1);
      if (order !== 'no tap') {
        const native = jest
          .spyOn(Linking, 'addEventListener')
          .mockReturnValue({remove: jest.fn()} as unknown as ReturnType<
            typeof Linking.addEventListener
          >);
        const {roknLinking} = jest.requireActual<
          typeof import('../src/navigation/roknLinking')
        >('../src/navigation/roknLinking');
        const unsubscribe = roknLinking.subscribe!(jest.fn());
        try {
          const deliver = native.mock.lastCall![1];
          await act(async () => deliver({url: 'https://rokn.app/course/72'}));
          expect(currentRoute()?.params).toMatchObject({courseId: '72'});
        } finally {
          unsubscribe?.();
        }
      }
      await act(async () => finish(claim));
      expect(currentRoute()?.params).toMatchObject({
        courseId: order === 'no tap' ? '11' : '72',
      });
      if (order === 'tap before receipt')
        expect(acknowledge).not.toHaveBeenCalled();
      else
        expect(acknowledge).toHaveBeenCalledWith(
          kind === 'checkout' ? claim : claim.receipt,
        );
    },
  );

  it('starts a fresh navigation stack before reading the new account’s checkout return', async () => {
    const store = await open();
    await act(async () => {
      navigationRef.navigate('CourseCertificate', {courseId: '52'});
    });
    expect(currentRoute()?.name).toBe('CourseCertificate');

    const claim = {
      returnTo: {name: 'CourseDetails' as const, params: {courseId: '11'}},
      receipt: 'replacement-return',
      createdAt: serverNowMs(),
      storageKey: 'replacement-checkout-return',
      accountBoundary: {scope: 'user-9', epoch: 2},
    };
    let finish!: (value: typeof claim) => void;
    const pending = new Promise<typeof claim>(resolve => {
      finish = resolve;
    });
    jest
      .spyOn(checkoutReturns, 'claimPendingCheckoutReturn')
      .mockReturnValueOnce(pending);

    await act(async () => {
      mockSessionEpoch = 2;
      store.dispatch(
        saveLoginData({api_token: 'replacement-token', user: {id: 9}}),
      );
    });

    expect(currentRoute()?.name).toBe('Home');
    expect(rootRoutes()).toEqual(['Tabs']);

    await act(async () => finish(claim));
    expect(currentRoute()).toMatchObject(claim.returnTo);
    expect(rootRoutes()).toEqual(['Tabs', 'CourseDetails']);
  });

  it('restores the public course the guest already opened when a session is adopted', async () => {
    const store = await open(configureStore({reducer: {auth: authReducer}}));
    await act(async () => {
      navigationRef.navigate('CourseDetails', {courseId: '52'});
    });

    const staleCheckout = {
      returnTo: {name: 'CourseDetails' as const, params: {courseId: '11'}},
      receipt: 'stored-return',
      createdAt: serverNowMs() - 1_000,
      storageKey: 'checkout-return',
      accountBoundary: {scope: 'user-9', epoch: 2},
    };
    jest
      .spyOn(checkoutReturns, 'claimPendingCheckoutReturn')
      .mockResolvedValueOnce(staleCheckout);

    await act(async () => {
      mockSessionEpoch = 2;
      store.dispatch(saveLoginData({api_token: 'guest-now-in', user: {id: 9}}));
    });

    expect(currentRoute()).toMatchObject({
      name: 'CourseDetails',
      params: {courseId: '52'},
    });
    expect(rootRoutes()).toEqual(['Tabs', 'CourseDetails']);
  });

  it.each(['before', 'after'] as const)(
    'restores a login destination saved %s a native course link only if it is newer',
    async saved => {
      const store = await open(configureStore({reducer: {auth: authReducer}}));
      const save = () =>
        loginReturns.savePendingLoginReturnTo({
          name: 'CourseDetails',
          params: {courseId: '11'},
        });
      const native = jest.spyOn(Linking, 'addEventListener').mockReturnValue({
        remove: jest.fn(),
      } as unknown as ReturnType<typeof Linking.addEventListener>);
      const {roknLinking} = jest.requireActual<
        typeof import('../src/navigation/roknLinking')
      >('../src/navigation/roknLinking');
      const unsubscribe = roknLinking.subscribe!(jest.fn());
      const clock = jest.spyOn(Date, 'now').mockReturnValue(Date.now());
      try {
        if (saved === 'before') await save();
        const deliver = native.mock.lastCall![1];
        await act(async () => deliver({url: 'https://rokn.app/course/72'}));
        expect(currentRoute()?.params).toMatchObject({courseId: '72'});
        if (saved === 'after') await save();

        await act(async () => {
          store.dispatch(
            saveLoginData({api_token: 'guest-now-in', user: {id: 9}}),
          );
        });

        expect(currentRoute()?.params).toMatchObject({
          courseId: saved === 'before' ? '72' : '11',
        });
      } finally {
        clock.mockRestore();
        unsubscribe?.();
      }
    },
  );

  it.each(['same session', 'replacement session'] as const)(
    'only reopens the checkout after a failed status read from the %s',
    async session => {
      const claim = {
        returnTo: {
          name: 'CourseDetails' as const,
          params: {courseId: '11', openPurchase: true},
        },
        checkoutId: 'in-flight',
        receipt: 'saved-checkout',
        createdAt: serverNowMs(),
        storageKey: 'checkout-return',
        accountBoundary: {scope: 'user-7', epoch: 1},
      };
      jest
        .spyOn(checkoutReturns, 'claimPendingCheckoutReturn')
        .mockResolvedValueOnce(claim);
      const acknowledge = jest
        .spyOn(checkoutReturns, 'acknowledgePendingCheckoutReturn')
        .mockClear();
      let rejectRead!: (error: Error) => void;
      const reading = new Promise<never>((_resolve, reject) => {
        rejectRead = reject;
      });
      const checkouts = require('../src/services/api/courseCheckout');
      const resume = jest
        .spyOn(checkouts, 'resumeCourseCheckout')
        .mockReturnValueOnce(reading);
      const store = await open();
      expect(resume).toHaveBeenCalledWith(claim.checkoutId);
      expect(currentRoute()?.name).toBe('Home');

      const replaced = session === 'replacement session';
      await act(async () => {
        if (replaced) {
          mockSessionEpoch = 2;
          store.dispatch(
            saveLoginData({api_token: 'replacement-token', user: {id: 7}}),
          );
        }
        rejectRead(
          new Error(replaced ? 'ACCOUNT_CHANGED_DURING_REQUEST' : 'offline'),
        );
      });

      expect(currentRoute()?.name).toBe(replaced ? 'Home' : 'CourseDetails');
      if (replaced) expect(acknowledge).not.toHaveBeenCalled();
      else expect(acknowledge).toHaveBeenCalledWith(claim);
    },
  );

  it('keeps checkout recovery on the same course link and retires it on a different link', async () => {
    await open();
    const storage = jest.requireActual<
      typeof import('../src/navigation/checkoutReturn')
    >('../src/navigation/checkoutReturn');
    const {roknLinking} = jest.requireActual<
      typeof import('../src/navigation/roknLinking')
    >('../src/navigation/roknLinking');
    const native = jest.spyOn(Linking, 'addEventListener').mockReturnValue({
      remove: jest.fn(),
    } as unknown as ReturnType<typeof Linking.addEventListener>);
    const unsubscribe = roknLinking.subscribe!(jest.fn());
    const clock = jest.spyOn(Date, 'now');
    let now = serverNowMs();
    clock.mockImplementation(() => now);
    try {
      await act(async () =>
        navigationRef.navigate('CourseDetails', {courseId: '11'}),
      );
      const receipt = await storage.savePendingCheckoutReturn(
        {name: 'CourseDetails', params: {courseId: '11', openPurchase: true}},
        undefined,
        'pending-course-payment',
      );
      expect(receipt).toBeDefined();
      const deliver = native.mock.lastCall![1];
      now += 100;
      await act(async () => {
        deliver({url: 'https://rokn.app/course/11'});
        deliver({
          url: 'rokn://payment-result?status=success&order_ref=CRS-01234567',
        });
      });
      expect(currentRoute()?.params).toMatchObject({courseId: '11'});
      await expect(storage.claimPendingCheckoutReturn()).resolves.toEqual(
        receipt,
      );
      now += 100;

      await act(async () => deliver({url: 'https://rokn.app/course/72'}));

      expect(currentRoute()?.params).toMatchObject({courseId: '72'});
      await expect(
        storage.claimPendingCheckoutReturn(),
      ).resolves.toBeUndefined();
    } finally {
      clock.mockRestore();
      unsubscribe?.();
    }
  });

  it('opens a warm notification or app link in its tab', async () => {
    await open();
    await act(async () => {
      openRoknDestination({name: 'Profile', params: {tab: 'certificates'}});
    });
    expect(currentRoute()?.name).toBe('Profile');
    expect(mockParams.Profile).toEqual({tab: 'certificates'});

    await act(async () => {
      openRoknDestination({name: 'CourseDetails', params: {courseId: '4'}});
    });
    expect(rootRoutes()).toEqual(['Tabs', 'CourseDetails']);
  });
});

it.each(['https://rokn.app/wallet', 'https://rokn.app/profile/certificates'])(
  'releases the native splash when the cold account destination renders: %s',
  async initialUrl => {
    const {
      StartupExperience,
    } = require('../src/screens/appInitializer/StartupExperience');
    jest.mocked(hide).mockClear();
    await AsyncStorage.clear();
    mockInitialUrl = initialUrl;
    const screen = initialUrl.endsWith('/wallet') ? 'Wallet' : 'Profile';
    delete mockMounts[screen];
    const store = signedIn();
    const render = (sessionReady: boolean) => (
      <Provider store={store}>
        <StartupExperience sessionReady={sessionReady}>
          <Navigation sessionReady={sessionReady} />
        </StartupExperience>
      </Provider>
    );
    let renderer!: TestRenderer.ReactTestRenderer;
    try {
      await act(async () => {
        renderer = TestRenderer.create(render(false));
      });
      expect(currentRoute()?.name).toBe(screen);
      expect(mockMounts[screen]).toBeUndefined();
      expect(hide).not.toHaveBeenCalled();

      await act(async () => renderer.update(render(true)));
      expect(mockMounts[screen]).toBe(1);
      expect(hide).toHaveBeenCalledTimes(1);
    } finally {
      if (renderer) await act(async () => renderer.unmount());
      mockInitialUrl = null;
    }
  },
);

it('reveals the local recovery screen if Home fails during cold start', async () => {
  const {
    StartupExperience,
  } = require('../src/screens/appInitializer/StartupExperience');
  await AsyncStorage.clear();
  jest.mocked(hide).mockClear();
  mockRenderFault = 'Home';
  const consoleError = jest
    .spyOn(console, 'error')
    .mockImplementation(() => {});
  let renderer: TestRenderer.ReactTestRenderer | undefined;
  try {
    await act(async () => {
      renderer = TestRenderer.create(
        <Provider store={signedIn()}>
          <StartupExperience sessionReady>
            <Navigation sessionReady />
          </StartupExperience>
        </Provider>,
      );
    });
    expect(currentRoute()?.name).toBe('Home');
    expect(hide).toHaveBeenCalledTimes(1);
    expect(reportClientError).toHaveBeenCalledWith(
      expect.any(Error),
      expect.objectContaining({
        source: 'react_screen_boundary.Home',
        fatal: false,
      }),
    );
  } finally {
    if (renderer) await act(async () => renderer!.unmount());
    mockRenderFault = null;
    consoleError.mockRestore();
  }
});
