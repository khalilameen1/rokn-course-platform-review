import {httpFailureOf, isRetryableHttpStatus} from '../constants/apiHttpError';
import {serverNowMs} from '../utils/serverClock';
import type {DurableOutboxOutcome} from './durableOutbox';
import {retryAfterMs} from './networkExperience';

export const eventDeliveryFailure = (error: unknown): DurableOutboxOutcome => {
  const {status} = httpFailureOf(error);
  if (status >= 400 && status < 500 && !isRetryableHttpStatus(status))
    return 'drop';
  const delay = retryAfterMs(error);
  if (delay === null) return 'retry';
  const retryAt = serverNowMs() + delay;
  return Number.isFinite(new Date(retryAt).getTime()) ? {retryAt} : 'retry';
};
