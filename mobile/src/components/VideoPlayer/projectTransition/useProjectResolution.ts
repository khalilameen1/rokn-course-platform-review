import {useCallback, useEffect, useRef, useState} from 'react';

import {
  loadProjectResolution,
  requestProjectHumanReview,
  retryProjectReport,
  retryProjectReview,
  type ProjectSubmissionOutcome,
} from '../courseLearningApi';
import type {
  CourseProject,
  ProjectFeedbackThread,
  ProjectReportStatus,
  ProjectStatus,
} from '../types';
import {reviewFeedbackForStatus} from '../courseLearning/projectJourney';
import {
  captureAccountSessionBoundary,
  assertAccountSessionBoundary,
  type AccountSessionBoundary,
} from '../../../services/accountStorage';
import {
  usePreparationOwner,
  type PreparedMutationFlight,
} from '../../../hooks/usePreparationOwner';

type ProjectResolution = Awaited<ReturnType<typeof loadProjectResolution>>;

export type ProjectRuntimeContract = {
  canSubmit: boolean;
  canContinue: boolean;
  feedbackLevel: 'pass_only' | 'report' | 'enhanced';
  reportEnabled: boolean;
  replyEnabled: boolean;
  canRetryReport: boolean;
  reportRetryEndpoint?: string;
  canRetryReview: boolean;
  humanReviewRequested: boolean;
  humanReviewEndpoint?: string;
  reviewRetryEndpoint?: string;
  reviewFailureCategory?: string;
};

type ProjectResolutionState = {
  status: ProjectStatus;
  reportStatus: ProjectReportStatus;
  reviewFeedback?: string;
  feedbackThread?: ProjectFeedbackThread;
  contract: ProjectRuntimeContract;
};

type ContractSource = {
  canSubmit?: boolean;
  canContinue?: boolean;
  feedbackLevel?: 'pass_only' | 'report' | 'enhanced';
  reportEnabled?: boolean;
  replyEnabled?: boolean;
  canRetryReport?: boolean;
  reportRetryEndpoint?: string;
  canRetryReview?: boolean;
  humanReviewRequested?: boolean;
  humanReviewEndpoint?: string;
  reviewRetryEndpoint?: string;
  reviewFailureCategory?: string;
};

const runtimeContract = (source: ContractSource): ProjectRuntimeContract => ({
  // Missing access flags fail closed. The canonical API always sends them;
  // treating omission as permission made an incomplete payload actionable.
  canSubmit: source.canSubmit === true,
  canContinue: source.canContinue === true,
  feedbackLevel: source.feedbackLevel ?? 'pass_only',
  reportEnabled: source.reportEnabled === true,
  replyEnabled:
    source.feedbackLevel === 'enhanced' && source.replyEnabled === true,
  canRetryReport: source.canRetryReport === true,
  reportRetryEndpoint: source.reportRetryEndpoint,
  canRetryReview: source.canRetryReview === true,
  humanReviewRequested: source.humanReviewRequested === true,
  humanReviewEndpoint: source.humanReviewEndpoint,
  reviewRetryEndpoint: source.reviewRetryEndpoint,
  reviewFailureCategory: source.reviewFailureCategory,
});

const stateFromProject = (project: CourseProject): ProjectResolutionState => {
  const contract = runtimeContract(project);
  return {
    status: project.status,
    reportStatus:
      project.reportStatus ??
      (contract.reportEnabled ? 'not_requested' : 'not_included'),
    reviewFeedback: reviewFeedbackForStatus(
      project.status,
      project.reviewFeedback,
    ),
    feedbackThread: project.feedbackThread,
    contract,
  };
};

const stateFromResolution = (
  resolution: ProjectResolution,
): ProjectResolutionState => ({
  status: resolution.status,
  reportStatus: resolution.reportStatus,
  reviewFeedback: reviewFeedbackForStatus(
    resolution.status,
    resolution.reviewFeedback,
  ),
  feedbackThread: resolution.feedbackThread ?? undefined,
  contract: runtimeContract(resolution),
});

export const useProjectResolution = ({
  active,
  appIsActive,
  project,
  onReviewResolution,
}: {
  active: boolean;
  appIsActive: boolean;
  project: CourseProject;
  onReviewResolution?: (resolution: ProjectResolution) => void;
}) => {
  const activeProjectIdRef = useRef(project.id);
  activeProjectIdRef.current = project.id;
  const [resolution, setResolution] = useState<ProjectResolutionState>(() =>
    stateFromProject(project),
  );
  const seedSnapshotRef = useRef<{
    decision: string;
    state: ProjectResolutionState;
  } | null>(null);
  const [reportRetrying, setReportRetrying] = useState(false);
  const [reportRecovery, setReportRecovery] = useState<{
    projectId: string;
    boundary: AccountSessionBoundary;
  } | null>(null);
  const pendingReportRecovery =
    reportRecovery?.projectId === project.id ? reportRecovery : null;
  const retryFlightRef = useRef<PreparedMutationFlight | null>(null);
  const reportReadGenerationRef = useRef(0);
  const reviewFlightRef = useRef<PreparedMutationFlight | null>(null);
  const reviewReadOnlyRef = useRef(false);
  const [reviewRetrying, setReviewRetrying] = useState(false);
  const [reviewRecoveryRequired, setReviewRecoveryRequired] = useState(false);
  const [reviewRecoveryError, setReviewRecoveryError] = useState('');
  const pollJitterRef = useRef(0.82 + Math.random() * 0.3);
  const ownsVisit = usePreparationOwner(project.id, active && appIsActive);
  const lastReportVisitRef = useRef({projectId: project.id, ownsVisit});
  useEffect(() => {
    const report = retryFlightRef.current;
    if (report?.phase === 'preparing' && !report.ownsVisit()) {
      retryFlightRef.current = null;
      setReportRetrying(false);
    }
    const review = reviewFlightRef.current;
    if (review?.phase === 'preparing' && !review.ownsVisit()) {
      reviewFlightRef.current = null;
      setReviewRetrying(false);
    }
  }, [ownsVisit]);

  const ownsProject = useCallback(
    (projectId: string) => activeProjectIdRef.current === projectId,
    [],
  );

  const applyResolution = useCallback((next: ProjectResolution) => {
    setReportRecovery(null);
    setResolution(stateFromResolution(next));
  }, []);

  useEffect(() => {
    const next = stateFromProject(project);
    const {canContinue, ...decisionContract} = next.contract;
    const thread = next.feedbackThread;
    const decision = JSON.stringify([
      project.id,
      next.status,
      next.reportStatus,
      next.reviewFeedback,
      decisionContract,
      thread && [
        thread.id,
        thread.status,
        thread.feedbackLevel,
        thread.canReply,
      ],
    ]);
    const previous = seedSnapshotRef.current;
    seedSnapshotRef.current = {decision, state: next};
    // A remapped course summary can replace a full thread and unlock media
    // without changing the report decision. Neither retires its pending retry
    // nor overwrites a result already acknowledged by that retry.
    if (previous?.decision !== decision) {
      setResolution(next);
      retryFlightRef.current = null;
      setReportRetrying(false);
      return;
    }
    const continuationChanged =
      previous.state.contract.canContinue !== canContinue;
    const threadChanged =
      JSON.stringify(previous.state.feedbackThread) !== JSON.stringify(thread);
    if (!continuationChanged && !threadChanged) return;
    setResolution(current => {
      const useSeedThread =
        threadChanged &&
        current.status === next.status &&
        current.reportStatus === next.reportStatus;
      if (!continuationChanged && !useSeedThread) return current;
      return {
        ...current,
        feedbackThread: useSeedThread ? thread : current.feedbackThread,
        contract: continuationChanged
          ? {...current.contract, canContinue}
          : current.contract,
      };
    });
  }, [project]);

  useEffect(() => {
    setReportRecovery(null);
    reviewReadOnlyRef.current = false;
    setReviewRecoveryRequired(false);
    setReviewRecoveryError('');
    setReviewRetrying(false);
    return () => {
      retryFlightRef.current = null;
      reviewFlightRef.current = null;
    };
  }, [project.id]);

  useEffect(() => {
    if (
      !active ||
      !appIsActive ||
      resolution.status !== 'review_unavailable' ||
      resolution.contract.canRetryReview
    ) {
      return;
    }
    const projectId = project.id;
    let cancelled = false;
    let timer: ReturnType<typeof setTimeout> | undefined;
    let attempts = 0;
    const ownsRead = () => !cancelled && ownsProject(projectId);
    const schedule = () => {
      attempts += 1;
      timer = setTimeout(() => void refresh(), attempts < 6 ? 5000 : 30000);
    };
    const refresh = async () => {
      if (reviewFlightRef.current) {
        schedule();
        return;
      }
      try {
        const next = await loadProjectResolution(projectId);
        if (!ownsRead()) return;
        if (next.status !== 'review_unavailable') {
          // The refreshed course map, not this small resolution response,
          // owns the newly unlocked content and signed media.
          applyResolution({...next, canContinue: false});
          onReviewResolution?.(next);
          return;
        }
        applyResolution(next);
      } catch {}
      if (ownsRead()) schedule();
    };
    void refresh();
    return () => {
      cancelled = true;
      if (timer) clearTimeout(timer);
    };
  }, [
    active,
    appIsActive,
    applyResolution,
    onReviewResolution,
    ownsProject,
    project.id,
    resolution.contract.canRetryReview,
    resolution.status,
  ]);

  useEffect(() => {
    const projectId = project.id;
    const previousVisit = lastReportVisitRef.current;
    const returning =
      previousVisit.projectId === projectId &&
      previousVisit.ownsVisit !== ownsVisit;
    lastReportVisitRef.current = {projectId, ownsVisit};
    const queued = resolution.reportStatus === 'queued';
    const refreshFailure =
      resolution.reportStatus === 'failed' &&
      (returning || !resolution.contract.canRetryReport);
    if (
      !ownsVisit() ||
      retryFlightRef.current ||
      resolution.status !== 'passed' ||
      !resolution.contract.reportEnabled ||
      (!queued && !refreshFailure)
    ) {
      return;
    }

    const generation = reportReadGenerationRef.current;
    let cancelled = false;
    let timer: ReturnType<typeof setTimeout> | undefined;
    let attempts = 0;
    const ownsRead = () =>
      !cancelled &&
      ownsVisit() &&
      ownsProject(projectId) &&
      generation === reportReadGenerationRef.current;
    const schedule = (minimumMs: number) => {
      attempts += 1;
      const backoff =
        attempts > 30
          ? 30000
          : Math.min(
              12000,
              minimumMs * Math.pow(1.45, Math.min(8, attempts - 1)),
            );
      timer = setTimeout(
        () => void refresh(),
        Math.round(backoff * pollJitterRef.current),
      );
    };
    const refresh = async () => {
      if (!ownsRead()) return;
      try {
        const next = await loadProjectResolution(projectId);
        if (!ownsRead()) return;
        applyResolution(next);
        if (queued && next.reportStatus === 'queued') schedule(2200);
      } catch {
        if (queued && ownsRead()) schedule(3500);
      }
    };
    void refresh();
    return () => {
      cancelled = true;
      if (timer) clearTimeout(timer);
    };
  }, [
    applyResolution,
    ownsProject,
    ownsVisit,
    project.id,
    resolution.contract.canRetryReport,
    resolution.contract.reportEnabled,
    resolution.reportStatus,
    resolution.status,
  ]);

  const applySubmissionOutcome = useCallback(
    (outcome: ProjectSubmissionOutcome) => {
      if (!outcome.accepted) return;
      setResolution(current => ({
        ...current,
        status: outcome.submissionStatus,
        contract: {
          ...current.contract,
          canSubmit: outcome.submissionStatus === 'needs_changes',
          canContinue:
            outcome.submissionStatus === 'passed' && outcome.canContinue,
          canRetryReview: outcome.canRetryReview === true,
          humanReviewRequested: outcome.humanReviewRequested === true,
          humanReviewEndpoint: outcome.humanReviewEndpoint,
          reviewRetryEndpoint: outcome.reviewRetryEndpoint,
          reviewFailureCategory: outcome.reviewFailureCategory,
        },
        reportStatus:
          outcome.submissionStatus === 'passed' &&
          current.contract.reportEnabled
            ? 'queued'
            : outcome.submissionStatus === 'needs_changes'
            ? 'not_requested'
            : current.reportStatus,
        reviewFeedback: reviewFeedbackForStatus(
          outcome.submissionStatus,
          outcome.reviewFeedback,
        ),
      }));
    },
    [],
  );

  const retryReport = useCallback(async () => {
    const {canRetryReport, reportRetryEndpoint} = resolution.contract;
    if (
      !ownsVisit() ||
      !ownsProject(project.id) ||
      (!pendingReportRecovery && (!reportRetryEndpoint || !canRetryReport)) ||
      retryFlightRef.current
    ) {
      return;
    }
    const projectId = project.id;
    const flight: PreparedMutationFlight = {phase: 'preparing', ownsVisit};
    retryFlightRef.current = flight;
    // A return read started before this retry cannot publish over its result.
    reportReadGenerationRef.current += 1;
    const ownsFlight = () =>
      ownsProject(projectId) && retryFlightRef.current === flight;
    const ownsPreparation = () => ownsFlight() && flight.ownsVisit();
    setReportRetrying(true);
    let boundary: AccountSessionBoundary | undefined;
    try {
      boundary = await captureAccountSessionBoundary();
      if (!ownsPreparation()) return;
      if (pendingReportRecovery) {
        if (
          pendingReportRecovery.boundary.scope !== boundary.scope ||
          pendingReportRecovery.boundary.epoch !== boundary.epoch
        ) {
          setReportRecovery(null);
          return;
        }
      }
      assertAccountSessionBoundary(boundary);
      if (!ownsPreparation()) return;
      flight.phase = 'dispatched';
      const next = pendingReportRecovery
        ? await loadProjectResolution(projectId)
        : await retryProjectReport(reportRetryEndpoint!);
      assertAccountSessionBoundary(boundary);
      // Only the committed retry response starts polling. Reading while the
      // POST is still pending can return the previous failure and stop it.
      if (ownsFlight()) applyResolution(next);
    } catch {
      if (
        pendingReportRecovery ||
        !boundary ||
        !ownsFlight() ||
        flight.phase !== 'dispatched'
      ) return;
      try {
        assertAccountSessionBoundary(boundary);
        const next = await loadProjectResolution(projectId);
        assertAccountSessionBoundary(boundary);
        if (ownsFlight()) applyResolution(next);
      } catch {
        if (!ownsFlight()) return;
        try {
          assertAccountSessionBoundary(boundary);
        } catch {
          return;
        }
        // The retry may already be queued. Until we read its state, the
        // learner's next action checks the report instead of posting again.
        setReportRecovery({projectId, boundary});
      }
    } finally {
      if (ownsFlight()) {
        retryFlightRef.current = null;
        setReportRetrying(false);
      }
    }
  }, [
    applyResolution,
    ownsProject,
    ownsVisit,
    pendingReportRecovery,
    project.id,
    resolution.contract,
  ]);

  const updateReview = useCallback(async (action: 'retry' | 'human') => {
    const {canRetryReview, reviewRetryEndpoint, humanReviewEndpoint} =
      resolution.contract;
    const readOnly = reviewReadOnlyRef.current;
    const endpoint = action === 'human' ? humanReviewEndpoint : reviewRetryEndpoint;
    if (
      !ownsVisit() ||
      !ownsProject(project.id) ||
      reviewFlightRef.current ||
      (!readOnly &&
        (!endpoint ||
          (action === 'retry' &&
            (!canRetryReview || resolution.status !== 'review_unavailable')) ||
          (action === 'human' &&
            !['review_unavailable', 'needs_changes'].includes(resolution.status))))
    )
      return;
    const projectId = project.id;
    const flight: PreparedMutationFlight = {phase: 'preparing', ownsVisit};
    reviewFlightRef.current = flight;
    const ownsFlight = () =>
      ownsProject(projectId) && reviewFlightRef.current === flight;
    const ownsPreparation = () => ownsFlight() && flight.ownsVisit();
    setReviewRetrying(true);
    setReviewRecoveryError('');
    const apply = (next: ProjectResolution) => {
      if (!ownsFlight()) return;
      reviewReadOnlyRef.current = false;
      setReviewRecoveryRequired(false);
      // A pass needs the course's fresh media entitlement before continuing.
      applyResolution({...next, canContinue: false});
      onReviewResolution?.(next);
    };
    let boundary: AccountSessionBoundary | undefined;
    try {
      boundary = await captureAccountSessionBoundary();
      assertAccountSessionBoundary(boundary);
      if (!ownsPreparation()) return;
      flight.phase = 'dispatched';
      const next = readOnly
        ? await loadProjectResolution(projectId)
        : action === 'human'
        ? await requestProjectHumanReview(endpoint!)
        : await retryProjectReview(endpoint!);
      assertAccountSessionBoundary(boundary);
      apply(next);
    } catch {
      // A timed-out POST may already be queued. Read the existing submission;
      // never turn an uncertain retry into a second review request.
      try {
        if (!boundary || !ownsFlight() || flight.phase !== 'dispatched') return;
        assertAccountSessionBoundary(boundary);
        const next = await loadProjectResolution(projectId);
        assertAccountSessionBoundary(boundary);
        apply(next);
        if (ownsFlight() && action === 'human' && next.humanReviewEndpoint) {
          setReviewRecoveryError('تعذّر إرسال طلب المراجعة  حاول مرة أخرى');
        }
      } catch {
        if (ownsFlight()) {
          reviewReadOnlyRef.current = true;
          setReviewRecoveryRequired(true);
          setReviewRecoveryError('تعذّر تحديث حالة المراجعة  تسليمك محفوظ');
        }
      }
    } finally {
      if (ownsFlight()) {
        reviewFlightRef.current = null;
        setReviewRetrying(false);
      }
    }
  }, [
    applyResolution,
    onReviewResolution,
    ownsProject,
    ownsVisit,
    project.id,
    resolution.contract,
    resolution.status,
  ]);

  const retryReview = useCallback(() => updateReview('retry'), [updateReview]);
  const requestHumanReview = useCallback(() => updateReview('human'), [updateReview]);

  return {
    ...resolution,
    applySubmissionOutcome,
    reportRetryAvailable:
      resolution.contract.canRetryReport &&
      Boolean(resolution.contract.reportRetryEndpoint),
    reportRecoveryRequired: pendingReportRecovery !== null,
    reportRetrying,
    retryReport,
    reviewRetryAvailable:
      resolution.contract.canRetryReview &&
      Boolean(resolution.contract.reviewRetryEndpoint),
    reviewRetrying,
    reviewRecoveryRequired,
    reviewRecoveryError,
    retryReview,
    requestHumanReview,
  };
};
