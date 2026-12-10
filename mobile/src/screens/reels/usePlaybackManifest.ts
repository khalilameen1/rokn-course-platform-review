import type {createSingleFlight} from '../../utils/singleFlight';
import {useCallback} from 'react';
import type {Dispatch, MutableRefObject, SetStateAction} from 'react';
import {openPlaybackSession} from '../../services/courseLearningApi';
import type {
  CourseLearningData,
  CourseReel,
} from '../../components/VideoPlayer/types';
import {
  applyPlaybackManifest,
  disableLessonPlayback,
  playbackFeatureErrorCode,
  playbackManifestHttpStatus,
} from './playbackCourseState';
import {learnerCopy} from '../../constants/learnerCopy';

type PlaybackManifestRefs = {
  activeReel: MutableRefObject<CourseReel | undefined>;
  course: MutableRefObject<CourseLearningData | null>;
  flights: MutableRefObject<ReturnType<typeof createSingleFlight<void>>>;
  mounted: MutableRefObject<boolean>;
  ownerGeneration: MutableRefObject<number>;
  playbackActive: MutableRefObject<boolean>;
  retries: MutableRefObject<Record<string, number>>;
  revisionReloadPending: MutableRefObject<boolean>;
  versions: MutableRefObject<Record<string, number>>;
};

const MAX_AUTOMATIC_MANIFEST_RETRIES = 3;

export const usePlaybackManifest = ({
  closeReplacedSession,
  courseId,
  dataSaver,
  onCourseAccessLost,
  onCourseRevisionChanged,
  playbackPreferencesReady,
  refs,
  scheduleDelayedAction,
  serverSession,
  setConnectionNote,
  setCourse,
  setManifestRefreshNonce,
}: {
  closeReplacedSession: (reel: CourseReel, sessionId: string) => void;
  courseId?: string;
  dataSaver: boolean;
  onCourseAccessLost?: () => void;
  onCourseRevisionChanged: () => void;
  playbackPreferencesReady: boolean;
  refs: PlaybackManifestRefs;
  scheduleDelayedAction: (action: () => void, delayMs: number) => void;
  serverSession: boolean | null;
  setConnectionNote: Dispatch<SetStateAction<string>>;
  setCourse: Dispatch<SetStateAction<CourseLearningData | null>>;
  setManifestRefreshNonce: Dispatch<SetStateAction<number>>;
}) => {
  const ownerGeneration = refs.ownerGeneration.current;

  return useCallback(
    (
      reel: CourseReel,
      expectedSessionId?: string,
      reuseExpectedSession = true,
    ) => {
      const ownsCourse = () =>
        refs.mounted.current &&
        refs.ownerGeneration.current === ownerGeneration &&
        courseId !== undefined &&
        refs.course.current?.id === courseId;
      if (!ownsCourse()) return;

      if (refs.revisionReloadPending.current) {
        onCourseRevisionChanged();
        return;
      }
      if (!serverSession || !playbackPreferencesReady) {
        return;
      }
      const lessonId = reel.lessonId;
      const ownsLesson = () => refs.activeReel.current?.lessonId === lessonId;
      const ownsVisibleLesson = () => refs.playbackActive.current && ownsLesson();
      // A lesson has one manifest owner. Preference changes or player recovery
      // may ask for the same lesson during the existing request; joining that
      // flight is cheaper and prevents the later request from invalidating a
      // perfectly usable signed response from the earlier one.
      const flightKey = `${ownerGeneration}:${lessonId}`;
      return refs.flights.current(flightKey, () => {
        const requestVersion = (refs.versions.current[lessonId] || 0) + 1;
        refs.versions.current[lessonId] = requestVersion;
        const ownsRequest = () =>
          ownsCourse() && refs.versions.current[lessonId] === requestVersion;
        const updateCourse = (
          update: (
            previous: CourseLearningData | null,
          ) => CourseLearningData | null,
        ) =>
          setCourse(previous => (ownsRequest() ? update(previous) : previous));

        const scheduleAutomaticRetry = (delayMs: number) => {
          if (!ownsLesson()) return false;
          const attempts = refs.retries.current[lessonId] || 0;
          if (attempts >= MAX_AUTOMATIC_MANIFEST_RETRIES) return false;
          scheduleDelayedAction(() => {
            if (!ownsRequest() || !ownsVisibleLesson()) return;
            const currentAttempts = refs.retries.current[lessonId] || 0;
            if (currentAttempts >= MAX_AUTOMATIC_MANIFEST_RETRIES) return;
            refs.retries.current[lessonId] = currentAttempts + 1;
            setManifestRefreshNonce(value =>
              ownsRequest() ? value + 1 : value,
            );
          }, delayMs);
          return true;
        };
        return openPlaybackSession(lessonId, {
          dataSaver,
          maxBitrateKbps: dataSaver ? 750 : undefined,
          playbackSessionId: reuseExpectedSession
            ? expectedSessionId
            : undefined,
        })
          .then(manifest => {
            if (!ownsRequest()) return;
            if (!manifest) {
              const scheduled = scheduleAutomaticRetry(10_000);
              if (ownsVisibleLesson()) {
                setConnectionNote(
                  scheduled
                    ? 'تعذّر تجديد رابط الفيديو\nسنحاول مرة أخرى'
                    : `تعذّر تجديد رابط الفيديو\n${learnerCopy.retry}`,
                );
              }
              return;
            }

            delete refs.retries.current[lessonId];

            if (
              expectedSessionId &&
              expectedSessionId !== manifest.playbackSessionId
            ) {
              closeReplacedSession(reel, expectedSessionId);
            }

            if (ownsVisibleLesson()) {
              setConnectionNote('');
            }
            updateCourse(previous =>
              applyPlaybackManifest(previous, {
                courseId,
                lessonId,
                expectedSessionId,
                manifest,
                revision: requestVersion,
              }),
            );
          })
          .catch((error: unknown) => {
            if (!ownsRequest()) return;
            const code = playbackFeatureErrorCode(error).toLowerCase();
            const status = playbackManifestHttpStatus(error);
            if (code === 'course_revision_changed') {
              onCourseRevisionChanged();
              return;
            }
            if (
              code === 'feature_temporarily_unavailable' ||
              code === 'feature_playback_disabled'
            ) {
              if (ownsVisibleLesson()) {
                setConnectionNote('تشغيل الفيديو متوقف مؤقتًا للصيانة');
              }
              return;
            }
            if (code === 'course_purchase_required') {
              if (onCourseAccessLost) {
                onCourseAccessLost();
                return;
              }
              if (ownsVisibleLesson()) {
                setConnectionNote('اختر فئة الكورس لتشغيل هذا المقطع');
              }
              updateCourse(previous =>
                disableLessonPlayback(
                  previous,
                  courseId,
                  lessonId,
                  'course_purchase_required',
                ),
              );
              return;
            }
            if (code === 'module_project_not_passed') {
              if (ownsVisibleLesson()) {
                setConnectionNote('اجتز مشروع العبور لتشغيل هذا المقطع');
              }
              updateCourse(previous =>
                disableLessonPlayback(
                  previous,
                  courseId,
                  lessonId,
                  'module_project_not_passed',
                ),
              );
              return;
            }
            if (status === 403 || status === 404 || code === 'lesson_locked') {
              if (ownsVisibleLesson()) {
                setConnectionNote('هذا المقطع غير متاح الآن');
              }
              updateCourse(previous =>
                disableLessonPlayback(
                  previous,
                  courseId,
                  lessonId,
                  'lesson_unavailable',
                ),
              );
              return;
            }
            if (status === 401) {
              if (ownsVisibleLesson()) {
                setConnectionNote('انتهى تسجيل الدخول\nسجّل الدخول ثم أكمل');
              }
              return;
            }
            const scheduled = scheduleAutomaticRetry(
              status === 409 ? 15_000 : 4_000,
            );
            if (ownsVisibleLesson()) {
              setConnectionNote(
                code === 'video_processing'
                  ? `الفيديو قيد التجهيز\n${learnerCopy.retryLater}`
                  : scheduled
                  ? 'تعذّر تجديد رابط الفيديو\nسنحاول مرة أخرى'
                  : `تعذّر تجديد رابط الفيديو\n${learnerCopy.retry}`,
              );
            }
          });
      });
    },
    [
      closeReplacedSession,
      courseId,
      dataSaver,
      onCourseAccessLost,
      onCourseRevisionChanged,
      ownerGeneration,
      playbackPreferencesReady,
      refs,
      scheduleDelayedAction,
      serverSession,
      setConnectionNote,
      setCourse,
      setManifestRefreshNonce,
    ],
  );
};
