import {
  isAccountChangedDuringRequest,
} from '../../../services/accountSessionErrors';
import {useCallback, useEffect, useRef, useState} from 'react';
import type {Dispatch, SetStateAction} from 'react';
import {
  deleteCourseRating,
  getCourseDetails,
  rateCourse,
  type CourseDetails,
} from '../../../services/roknApi';
import {usePreparationOwner} from '../../../hooks/usePreparationOwner';
import {learnerErrorMessage} from '../../../utils/errorPayload';

type CourseRatingInput = {
  course: CourseDetails | null;
  courseId: string;
  identityKey: string;
  owned: boolean;
  reload: () => void;
  serverSession: boolean | null;
  setCourse: Dispatch<SetStateAction<CourseDetails | null>>;
  setNotice: (message: string) => void;
};

export const useCourseRating = ({
  course,
  courseId,
  identityKey,
  owned,
  reload,
  serverSession,
  setCourse,
  setNotice,
}: CourseRatingInput) => {
  const [busy, setBusy] = useState(false);
  const rating = course?.userRating ?? null;
  const ownsRatingVisit = usePreparationOwner(`${identityKey}:${courseId}`, true);
  const inFlightRef = useRef<(() => boolean) | null>(null);

  useEffect(() => {
    if (!inFlightRef.current?.()) {
      inFlightRef.current = null;
      setBusy(false);
    }
  }, [ownsRatingVisit]);

  const updateCourse = useCallback(
    (result: {
      rating: number | null;
      version: number;
      averageRating: number | null;
      ratingsCount: number;
    }) => {
      setCourse(current =>
        // Equal means a read has already observed this mutation. Keep its
        // aggregates, which may include newer ratings from other students.
        current && result.version > (current.ratingVersion ?? 0)
          ? {
              ...current,
              userRating: result.rating,
              ratingVersion: result.version,
              ratingAverage: result.averageRating,
              ratingsCount: result.ratingsCount,
            }
          : current,
      );
    },
    [setCourse],
  );

  const changeRating = useCallback(
    async (value: number | null) => {
      const version = course?.ratingVersion;
      if (
        !ownsRatingVisit() ||
        inFlightRef.current?.() ||
        version === undefined
      ) {
        return;
      }
      if (value === null) {
        if (!rating || !version) return;
      } else if (serverSession !== true || !owned || !course?.ratingEligible) {
        return;
      }

      inFlightRef.current = ownsRatingVisit;
      setBusy(true);
      setNotice('');
      try {
        const result = value === null
          ? await deleteCourseRating(courseId, version)
          : await rateCourse(courseId, value, version);
        if (ownsRatingVisit()) updateCourse(result);
      } catch (error) {
        if (!ownsRatingVisit() || isAccountChangedDuringRequest(error)) {
          return;
        }
        const fresh = await getCourseDetails(courseId).catch(() => null);
        if (!ownsRatingVisit()) return;
        if (
          fresh && fresh.ratingVersion !== undefined &&
          fresh.ratingVersion >= version &&
          fresh.userRating === value &&
          (fresh.ratingVersion > version || rating === value)
        ) {
          updateCourse({
            rating: value,
            version: fresh.ratingVersion,
            averageRating: fresh.ratingAverage ?? null,
            ratingsCount: fresh.ratingsCount ?? 0,
          });
          return;
        }
        const message = value === null ? 'تعذّر تأكيد حذف التقييم' : 'تعذّر تأكيد حفظ التقييم';
        setNotice(learnerErrorMessage(error, message));
        reload();
      } finally {
        if (inFlightRef.current === ownsRatingVisit) {
          inFlightRef.current = null;
          if (ownsRatingVisit()) setBusy(false);
        }
      }
    },
    [
      course,
      courseId,
      owned,
      ownsRatingVisit,
      rating,
      reload,
      serverSession,
      setNotice,
      updateCourse,
    ],
  );

  const submit = useCallback((value: number) => changeRating(value), [changeRating]);
  const remove = useCallback(() => changeRating(null), [changeRating]);
  return {busy, rating, remove, submit};
};
