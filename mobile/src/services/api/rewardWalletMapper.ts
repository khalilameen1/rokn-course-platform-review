import {isApiRecord, requireNonNegativeNumber} from './responseDecoding';

export const DEFAULT_REWARDS_HELP = [
  'وقت شراء الكورس بنحسب خصم مكافآتك تلقائي وبتشوف المبلغ المطلوب قبل الدفع',
  'لو بترقّي اشتراكك بتدفع فرق السعر من غير خصم مكافآت',
];

export type RewardTransaction = {
  id: string;
  amount: number;
  label: string;
  category?: string;
  occurred_at?: string;
};

const mapRewardTransactions = (
  rows: unknown[],
  rewardAmount: (item: Record<string, unknown>) => unknown,
): RewardTransaction[] => {
  const seen = new Set<string>();
  return rows.map(item => {
    if (
      !isApiRecord(item) ||
      typeof item.label_ar !== 'string' ||
      !item.label_ar.trim() ||
      !['credit', 'debit'].includes(String(item.direction)) ||
      (item.category != null && typeof item.category !== 'string') ||
      (item.occurred_at != null && typeof item.occurred_at !== 'string')
    ) {
      throw new Error('API_CONTRACT_INVALID_REWARD_TRANSACTION');
    }
    const id = String(item.id ?? '').trim();
    const amount = requireNonNegativeNumber(
      rewardAmount(item),
      'REWARD_TRANSACTION_AMOUNT',
    );
    if (!id || seen.has(id) || !Number.isSafeInteger(amount) || amount <= 0) {
      throw new Error('API_CONTRACT_INVALID_REWARD_TRANSACTION');
    }
    seen.add(id);
    const category =
      typeof item.category === 'string' ? item.category : undefined;
    return {
      id,
      amount: item.direction === 'debit' ? -amount : amount,
      label: item.label_ar.trim(),
      category,
      occurred_at:
        typeof item.occurred_at === 'string' ? item.occurred_at : undefined,
    };
  });
};

export const mapRewardHistoryTransactions = (rows: unknown[]) =>
  mapRewardTransactions(rows, item => item.reward_coins);

export const mapRewardWallet = (
  projection: unknown,
  ledger: unknown[],
  rewardBalance: number,
) => {
  if (projection === undefined) {
    // Older wallet summaries include reward attribution on the general ledger.
    const rewardRows = ledger.filter(
      item =>
        isApiRecord(item) &&
        (Number(item.reward_coins) > 0 || item.bucket === 'reward'),
    );
    return {
      transactions: mapRewardTransactions(
        rewardRows,
        item => item.reward_coins ?? item.amount,
      ),
      rules: DEFAULT_REWARDS_HELP,
    };
  }

  if (
    !isApiRecord(projection) ||
    requireNonNegativeNumber(projection.balance, 'REWARDS_BALANCE') !==
      rewardBalance ||
    typeof projection.help !== 'string' ||
    !projection.help.trim() ||
    !Array.isArray(projection.recent_transactions)
  ) {
    throw new Error('API_CONTRACT_INVALID_REWARDS');
  }

  return {
    transactions: mapRewardTransactions(
      projection.recent_transactions,
      item => item.amount,
    ),
    rules: projection.help
      .split(/\r?\n/)
      .map(line => line.trim())
      .filter(Boolean),
  };
};
