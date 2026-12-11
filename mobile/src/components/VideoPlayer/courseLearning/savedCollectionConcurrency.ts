import type {AccountSessionBoundary} from '../../../services/accountStorage';

export const ownerKey = (boundary: AccountSessionBoundary) =>
  `${boundary.scope}:${boundary.epoch}`;
