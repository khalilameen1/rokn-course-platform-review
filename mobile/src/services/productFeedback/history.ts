import {firstBoolean} from '../api/responseDecoding';
import type {ProductFeedbackCase} from './contracts';

/** An incomplete read is usable data, but never an authoritative replacement. */
export class ProductFeedbackHistoryIncompleteError extends Error {
  readonly cases: ProductFeedbackCase[];
  readonly reason: unknown;

  constructor(cases: ProductFeedbackCase[], reason: unknown) {
    super('SUPPORT_HISTORY_INCOMPLETE');
    this.name = 'ProductFeedbackHistoryIncompleteError';
    this.cases = cases;
    this.reason = reason;
  }
}

export type FeedbackHistoryPage =
  | {pagination_mode: 'cursor'; before_id?: number}
  | {page: number};

export const nextFeedbackHistoryPage = (
  pagination: Record<string, unknown>,
  requested: FeedbackHistoryPage,
  itemCount: number,
): FeedbackHistoryPage | undefined => {
  const hasMore = firstBoolean(pagination.has_more);
  if (hasMore === undefined || (hasMore && itemCount === 0)) {
    throw new Error('INVALID_SUPPORT_CASES_PAGINATION');
  }

  if ('next_before_id' in pagination) {
    const next = pagination.next_before_id;
    if (hasMore && !('page' in requested)) {
      if (
        typeof next === 'number' &&
        Number.isSafeInteger(next) &&
        next > 0 &&
        (requested.before_id === undefined || next < requested.before_id)
      ) {
        return {pagination_mode: 'cursor', before_id: next};
      }
    } else if (!hasMore && next === null && !('page' in requested)) {
      return undefined;
    }
    throw new Error('INVALID_SUPPORT_CASES_PAGINATION');
  }

  // Servers that predate the cursor can answer the initial request with the
  // numbered contract. Once a cursor was issued, switching formats is invalid.
  const page = 'page' in requested ? requested.page : 1;
  const lastPage = Number(pagination.last_page);
  if (
    'before_id' in requested ||
    Number(pagination.current_page) !== page ||
    !Number.isSafeInteger(lastPage) ||
    lastPage < 1 ||
    lastPage > 100000 ||
    hasMore !== (page < lastPage) ||
    (lastPage < page && itemCount > 0)
  ) {
    throw new Error('INVALID_SUPPORT_CASES_PAGINATION');
  }
  return hasMore ? {page: page + 1} : undefined;
};

export const mergeProductFeedbackHistory = (
  previous: ProductFeedbackCase[],
  received: ProductFeedbackCase[],
) => {
  const cases = new Map(previous.map(item => [item.publicId, item]));
  received.forEach(item => cases.set(item.publicId, item));
  return [...cases.values()].sort(
    (a, b) =>
      b.updatedAt.localeCompare(a.updatedAt) ||
      b.publicId.localeCompare(a.publicId),
  );
};
