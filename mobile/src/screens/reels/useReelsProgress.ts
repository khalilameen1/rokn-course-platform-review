import {playbackConfirmsSection} from '../../components/VideoPlayer/courseLearning/playbackSession';
import {createSingleFlight} from '../../utils/singleFlight';
import {trackProductEvent} from '../../services/productAnalytics';
import {
  useCallback,
  useEffect,
  useState,
  useRef,
  type Dispatch,
  type MutableRefObject,
  type SetStateAction,
} from 'react';
import {
  flushPendingPlaybackPositions,
  markSectionComplete,
  savePlaybackPosition,
} from '../../services/courseLearningApi';
import type {PlaybackRuntimeMetrics} from '../../components/VideoPlayer/playbackTelemetry';
import type {
  CourseFeedItem,
  CourseLearningData,
  CourseReel,
} from '../../components/VideoPlayer/types';
import {scheduleNextLearningReminder} from '../../services/smartReminders';
import {
  buildPlaybackEvidence,
  markReelCompleted,
  nextLearningTitle,
  reelCompletionNeedsLearningMapRefresh,
} from './progress';

type ReelsProgressRefs = {
  completionSent: MutableRefObject<Set<string>>;
  feedLength: MutableRefObject<number>;
  lastPersisted: MutableRefObject<Record<string, number>>;
  ownerGeneration: MutableRefObject<number>;
  playbackDurations: MutableRefObject<Record<string, number>>;
  playbackRuntime: MutableRefObject<Record<string, PlaybackRuntimeMetrics>>;
  positions: MutableRefObject<Record<string, number>>;
};

export const useReelsProgress = ({
  autoplay,
  course,
  currentIndex,
  feedItems,
  maybeOfferReminders,
  playbackSpeed,
  previewMode,
  refs,
  refreshAfterSectionCompletion,
  scrollToIndex,
  setChatVisible,
  setCourse,
  setPreviewGateVisible,
}: {
  autoplay: boolean;
  course: CourseLearningData | null;
  currentIndex: number;
  feedItems: CourseFeedItem[];
  maybeOfferReminders: () => void;
  playbackSpeed: number;
  previewMode: boolean;
  refs: ReelsProgressRefs;
  refreshAfterSectionCompletion: (targetIndex: number) => Promise<boolean>;
  scrollToIndex: (index: number, animated?: boolean) => void;
  setChatVisible: Dispatch<SetStateAction<boolean>>;
  setCourse: Dispatch<SetStateAction<CourseLearningData | null>>;
  setPreviewGateVisible: Dispatch<SetStateAction<boolean>>;
}) => {
  const renderOwnerGeneration = refs.ownerGeneration.current;
  const activeContextRef = useRef({courseId: '', feedKey: ''});
  const completedPreview = useRef<string | null>(null);
  const completionFlightsRef = useRef(createSingleFlight<boolean>());
  activeContextRef.current = {
    courseId: course?.id || '',
    feedKey: feedItems[currentIndex]?.key || '',
  };

  const ownsCourse = useCallback(
    (courseId: string) =>
      refs.ownerGeneration.current === renderOwnerGeneration &&
      activeContextRef.current.courseId === courseId,
    [refs.ownerGeneration, renderOwnerGeneration],
  );
  const ownsActiveReel = useCallback(
    (courseId: string, reel: CourseReel) =>
      ownsCourse(courseId) &&
      activeContextRef.current.feedKey === `reel-${reel.id}`,
    [ownsCourse],
  );

  const [awaitingNext, setAwaitingNext] = useState<{
    courseId: string;
    reel: CourseReel;
    owner: number;
  } | null>(null);
  useEffect(() => {
    if (!awaitingNext) return;
    if (
      awaitingNext.owner === renderOwnerGeneration &&
      autoplay &&
      ownsActiveReel(awaitingNext.courseId, awaitingNext.reel)
    ) {
      const next = feedItems[currentIndex + 1];
      if (next?.type === 'reel' && !next.reel.isLocked)
        scrollToIndex(currentIndex + 1);
    }
    setAwaitingNext(null);
  }, [
    awaitingNext,
    autoplay,
    currentIndex,
    feedItems,
    ownsActiveReel,
    renderOwnerGeneration,
    scrollToIndex,
  ]);

  const updateReelCompletion = useCallback(
    (courseId: string, reel: CourseReel) => {
      setCourse(current =>
        current?.id === courseId
          ? markReelCompleted(
              current,
              reel,
              !reelCompletionNeedsLearningMapRefresh(current, reel),
            )
          : current,
      );
    },
    [setCourse],
  );

  const confirmReelCompletion = useCallback(
    (reel: CourseReel, evidenceSave: Promise<void>): Promise<boolean> => {
      if (!course) return Promise.resolve(false);
      const courseId = course.id;
      const flightKey = `${renderOwnerGeneration}:${courseId}:${reel.sectionId}`;
      return completionFlightsRef.current(flightKey, async () => {
        try {
          await evidenceSave;
          if (!ownsCourse(courseId)) return false;
          await flushPendingPlaybackPositions();
          if (!ownsCourse(courseId)) return false;
          const completed = await markSectionComplete(
            courseId,
            reel.sectionId,
            boundary =>
              playbackConfirmsSection(
                reel.playbackSessionId,
                boundary,
                courseId,
                reel.sectionId,
              ),
          );
          if (!ownsCourse(courseId)) return false;
          if (!completed) {
            refs.completionSent.current.delete(reel.sectionId);
            return false;
          }
          updateReelCompletion(courseId, reel);
          return true;
        } catch {
          refs.completionSent.current.delete(reel.sectionId);
          return false;
        }
      });
    },
    [
      course,
      ownsCourse,
      refs.completionSent,
      renderOwnerGeneration,
      updateReelCompletion,
    ],
  );

  const updateReminder = useCallback(
    (currentCourse: CourseLearningData, reel: CourseReel) => {
      const index = feedItems.findIndex(
        item => item.type === 'reel' && item.reel.id === reel.id,
      );
      if (index < 0) return;
      const next = feedItems[index + 1];
      const preview = next?.type === 'reel' ? next.reel : undefined;
      const title = previewMode
        ? preview?.title
        : nextLearningTitle(currentCourse, reel);
      if (!title && !previewMode) return;
      void scheduleNextLearningReminder({
        courseId: currentCourse.id,
        courseTitle: currentCourse.title,
        nextReelTitle: title,
        lessonId: previewMode ? preview?.lessonId : undefined,
        finishedPreview: previewMode && !preview,
      }).catch(() => undefined);
    },
    [feedItems, previewMode],
  );

  const persistProgress = useCallback(
    (reel: CourseReel, currentTime: number, duration: number) => {
      if (!course || !ownsCourse(course.id)) return;
      refs.positions.current[`${course.id}:${reel.id}`] = currentTime;
      if (duration > 0) refs.playbackDurations.current[reel.id] = duration;
      const runtime = refs.playbackRuntime.current[reel.id];
      const hasSavedSample = Object.prototype.hasOwnProperty.call(
        refs.lastPersisted.current,
        reel.id,
      );
      const lastSaved = refs.lastPersisted.current[reel.id] || 0;
      const reachedCompletion = duration > 0 && currentTime / duration >= 0.95;
      const needsCompletion =
        reachedCompletion && !refs.completionSent.current.has(reel.sectionId);
      const evidence = buildPlaybackEvidence(reel, runtime, playbackSpeed);
      let progressSave: Promise<void> | null = null;
      if (
        !hasSavedSample ||
        Math.abs(currentTime - lastSaved) >= 15 ||
        needsCompletion
      ) {
        refs.lastPersisted.current[reel.id] = currentTime;
        progressSave = savePlaybackPosition(
          course.id,
          reel.id,
          currentTime,
          reel.lessonId,
          duration,
          reachedCompletion,
          evidence,
        );
        if (!reachedCompletion) progressSave.catch(() => undefined);
      }
      if (needsCompletion) {
        refs.completionSent.current.add(reel.sectionId);
        const finalEvidenceSave =
          progressSave ??
          savePlaybackPosition(
            course.id,
            reel.id,
            currentTime,
            reel.lessonId,
            duration,
            true,
            evidence,
          );
        const completeLocally = previewMode;
        if (completeLocally) {
          updateReelCompletion(course.id, reel);
        }
        void confirmReelCompletion(reel, finalEvidenceSave).then(completed => {
          if (!completed && !completeLocally) return;
          if (!ownsActiveReel(course.id, reel)) return;
          updateReminder(course, reel);
        });
      }
    },
    [
      course,
      updateReminder,
      ownsActiveReel,
      ownsCourse,
      playbackSpeed,
      previewMode,
      refs,
      confirmReelCompletion,
      updateReelCompletion,
    ],
  );

  const completeAndAdvance = useCallback(
    (reel: CourseReel) => {
      if (!course || !ownsCourse(course.id)) return;
      const completeLocally = previewMode;
      const nextItem = feedItems[currentIndex + 1];
      // Moving to an already-accessible reel needs no new completion grant.
      // Keep recording/confirming progress, but do not hold autoplay behind
      // that acknowledgement. Projects and newly locked steps still wait.
      const canAdvanceWithoutConfirmation =
        completeLocally ||
        (nextItem?.type === 'reel' && !nextItem.reel.isLocked);
      if (completeLocally) {
        updateReelCompletion(course.id, reel);
      }
      const advance = async () => {
        if (!ownsActiveReel(course.id, reel)) return;
        const isLastPreviewReel =
          previewMode && currentIndex >= refs.feedLength.current - 1;
        updateReminder(course, reel);
        if (isLastPreviewReel) {
          const previewKey = JSON.stringify([
            renderOwnerGeneration,
            course.id,
            reel.id,
          ]);
          if (completedPreview.current !== previewKey) {
            completedPreview.current = previewKey;
            void trackProductEvent({
              event_name: 'sample_completed',
              screen_key: 'player',
              course_id: course.id,
            });
          }
          setChatVisible(false);
          setPreviewGateVisible(true);
          return;
        }
        if (
          !previewMode &&
          reelCompletionNeedsLearningMapRefresh(course, reel)
        ) {
          // The fresh contract owns project requirements, report tier and the
          // newly-opened gate. On failure, stay on the completed reel so the
          // learner never lands on an empty or incorrectly locked transition.
          // Autoplay controls reel-to-reel motion. A crossing project is the
          // next authored step itself, so it must open after completion even
          // when automatic video playback is disabled.
          await refreshAfterSectionCompletion(currentIndex + 1);
          return;
        }
        // Optional consent belongs only to an ordinary reel boundary, never
        // the last preview, course end or an authored project transition.
        if (nextItem?.type === 'reel' && !nextItem.reel.isLocked) {
          maybeOfferReminders();
        }
        if (autoplay && ownsActiveReel(course.id, reel)) {
          if (nextItem?.type === 'reel' && !nextItem.reel.isLocked)
            scrollToIndex(currentIndex + 1);
          else if (!previewMode && nextLearningTitle(course, reel)) {
            // A gated successor enters the pager only after the completion state commits.
            setAwaitingNext({
              courseId: course.id,
              reel,
              owner: renderOwnerGeneration,
            });
          }
        }
      };
      if (!refs.completionSent.current.has(reel.sectionId)) {
        refs.completionSent.current.add(reel.sectionId);
        const position = Math.max(
          0,
          refs.positions.current[`${course.id}:${reel.id}`] || 0,
        );
        const duration = Math.max(position, reel.durationSeconds || 0);
        const runtime = refs.playbackRuntime.current[reel.id];
        const evidenceSave = savePlaybackPosition(
          course.id,
          reel.id,
          position,
          reel.lessonId,
          duration || undefined,
          true,
          buildPlaybackEvidence(reel, runtime, playbackSpeed),
        );
        const confirmation = confirmReelCompletion(reel, evidenceSave);
        if (canAdvanceWithoutConfirmation) {
          void advance();
        } else {
          void confirmation.then(completed => {
            if (completed) void advance();
          });
        }
        return;
      }
      if (canAdvanceWithoutConfirmation || reel.isCompleted) {
        void advance();
        return;
      }
      // persistProgress may have crossed the completion threshold immediately
      // before the native onEnd callback. Join that same request instead of
      // dropping autoplay merely because the server is still confirming it.
      void confirmReelCompletion(reel, Promise.resolve()).then(completed => {
        if (completed) void advance();
      });
    },
    [
      renderOwnerGeneration,
      autoplay,
      course,
      confirmReelCompletion,
      currentIndex,
      feedItems,
      maybeOfferReminders,
      updateReminder,
      ownsActiveReel,
      ownsCourse,
      playbackSpeed,
      previewMode,
      refs,
      refreshAfterSectionCompletion,
      scrollToIndex,
      setChatVisible,
      setPreviewGateVisible,
      updateReelCompletion,
    ],
  );

  return {completeAndAdvance, persistProgress};
};
