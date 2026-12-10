jest.mock('@gorhom/bottom-sheet', () => ({__esModule: true, ...require('@gorhom/bottom-sheet/mock')}));

import React, {useState} from 'react';
import {Modal, Text} from 'react-native';
import TestRenderer, {act} from 'react-test-renderer';

jest.mock('@react-navigation/native', () => ({useNavigation: () => ({})}));
jest.mock('react-native-safe-area-context', () => ({
  useSafeAreaInsets: () => ({top: 0, bottom: 0, left: 0, right: 0}),
}));
jest.mock('../src/components/containers/Containers', () => {
  const {View} = require('react-native');
  return {Container: View, Content: View};
});
jest.mock('../src/components/view/HeaderWithBack', () => () => null);
jest.mock('../src/components/ui/RoknCoin', () => ({
  __esModule: true,
  default: () => null,
  CoinAmount: () => null,
  RoknCoinStack: () => null,
}));
jest.mock('../src/components/ui/TaskBrandIcon', () => () => null);
jest.mock('../src/hooks/useReducedMotion', () => ({
  useReducedMotion: () => true,
}));

import {WalletView} from '../src/screens/wallet/WalletView';
import type {WalletController} from '../src/screens/wallet/useWalletController';

describe('wallet details on demand', () => {
  const transaction = {
    id: '1',
    title: 'مكافأة الترحيب',
    amount: 50,
    createdAt: Date.now(),
  };
  const refreshWallet = jest.fn();
  let renderer: TestRenderer.ReactTestRenderer;

  const render = async (
    transactions = [transaction],
    walletStatus = 'ready',
    historyState: Partial<WalletController['history']> = {},
  ) => {
    const Harness = () => {
      const [walletModal, setWalletModal] =
        useState<WalletController['walletModal']>(null);
      const controller = {
        history: {
          ready: false,
          loading: false,
          hasMore: false,
          loadingMore: false,
          failed: false,
          loadMoreFailed: false,
          loadMore: jest.fn(),
          retry: jest.fn(),
          ...historyState,
        },
        ownerReady: true,
        serverSession: true,
        usingRemoteWallet: true,
        displayedBalance: 50,
        displayedRewardBalance: 0,
        displayedCoinRules: ['استخدم العملات لفتح الكورسات'],
        displayedPackages: [],
        displayedTasks: [],
        displayedTransactions: transactions,
        taskLoadingIds: [],
        tasksStatus: 'success',
        packagesStatus: 'success',
        walletStatus,
        walletModal,
        setWalletModal,
        refreshWallet,
      } as unknown as WalletController;
      return <WalletView controller={controller} />;
    };
    await act(async () => {
      renderer = TestRenderer.create(<Harness />);
    });
  };
  const hasText = (text: string) =>
    renderer.root
      .findAllByType(Text)
      .some(node => node.props.children === text);
  const pressText = async (text: string) => {
    const button = renderer.root
      .findAll(node => typeof node.props.onPress === 'function')
      .find(
        node =>
          node.props.accessibilityLabel === text ||
          node.findAllByType(Text).some(child => child.props.children === text),
      );
    expect(button).toBeDefined();
    await act(async () => {
      button!.props.onPress();
    });
  };
  afterEach(async () => {
    await act(async () => renderer?.unmount());
  });

  it('keeps transactions hidden until selected and closes with the shared sheet', async () => {
    await render();
    expect(
      renderer.root.findAll(
        node => node.props.accessibilityLabel === 'سجل المكافآت',
      ).length,
    ).toBeGreaterThan(0);
    expect(hasText(transaction.title)).toBe(false);
    await pressText('سجل المكافآت');
    expect(hasText(transaction.title)).toBe(true);
    expect(hasText('سجل المكافآت')).toBe(true);
    expect(hasText('كيف يعمل الرصيد')).toBe(true);
    await act(async () => {
      renderer.root.findByType(Modal).props.onRequestClose();
    });
    expect(hasText(transaction.title)).toBe(false);
    await pressText('كيف يعمل الرصيد');
    expect(hasText('استخدم العملات لفتح الكورسات')).toBe(true);
    expect(hasText(transaction.title)).toBe(false);
  });

  it('keeps a clear empty history behind the same entry point', async () => {
    await render([]);
    expect(hasText('لا توجد عمليات بعد')).toBe(false);
    await pressText('سجل المكافآت');
    expect(hasText('لا توجد عمليات بعد')).toBe(true);
    await pressText('إغلاق التفاصيل');
    expect(hasText('لا توجد عمليات بعد')).toBe(false);
  });

  it('does not describe a failed history load as an empty wallet', async () => {
    await render([], 'error');
    await pressText('سجل المكافآت');
    expect(hasText('تعذّر تحميل السجل')).toBe(true);
    expect(hasText('لا توجد عمليات بعد')).toBe(false);
    await pressText('إعادة المحاولة');
    expect(refreshWallet).toHaveBeenCalledTimes(1);
  });

  it('uses the authoritative history result when the wallet refresh fails', async () => {
    await render([], 'error', {ready: true});
    await pressText('سجل المكافآت');
    expect(hasText('لا توجد عمليات بعد')).toBe(true);
    expect(hasText('تعذّر تحميل السجل')).toBe(false);
  });

  it('keeps help controlled by the server without a nested paid-balance page', async () => {
    await render();
    await pressText('كيف يعمل الرصيد');
    expect(hasText('استخدم العملات لفتح الكورسات')).toBe(true);
    expect(hasText('رصيد مدفوع متاح عند الشراء')).toBe(false);
    expect(hasText('إجمالي الرصيد')).toBe(false);
    expect(hasText('رصيد مدفوع')).toBe(false);
    await pressText('كيف يعمل الرصيد');
    expect(hasText('استخدم العملات لفتح الكورسات')).toBe(false);
  });

  it('keeps reward credits and debits directionally isolated in recent history', async () => {
    await render([
      transaction,
      {...transaction, id: '2', title: 'خصم على اشتراك كورس', amount: -20},
    ]);
    await pressText('سجل المكافآت');
    expect(hasText('\u2066+ ٥٠\u2069')).toBe(true);
    expect(hasText('\u2066− ٢٠\u2069')).toBe(true);
    expect(hasText('سجل المكافآت')).toBe(true);
  });
});
