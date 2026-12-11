import {
  FEEDBACK_MESSAGE_LIMIT,
  feedbackLength,
} from './productFeedback/contracts';
import {publicRequest} from '../constants/api';
import {
  assertAccountSessionBoundary,
  type AccountSessionBoundary,
} from './accountStorage';
import {feedbackAccountBoundary} from './productFeedback/account';
import {
  isUuid,
  isFeedbackPublicId,
  type FeedbackAttachment,
  type ProductFeedbackReceipt,
  type ProductFeedbackCase,
} from './productFeedback/contracts';
import {
  createReplyBody,
  parseCase,
  parseOpenReportPage,
} from './productFeedback/wire';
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
} from './productFeedback/drafts';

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

export const loadOpenSupportReports = async (
  owner: AccountSessionBoundary,
  beforeId: number | null,
  signal: AbortSignal,
) => {
  const boundary = await feedbackAccountBoundary(owner);
  const response = await publicRequest.get('feedback', {
    params: {
      view: 'summary',
      status_scope: 'open',
      pagination_mode: 'cursor',
      ...(beforeId === null ? {} : {before_id: beforeId}),
    },
    signal,
  });
  assertAccountSessionBoundary(boundary);
  return parseOpenReportPage((response.data as {data?: unknown})?.data);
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
