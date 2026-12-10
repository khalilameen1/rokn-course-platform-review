import type {PlaybackEvidenceContext} from '../../services/courseLearningApi';
import type {PlaybackRuntimeMetrics} from '../../components/VideoPlayer/playbackTelemetry';
import type {
  CourseLearningData,
  CourseReel,
} from '../../components/VideoPlayer/types';
import {
  courseReelStep,
  courseStepAfterReel,
} from '../../components/VideoPlayer/courseLearning/sequence';

/**
 * Locked projects intentionally arrive without their private
 * content. Once the preceding reel is accepted, refresh that one boundary
 * before opening it instead of displaying a locally-unlocked empty shell.
 */
export const reelCompletionNeedsLearningMapRefresh = (
  course: CourseLearningData,
  reel: CourseReel,
): boolean => {
  const next = courseStepAfterReel(course, reel)?.step;
  return next?.type === 'project';
};

export const buildPlaybackEvidence = (
  reel: Pick<CourseReel, 'playbackSessionId'>,
  runtime: PlaybackRuntimeMetrics | undefined,
  playbackRate: number,
): PlaybackEvidenceContext => ({
  playbackSessionId: reel.playbackSessionId,
  effectiveQuality: runtime?.effectiveQuality,
  effectiveBitrateKbps: runtime?.effectiveBitrateKbps,
  playbackRate,
  recoveryCount: runtime?.recoveryCount,
  bufferCount: runtime?.bufferCount,
  bufferDurationMs: runtime?.bufferDurationMs,
  startupLatencyMs: runtime?.startupLatencyMs,
  diagnostics: runtime?.diagnostics,
});

export const nextLearningTitle = (
  course: CourseLearningData,
  reel: CourseReel,
) => {
  const nextStep = courseStepAfterReel(course, reel)?.step;
  return nextStep?.type === 'reel'
    ? nextStep.reel.title
    : nextStep?.project.title;
};

/** Project access comes from the refreshed map after an acknowledged reel. */
export const markReelCompleted = (
  course: CourseLearningData,
  reel: CourseReel,
): CourseLearningData => {
  if (!courseReelStep(course, reel)) return course;
  const completed = {
    ...course,
    modules: course.modules.map(module =>
      module.id === reel.moduleId
        ? {
            ...module,
            reels: module.reels.map(candidate =>
              candidate.id === reel.id
                ? {...candidate, isCompleted: true}
                : candidate,
            ),
          }
        : module,
    ),
  };
  const successor = courseStepAfterReel(completed, reel);
  if (
    successor?.step.type !== 'reel' ||
    successor.step.reel.lockReason !== 'previous_section_incomplete'
  ) {
    return completed;
  }
  const successorId = successor.step.reel.id;
  return {
    ...completed,
    modules: completed.modules.map((module, index) =>
      index === successor.moduleIndex
        ? {
            ...module,
            isLocked: false,
            lockReason: undefined,
            reels: module.reels.map(candidate =>
              candidate.id === successorId
                ? {...candidate, isLocked: false, lockReason: undefined}
                : candidate,
            ),
          }
        : module,
    ),
  };
};
