import {requireProductFeature} from '../../../services/productFeatures';
import {retryAfterMs} from '../../../services/networkExperience';
import {
  getProjectSubmission,
  lookupProjectSubmission,
  getProjectUploadSlots,
  postProjectUploadSlot,
  postProjectSubmission,
} from '../../../services/api/projectSubmissions';
import {withUploadStallTimeout} from '../../../services/uploadStallTimeout';
import {publishProjectUploadProgress} from './projectSubmissionProgress';
import {
  asRecord,
  type DataRecord,
  valueAsBoolean,
  valueAsString,
} from './shared';
import {
  parseProjectSubmissionStatus,
  projectHumanReviewFields,
} from './projectRemote';
import {
  assertProjectSubmissionOwner,
  runSubmissionSync,
  type ProjectSubmissionOperation,
} from '../../../services/projectSubmissionOwnership';
import {
  retryableProjectSubmissionFailure,
  savePendingProjectSubmission,
} from '../../../services/projectSubmissionStore';
import {
  canonicalSubmissionPublicId,
  PUBLIC_SUBMISSION_ID_PATTERN,
  type PendingProjectSubmission,
  type SubmissionSyncResult,
} from '../../../services/projectSubmissionTypes';

const makeSubmissionForm = (pending: PendingProjectSubmission, slots?: string[]) => {
  const form = new FormData();
  if (pending.submissionText) {
    form.append('submission_text', pending.submissionText);
  }
  if (slots) slots.forEach(id => form.append('submission_attachment_ids[]', id));
  else pending.selectedFiles?.forEach(file =>
    form.append('submission_files[]', {
      uri: file.uri,
      name: file.name,
      type: file.type,
    } as unknown as Blob),
  );
  form.append('client_submission_id', pending.clientSubmissionId);
  return form;
};

const unwrapResponseData = (response: unknown): DataRecord => {
  const root = asRecord(response);
  const data = asRecord(root.data);
  return asRecord(data.data || root.data || response);
};

/** The server owns the receipts so losing an upload response or restarting the app is recoverable. */
const stageProjectFiles = async (
  pending: PendingProjectSubmission,
  operation: ProjectSubmissionOperation,
  retry: boolean,
  headers: Record<string, string>,
) => {
  const files = pending.selectedFiles ?? [];
  if (files.length < 2) return undefined;
  const received = retry ? asRecord(unwrapResponseData(await getProjectUploadSlots(
    pending.projectId, pending.clientSubmissionId, headers,
  )).slots) : {};
  const total = files.every(file => Number(file.size) > 0)
    ? files.reduce((sum, file) => sum + Number(file.size), 0) : null;
  const ids: string[] = [];
  let completed = 0;
  for (const [index, file] of files.entries()) {
    assertProjectSubmissionOwner(operation);
    let id = valueAsString(received[index]);
    if (!PUBLIC_SUBMISSION_ID_PATTERN.test(id)) {
      const form = new FormData();
      form.append('client_submission_id', pending.clientSubmissionId);
      form.append('slot', String(index));
      form.append('file', {uri: file.uri, name: file.name, type: file.type} as unknown as Blob);
      const response = await withUploadStallTimeout(
        transport => postProjectUploadSlot(pending.projectId, form, {
          ...transport, headers: {...headers, 'Content-Type': 'multipart/form-data'},
        }),
        {onUploadProgress: event => {
          assertProjectSubmissionOwner(operation);
          const loaded = Math.min(Number(event.loaded) || 0, file.size ?? Infinity);
          publishProjectUploadProgress(pending.projectId, {loaded: completed + loaded, total});
        }},
      );
      assertProjectSubmissionOwner(operation);
      id = valueAsString(unwrapResponseData(response).id);
      if (!PUBLIC_SUBMISSION_ID_PATTERN.test(id)) throw new Error('PROJECT_UPLOAD_RECEIPT_INVALID');
    }
    ids.push(id);
    completed += Number(file.size) || 0;
    publishProjectUploadProgress(pending.projectId, {loaded: completed, total});
  }
  return ids;
};

const parseSubmissionResult = (payload: DataRecord): SubmissionSyncResult => {
  const reviewFeedback = valueAsString(payload.feedback).trim();
  return {
    submissionStatus: parseProjectSubmissionStatus(
      payload.submission_status,
      true,
    ),
    accepted: true,
    canContinue: valueAsBoolean(payload.can_continue),
    ...('can_retry_review' in payload
      ? {
          canRetryReview: payload.can_retry_review === true,
          reviewRetryEndpoint:
            valueAsString(payload.review_retry_endpoint) || undefined,
          reviewFailureCategory:
            valueAsString(payload.review_failure_category) || undefined,
        }
      : {}),
    ...projectHumanReviewFields(payload),
    ...(reviewFeedback ? {reviewFeedback} : {}),
  };
};

const waitFor = (milliseconds: number) =>
  new Promise<void>(resolve => setTimeout(resolve, milliseconds));

const requestStatus = (error: unknown): number | null => {
  if (!error || typeof error !== 'object') return null;
  const candidate = error as {
    status?: unknown;
    response?: {status?: unknown};
  };
  const status = Number(candidate.status ?? candidate.response?.status);
  return Number.isFinite(status) && status > 0 ? status : null;
};


const reportUncertainSubmission = (
  source: 'unknown_upload' | 'invalid_ack',
) => {
  void import('../../../services/operationalTelemetry')
    .then(({reportClientError}) =>
      reportClientError(
        new Error(`PROJECT_SUBMISSION_${source.toUpperCase()}`),
        {
          source: `project_submission_${source}`,
        },
      ),
    )
    .catch(() => undefined);
};

const unconfirmedSubmission = (): SubmissionSyncResult => ({
  submissionStatus: 'evaluating',
  accepted: false,
  canContinue: false,
});

const pollProjectSubmission = async (
  pending: PendingProjectSubmission,
  operation: ProjectSubmissionOperation,
  attempts = 5,
): Promise<SubmissionSyncResult> => {
  if (!pending.publicId) {
    return {
      submissionStatus: 'draft',
      accepted: false,
      canContinue: false,
    };
  }

  for (let attempt = 0; attempt < attempts; attempt += 1) {
    if (attempt > 0) {
      const delay = Math.min(
        3500,
        Math.max(700, Number(pending.pollAfterSeconds || 1) * 1000),
      );
      await waitFor(delay);
    }
    try {
      assertProjectSubmissionOwner(operation);
      const response = await getProjectSubmission(
        canonicalSubmissionPublicId(pending.publicId),
        12000,
      );
      assertProjectSubmissionOwner(operation);
      const result = parseSubmissionResult(unwrapResponseData(response));
      if (
        result.submissionStatus === 'passed' ||
        result.submissionStatus === 'review_unavailable' ||
        result.submissionStatus === 'needs_changes'
      ) {
        return result;
      }
    } catch (error) {
      assertProjectSubmissionOwner(operation);
      if (
        error instanceof Error &&
        error.message === 'PROJECT_SUBMISSION_CONTRACT_INVALID'
      ) {
        throw error;
      }
      return {
        submissionStatus: 'evaluating',
        accepted: true,
        canContinue: false,
      };
    }
  }
  return {
    submissionStatus: 'evaluating',
    accepted: true,
    canContinue: false,
  };
};

const persistAcceptedSubmission = async (
  pending: PendingProjectSubmission,
  operation: ProjectSubmissionOperation,
) => {
  try {
    // Keep the old durable files and idempotency key until the server identity
    // is committed locally; the outbox releases the uploaded files only after
    // that commit. A failed write must not delete the retry payload.
    await savePendingProjectSubmission(
      {...pending, selectedFiles: []},
      operation,
    );
    pending.selectedFiles = [];
  } catch {
    assertProjectSubmissionOwner(operation);
    void import('../../../services/operationalTelemetry')
      .then(({reportClientError}) =>
        reportClientError(new Error('PROJECT_SUBMISSION_ACKNOWLEDGEMENT'), {
          source: 'project_submission_acknowledgement',
        }),
      )
      .catch(() => undefined);
  }
  assertProjectSubmissionOwner(operation);
};

export const recoverSubmissionAcknowledgement = async (
  pending: PendingProjectSubmission,
  operation: ProjectSubmissionOperation,
  waitForCommit = false,
): Promise<
  | {kind: 'found'; result: SubmissionSyncResult}
  | {kind: 'missing' | 'unavailable'}
> => {
  if (pending.publicId) {
    // A second device can be given an existing submission whose upload key
    // belongs to the first device. Read that acknowledged submission by ID.
    const result = await pollProjectSubmission(pending, operation, 1);
    return {kind: 'found', result};
  }

  // A response can be lost before the server transaction commits. Bound the
  // complete read recovery, including short 404 waits, to one read budget.
  const deadline = Date.now() + 12000;
  const attempts = waitForCommit ? 3 : 1;
  for (let attempt = 0; attempt < attempts; attempt += 1) {
    if (attempt)
      await waitFor(Math.max(0, Math.min(1000, deadline - Date.now())));
    assertProjectSubmissionOwner(operation);
    const remaining = deadline - Date.now();
    if (remaining <= 0) return {kind: 'unavailable'};
    let payload: DataRecord;
    try {
      const response = await lookupProjectSubmission(
        pending.projectId,
        pending.clientSubmissionId,
        remaining,
      );
      assertProjectSubmissionOwner(operation);
      payload = unwrapResponseData(response);
    } catch (error) {
      assertProjectSubmissionOwner(operation);
      if (requestStatus(error) !== 404) return {kind: 'unavailable'};
      if (attempt + 1 === attempts) return {kind: 'missing'};
      continue;
    }

    // Never substitute the latest project attempt or another owner's result
    // for this outbox identity, even when its status happens to be terminal.
    const id = valueAsString(payload.id);
    if (
      payload.client_submission_id !== pending.clientSubmissionId ||
      String(payload.project_id) !== pending.projectId ||
      !PUBLIC_SUBMISSION_ID_PATTERN.test(id)
    ) {
      reportUncertainSubmission('invalid_ack');
      return {kind: 'unavailable'};
    }
    let result: SubmissionSyncResult;
    try {
      result = parseSubmissionResult(payload);
      if (result.submissionStatus === 'draft') {
        throw new Error('PROJECT_SUBMISSION_CONTRACT_INVALID');
      }
    } catch {
      reportUncertainSubmission('invalid_ack');
      return {kind: 'unavailable'};
    }
    pending.publicId = id.toLowerCase();
    pending.pollAfterSeconds = Number(payload.poll_after_seconds) || 1;
    await persistAcceptedSubmission(pending, operation);
    // The course watcher owns any remaining review wait. Identity recovery
    // must not append a second polling budget to the bounded lookup itself.
    return {kind: 'found', result};
  }
  return {kind: 'missing'};
};

const resolveUncertainSubmission = async (
  pending: PendingProjectSubmission,
  operation: ProjectSubmissionOperation,
  source: 'unknown_upload' | 'invalid_ack',
) => {
  reportUncertainSubmission(source);
  const recovered = await recoverSubmissionAcknowledgement(
    pending,
    operation,
    true,
  );
  return recovered.kind === 'found'
    ? recovered.result
    : unconfirmedSubmission();
};

const performProjectSubmissionSync = async (
  pending: PendingProjectSubmission,
  operation: ProjectSubmissionOperation,
): Promise<SubmissionSyncResult> => {
  assertProjectSubmissionOwner(operation);
  if (pending.accountScope !== operation.boundary.scope) {
    throw new Error('PROJECT_SUBMISSION_SCOPE_MISMATCH');
  }
  if (pending.publicId) {
    if (pending.selectedFiles?.length) {
      await persistAcceptedSubmission(pending, operation);
    }
    return pollProjectSubmission(pending, operation);
  }
  // A server cooldown is the outbox's `notBefore`: replay skips it and a
  // learner tap is refused before reaching here.

  // Legacy outboxes have no marker and may already exist on the server. A
  // failed lookup is not permission to replay their multipart upload.
  const hasUnconfirmedUpload = pending.uploadAttempted !== false;
  if (hasUnconfirmedUpload) {
    const recovered = await recoverSubmissionAcknowledgement(
      pending,
      operation,
    );
    if (recovered.kind === 'found') return recovered.result;
    if (recovered.kind === 'unavailable') return unconfirmedSubmission();
  }

  assertProjectSubmissionOwner(operation);
  await requireProductFeature('project_uploads');
  assertProjectSubmissionOwner(operation);
  pending.uploadAttempted = true;
  await savePendingProjectSubmission(pending, operation);
  assertProjectSubmissionOwner(operation);

  let response: unknown;
  try {
    assertProjectSubmissionOwner(operation);
    const headers = {'X-Rokn-Trainer-Flow': pending.trainerRequested ? 'on-demand' : 'legacy'};
    publishProjectUploadProgress(pending.projectId, {loaded: 0, total: null});
    const slots = await stageProjectFiles(pending, operation, hasUnconfirmedUpload, headers);
    assertProjectSubmissionOwner(operation);
    response = await withUploadStallTimeout(
      transport =>
        postProjectSubmission(pending.projectId, makeSubmissionForm(pending, slots), {
          ...transport,
          headers: {
            'Content-Type': 'multipart/form-data',
            'Idempotency-Key': pending.clientSubmissionId,
            ...headers,
          },
        }),
      {
        onUploadProgress: event => {
          if (slots) return;
          assertProjectSubmissionOwner(operation);
          publishProjectUploadProgress(pending.projectId, {
            loaded: Math.max(0, Number(event.loaded) || 0),
            total:
              Number.isFinite(Number(event.total)) && Number(event.total) > 0
                ? Number(event.total)
                : null,
          });
        },
      },
    );
    assertProjectSubmissionOwner(operation);
    publishProjectUploadProgress(pending.projectId, null);
  } catch (error) {
    assertProjectSubmissionOwner(operation);
    publishProjectUploadProgress(pending.projectId, null);
    const errorResponse = asRecord(asRecord(error).response || error);
    if (
      hasUnconfirmedUpload &&
      requestStatus(error) === 409 &&
      asRecord(errorResponse.data).code === 'course_revision_changed'
    ) {
      // Refusing this replay after publication cannot reject the earlier POST
      // whose ACK was lost. Its exact identity may have committed since the
      // preflight lookup. Never discard it or move its key to another project.
      const recovered = await recoverSubmissionAcknowledgement(
        pending,
        operation,
        true,
      );
      if (recovered.kind === 'found') return recovered.result;
      if (
        recovered.kind === 'missing' &&
        asRecord(asRecord(errorResponse.data).data)
          .submission_admission_closed === true
      ) {
        // New servers serialize this receipt against admission: no older
        // upload can commit after the marked rejection and missing lookup.
        // Preserve the original revision contract for explicit draft recovery.
        throw error;
      }
      throw new Error('PROJECT_SUBMISSION_PREVIOUS_ATTEMPT_PENDING');
    }
    if (requestStatus(error) === 429) {
      // This POST was explicitly refused, not lost in transit. The outbox
      // persists the server's cooldown (`notBefore`) from this coded refusal,
      // so taps, resume and process restart cannot bypass it.
      throw Object.assign(new Error('PROJECT_SUBMISSION_RATE_LIMITED'), {
        status: 429,
        retryAfterSeconds: Math.ceil((retryAfterMs(error) ?? 60_000) / 1000),
      });
    }
    if (retryableProjectSubmissionFailure(error)) {
      return resolveUncertainSubmission(pending, operation, 'unknown_upload');
    }
    throw error;
  }

  const payload = unwrapResponseData(response);
  let immediateResult: SubmissionSyncResult;
  try {
    immediateResult = parseSubmissionResult(payload);
  } catch {
    return resolveUncertainSubmission(pending, operation, 'invalid_ack');
  }
  if (
    immediateResult.submissionStatus === 'passed' ||
    immediateResult.submissionStatus === 'review_unavailable' ||
    immediateResult.submissionStatus === 'needs_changes'
  ) {
    return immediateResult;
  }

  const publicId = valueAsString(payload.id);
  if (!PUBLIC_SUBMISSION_ID_PATTERN.test(publicId)) {
    return resolveUncertainSubmission(pending, operation, 'invalid_ack');
  }
  pending.publicId = publicId.toLowerCase();
  pending.pollAfterSeconds = Number(payload.poll_after_seconds) || 1;
  await persistAcceptedSubmission(pending, operation);
  return pollProjectSubmission(pending, operation);
};

export const syncProjectSubmission = (
  pending: PendingProjectSubmission,
  operation: ProjectSubmissionOperation,
) =>
  runSubmissionSync(pending.clientSubmissionId, operation, () =>
    performProjectSubmissionSync(pending, operation),
  );
