import {publicRequest, type RoknRequestConfig} from '../../constants/api';

/**
 * Project submission requests. Delivery, retry and the durable record live in
 * the submission outbox adapter (services/projectSubmissionStore).
 */
export const getProjectSubmission = (publicId: string, timeout: number) =>
  publicRequest.get(`project-submissions/${publicId}`, {timeout});

export const lookupProjectSubmission = (
  projectId: string,
  clientSubmissionId: string,
  timeout: number,
) =>
  publicRequest.get(`projects/${projectId}/submissions/lookup`, {
    params: {client_submission_id: clientSubmissionId},
    timeout,
  });

export const getProjectUploadSlots = (
  projectId: string,
  attempt: string,
  headers: Record<string, string>,
) => publicRequest.get(`projects/${projectId}/submissions/uploads`, {
  params: {client_submission_id: attempt}, headers, timeout: 12000,
});

export const postProjectUploadSlot = (projectId: string, form: FormData, config: RoknRequestConfig) =>
  publicRequest.post(`projects/${projectId}/submissions/uploads`, form, config);

export const postProjectSubmission = (
  projectId: string,
  form: FormData,
  config: RoknRequestConfig,
) => publicRequest.post(`projects/${projectId}/submissions`, form, config);
