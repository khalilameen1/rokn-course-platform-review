let mockAccountEpoch = 1;

jest.mock('@react-native-async-storage/async-storage', () => ({
  getItem: jest.fn(async () => null),
  setItem: jest.fn(async () => undefined),
}));

jest.mock('../src/constants/distribution', () => ({
  DISTRIBUTION_CHANNEL: 'direct',
}));

jest.mock('../src/services/accountStorage', () => ({
  accountScopedStorageKey: jest.fn(
    async (key: string, boundary?: {scope: string}) =>
      `${key}:${boundary?.scope ?? 'user-1'}`,
  ),
  captureAccountSessionBoundary: jest.fn(async () => ({
    epoch: mockAccountEpoch,
    scope: `user-${mockAccountEpoch}`,
  })),
  assertAccountSessionBoundary: jest.fn((boundary: {epoch: number}) => {
    if (boundary.epoch !== mockAccountEpoch) {
      throw new Error('ACCOUNT_CHANGED_DURING_REQUEST');
    }
  }),
}));

jest.mock('../src/constants/api', () => ({
  publicRequest: {get: jest.fn(), post: jest.fn()},
}));

import {publicRequest} from '../src/constants/api';
import {getCoinTasks} from '../src/services/api/economy';

const mockGet = publicRequest.get as jest.Mock;

describe('wallet economy reliability', () => {
  beforeEach(() => {
    jest.clearAllMocks();
    mockAccountEpoch = 1;
  });

  it('renders the canonical dashboard task title without client rewriting', async () => {
    mockGet.mockResolvedValueOnce({
      data: {
        data: [
          {
            id: 11,
            action_key: 'follow_instagram',
            title_ar: 'تابع حساب ركن على إنستغرام',
            coins_amount: 75,
            task_state: 'available',
            action_url: 'https://instagram.com/rokn.app',
            requires_external_visit: true,
          },
        ],
      },
    });

    await expect(getCoinTasks()).resolves.toEqual([
      expect.objectContaining({title: 'تابع حساب ركن على إنستغرام'}),
    ]);
  });

  it('rejects a task without an action identity', async () => {
    mockGet.mockResolvedValueOnce({
      data: {
        data: [
          {
            id: 11,
            action_key: '',
            title_ar: 'تابع حساب ركن',
            coins_amount: 75,
            task_state: 'available',
            requires_external_visit: true,
          },
        ],
      },
    });

    await expect(getCoinTasks()).rejects.toThrow(
      'API_CONTRACT_INVALID_COIN_TASKS',
    );
  });

  // The wallet snapshot (per-account key, validation, no age limit) is
  // proven in queryPersistence.test.tsx; a failed read keeping its saved
  // copy visibly in error state is proven in accountQueryIsolation.test.tsx.
});
