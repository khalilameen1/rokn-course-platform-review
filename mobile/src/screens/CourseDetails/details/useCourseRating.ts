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

  const submit = useCallback(
    async (value: number) => {
      const version = course?.ratingVersion;
      if (
        inFlightRef.current ||
        busy ||
        serverSession !== true ||
        !owned ||
        !course?.ratingEligible ||
        version === undefined
      ) {
        return;
      }
      const operation = {
        courseId,
        identityKey,
        generation: generationRef.current,
      };
      inFlightRef.current = true;
      setBusy(true);
      setNotice('');
      try {
        const result = await rateCourse(courseId, value, version);
        if (
          !owns(operation.courseId, operation.identityKey, operation.generation)
        ) {
          return;
        }
        updateCourse(result);
      } catch (error) {
        if (
          !owns(operation.courseId, operation.identityKey, operation.generation)
        ) {
          return;
        }
        setNotice(learnerErrorMessage(error, 'تعذّر حفظ التقييم'));
        reload();
      } finally {
        if (
          owns(operation.courseId, operation.identityKey, operation.generation)
        ) {
          inFlightRef.current = false;
          setBusy(false);
        }
      }
    },
    [
      busy,
      course,
      courseId,
      identityKey,
      owned,
      owns,
      reload,
      serverSession,
      setNotice,
      updateCourse,
    ],
  );

  const remove = useCallback(async () => {
    const version = course?.ratingVersion;
    if (inFlightRef.current || busy || !rating || !version) return;
    const operation = {
      courseId,
      identityKey,
      generation: generationRef.current,
    };
    inFlightRef.current = true;
    setBusy(true);
    setNotice('');
    try {
      const result = await deleteCourseRating(courseId, version);
      if (
        !owns(operation.courseId, operation.identityKey, operation.generation)
      ) {
        return;
      }
      updateCourse({...result, rating: null});
    } catch (error) {
      if (
        !owns(operation.courseId, operation.identityKey, operation.generation)
      ) {
        return;
      }
      const fresh = await getCourseDetails(courseId).catch(() => null);
      if (!owns(operation.courseId, operation.identityKey, operation.generation)) return;
      if (fresh && fresh.userRating == null && (fresh.ratingVersion ?? 0) > version) {
        updateCourse({
          rating: null,
          version: fresh.ratingVersion!,
          averageRating: fresh.ratingAverage ?? null,
          ratingsCount: fresh.ratingsCount ?? 0,
        });
        return;
      }
      setNotice(learnerErrorMessage(error, 'تعذّر تأكيد حذف التقييم'));
      reload();
    } finally {
      if (
        owns(operation.courseId, operation.identityKey, operation.generation)
      ) {
        inFlightRef.current = false;
        setBusy(false);
      }
    }
  }, [
    busy,
    course?.ratingVersion,
    courseId,
    identityKey,
    owns,
    rating,
    reload,
    setNotice,
    updateCourse,
  ]);

  return {busy, rating, remove, submit};
};
