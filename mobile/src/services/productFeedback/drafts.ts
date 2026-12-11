import {limitFeedbackText} from './contracts';
import AsyncStorage from '@react-native-async-storage/async-storage';
import {
  accountScopedStorageKey,
  assertAccountSessionBoundary,
  type AccountSessionBoundary,
} from '../accountStorage';
import {assertFeedbackAccount, feedbackAccountBoundary} from './account';
import {learnerDraftStorage} from '../learnerDraftStorage';
import {
  learnerDraftFileIsReadable,
  removeLearnerDraftFile,
  retainLearnerDraftFiles,
} from '../learnerDraftFiles';
import {
  isUuid,
  type FeedbackAttachment,
  type ProductFeedbackReplyDraft,
} from './contracts';
import {createKeyedAsyncQueue} from '../../utils/keyedAsyncQueue';

const REPLY_DRAFT_PREFIX = `${learnerDraftStorage.feedbackReply.namespace}:`;

// One serialized lane for every feedback draft key (shared keyed queue).
const draftOperations = createKeyedAsyncQueue();

const withDraftLock = <T>(operation: () => Promise<T>) =>
  draftOperations('product-feedback-drafts', operation);

const replyDraftKey = (publicId: string, boundary: AccountSessionBoundary) => {
  assertFeedbackAccount(boundary);
  return accountScopedStorageKey(`${REPLY_DRAFT_PREFIX}${publicId}`, boundary);
};

/** The old screenshot remains recoverable until its replacement is durable. */
const replaceFeedbackDraft = async (
  key: string,
  draft: ProductFeedbackReplyDraft | null,
  boundary: AccountSessionBoundary,
  discardedAttachments: FeedbackAttachment[] = [],
) => {
  const raw = await AsyncStorage.getItem(key);
  assertAccountSessionBoundary(boundary);
  let previous: FeedbackAttachment | undefined;
  if (raw) {
    try {
      previous = JSON.parse(raw)?.attachment;
    } catch {}
  }
  if (draft) await AsyncStorage.setItem(key, JSON.stringify(draft));
  else await AsyncStorage.removeItem(key);
  assertAccountSessionBoundary(boundary);
  const retired = new Map(
    [previous, ...discardedAttachments]
      .filter(
        (file): file is FeedbackAttachment =>
          Boolean(file?.uri) && file?.uri !== draft?.attachment?.uri,
      )
      .map(file => [file.uri, file]),
  );
  // Only obsolete files are queued; native cleanup cannot turn a committed
  // draft into a failed save or block sending that already-durable draft.
  void Promise.all(
    [...retired.values()].map(file => removeLearnerDraftFile(file)),
  ).catch(() => undefined);
};

export const loadProductFeedbackReplyDraft = async (
  publicId: string,
  ownerBoundary?: AccountSessionBoundary,
  referenceOwner?: string,
) => {
  const boundary = await feedbackAccountBoundary(ownerBoundary);
  const key = await replyDraftKey(publicId, boundary);
  return withDraftLock(async () => {
    assertAccountSessionBoundary(boundary);
    const value = String((await AsyncStorage.getItem(key)) || '');
    assertAccountSessionBoundary(boundary);
    if (!value) return null;
    let parsed: Partial<ProductFeedbackReplyDraft> | null = null;
    try {
      parsed = JSON.parse(value) as Partial<ProductFeedbackReplyDraft>;
    } catch {}
    if (typeof parsed?.message === 'string' && isUuid(parsed.clientRequestId)) {
      let attachment = parsed.attachment;
      let clientRequestId = String(parsed.clientRequestId);
      if (attachment && !(await learnerDraftFileIsReadable(attachment))) {
        assertAccountSessionBoundary(boundary);
        await removeLearnerDraftFile(attachment);
        attachment = undefined;
        // The body no longer matches the original request fingerprint. A
        // new logical attempt is safer than retrying one key with a changed
        // multipart body and becoming permanently stuck on HTTP 409.
        clientRequestId = '';
      }
      assertAccountSessionBoundary(boundary);
      // Protect a restored editor's file before releasing the same draft lock
      // that an older accepted reply uses to retire its durable slot.
      if (referenceOwner && attachment) {
        await retainLearnerDraftFiles(
          referenceOwner,
          [attachment],
          boundary.scope,
        );
        assertAccountSessionBoundary(boundary);
      }
      return {
        attachment,
        clientRequestId,
        message: limitFeedbackText(parsed.message),
      } satisfies ProductFeedbackReplyDraft;
    }
    await AsyncStorage.removeItem(key);
    assertAccountSessionBoundary(boundary);
    return null;
  });
};

export const saveProductFeedbackReplyDraft = async (
  publicId: string,
  draft: ProductFeedbackReplyDraft | null,
  ownerBoundary?: AccountSessionBoundary | Promise<AccountSessionBoundary>,
  discardedAttachments: FeedbackAttachment[] = [],
) => {
  const boundarySource = ownerBoundary || feedbackAccountBoundary();
  // Queue ownership starts before asynchronous capture. A departure save is
  // ordered before the next controller's same-case restoration, even if capture
  // has not settled yet. Attach a rejection handler now while other writes run.
  const resolvedBoundary = Promise.resolve(boundarySource).then(
    boundary => ({boundary}),
    error => ({error}),
  );
  await withDraftLock(async () => {
    const resolved = await resolvedBoundary;
    if ('error' in resolved) throw resolved.error;
    const boundary = resolved.boundary;
    assertAccountSessionBoundary(boundary);
    const key = await replyDraftKey(publicId, boundary);
    assertAccountSessionBoundary(boundary);
    const normalized = limitFeedbackText(draft?.message ?? '');
    if (
      (normalized.trim() || draft?.attachment) &&
      isUuid(draft?.clientRequestId)
    ) {
      await replaceFeedbackDraft(
        key,
        {
          attachment: draft?.attachment,
          clientRequestId: draft!.clientRequestId,
          message: normalized,
        } satisfies ProductFeedbackReplyDraft,
        boundary,
        discardedAttachments,
      );
      assertAccountSessionBoundary(boundary);
      return;
    }
    await replaceFeedbackDraft(key, null, boundary, discardedAttachments);
    assertAccountSessionBoundary(boundary);
  });
};

/** An old accepted send must never remove a newer same-case draft or its file. */
export const clearAcceptedProductFeedbackReplyDraft = async (
  publicId: string,
  clientRequestId: string,
  boundary: AccountSessionBoundary,
  discardedAttachments: FeedbackAttachment[] = [],
): Promise<boolean> => {
  if (!isUuid(clientRequestId)) throw new Error('INVALID_FEEDBACK_ATTEMPT');
  return withDraftLock(async () => {
    assertAccountSessionBoundary(boundary);
    const key = await replyDraftKey(publicId, boundary);
    const raw = await AsyncStorage.getItem(key);
    assertAccountSessionBoundary(boundary);
    if (raw !== null) {
      let requestId: unknown;
      try {
        requestId = JSON.parse(raw)?.clientRequestId;
      } catch {}
      if (requestId !== clientRequestId) return false;
    }
    await replaceFeedbackDraft(key, null, boundary, discardedAttachments);
    assertAccountSessionBoundary(boundary);
    return true;
  });
};
