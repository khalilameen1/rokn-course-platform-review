import pTimeout from 'p-timeout';

export const settleWithin = <T>(
  operation: Promise<T>,
  fallback: T,
  timeoutMs = 750,
): Promise<T> =>
  pTimeout(operation, timeoutMs, () => fallback).catch(() => fallback);
