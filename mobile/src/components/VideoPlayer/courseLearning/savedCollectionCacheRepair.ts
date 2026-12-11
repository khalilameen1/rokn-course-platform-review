import {
  isAccountChangedDuringRequest,
} from '../../../services/accountSessionErrors';
import {
  assertAccountSessionBoundary,
  type AccountSessionBoundary,
} from '../../../services/accountStorage';
import {settleWithin} from '../../../utils/settleWithin';

export const acceptRemoteCacheRepair = async (
  accountBoundary: AccountSessionBoundary,
  repair: () => Promise<unknown>,
) => {
  try {
    assertAccountSessionBoundary(accountBoundary);
    // Only the caller's wait is bounded. Each cache keeps its raw queue so a
    // late native write cannot overtake a newer repair or authoritative read.
    await settleWithin(repair(), undefined);
    assertAccountSessionBoundary(accountBoundary);
  } catch (error) {
    if (isAccountChangedDuringRequest(error)) {
      throw error;
    }
    // The server mutation is already authoritative. The next folder/library
    // read and the feed reconciliation rebuild both caches, so no mutation
    // outbox may replay a successful write or delete.
  }
};
