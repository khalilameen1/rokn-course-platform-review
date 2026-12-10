import React from 'react';
import {AppState, type AppStateStatus} from 'react-native';
import TestRenderer, {act} from 'react-test-renderer';
import type {QueryClient} from '@tanstack/react-query';
import type {AccountSessionBoundary} from '../src/services/accountStorage';
import type {CoinTask, WalletSnapshot} from '../src/services/roknApi';
import {createTestQueryClient, withQueryClient} from './helpers/queryClient';

const mockWallet = jest.fn();
const mockHistory = jest.fn();
const mockPackages = jest.fn();
const mockTasks = jest.fn();
const mockHasSession = jest.fn();
const mockCaptureBoundary = jest.fn();
let mockBoundary = {scope: 'account-a', epoch: 1};
let mockFocused = true;

jest.mock('@react-navigation/native', () => ({
  useFocusEffect: (effect: () => void | (() => void)) => {
    const {useEffect} = jest.requireActual('react');
    const focused = mockFocused;
    useEffect(() => (focused ? effect() : undefined), [effect, focused]);
  },
}));
jest.mock('../src/services/api/walletEconomy', () => ({
  getRewardHistoryPage: (...args: unknown[]) => mockHistory(...args),
}));
jest.mock('../src/services/roknApi', () => ({
  getWallet: (...args: unknown[]) => mockWallet(...args),
  getCoinPackages: (...args: unknown[]) => mockPackages(...args),
  getCoinTasks: (...args: unknown[]) => mockTasks(...args),
  hasSession: (...args: unknown[]) => mockHasSession(...args),
}));
jest.mock('../src/services/accountStorage', () => ({
  captureAccountSessionBoundary: (...args: unknown[]) =>
    mockCaptureBoundary(...args),
  assertAccountSessionBoundary: (boundary: {scope: string; epoch: number}) => {
    if (
      boundary.scope !== mockBoundary.scope ||
      boundary.epoch !== mockBoundary.epoch
    ) {
      throw new Error('ACCOUNT_CHANGED_DURING_REQUEST');
    }
  },
}));

import {useWalletData} from '../src/screens/wallet/useWalletData';

const wallet = (rewardBalance: number): WalletSnapshot => ({
  balance: rewardBalance,
  paidBalance: 0,
  rewardBalance,
  coinRules: [],
  transactions: [],
});
const task = (status: CoinTask['status']): CoinTask => ({
  id: 'production-12',
  serverId: '12',
  actionKey: 'link_whatsapp',
  title: 'اربط واتسابك بركن',

  reward: 15,
  requiresExternalVisit: true,
  status,
});
const deferred = <T,>() => {
  let resolve!: (value: T) => void;
  let reject!: (error: unknown) => void;
  const promise = new Promise<T>((yes, no) => {
    resolve = yes;
    reject = no;
  });
  return {promise, resolve, reject};
};

describe('wallet foreground snapshot after external task credit', () => {
  let renderer: TestRenderer.ReactTestRenderer | undefined;
  let data!: ReturnType<typeof useWalletData>;
  let listeners: Set<(state: AppStateStatus) => void>;
  let client: QueryClient;
  const Harness = ({
    identityKey = 'account-a',
    historyOpen = false,
  }: {
    identityKey?: string;
    historyOpen?: boolean;
  }) => {
    data = useWalletData(identityKey, historyOpen);
    return null;
  };
  const render = (identityKey = 'account-a', historyOpen = false) =>
    withQueryClient(
      <Harness identityKey={identityKey} historyOpen={historyOpen} />,
      client,
    );
  const mount = async () => {
    await act(async () => {
      renderer = TestRenderer.create(render());
    });
  };
  const emit = async (...states: AppStateStatus[]) => {
    await act(async () => {
      states.forEach(state => {
        AppState.currentState = state;
        listeners.forEach(listener => listener(state));
      });
    });
  };
  const setFocused = async (focused: boolean) => {
    mockFocused = focused;
    await act(async () => renderer!.update(render()));
  };
  const returnToWallet = async (via: 'app' | 'screen') => {
    if (via === 'app') await emit('background', 'active');
    else {
      await setFocused(false);
      await setFocused(true);
    }
  };

  beforeEach(() => {
    jest.resetAllMocks();
    client = createTestQueryClient();
    mockBoundary = {scope: 'account-a', epoch: 1};
    mockFocused = true;
    mockCaptureBoundary.mockImplementation(async () => ({...mockBoundary}));
    mockHasSession.mockResolvedValue(true);
    mockWallet.mockResolvedValue(wallet(100));
    mockTasks.mockResolvedValue([task('started')]);
    mockPackages.mockResolvedValue([]);
    AppState.currentState = 'active';
    listeners = new Set();
    jest
      .spyOn(AppState, 'addEventListener')
      .mockImplementation((_event, listener) => {
        listeners.add(listener);
        return {
          remove: () => {
            listeners.delete(listener);
          },
        };
      });
  });
  afterEach(async () => {
    if (renderer) await act(async () => renderer!.unmount());
    renderer = undefined;
    jest.restoreAllMocks();
  });

  it('refreshes only the task list at its deadline on the same screen', async () => {
    jest.useFakeTimers();
    try {
      const pending = {...task('started'), actionKey: 'coin_guide', claimCheckAt: Date.now() + 60000};
      mockTasks.mockResolvedValueOnce([pending]).mockResolvedValue([
        {...pending, status: 'ready_to_claim'},
      ]);
      await mount();
      await act(async () => { await jest.advanceTimersByTimeAsync(59999); });
      expect(data.tasks[0].status).toBe('started');
      expect(mockTasks).toHaveBeenCalledTimes(1);
      await act(async () => { await jest.advanceTimersByTimeAsync(2); });
      expect(data.tasks[0].status).toBe('ready_to_claim');
      expect(mockTasks).toHaveBeenCalledTimes(2);
      expect(mockWallet).toHaveBeenCalledTimes(1);
    } finally {
      jest.useRealTimers();
    }
  });

  it('loads the current history when opened even if the wallet preview is empty', async () => {
    mockWallet.mockResolvedValue({...wallet(100), rewardTransactions: []});
    mockHistory.mockResolvedValue({entries: [{id: 'new-credit', amount: 20}]});
    await mount();
    expect(mockHistory).not.toHaveBeenCalled();

    await act(async () => renderer!.update(render('account-a', true)));

    expect(mockHistory).toHaveBeenCalledWith(1, mockBoundary);
    expect(data.history.data?.pages[0].entries).toEqual([
      {id: 'new-credit', amount: 20},
    ]);
  });

  it('loads rewards without consulting store packages, including foreground refresh', async () => {
    await mount();
    expect(data.wallet?.rewardBalance).toBe(100);
    expect(data.tasks).toHaveLength(1);
    await emit('background', 'active');
    expect(mockPackages).not.toHaveBeenCalled();
    expect(data.walletStatus).toBe('ready');
    expect(mockWallet).toHaveBeenCalledTimes(2);
  });

  it.each(['resolved', 'rejected'] as const)(
    'replaces a read in flight with one fresh wallet/tasks snapshot after a return (%s)',
    async settlement => {
      await mount();
      expect(data.wallet?.balance).toBe(100);
      const oldWallet = deferred<WalletSnapshot>();
      const oldTasks = deferred<CoinTask[]>();
      mockWallet.mockReturnValueOnce(oldWallet.promise);
      mockTasks.mockReturnValueOnce(oldTasks.promise);
      await act(async () => {
        void data.refresh();
      });
      expect(mockWallet).toHaveBeenCalledTimes(2);

      await emit('background');
      // WhatsApp settles on the server while that read is still pending. Its
      // response is now out of date.
      mockWallet.mockResolvedValue(wallet(115));
      mockTasks.mockResolvedValue([task('claimed')]);
      await emit('active', 'active', 'background', 'active', 'active');
      await act(async () => {
        if (settlement === 'resolved') {
          oldWallet.resolve(wallet(100));
          oldTasks.resolve([task('started')]);
        } else {
          oldWallet.reject(new Error('old wallet unavailable'));
          oldTasks.reject(new Error('old tasks unavailable'));
        }
      });
      expect(data.wallet?.balance).toBe(115);
      expect(data.tasks[0].status).toBe('claimed');
      const reads = mockWallet.mock.calls.length;

      // Duplicate active notifications are not another trip out of the app.
      await emit('active', 'active');
      expect(mockWallet).toHaveBeenCalledTimes(reads);
      expect(data.walletStatus).toBe('ready');
      expect(data.tasksStatus).toBe('ready');
    },
  );

  it('follows a first read still in flight with one fresh snapshot', async () => {
    const firstWallet = deferred<WalletSnapshot>();
    mockWallet.mockReturnValueOnce(firstWallet.promise);
    await mount();
    expect(data.walletStatus).toBe('loading');
    mockWallet.mockResolvedValue(wallet(115));
    await emit('background', 'active');
    expect(mockWallet).toHaveBeenCalledTimes(1);
    await act(async () => firstWallet.resolve(wallet(100)));
    expect(mockWallet).toHaveBeenCalledTimes(2);
    expect(data.wallet?.balance).toBe(115);
  });

  it('refreshes once immediately when returning without an in-flight read', async () => {
    await mount();
    mockWallet.mockResolvedValue(wallet(115));
    mockTasks.mockResolvedValue([task('claimed')]);
    await emit('background', 'active', 'active');
    expect(mockWallet).toHaveBeenCalledTimes(2);
    expect(data.wallet?.balance).toBe(115);
    expect(data.tasks[0].status).toBe('claimed');
  });

  it('refreshes after screen refocus without duplicating initial mount or repeated focus reads', async () => {
    await mount();
    expect(mockWallet).toHaveBeenCalledTimes(1);
    await setFocused(false);
    expect(listeners.size).toBe(0);
    mockWallet.mockResolvedValue(wallet(115));
    mockTasks.mockResolvedValue([task('claimed')]);
    await setFocused(true);
    await setFocused(true);
    expect(mockWallet).toHaveBeenCalledTimes(2);
    expect(mockTasks).toHaveBeenCalledTimes(2);
    expect(data.wallet?.balance).toBe(115);
    expect(data.tasks[0].status).toBe('claimed');
    expect(listeners.size).toBe(1);
  });

  it.each(['app', 'screen'] as const)(
    'drops the old account %s return refresh and its late response',
    async via => {
      await mount();
      const oldWallet = deferred<WalletSnapshot>();
      mockWallet.mockReturnValueOnce(oldWallet.promise);
      await returnToWallet(via);

      mockBoundary = {scope: 'account-b', epoch: 2};
      mockWallet.mockResolvedValue(wallet(40));
      mockTasks.mockResolvedValue([task('available')]);
      await act(async () => renderer!.update(render('account-b')));
      expect(data.wallet?.balance).toBe(40);
      expect(data.tasks[0].status).toBe('available');

      await act(async () => oldWallet.resolve(wallet(100)));
      expect(data.wallet?.balance).toBe(40);
      expect(client.getQueryData(['account-a', 'wallet'])).toBeUndefined();
    },
  );

  it.each(['app', 'screen'] as const)(
    'stops %s return work and removes the listener on unmount',
    async via => {
      await mount();
      const oldWallet = deferred<WalletSnapshot>();
      mockWallet.mockReturnValueOnce(oldWallet.promise);
      await returnToWallet(via);
      const previousController = data;
      await act(async () => renderer!.unmount());
      renderer = undefined;
      expect(listeners.size).toBe(0);
      const reads = mockWallet.mock.calls.length;

      await act(async () => oldWallet.resolve(wallet(100)));
      await previousController.refreshAfterCurrent();
      expect(
        previousController.ownsBoundary(mockBoundary as AccountSessionBoundary),
      ).toBe(false);
      expect(mockWallet).toHaveBeenCalledTimes(reads);
    },
  );

  it('does not begin session or remote reads after a late boundary resolves on unmount', async () => {
    const boundary = deferred<AccountSessionBoundary>();
    mockCaptureBoundary.mockReturnValueOnce(boundary.promise);
    await mount();
    await emit('background', 'active');
    await act(async () => renderer!.unmount());
    renderer = undefined;
    await act(async () =>
      boundary.resolve(mockBoundary as AccountSessionBoundary),
    );
    expect(mockHasSession).not.toHaveBeenCalled();
    expect(mockWallet).not.toHaveBeenCalled();
    expect(mockTasks).not.toHaveBeenCalled();
  });
});
