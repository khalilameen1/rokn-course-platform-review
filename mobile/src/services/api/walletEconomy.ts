import {createSingleFlight} from '../../utils/singleFlight';
import {publicRequest} from '../../constants/api';
import {
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
  type AccountSessionBoundary,
} from '../accountStorage';
import {invalidateCheckinDashboard} from '../query/learningInvalidation';
import {
  notifyWalletSettlement,
  subscribeWalletSettlements,
} from '../walletSettlement';
import {
  mapRewardHistoryTransactions,
  mapRewardWallet,
  type RewardTransaction,
} from './rewardWalletMapper';
import {
  isApiRecord,
  nonNegativeNumber,
  payload,
  requireNonNegativeNumber,
} from './responseDecoding';

type WalletTransactionDto = {
  id?: unknown;
  amount?: unknown;
  direction?: unknown;
  occurred_at?: string;
  category?: string;
  label_ar?: unknown;
};

type WalletDto = {
  rewards?: unknown;
  total_balance?: unknown;
  purchased_balance?: unknown;
  reward_balance?: unknown;
  coin_rules?: unknown;
  recent_transactions?: WalletTransactionDto[];
};

export type WalletSnapshot = {
  rewardTransactions?: RewardTransaction[];
  rewardRules?: string[];
  balance: number;
  paidBalance: number;
  rewardBalance: number;
  coinRules: string[];
  transactions: Array<{
    id: string;
    amount: number;
    occurred_at?: string;
    label: string;
  }>;
};

export type RewardResult = {
  activityDate?: string;
  awarded: number;
  balance: number;
  rewardBalance: number;
};

const financialSnapshot = (data: WalletDto) => {
  const balance = requireNonNegativeNumber(
    data.total_balance,
    'WALLET_TOTAL_BALANCE',
  );
  const paidBalance = requireNonNegativeNumber(
    data.purchased_balance,
    'WALLET_PAID_BALANCE',
  );
  const rewardBalance = requireNonNegativeNumber(
    data.reward_balance,
    'WALLET_REWARD_BALANCE',
  );
  if (paidBalance + rewardBalance !== balance) {
    throw new Error('API_CONTRACT_INVALID_WALLET_BREAKDOWN');
  }
  return {balance, paidBalance, rewardBalance};
};

const dailyRewardFlights = createSingleFlight<RewardResult>();

export const claimDailyReward = async (
  ownerBoundary?: AccountSessionBoundary,
): Promise<RewardResult> => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  const flightKey = `${boundary.scope}:${boundary.epoch}`;
  return dailyRewardFlights(flightKey, async () => {
    assertAccountSessionBoundary(boundary);
    const data = payload(await publicRequest.post('rewards/daily'));
    assertAccountSessionBoundary(boundary);
    const result = {
      ...(typeof data.activity_date === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(data.activity_date)
        ? {activityDate: data.activity_date}
        : {}),
      awarded: requireNonNegativeNumber(data.awarded, 'REWARD_AWARDED'),
      balance: requireNonNegativeNumber(data.balance, 'REWARD_BALANCE'),
      rewardBalance: requireNonNegativeNumber(
        data.reward_balance,
        'REWARD_BUCKET_BALANCE',
      ),
    };
    // The daily operation can outlive Home. Even an idempotent replay can
    // confirm a credit whose original acknowledgement was lost.
    notifyWalletSettlement(boundary);
    invalidateCheckinDashboard(boundary.scope);
    return result;
  });
};

const readCurrentWallet = async <T>(
  boundary: AccountSessionBoundary,
  read: () => Promise<T>,
): Promise<T> => {
  assertAccountSessionBoundary(boundary);
  let settledDuringRead = false;
  const unsubscribe = subscribeWalletSettlements(settlement => {
    if (
      settlement.scope === boundary.scope &&
      settlement.epoch === boundary.epoch
    ) {
      settledDuringRead = true;
    }
  });
  try {
    const first = await read();
    assertAccountSessionBoundary(boundary);
    if (!settledDuringRead) return first;

    // Only an acknowledged mutation supersedes a read. Refresh once even
    // when the caller has no cached snapshot to invalidate yet.
    settledDuringRead = false;
    const refreshed = await read();
    assertAccountSessionBoundary(boundary);
    if (settledDuringRead) throw new Error('WALLET_CHANGED_DURING_REQUEST');
    return refreshed;
  } finally {
    unsubscribe();
  }
};

export const getRewardHistoryPage = async (
  page: number,
  boundary: AccountSessionBoundary,
) => {
  const result = payload(
    await readCurrentWallet(boundary, () =>
      publicRequest.get('wallet/transactions', {
        params: {bucket: 'reward', per_page: 20, page},
      }),
    ),
  );
  if (
    !Array.isArray(result.transactions) ||
    !isApiRecord(result.pagination) ||
    Number(result.pagination.current_page) !== page ||
    !Number.isInteger(Number(result.pagination.last_page))
  ) {
    throw new Error('API_CONTRACT_INVALID_REWARD_HISTORY');
  }
  return {
    entries: mapRewardHistoryTransactions(result.transactions),
    nextPage: page < Number(result.pagination.last_page) ? page + 1 : undefined,
  };
};

export const getWallet = async (): Promise<WalletSnapshot> => {
  const boundary = await captureAccountSessionBoundary();
  const data = payload<WalletDto>(
    await readCurrentWallet(boundary, () => publicRequest.get('wallet')),
  );
  const balances = financialSnapshot(data);
  const seenTransactionIds = new Set<string>();
  if (
    !Array.isArray(data.recent_transactions) ||
    data.recent_transactions.some(item => {
      if (!isApiRecord(item)) return true;
      const id = String(item.id ?? '').trim();
      const direction = String(item.direction ?? '').toLowerCase();
      const malformed =
        id === '' ||
        seenTransactionIds.has(id) ||
        !['credit', 'debit'].includes(direction) ||
        nonNegativeNumber(item.amount) === null ||
        typeof item.label_ar !== 'string' ||
        item.label_ar.trim() === '' ||
        (item.category !== undefined &&
          item.category !== null &&
          typeof item.category !== 'string') ||
        (item.occurred_at !== undefined &&
          item.occurred_at !== null &&
          typeof item.occurred_at !== 'string');
      if (!malformed) seenTransactionIds.add(id);
      return malformed;
    })
  ) {
    throw new Error('API_CONTRACT_INVALID_WALLET_TRANSACTIONS');
  }

  const rewards = mapRewardWallet(
    data.rewards,
    data.recent_transactions,
    balances.rewardBalance,
  );
  const snapshot: WalletSnapshot = {
    rewardTransactions: rewards.transactions,
    rewardRules: rewards.rules,
    ...balances,
    coinRules: Array.isArray(data.coin_rules)
      ? data.coin_rules.map(String).filter(Boolean)
      : typeof data.coin_rules === 'string'
      ? data.coin_rules
          .split(/\r?\n|[.!؟]\s+/)
          .map(rule => rule.trim())
          .filter(Boolean)
      : [],
    transactions: data.recent_transactions.map(item => {
      const amount = Number(item.amount);
      return {
        id: String(item.id).trim(),
        amount:
          String(item.direction).toLowerCase() === 'debit' ? -amount : amount,
        occurred_at: item.occurred_at,
        label: String(item.label_ar).trim(),
      };
    }),
  };
  assertAccountSessionBoundary(boundary);
  return snapshot;
};
