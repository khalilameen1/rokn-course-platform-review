import {
  FEEDBACK_MESSAGE_LIMIT,
  feedbackLength,
  reportLongEnough,
} from './productFeedback/contracts';
import {publicRequest} from '../constants/api';
import {
  assertAccountSessionBoundary,
  type AccountSessionBoundary,
} from './accountStorage';
import {feedbackAccountBoundary} from './productFeedback/account';
import {
  isUuid,
  isRecord,
  isFeedbackPublicId,
  type FeedbackAttachment,
  type ProductFeedbackCategory,
  type ProductFeedbackContext,
  type ProductFeedbackReceipt,
  type ProductFeedbackCase,
} from './productFeedback/contracts';
import {
  createFeedbackBody,
  createReplyBody,
  parseReceipt,
  parseCase,
} from './productFeedback/wire';
import {
  mergeProductFeedbackHistory,
  nextFeedbackHistoryPage,
  type FeedbackHistoryPage,
} from './productFeedback/history';
export {mergeProductFeedbackHistory} from './productFeedback/history';
export type {FeedbackHistoryPage} from './productFeedback/history';
export type {
  ProductFeedbackCategory,
  FeedbackAttachment,
  ProductFeedbackContext,
  ProductFeedbackDraft,
  ProductFeedbackReceipt,
  ProductFeedbackMessage,
  ProductFeedbackArtifact,
  ProductFeedbackReplyDraft,
  ProductFeedbackCase,
} from './productFeedback/contracts';
export {
  loadProductFeedbackReplyDraft,
  saveProductFeedbackReplyDraft,
  clearAcceptedProductFeedbackReplyDraft,
  loadProductFeedbackDraft,
  saveProductFeedbackDraft,
  clearProductFeedbackDraft,
} from './productFeedback/drafts';

/**
 * Feedback remains server-owned. A pending screenshot is copied only into the
 * app's private draft directory so an interrupted send can be resumed.
 */
export const submitProductFeedback = async (
  input: {
    attachment?: FeedbackAttachment;
    category: ProductFeedbackCategory;
    context?: ProductFeedbackContext;
    message: string;
    clientRequestId: string;
  },
  ownerBoundary?: AccountSessionBoundary,
): Promise<ProductFeedbackReceipt> => {
  const boundary = await feedbackAccountBoundary(ownerBoundary);
  if (
    !isUuid(input.clientRequestId) ||
    !reportLongEnough(input.message) ||
    feedbackLength(input.message.trim()) > FEEDBACK_MESSAGE_LIMIT
  ) {
    throw new Error('INVALID_FEEDBACK_ATTEMPT');
  }
  assertAccountSessionBoundary(boundary);
  const response = await publicRequest.post(
    'feedback',
    createFeedbackBody(input),
    {
      timeout: 30000,
      headers: {'Idempotency-Key': input.clientRequestId},
    },
  );
  assertAccountSessionBoundary(boundary);
  const payload =
    (response.data as {data?: Record<string, unknown>})?.data || {};
  return parseReceipt(payload);
};

export const loadProductFeedbackCase = async (
  publicId: string,
  accountBoundary?: AccountSessionBoundary,
  signal?: AbortSignal,
): Promise<ProductFeedbackCase> => {
  if (!isFeedbackPublicId(publicId)) {
    throw new Error('INVALID_SUPPORT_CASE');
  }
  const boundary = await feedbackAccountBoundary(accountBoundary);
  assertAccountSessionBoundary(boundary);
  const response = await publicRequest.get(
    `feedback/${encodeURIComponent(publicId)}`,
    {signal},
  );
  assertAccountSessionBoundary(boundary);
  const detail = parseCase((response.data as {data?: unknown})?.data);
  if (detail.publicId !== publicId) throw new Error('INVALID_SUPPORT_CASE');
  return detail;
};

export const loadProductFeedbackCases = async (
  ownerBoundary?: AccountSessionBoundary,
  page?: {
    cursor?: FeedbackHistoryPage;
    signal?: AbortSignal;
    onPage: (next?: FeedbackHistoryPage) => void;
  },
): Promise<ProductFeedbackCase[]> => {
  const boundary = await feedbackAccountBoundary(ownerBoundary);
  const cases = new Map<string, ProductFeedbackCase>();
  let requested: FeedbackHistoryPage | undefined = page?.cursor ?? {
    pagination_mode: 'cursor',
  };
  for (let read = 0; requested && read < 100_000; read += 1) {
    assertAccountSessionBoundary(boundary);
    const response = await publicRequest.get('feedback', {
      ...(page?.signal ? {signal: page.signal} : {}),
      params: page ? {...requested, view: 'summary'} : requested,
    });
    assertAccountSessionBoundary(boundary);
    const data = (response.data as {data?: unknown})?.data;
    if (!isRecord(data) || !Array.isArray(data.items)) {
      throw new Error('INVALID_SUPPORT_CASES_RESPONSE');
    }
    const items = data.items.map(parseCase);
    const pagination = isRecord(data.pagination) ? data.pagination : {};
    requested = nextFeedbackHistoryPage(pagination, requested, items.length);
    items.forEach(item => {
      if (cases.has(item.publicId)) {
        throw new Error('SUPPORT_CASES_CHANGED_DURING_READ');
      }
      cases.set(item.publicId, item);
    });
    if (page && data.view === 'summary') {
      page.onPage(requested);
      requested = undefined;
    }
  }
  if (requested) throw new Error('INVALID_SUPPORT_CASES_PAGINATION');
  return mergeProductFeedbackHistory([], [...cases.values()]);
};

export const replyToProductFeedback = async (
  input: {
    attachment?: FeedbackAttachment;
    clientRequestId: string;
    message: string;
    publicId: string;
  },
  ownerBoundary?: AccountSessionBoundary,
): Promise<ProductFeedbackCase> => {
  const boundary = await feedbackAccountBoundary(ownerBoundary);
  if (
    !isUuid(input.clientRequestId) ||
    !input.message.trim() ||
    feedbackLength(input.message.trim()) > FEEDBACK_MESSAGE_LIMIT
  ) {
    throw new Error('INVALID_SUPPORT_REPLY_ATTEMPT');
  }
  const form = createReplyBody(input);
  assertAccountSessionBoundary(boundary);
  const response = await publicRequest.post(
    `feedback/${encodeURIComponent(input.publicId)}/messages`,
    form,
    {
      timeout: 30000,
      headers: {'Idempotency-Key': input.clientRequestId},
    },
  );
  assertAccountSessionBoundary(boundary);
  return parseCase((response.data as {data?: unknown})?.data);
};
