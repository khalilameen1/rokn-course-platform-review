import {ACCOUNT_SESSION_CHANGED} from './accountSessionErrors';
import {createKeyedAsyncQueue} from '../utils/keyedAsyncQueue';
import {createSingleFlight} from '../utils/singleFlight';
import {
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
  type AccountSessionBoundary,
} from './accountStorage';
import type {
  ProjectSubmissionOutcome,
  ProjectSubmissionRetryOutcome,
  SubmissionSyncResult,
} from './projectSubmissionTypes';

export type ProjectSubmissionOperation = Readonly<{
  boundary: AccountSessionBoundary;
  generation: number;
}>;

let submissionFlights = createSingleFlight<SubmissionSyncResult>();
let foregroundFlights = createSingleFlight<ProjectSubmissionOutcome>();
let retryFlights = createSingleFlight<ProjectSubmissionRetryOutcome[]>();
let projectOperations = createKeyedAsyncQueue();
let runtimeGeneration = 0;

const operationKey = (operation: ProjectSubmissionOperation) =>
  `${operation.boundary.scope}:${operation.boundary.epoch}`;

const projectKey = (projectId: string, operation: ProjectSubmissionOperation) =>
  `${operationKey(operation)}:${projectId}`;

export const assertProjectSubmissionOwner = (
  operation: ProjectSubmissionOperation,
) => {
  if (operation.generation !== runtimeGeneration) {
    throw new Error(ACCOUNT_SESSION_CHANGED);
  }
  assertAccountSessionBoundary(operation.boundary);
};

export const beginProjectSubmissionOperation = async () => {
  const generation = runtimeGeneration;
  const boundary = await captureAccountSessionBoundary();
  const operation = {boundary, generation};
  assertProjectSubmissionOwner(operation);
  return operation;
};

export const runForegroundSubmission = (
  projectId: string,
  operation: ProjectSubmissionOperation,
  start: () => Promise<ProjectSubmissionOutcome>,
) => foregroundFlights(projectKey(projectId, operation), () => Promise.resolve().then(start));

export const runSubmissionSync = (
  clientSubmissionId: string,
  operation: ProjectSubmissionOperation,
  start: () => Promise<SubmissionSyncResult>,
) =>
  submissionFlights(
    `${operationKey(operation)}:${clientSubmissionId}`,
    () => Promise.resolve().then(start),
  );

export const runPendingSubmissionRetry = (
  operation: ProjectSubmissionOperation,
  start: () => Promise<ProjectSubmissionRetryOutcome[]>,
) => retryFlights(operationKey(operation), () => Promise.resolve().then(start));

/** Serialize replacement, upload and retry for one project and account. */
export const withProjectSubmissionLock = async <T>(
  projectId: string,
  operation: ProjectSubmissionOperation,
  task: () => Promise<T>,
): Promise<T> => {
  return projectOperations(projectKey(projectId, operation), async () => {
    assertProjectSubmissionOwner(operation);
    return task();
  });
};

export const quiesceProjectSubmissionOwnership = () => {
  runtimeGeneration += 1;
  submissionFlights = createSingleFlight<SubmissionSyncResult>();
  foregroundFlights = createSingleFlight<ProjectSubmissionOutcome>();
  retryFlights = createSingleFlight<ProjectSubmissionRetryOutcome[]>();
  projectOperations = createKeyedAsyncQueue();
};
