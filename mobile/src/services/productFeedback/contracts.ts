import feedbackMessage from '../../config/contracts/feedback_message.json';
import {truncateToCodePointLimit} from '../../utils/unicodeText';
import {isResourceUuid} from '../../utils/resourceUuid';
export type ProductFeedbackCategory =
  | 'problem'
  | 'idea'
  | 'content'
  | 'playback';

export type FeedbackAttachment = {
  fileName?: string;
  size?: number;
  type?: string;
  uri: string;
};

export type ProductFeedbackContext = {
  includeDiagnostics?: boolean;
  locale?: string;
  sourceScreen?: string;
};

export type ProductFeedbackDraft = {
  attachment?: FeedbackAttachment;
  category: ProductFeedbackCategory;
  clientRequestId: string;
  includeDiagnostics: boolean;
  message: string;
  sourceScreen?: string;
  updatedAt: number;
};

export type ProductFeedbackReceipt = {
  accessToken?: string;
  attachments: ProductFeedbackArtifact[];
  caseNumber: string;
  createdAt: string;
  messages: ProductFeedbackMessage[];
  publicId: string;
  replayed: boolean;
  status: string;
};

export type ProductFeedbackMessage = {
  attachments: ProductFeedbackArtifact[];
  author: 'learner' | 'support';
  createdAt: string;
  hasAttachment: boolean;
  publicId: string;
  text: string;
};

export type ProductFeedbackArtifact = {
  expiresAt: string;
  height?: number;
  id: string;
  mime: string;
  name: string;
  size: number;
  url: string;
  width?: number;
};

export type ProductFeedbackReplyDraft = {
  attachment?: FeedbackAttachment;
  clientRequestId: string;
  message: string;
};

export type ProductFeedbackCase = Omit<ProductFeedbackReceipt, 'replayed'> & {
  summaryOnly?: boolean;
  category: string;
  message: string;
  updatedAt: string;
};

export type ProductFeedbackDraftConflict = {
  id: string;
  publicId?: string;
  type: 'new' | 'reply';
};

export const backendCategory: Record<ProductFeedbackCategory, string> = {
  problem: 'bug',
  idea: 'suggestion',
  content: 'course_content',
  playback: 'playback',
};

export const isUuid = (value: unknown) => isResourceUuid(String(value || ''));

export const isFeedbackPublicId = (value: string): boolean =>
  /^[0-9A-HJKMNP-TV-Z]{26}$/i.test(value);

export const isProductFeedbackCategory = (
  value: unknown,
): value is ProductFeedbackCategory =>
  Object.prototype.hasOwnProperty.call(backendCategory, String(value));

export const isRecord = (value: unknown): value is Record<string, unknown> =>
  typeof value === 'object' && value !== null;

export const safeAccessToken = (value: unknown) => {
  const token = String(value || '').trim();
  return /^[A-Za-z0-9_-]{32,128}$/.test(token) ? token : undefined;
};

export const FEEDBACK_MESSAGE_LIMIT = feedbackMessage.maximum_length;
export const MIN_REPORT_LENGTH = feedbackMessage.minimum_report_length;

// Match the code points counted by Laravel's string validation.
export const feedbackLength = (message: string) => Array.from(message).length;

export const reportLongEnough = (message: string) =>
  feedbackLength(message.trim()) >= MIN_REPORT_LENGTH;

export const limitFeedbackText = (message: string) =>
  truncateToCodePointLimit(message, FEEDBACK_MESSAGE_LIMIT);
