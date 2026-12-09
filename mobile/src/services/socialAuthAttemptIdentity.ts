import type {PendingSocialAuthAttempt} from './pendingSocialAuthAttemptStore';

// Completion receipts and callback URLs change while an attempt is in flight.
// They must not give that attempt a new owner or merge login with reauthentication.
export const socialAuthAttemptKey = (
  attempt: Partial<PendingSocialAuthAttempt> | null,
) =>
  attempt
    ? JSON.stringify([
        attempt.provider,
        attempt.verifier,
        attempt.startedAt,
        attempt.purpose ?? 'login',
      ])
    : '';

export const sameSocialAuthAttempt = (
  current: Partial<PendingSocialAuthAttempt> | null,
  expected: PendingSocialAuthAttempt,
) =>
  Boolean(current) &&
  socialAuthAttemptKey(current) === socialAuthAttemptKey(expected);
