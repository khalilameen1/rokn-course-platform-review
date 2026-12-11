import React from 'react';
import TestRenderer, {act} from 'react-test-renderer';

const mockClaimDailyReward = jest.fn();
let mockServerNowMs = Date.UTC(2026, 8, 4, 20, 30);

jest.mock('../src/services/api/walletEconomy', () => ({
  claimDailyReward: (...args: unknown[]) => mockClaimDailyReward(...args),
}));
jest.mock('../src/services/accountStorage', () => ({
  captureAccountSessionBoundary: async () => ({epoch: 1, scope: 'account-a'}),
}));
jest.mock('../src/utils/serverClock', () => ({
  serverNowMs: () => mockServerNowMs,
}));

import {useDailyCheckin} from '../src/screens/appInitializer/useDailyCheckin';

const flush = async () => {
  await Promise.resolve();
  await Promise.resolve();
  await Promise.resolve();
};

describe('app daily check-in recovery', () => {
  beforeEach(() => {
    jest.clearAllMocks();
    mockServerNowMs = Date.UTC(2026, 8, 4, 20, 30);
  });

  const Harness = ({active}: {active: boolean}) => {
    useDailyCheckin(active, 'account-a');
    return null;
  };

  it('retries a failed daily claim when the account returns to foreground', async () => {
    mockClaimDailyReward
      .mockRejectedValueOnce(new Error('lost response'))
      .mockResolvedValueOnce({awarded: 20, balance: 120, rewardBalance: 20});

    let renderer!: TestRenderer.ReactTestRenderer;
    await act(async () => {
      renderer = TestRenderer.create(<Harness active />);
      await flush();
    });
    expect(mockClaimDailyReward).toHaveBeenCalledTimes(1);

    await act(async () => {
      renderer.update(<Harness active={false} />);
      await flush();
    });
    await act(async () => {
      renderer.update(<Harness active />);
      await flush();
    });

    expect(mockClaimDailyReward).toHaveBeenCalledTimes(2);
    await act(async () => renderer.unmount());
  });

  it('uses the Cairo calendar boundary for the next daily claim', async () => {
    mockClaimDailyReward.mockResolvedValue({
      awarded: 20,
      balance: 120,
      rewardBalance: 20,
    });

    let renderer!: TestRenderer.ReactTestRenderer;
    await act(async () => {
      renderer = TestRenderer.create(<Harness active />);
      await flush();
    });
    expect(mockClaimDailyReward).toHaveBeenCalledTimes(1);

    await act(async () => {
      renderer.update(<Harness active={false} />);
      await flush();
    });
    await act(async () => {
      mockServerNowMs += 60 * 60 * 1000;
      renderer.update(<Harness active />);
      await flush();
    });

    expect(mockClaimDailyReward).toHaveBeenCalledTimes(2);
    await act(async () => renderer.unmount());
  });

  it('checks in at Cairo midnight while the player stays open, using the confirmed day even with a fast device clock', async () => {
    jest.useFakeTimers();
    const saturday = Date.UTC(2026, 8, 5, 20, 59, 55);
    mockServerNowMs = saturday + 3600000;
    mockClaimDailyReward.mockImplementationOnce(async () => {
      mockServerNowMs = saturday;
      return {activityDate: '2026-09-05'};
    }).mockResolvedValueOnce({activityDate: '2026-09-06'});
    let view!: TestRenderer.ReactTestRenderer;
    try {
      await act(async () => { view = TestRenderer.create(<Harness active />); await flush(); });
      mockServerNowMs = saturday + 5000;
      await act(async () => { jest.advanceTimersByTime(5000); await flush(); });
      expect(mockClaimDailyReward).toHaveBeenCalledTimes(2);
    } finally {
      await act(async () => view?.unmount());
      jest.useRealTimers();
    }
  });

  it.each(['foreground', 'background'] as const)(
    'handles a return across midnight while the previous claim is pending (%s)',
    async visibility => {
      const response = {awarded: 20, balance: 120, rewardBalance: 20};
      let finishPrevious!: (result: typeof response) => void;
      mockClaimDailyReward
        .mockImplementationOnce(
          () =>
            new Promise(resolve => {
              finishPrevious = resolve;
            }),
        )
        .mockResolvedValue(response);

      let renderer!: TestRenderer.ReactTestRenderer;
      await act(async () => {
        renderer = TestRenderer.create(<Harness active />);
        await flush();
      });
      try {
        expect(mockClaimDailyReward).toHaveBeenCalledTimes(1);
        await act(async () => renderer.update(<Harness active={false} />));
        mockServerNowMs += 60 * 60 * 1000;
        await act(async () => renderer.update(<Harness active />));
        expect(mockClaimDailyReward).toHaveBeenCalledTimes(1);

        if (visibility === 'background') {
          await act(async () => renderer.update(<Harness active={false} />));
        }
        await act(async () => {
          finishPrevious(response);
          await flush();
        });
        expect(mockClaimDailyReward).toHaveBeenCalledTimes(
          visibility === 'foreground' ? 2 : 1,
        );

        await act(async () => renderer.update(<Harness active={false} />));
        await act(async () => renderer.update(<Harness active />));
        expect(mockClaimDailyReward).toHaveBeenCalledTimes(2);
      } finally {
        await act(async () => renderer.unmount());
      }
    },
  );
});
