import {useCallback, useEffect, useRef} from 'react';
import type {Dispatch, MutableRefObject, SetStateAction} from 'react';
import {
  getLocalLearningState,
  loadCourseLearningData,
} from '../../services/courseLearningApi';
import type {CourseLearningData} from '../../components/VideoPlayer/types';
import {buildAccessibleFeed} from './presentation';
import {useAppForegroundState} from '../../hooks/useAppActiveState';
import {
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
} from '../../services/accountStorage';
import {
  emptyLocalLearningState,
  overlayLocalLearningState,
} from '../../services/learningPlayerState';
import {settleWithin} from '../../utils/settleWithin';
import {
  loadProjectResolution,
  retryPendingProjectSubmissions,
  subscribeProjectSubmissionRecovery,
  type ProjectSubmissionRetryOutcome,
  watchProjectResolution,
  type ProjectResolution,
} from '../../components/VideoPlayer/courseLearning/projects';

type ProjectReviewRefs = {
  loadedCourse: MutableRefObject<CourseLearningData | null>;
  mounted: MutableRefObject<boolean>;
  ownerGeneration: MutableRefObject<number>;
  reviewWatcher: MutableRefObject<number>;
  watchedProject: MutableRefObject<string | null>;
};

export const useProjectReview = ({
  active,
  course,
  previewMode,
  refs,
  setCourse,
}: {
  active: boolean;
  course: CourseLearningData | null;
  previewMode: boolean;
  refs: ProjectReviewRefs;
  setCourse: Dispatch<SetStateAction<CourseLearningData | null>>;
}) => {
  const appIsActive = useAppForegroundState();
  const reviewActive = active && appIsActive;
  const pendingMapRefreshRef = useRef<string | null>(null);
  const mapRefreshSequenceRef = useRef(0);
  const stopReviewRef = useRef<(() => void) | undefined>(undefined);
  const courseProjectIds =
    course?.modules
      .flatMap(module => module.projects || [])
      .map(project => project.id) || [];
  const courseProjectKey = courseProjectIds.join(':');
  const recoveryCourseId = course?.id;

  useEffect(() => {
    pendingMapRefreshRef.current = null;
  }, [course?.id, courseProjectKey]);

  const publishReviewResolution = useCallback(
    (projectId: string, resolution: ProjectResolution) => {
      if (!refs.mounted.current || refs.loadedCourse.current?.id !== course?.id)
        return;
      setCourse(current =>
        !current || current.id !== course?.id
          ? current
          : {
              ...current,
              modules: current.modules.map(module => ({
                ...module,
                projects: module.projects?.map(project =>
                  project.id !== projectId
                    ? project
                    : {
                        ...project,
                        ...resolution,
                        feedbackThread: resolution.feedbackThread ?? undefined,
                        canContinue: false,
                      },
                ),
              })),
            },
      );
    },
    [course?.id, refs, setCourse],
  );

  const refreshProjectState = useCallback(
    async (projectId: string) => {
      const activeCourseId = course?.id;
      const ownerGeneration = refs.ownerGeneration.current;
      if (!activeCourseId) return null;
      const refreshSequence = ++mapRefreshSequenceRef.current;
      try {
        const boundary = await captureAccountSessionBoundary();
        const isCurrent = () => {
          if (
            !refs.mounted.current ||
            mapRefreshSequenceRef.current !== refreshSequence ||
            refs.ownerGeneration.current !== ownerGeneration ||
            refs.loadedCourse.current?.id !== activeCourseId
          ) {
            return false;
          }
          try {
            assertAccountSessionBoundary(boundary);
            return true;
          } catch {
            return false;
          }
        };
        if (!isCurrent()) return null;
        // Match course entry: one optional cache read, concurrent with the
        // server map and bounded by the same short local-display budget.
        const localStateFlight = settleWithin(
          getLocalLearningState(undefined, boundary),
          emptyLocalLearningState(),
          250,
        );
        const result = await loadCourseLearningData(activeCourseId, {
          reconcilePending: false,
        });
        if (!isCurrent()) return null;
        const localState = await localStateFlight;
        if (!isCurrent()) return null;
        const refreshed = overlayLocalLearningState(result.course, localState);
        const project = refreshed.modules
          .flatMap(module => module.projects || [])
          .find(item => item?.id === projectId);
        // Publication can replace or remove this project after its decision.
        // The guarded current course map still owns progression; never retain
        // an archived map solely because its old project ID disappeared.
        pendingMapRefreshRef.current = null;
        setCourse(refreshed);
        if (!project) return null;
        const refreshedFeed = buildAccessibleFeed(refreshed);
        const projectFeedIndex = refreshedFeed.findIndex(
          item => item.type === 'project' && item.project.id === projectId,
        );
        return {
          status: project.status,
          canContinue:
            projectFeedIndex >= 0 &&
            projectFeedIndex < refreshedFeed.length - 1,
        };
      } catch {
        return null;
      }
    },
    [course?.id, refs, setCourse],
  );

  const watchProjectUntilResolved = useCallback(
    (projectId: string) => {
      if (!reviewActive) return;
      if (
        !refs.loadedCourse.current?.modules.some(module =>
          module.projects?.some(project => project.id === projectId),
        )
      )
        return;
      if (refs.watchedProject.current === projectId) return;
      stopReviewRef.current?.();
      refs.watchedProject.current = projectId;
      const watcher = ++refs.reviewWatcher.current;
      const ownsWatcher = () =>
        reviewActive &&
        refs.mounted.current &&
        refs.reviewWatcher.current === watcher;
      stopReviewRef.current = watchProjectResolution({
        projectId,
        resolve: async currentProjectId => {
          const resolution = await loadProjectResolution(currentProjectId);
          if (!ownsWatcher()) return null;
          if (resolution.status === 'review_unavailable') {
            pendingMapRefreshRef.current = null;
            publishReviewResolution(currentProjectId, resolution);
            return {status: resolution.status, canContinue: false};
          }
          if (
            resolution.status !== 'passed' &&
            resolution.status !== 'needs_changes'
          ) {
            return {status: resolution.status, canContinue: false};
          }
          // Reload the larger course contract only once after the decision so
          // its newly unlocked manifests and map state arrive together.
          const refreshed = await refreshProjectState(currentProjectId);
          if (!ownsWatcher()) return null;
          if (refreshed) return refreshed;

          // Knowing the decision is not enough to advance: the course payload
          // owns the newly unlocked section and its signed-media entitlement.
          // Report this poll as still evaluating so the watcher keeps trying
          // after a transient map failure instead of freezing forever on the
          // old project card.
          pendingMapRefreshRef.current = currentProjectId;
          return {status: 'evaluating' as const, canContinue: false};
        },
        isActive: ownsWatcher,
        initialDelayMs: 2500,
        onExhausted: () => {
          if (refs.reviewWatcher.current === watcher) {
            refs.watchedProject.current = null;
          }
        },
        onResolution: refreshed => {
          if (
            refreshed.status === 'passed' ||
            refreshed.status === 'review_unavailable' ||
            refreshed.status === 'needs_changes'
          ) {
            refs.watchedProject.current = null;
          }
        },
      });
    },
    [publishReviewResolution, refreshProjectState, refs, reviewActive],
  );

  const applyReviewResolution = useCallback(
    (projectId: string, resolution: ProjectResolution) => {
      publishReviewResolution(projectId, resolution);
      if (
        resolution.status === 'passed' ||
        resolution.status === 'needs_changes'
      ) {
        const generation = refs.ownerGeneration.current;
        void refreshProjectState(projectId).then(result => {
          if (
            !result &&
            generation === refs.ownerGeneration.current &&
            refs.mounted.current
          )
            watchProjectUntilResolved(projectId);
        });
      } else if (resolution.status !== 'review_unavailable') {
        watchProjectUntilResolved(projectId);
      }
    },
    [
      publishReviewResolution,
      refreshProjectState,
      refs,
      watchProjectUntilResolved,
    ],
  );

  useEffect(() => {
    return () => {
      stopReviewRef.current?.();
      stopReviewRef.current = undefined;
      mapRefreshSequenceRef.current += 1;
      refs.reviewWatcher.current += 1;
      refs.watchedProject.current = null;
    };
  }, [course?.id, courseProjectKey, refs, reviewActive]);

  useEffect(() => {
    if (!course || previewMode || !reviewActive) return;
    const pendingProjectId = pendingMapRefreshRef.current;
    const reviewingProject = pendingProjectId
      ? course.modules
          .flatMap(module => module.projects || [])
          .find(project => project?.id === pendingProjectId)
      : course.modules
          .flatMap(module => module.projects || [])
          .find(project => project?.status === 'evaluating');
    if (reviewingProject) watchProjectUntilResolved(reviewingProject.id);
  }, [course, previewMode, reviewActive, watchProjectUntilResolved]);

  useEffect(() => {
    if (!recoveryCourseId || previewMode || !reviewActive) return;
    const courseId = recoveryCourseId;
    const projectIds = new Set(courseProjectKey.split(':').filter(Boolean));
    let activeOwner = true;
    const refreshingProjects = new Set<string>();
    const applyRecovered = (
      outcomes: readonly ProjectSubmissionRetryOutcome[],
    ) => {
      if (!activeOwner || refs.loadedCourse.current?.id !== courseId) return;
      const recovered = outcomes.filter(
        outcome =>
          outcome.accepted &&
          outcome.submissionStatus !== 'draft' &&
          projectIds.has(outcome.projectId),
      );
      if (!recovered.length) return;

      recovered.forEach(outcome => {
        if (refreshingProjects.has(outcome.projectId)) return;
        refreshingProjects.add(outcome.projectId);
        // Recovery is only a freshness signal. The server map remains the
        // sole decision for pass/retry and for unlocking the next section.
        void refreshProjectState(outcome.projectId)
          .then(refreshed => {
            if (!refreshed && activeOwner) {
              watchProjectUntilResolved(outcome.projectId);
            }
          })
          .finally(() => refreshingProjects.delete(outcome.projectId));
      });
    };

    let unsubscribe: () => void = () => undefined;
    void captureAccountSessionBoundary()
      .then(boundary => {
        if (!activeOwner) return;
        unsubscribe = subscribeProjectSubmissionRecovery(
          applyRecovered,
          boundary,
        );
        // Joins the startup flight when one exists. The course stays
        // interactive; its owner receives the durable result above.
        return retryPendingProjectSubmissions();
      })
      .catch(() => undefined);
    return () => {
      activeOwner = false;
      unsubscribe();
    };
  }, [
    recoveryCourseId,
    courseProjectKey,
    previewMode,
    refs.loadedCourse,
    refreshProjectState,
    reviewActive,
    watchProjectUntilResolved,
  ]);

  return {
    refreshProjectState,
    watchProjectUntilResolved,
    applyReviewResolution,
  };
};
