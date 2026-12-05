import {isResourceUuid} from '../utils/resourceUuid';
import type {
  ProjectStatus,
  SelectedProjectFile,
} from '../components/VideoPlayer/types';

export type PendingProjectSubmission = {
  projectId: string;
  accountScope: string;
  clientSubmissionId: string;
  fingerprint: string;
  selectedFiles?: SelectedProjectFile[];
  submissionText?: string;
  publicId?: string;
  pollAfterSeconds?: number;
  uploadAttempted?: boolean;
  trainerRequested?: true;
};

export type SubmissionSyncResult = {
  submissionStatus: ProjectStatus;
  accepted: boolean;
  canContinue: boolean;
  reviewFeedback?: string;
  canRetryReview?: boolean;
  humanReviewRequested?: boolean;
  humanReviewEndpoint?: string;
  reviewRetryEndpoint?: string;
  reviewFailureCategory?: string;
};

export type ProjectSubmissionOutcome = SubmissionSyncResult & {
  preserveDraft?: boolean;
};

export type ProjectSubmissionRetryOutcome = SubmissionSyncResult & {
  projectId: string;
};

/** v2 kept one key per project: `${prefix}:${scope}:${projectId}`. */

export const canonicalSubmissionPublicId = (value: string) => {
  const id = String(value).trim().toLowerCase();
  if (!isResourceUuid(id)) {
    throw new Error('INVALID_SUBMISSION_ID');
  }
  return id;
};
