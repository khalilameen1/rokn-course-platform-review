import {publicRequest} from '../../constants/api';
import {
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
  type AccountSessionBoundary,
} from '../accountStorage';

export const clearWatchHistory = async (
  ownerBoundary?: AccountSessionBoundary,
  throughMs?: number,
): Promise<void> => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  assertAccountSessionBoundary(boundary);
  await publicRequest.delete(
    'user/watch-history',
    throughMs === undefined ? undefined : {params: {through_ms: throughMs}},
  );
  assertAccountSessionBoundary(boundary);
};
