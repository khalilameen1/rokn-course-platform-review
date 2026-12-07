import {
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
  type AccountSessionBoundary,
} from '../accountStorage';

export function assertFeedbackAccount(boundary: AccountSessionBoundary) {
  assertAccountSessionBoundary(boundary);
  if (!boundary.scope.startsWith('user-'))
    throw new Error('SUPPORT_REQUIRES_ACCOUNT');
}

export async function feedbackAccountBoundary(owner?: AccountSessionBoundary) {
  const boundary = owner ?? (await captureAccountSessionBoundary());
  assertFeedbackAccount(boundary);
  return boundary;
}
