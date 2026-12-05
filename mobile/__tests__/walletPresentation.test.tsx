jest.mock('@gorhom/bottom-sheet', () => ({__esModule: true, ...require('@gorhom/bottom-sheet/mock')}));

import React from 'react';
import {ScrollView, StyleSheet, Text} from 'react-native';
import TestRenderer, {act} from 'react-test-renderer';
import {WalletView} from '../src/screens/wallet/WalletView';
import {RoknCoinStack, CoinAmount} from '../src/components/ui/RoknCoin';
import {AppArtwork} from '../src/components/ui/AppArtwork';
import TaskBrandIcon from '../src/components/ui/TaskBrandIcon';
import {walletStyles} from '../src/screens/wallet/walletStyles';
import {learnerRewardTasks} from '../src/screens/wallet/rewardsPresentation';
import type {WalletController} from '../src/screens/wallet/useWalletController';
import {formatArabicNumber} from '../src/constants/arabicFormatting';
import {Accessibility} from '../src/constants/designSystem';

let mockDimensions = {width: 390, height: 844, scale: 2, fontScale: 1};
jest.mock('react-native/Libraries/Utilities/useWindowDimensions', () => ({
  __esModule: true,
  default: () => mockDimensions,
}));
jest.mock('@react-navigation/native', () => ({useNavigation: () => ({})}));
jest.mock('react-native-safe-area-context', () => ({
  useSafeAreaInsets: () => ({top: 0, bottom: 0, left: 0, right: 0}),
}));
jest.mock('../src/components/view/HeaderWithBack', () => () => null);
jest.mock('../src/components/ui/TaskBrandIcon', () => () => null);
jest.mock('../src/hooks/useReducedMotion', () => ({
  useReducedMotion: () => true,
}));
jest.mock('../src/components/containers/Containers', () => {
  const {View: MockView} = require('react-native');
  return {Container: MockView, Content: MockView};
});
jest.mock('../src/components/ui/PremiumUI', () => {
  const {View: MockView} = require('react-native');
  return {ResponsiveFrame: MockView, StatusView: () => null};
});

const makeController = (
  overrides: Partial<WalletController> = {},
): WalletController => ({
  displayedBalance: 1250,
  displayedRewardBalance: 250,
  displayedCoinRules: ['قيمة الخصم تظهر قبل الدفع'],
  displayedTasks: [
    {
      id: 'production-1',
      serverId: '1',
      title: 'تابع ركن على يوتيوب',
      description: 'شرح طويل لا يظهر في الصفحة',
      reward: 50,
      actionKey: 'follow_youtube',
      status: 'available',
      requiresExternalVisit: true,
    },
  ],
  displayedTransactions: [],
  handleTask: jest.fn(),
  isTaskWaiting: () => false,
  manualRefreshing: false,
  ownerReady: true,
  refreshWallet: jest.fn(),
  refreshWalletManually: jest.fn(),
  serverSession: true,
  setWalletModal: jest.fn(),
  taskActionLabel: () => 'اشتراك',
  taskLoadingIds: [],
  tasksStatus: 'ready',
  usingRemoteWallet: true,
  walletModal: null,
  walletStatus: 'ready',
  ...overrides,
});

describe('rewards presentation', () => {
  let renderer: TestRenderer.ReactTestRenderer;
  const render = async (controller = makeController()) => {
    await act(async () => {
      renderer = TestRenderer.create(<WalletView controller={controller} />);
    });
    return renderer.root;
  };
  const texts = () =>
    renderer.root.findAllByType(Text).map(node => node.props.children);
  const taskButton = () =>
    renderer.root
      .findAll(node => typeof node.props.style === 'function')
      .find(node => node.props.accessibilityLabel?.startsWith('اشتراك '))!;
  afterEach(async () => {
    await act(async () => renderer?.unmount());
    mockDimensions = {width: 390, height: 844, scale: 2, fontScale: 1};
  });
  it.each([
    [320, 1],
    [320, 2],
    [390, 1],
    [430, 1.3],
    [800, 2],
  ])(
    'shows earned balance, artwork and no top-up catalogue at %idp / font scale %s',
    async (width, fontScale) => {
      mockDimensions = {...mockDimensions, width, fontScale};
      const root = await render();
      expect(root.findAllByType(RoknCoinStack)).toHaveLength(1);
      expect(texts()).toContain('اكسب عملات');
      expect(texts()).toContain(formatArabicNumber(250));
      expect(texts()).not.toContain(formatArabicNumber(1250));
      expect(texts()).not.toContain('شحن الرصيد');
      expect(texts()).not.toContain('رصيدك');
      expect(texts()).toContain('السجل');
      expect(root.findByType(RoknCoinStack).props.size).toBe(102);
      const balance = root
        .findAllByType(Text)
        .find(node => node.props.accessibilityLabel === 'رصيد المكافآت')!;
      expect(balance.props.numberOfLines).toBe(1);
      expect(balance.props.adjustsFontSizeToFit).not.toBe(true);
      expect(balance.props.maxFontSizeMultiplier).toBeUndefined();
      expect(balance.props.allowFontScaling).not.toBe(false);
      expect(balance.props.accessibilityValue).toEqual({
        text: formatArabicNumber(250),
      });
      const rail = root
        .findAllByType(ScrollView)
        .find(node => node.props.horizontal === true)!;
      expect(rail.props.alwaysBounceHorizontal).toBe(false);
      expect(rail.props.showsHorizontalScrollIndicator).toBe(true);
      expect(
        StyleSheet.flatten(rail.props.contentContainerStyle),
      ).toMatchObject({flexGrow: 1});
      expect(
        StyleSheet.flatten(walletStyles.rewardsBalanceCopy).flexShrink,
      ).toBe(0);
      expect(StyleSheet.flatten(walletStyles.rewardsBalance).flexShrink).toBe(
        0,
      );
      expect(walletStyles.rewardsBalance).not.toHaveProperty('maxWidth');
      const hero = root.findAll(
        node =>
          typeof node.type === 'string' &&
          node.props.style === walletStyles.rewardsHero,
      )[0];
      expect(StyleSheet.flatten(hero.props.style)).toMatchObject({
        direction: 'rtl',
        flexDirection: 'row',
      });
      // Inspect the rendered host row, not React Native's component/host wrapper
      // identity. In RTL Yoga the first slot is physically on the right.
      expect(
        hero.children.map(child => {
          if (typeof child === 'string') return 'unexpected-text';
          if (child.props.style === walletStyles.rewardsBalanceCopy)
            return 'amount';
          if (child.type === RoknCoinStack) return 'artwork';
          return 'unexpected-slot';
        }),
      ).toEqual(['amount', 'artwork']);
      const amountSlot = hero.children[0] as TestRenderer.ReactTestInstance;
      expect(
        amountSlot.findAllByType(Text).map(node => ({
          label: node.props.accessibilityLabel,
          amount: node.props.children,
        })),
      ).toEqual([{label: 'رصيد المكافآت', amount: formatArabicNumber(250)}]);
    },
  );
  it.each([0, 60, 7890, 1000000])(
    'keeps the complete amount available beside the artwork (balance=%i)',
    async balance => {
      mockDimensions = {...mockDimensions, width: 320, fontScale: 2};
      const root = await render(
        makeController({displayedRewardBalance: balance}),
      );
      const amount = root
        .findAllByType(Text)
        .find(node => node.props.accessibilityLabel === 'رصيد المكافآت')!;
      expect(amount.props.children).toBe(formatArabicNumber(balance));
      expect(amount.props.accessibilityValue.text).toBe(
        formatArabicNumber(balance),
      );
      expect(amount.props.adjustsFontSizeToFit).not.toBe(true);
      expect(amount.props.allowFontScaling).not.toBe(false);
      expect(amount.props.maxFontSizeMultiplier).toBeUndefined();
      expect(
        root
          .findAllByType(ScrollView)
          .some(node => node.props.horizontal === true),
      ).toBe(true);
    },
  );
  it('keeps the task title, brand and reward without a description paragraph', async () => {
    const controller = makeController();
    const root = await render(controller);
    expect(texts()).toContain('اشترك في قناتنا على يوتيوب');
    expect(texts()).not.toContain(controller.displayedTasks[0].description);
    expect(root.findByType(TaskBrandIcon).props).toEqual({
      value: 'follow_youtube',
      plain: true,
    });
    const coins = root
      .findAllByType(AppArtwork)
      .filter(node => node.props.asset === 'coin');
    expect(coins).toHaveLength(1);
    expect(StyleSheet.flatten(coins[0].props.style)).toMatchObject({
      width: 18,
      height: 18,
    });
    expect(coins[0].props.resizeMode).toBe('contain');
    expect(texts()).toContain(`\u2066+ ${formatArabicNumber(50)}\u2069`);
    expect(
      StyleSheet.flatten(taskButton().props.style({pressed: false})).minHeight,
    ).toBeGreaterThanOrEqual(Accessibility.minTouchTarget);
    await act(async () => taskButton().props.onPress());
    expect(controller.handleTask).toHaveBeenCalledWith(
      controller.displayedTasks[0],
    );
  });
  it('lets the server validate a visible task after a failed refresh', async () => {
    const controller = makeController({tasksStatus: 'error'});
    await render(controller);
    expect(taskButton().props.disabled).toBe(false);
    await act(async () => taskButton().props.onPress());
    expect(controller.handleTask).toHaveBeenCalledWith(
      controller.displayedTasks[0],
    );
  });
  it('places completed tasks behind a disclosure and never exposes welcome as a claim', async () => {
    const controller = makeController();
    const completed = {
      ...controller.displayedTasks[0],
      status: 'claimed' as const,
    };
    const tasks = learnerRewardTasks([
      completed,
      {...completed, actionKey: 'register'},
      {...completed, actionKey: 'welcome_bonus'},
    ]);
    expect(tasks).toEqual([completed]);
    const root = await render({...controller, displayedTasks: tasks});
    expect(texts()).not.toContain('اشترك في قناتنا على يوتيوب');
    const toggle = root.findAll(
      node =>
        node.props['aria-expanded'] === false &&
        typeof node.props.onPress === 'function',
    )[0];
    await act(async () => toggle.props.onPress());
    expect(texts()).toContain('اشترك في قناتنا على يوتيوب');
    expect(root.findAllByType(CoinAmount)).toHaveLength(0);
  });
  it('has matching disclosure styling and safe touch targets', async () => {
    await render();
    expect(walletStyles.disclosure.minHeight).toBeGreaterThanOrEqual(
      Accessibility.minTouchTarget,
    );
    expect(walletStyles.disclosure).not.toHaveProperty('backgroundColor');
    const button = renderer.root
      .findAll(node => typeof node.props.style === 'function')
      .find(node =>
        node
          .findAllByType(Text)
          .some(text => text.props.children === 'كيف يعمل الرصيد'),
      )!;
    expect(
      StyleSheet.flatten(button.props.style({pressed: false})),
    ).toMatchObject({
      ...walletStyles.disclosure,
      ...walletStyles.helpDisclosure,
    });
    expect(walletStyles.taskAction.backgroundColor).not.toBe('transparent');
  });
  it('does not invent a zero balance while loading or after a failure', async () => {
    await render(
      makeController({displayedBalance: null, walletStatus: 'error'}),
    );
    expect(texts()).toContain('—');
    expect(texts()).toContain('تعذّر تحديث الرصيد');
    expect(texts()).not.toContain(formatArabicNumber(0));
  });
});
