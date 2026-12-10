import {
  EMPTY,
  catchError,
  defer,
  map,
  of,
  repeat,
  switchMap,
  takeWhile,
  timer,
} from 'rxjs';
import {createSingleFlight} from '../../../utils/singleFlight';
import {isResourceUuid} from '../../../utils/resourceUuid';
import {
  getProject,
  getProjectFeedbackThread,
  postProjectFeedbackMessage,
  postProjectSubmissionAction,
  postProjectFeedbackAttachment,
} from '../../../services/api/projects';
import {
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
} from '../../../services/accountStorage';
import {openChatAttachment} from './openChatAttachment';
import {secureRandomUuid} from '../../../utils/secureRandom';
import {cleanUnicodeText} from '../../../utils/unicodeText';
import type {
  ChatAttachmentDraft,
  ProjectFeedbackThread,
  ProjectReportStatus,
  ProjectStatus,
} from '../types';
import {
  asRecord,
  type DataRecord,
  valueAsBoolean,
  valueAsString,
} from './shared';
import {mapProjectFeedbackThread} from './projectFeedbackMapping';
import {reviewFeedbackForStatus} from './projectJourney';
import {publishCourseRevisionChange} from './playbackRevision';

const attachmentFlights = createSingleFlight<void>();

/** The editor owns revision parsing and navigation after its draft is safe. */
export const requestProjectRevisionConfirmation = (projectId: string) =>
  getProject(projectId, 12000);

const numericProjectId = (value: string) => {
  const id = String(value).trim();
  if (!/^\d+$/.test(id) || Number(id) <= 0)
    throw new Error('INVALID_PROJECT_ID');
  return id;
};

const publicId = (value: string, field: string) => {
  const id = String(value).trim().toLowerCase();
  if (!isResourceUuid(id)) throw new Error(`INVALID_${field}_ID`);
  return id;
};

const payloadFrom = (response: unknown): DataRecord => {
  // publicRequest returns AxiosResponse, not the API body. Project endpoints
  // put their business payload inside the body's explicit `data` envelope.
  const body = asRecord(asRecord(response).data);
  return asRecord(body.data);
};

export const parseProjectSubmissionStatus = (
  value: unknown,
  hasSubmission = false,
): ProjectStatus => {
  const status = valueAsString(value).trim().toLowerCase();
  if (
    status === 'draft' ||
    status === 'evaluating' ||
    status === 'review_unavailable' ||
    status === 'passed' ||
    status === 'needs_changes'
  ) {
    return status;
  }
  if (!hasSubmission && !status) return 'draft';
  throw new Error('PROJECT_SUBMISSION_CONTRACT_INVALID');
};

/** Unavailable reviews wait for an explicit retry or human review, not another poll. */
export const projectReviewPollingComplete = (status: ProjectStatus): boolean =>
  status === 'passed' ||
  status === 'review_unavailable' ||
  status === 'needs_changes';

export const parseProjectReportStatus = (
  value: unknown,
): ProjectReportStatus => {
  const status = valueAsString(value).trim().toLowerCase();
  if (
    status === 'not_included' ||
    status === 'not_requested' ||
    status === 'queued' ||
    status === 'ready' ||
    status === 'failed'
  ) {
    return status;
  }
  throw new Error('PROJECT_REPORT_CONTRACT_INVALID');
};

export const loadProjectFeedbackThread = async (
  projectId: string,
  threadId?: string,
): Promise<ProjectFeedbackThread | null> => {
  const boundary = await captureAccountSessionBoundary();
  const response = threadId
    ? await getProjectFeedbackThread(publicId(threadId, 'PROJECT_THREAD'))
    : await getProject(numericProjectId(projectId));
  assertAccountSessionBoundary(boundary);
  const payload = payloadFrom(response);
  return mapProjectFeedbackThread(
    threadId ? payload : asRecord(payload.latest_submission).feedback_thread,
  );
};

export const loadProjectResolution = async (projectId: string) => {
  const boundary = await captureAccountSessionBoundary();
  try {
    const response = await getProject(numericProjectId(projectId));
    assertAccountSessionBoundary(boundary);
    const submission = asRecord(payloadFrom(response).latest_submission);
    return projectResolutionFromSubmission(submission);
  } catch (error) {
    assertAccountSessionBoundary(boundary);
    // Staged publication archives project IDs too. Let the existing course
    // reload owner replace the map without resubmitting this accepted attempt.
    publishCourseRevisionChange(error);
    throw error;
  }
};

export const projectReviewRetryFields = (submission: DataRecord) => ({
  canRetryReview: submission.can_retry_review === true,
  reviewRetryEndpoint:
    valueAsString(submission.review_retry_endpoint) || undefined,
  reviewFailureCategory:
    valueAsString(submission.review_failure_category) || undefined,
});

export const projectHumanReviewFields = (submission: DataRecord) =>
  'human_review_requested' in submission
    ? {
        humanReviewRequested: submission.human_review_requested === true,
        humanReviewEndpoint:
          valueAsString(submission.human_review_endpoint) || undefined,
      }
    : {};

export const projectFeedbackLevelFrom = (
  value: unknown,
): 'pass_only' | 'report' | 'enhanced' =>
  value === 'report' || value === 'enhanced' ? value : 'pass_only';

export const projectResolutionFromSubmission = (
  submission: DataRecord,
  summary = false,
) => {
  if (!submission.id) throw new Error('PROJECT_SUBMISSION_CONTRACT_INVALID');
  const status = parseProjectSubmissionStatus(
    submission.submission_status,
    true,
  );

  const feedbackLevel = projectFeedbackLevelFrom(submission.feedback_level);
  const reportEnabled = valueAsBoolean(submission.report_enabled);

  return {
    status,
    canSubmit: valueAsBoolean(submission.can_submit),
    canContinue: valueAsBoolean(submission.can_continue),
    feedbackLevel,
    reportEnabled,
    reportStatus: parseProjectReportStatus(submission.report_status),
    replyEnabled: valueAsBoolean(submission.reply_enabled),
    reviewFeedback: reviewFeedbackForStatus(
      status,
      valueAsString(submission.feedback),
    ),
    canRetryReport: valueAsBoolean(submission.can_retry_report),
    ...projectReviewRetryFields(submission),
    ...projectHumanReviewFields(submission),
    reportRetryEndpoint:
      valueAsString(submission.report_retry_endpoint) || undefined,
    feedbackThread:
      summary && (!reportEnabled || feedbackLevel === 'pass_only')
        ? undefined
        : mapProjectFeedbackThread(submission.feedback_thread, {
            transcriptIncluded: !summary,
          }),
  };
};

export type ProjectResolution = ReturnType<
  typeof projectResolutionFromSubmission
>;

const postProjectReviewAction = async (
  endpoint: string,
  action: 'retry' | 'request-human',
): Promise<ProjectResolution> => {
  const route = endpoint.replace(/^\/?api\/v1\//, '');
  const match =
    /^project-submissions\/([^/]+)\/review\/(retry|request-human)$/.exec(route);
  if (match?.[2] !== action) {
    throw new Error(
      action === 'retry'
        ? 'INVALID_PROJECT_REVIEW_RETRY_ENDPOINT'
        : 'INVALID_PROJECT_HUMAN_REVIEW_ENDPOINT',
    );
  }
  const submissionId = publicId(match[1], 'PROJECT_SUBMISSION');
  const boundary = await captureAccountSessionBoundary();
  const response = await postProjectSubmissionAction(route, 30000);
  assertAccountSessionBoundary(boundary);
  const payload = payloadFrom(response);
  if (valueAsString(payload.id).toLowerCase() !== submissionId) {
    throw new Error('PROJECT_SUBMISSION_CONTRACT_INVALID');
  }
  return projectResolutionFromSubmission(payload);
};

export const retryProjectReview = (endpoint: string) =>
  postProjectReviewAction(endpoint, 'retry');

export const requestProjectHumanReview = (endpoint: string) =>
  postProjectReviewAction(endpoint, 'request-human');

export const retryProjectReport = async (
  endpoint: string,
): Promise<ProjectResolution> => {
  const route = endpoint.replace(/^\/?api\/v1\//, '');
  const match = /^project-submissions\/([^/]+)\/report\/retry$/.exec(route);
  if (!match) throw new Error('INVALID_PROJECT_REPORT_RETRY_ENDPOINT');
  const submissionId = publicId(match[1], 'PROJECT_SUBMISSION');
  const boundary = await captureAccountSessionBoundary();
  const response = await postProjectSubmissionAction(route);
  assertAccountSessionBoundary(boundary);
  const payload = payloadFrom(response);
  if (valueAsString(payload.id).toLowerCase() !== submissionId) {
    throw new Error('PROJECT_SUBMISSION_CONTRACT_INVALID');
  }
  return projectResolutionFromSubmission(payload);
};

export const watchProjectResolution = <T extends {status: ProjectStatus}>({
  projectId,
  resolve,
  onResolution,
  onExhausted,
  isActive = () => true,
  maxAttempts = Number.POSITIVE_INFINITY,
  initialDelayMs = 0,
}: {
  projectId: string;
  resolve: (projectId: string) => Promise<T | null>;
  onResolution: (resolution: T) => void;
  onExhausted?: () => void;
  isActive?: () => boolean;
  maxAttempts?: number;
  initialDelayMs?: number;
}): (() => void) => {
  const jitter =
    Array.from(projectId).reduce((sum, char) => sum + char.charCodeAt(0), 0) %
    31;
  const wait = (ms: number) => timer(Math.round(ms * (0.85 + jitter / 100)));

  const read = defer(() => (isActive() ? resolve(projectId) : of(null))).pipe(
    map(resolution => {
      if (!isActive()) return false;
      if (!resolution) return true;
      onResolution(resolution);
      return !projectReviewPollingComplete(resolution.status);
    }),
    catchError(error => {
      if (!isActive()) return of(false);
      if (
        error instanceof Error &&
        [
          'PROJECT_SUBMISSION_CONTRACT_INVALID',
          'PROJECT_REPORT_CONTRACT_INVALID',
        ].includes(error.message)
      ) {
        onExhausted?.();
        return of(false);
      }
      return of(true);
    }),
    repeat({
      delay: attempt => {
        if (!isActive()) return EMPTY;
        if (attempt >= maxAttempts) {
          onExhausted?.();
          return EMPTY;
        }
        // A delayed review stays visible while later reads ease off.
        return wait(
          attempt >= 30
            ? 30000
            : Math.min(12000, 2200 * 1.4 ** Math.min(7, attempt - 1)),
        );
      },
    }),
    takeWhile(keepReading => keepReading),
  );
  const stream =
    initialDelayMs > 0
      ? wait(initialDelayMs).pipe(switchMap(() => read))
      : read;
  const subscription = stream.subscribe();
  return () => subscription.unsubscribe();
};

export const openProjectInputAttachment = (input: {
  projectId: string;
  threadId?: string;
  file: ChatAttachmentDraft;
}) =>
  (async () => {
    const boundary = await captureAccountSessionBoundary();
    const attachmentId = String(
      input.file.serverId ||
        input.file.uploadId ||
        input.file.downloadUrl ||
        '',
    ).trim();
    if (!attachmentId) throw new Error('PROJECT_ATTACHMENT_UNAVAILABLE');
    const key = [
      boundary.scope,
      input.projectId,
      input.threadId || 'submission',
      attachmentId,
    ].join(':');
    return attachmentFlights(key, () =>
      openChatAttachment(input.file, boundary, 'project', id =>
        publicId(id, 'ATTACHMENT'),
      ),
    );
  })();

export const sendProjectFeedbackMessage = async (
  threadId: string,
  message: string,
  clientRequestId = secureRandomUuid(),
  attachmentIds: string[] = [],
): Promise<ProjectFeedbackThread> => {
  const boundary = await captureAccountSessionBoundary();
  const response = await postProjectFeedbackMessage(
    publicId(threadId, 'PROJECT_THREAD'),
    {
      message: cleanUnicodeText(message),
      client_request_id: clientRequestId,
      attachment_ids: attachmentIds,
    },
    clientRequestId,
  );
  assertAccountSessionBoundary(boundary);
  const thread = mapProjectFeedbackThread(payloadFrom(response));
  if (!thread) throw new Error('PROJECT_FEEDBACK_THREAD_UNAVAILABLE');
  return thread;
};

export const uploadProjectFeedbackAttachment = async (
  threadId: string,
  file: ChatAttachmentDraft,
): Promise<string> => {
  const boundary = await captureAccountSessionBoundary();
  const body = new FormData();
  body.append('client_upload_id', file.uploadId);
  body.append('attachment', {
    uri: file.uri,
    name: file.name,
    type: file.type,
  } as unknown as Blob);
  const response = await postProjectFeedbackAttachment(
    publicId(threadId, 'PROJECT_THREAD'),
    body,
  );
  assertAccountSessionBoundary(boundary);
  const id = valueAsString(asRecord(payloadFrom(response)).id);
  if (!id) throw new Error('PROJECT_FEEDBACK_ATTACHMENT_UPLOAD_FAILED');
  return id;
};
