import {useCallback, useEffect, useRef, useState} from 'react';
import type {Dispatch, SetStateAction} from 'react';
import {
  deleteCourseRating,
  getCourseDetails,
  rateCourse,
  type CourseDetails,
} from '../../../services/roknApi';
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
  const inFlightRef = useRef(false);
  const generationRef = useRef(0);
  const scopeRef = useRef({courseId, identityKey});

  useEffect(() => {
    scopeRef.current = {courseId, identityKey};
    generationRef.current += 1;
    inFlightRef.current = false;
    setBusy(false);
  }, [courseId, identityKey]);

  const owns = useCallback(
    (expectedCourseId: string, expectedIdentity: string, generation: number) =>
      scopeRef.current.courseId === expectedCourseId &&
      scopeRef.current.identityKey === expectedIdentity &&
      generationRef.current === generation,
    [],
  );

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
      if (inFlightRef.current || busy || version === undefined) return;
      if (value === null) {
        if (!rating || !version) return;
      } else if (serverSession !== true || !owned || !course?.ratingEligible) {
        return;
      }

      const generation = generationRef.current;
      const stillOwns = () => owns(courseId, identityKey, generation);
      inFlightRef.current = true;
      setBusy(true);
      setNotice('');
      try {
        const result = value === null
          ? await deleteCourseRating(courseId, version)
          : await rateCourse(courseId, value, version);
        if (stillOwns()) updateCourse({...result, rating: value});
      } catch (error) {
        if (!stillOwns()) return;
        const fresh = await getCourseDetails(courseId).catch(() => null);
        if (!stillOwns()) return;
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
        if (stillOwns()) {
          inFlightRef.current = false;
          setBusy(false);
        }
      }
    },
    [busy, course, courseId, identityKey, owned, owns, rating, reload, serverSession, setNotice, updateCourse],
  );

  const submit = useCallback((value: number) => changeRating(value), [changeRating]);
  const remove = useCallback(() => changeRating(null), [changeRating]);
  return {busy, rating, remove, submit};
};
