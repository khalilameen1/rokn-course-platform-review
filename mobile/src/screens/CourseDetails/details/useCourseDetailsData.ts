import {accountSessionQuery} from '../../../services/query/accountSessionQuery';
import {useQuery, useQueryClient} from '@tanstack/react-query';
import {useCallback, useEffect, useMemo, useState} from 'react';
import type {Dispatch, SetStateAction} from 'react';
import {isCourseRevisionChangedError} from '../../../services/api/courseReadFailures';
import {
  getCourseDetailsSnapshot,
  isCourseUnavailableError,
} from '../../../services/roknApi';
import type {CourseDetails as CourseDetailsDto} from '../../../services/roknApi';
import {friendlyNetworkMessage} from '../../../services/networkExperience';
import {assertAccountSessionBoundary} from '../../../services/accountStorage';
import {
  applyLocalLearningState,
  mapCoursePayload,
} from '../../../components/VideoPlayer/courseLearningApi';
import type {CourseLearningData} from '../../../components/VideoPlayer/types';
import {
  learningNavigationHandoff,
  type FreshLearningRead,
} from '../../../components/VideoPlayer/courseLearning/navigationHandoff';
import {
  captureScopedBoundary,
  useAccountQueryScope,
} from '../../../services/query/accountQueryScope';
import {isRestoredSnapshot} from '../../../services/query/queryClient';
import {accountQueryKeys} from '../../../services/query/queryKeys';
import {
  discardSnapshotWith,
  restoreBeforeFailing,
} from '../../../services/query/queryPersistence';
import {settleWithin} from '../../../utils/settleWithin';
import {learnerCopy} from '../../../constants/learnerCopy';

type UseCourseDetailsDataParams = {
  courseId: string;
  identityKey: string;
};

/** One course-details query entry: the details and their learning graph. */
export type CourseDetailsQueryData = {
  course: CourseDetailsDto;
  learning: CourseLearningData | null;
  /** Only a fresh server response may prepare the learning transition. */
  learningRead: FreshLearningRead | null;
};

const CACHED_DETAILS_NOTICE =
  'نعرض آخر تفاصيل محفوظة\nسنحدّثها عند عودة الاتصال';
const UNAVAILABLE_ERROR =
  'هذا الكورس غير متاح الآن\nعد إلى الرئيسية واختر كورسًا آخر';
const isAccountChange = (error: unknown) =>
  error instanceof Error && error.message === 'ACCOUNT_CHANGED_DURING_REQUEST';

/**
 * A foreground read can predate an acknowledged rating edit or deletion. Its
 * personal version is monotonic, including deletes. Equal versions still
 * accept aggregates changed by other students. Used as the query's
 * `structuralSharing`, so it also guards reads racing `setQueryData`.
 */
export const keepNewerRating = (previous: unknown, next: unknown): unknown => {
  const current = previous as CourseDetailsQueryData | undefined;
  const incoming = next as CourseDetailsQueryData;
  if (
    !current ||
    !incoming?.course ||
    (current.course.ratingVersion ?? 0) <= (incoming.course.ratingVersion ?? 0)
  ) {
    return incoming;
  }
  return {
    ...incoming,
    course: {
      ...incoming.course,
      userRating: current.course.userRating,
      ratingVersion: current.course.ratingVersion,
      ratingAverage: current.course.ratingAverage,
      ratingsCount: current.course.ratingsCount,
    },
  };
};

export const useCourseDetailsData = ({
  courseId,
  identityKey,
}: UseCourseDetailsDataParams) => {
  const client = useQueryClient();
  const {scope, failed: scopeFailed} = useAccountQueryScope(identityKey);
  const keys = useMemo(() => accountQueryKeys(scope), [scope]);
  const detailsKey = useMemo(
    () => keys.courseDetails(courseId),
    [courseId, keys],
  );
  const [ownershipReloading, setOwnershipReloading] = useState(false);

  const details = useQuery({
    queryKey: detailsKey,
    queryFn: restoreBeforeFailing(
      async ({signal}): Promise<CourseDetailsQueryData> => {
        const boundary = await captureScopedBoundary(scope!);
        try {
          const snapshot = await getCourseDetailsSnapshot(courseId, {signal});
          const course = snapshot.course;
          const receivedAt = Date.now();
          const mappedLearningCourse = snapshot.responsePayload
            ? mapCoursePayload(snapshot.responsePayload)
            : null;
          if (course.owned && !mappedLearningCourse) {
            throw new Error('API_CONTRACT_INVALID_COURSE_LEARNING_SNAPSHOT');
          }
          // Local completion hints are optional; a stalled native cache must
          // not hide the fresh server course or replace its access gates.
          const learning =
            course.owned && mappedLearningCourse
              ? await settleWithin(
                  applyLocalLearningState(mappedLearningCourse),
                  mappedLearningCourse,
                )
              : null;
          assertAccountSessionBoundary(boundary);
          return {
            course,
            learning,
            learningRead:
              !course.fromCache && mappedLearningCourse
                ? {course: mappedLearningCourse, boundary, receivedAt}
                : null,
          };
        } catch (error) {
          // A retired course or a changed published revision must not survive
          // as the guest's device copy.
          if (
            isCourseUnavailableError(error) ||
            isCourseRevisionChangedError(error)
          ) {
            throw discardSnapshotWith(error);
          }
          throw error;
        }
      },
    ),
    enabled: scope !== null && Boolean(courseId),
    structuralSharing: keepNewerRating,
    // The screen reloads on focus and on return to the app itself.
    refetchOnWindowFocus: false,
  });

  const detailsQuery = client
    .getQueryCache()
    .find({queryKey: detailsKey, exact: true});
  const detailsError = details.isError ? details.error : null;
  const unavailable = Boolean(
    detailsError && isCourseUnavailableError(detailsError),
  );
  // Details are network-first: a guest's saved copy is shown only after the
  // server read fails, never while it is still loading.
  const awaitingServer = isRestoredSnapshot(detailsQuery) && details.isFetching;
  const shownData =
    details.data && !unavailable && !awaitingServer ? details.data : null;
  const guestScope = Boolean(scope?.startsWith('guest-'));
  const savedCopyShown = Boolean(
    shownData &&
      (shownData.course.fromCache ||
        (guestScope && detailsError && !isAccountChange(detailsError))),
  );
  const remoteCourse = shownData
    ? savedCopyShown && !shownData.course.fromCache
      ? {...shownData.course, fromCache: true}
      : shownData.course
    : null;
  const detailsLoaded = remoteCourse !== null;
  const publicGraph = shownData?.learningRead?.course;
  const previewUrl =
    remoteCourse &&
    !remoteCourse.owned &&
    !remoteCourse.fromCache &&
    publicGraph?.id === courseId
      ? publicGraph.modules
          .filter(module => !module.isLocked)
          .flatMap(module => module.reels)
          .find(
            reel =>
              reel.isPreview &&
              !reel.isLocked &&
              reel.videoUrl.startsWith('https://'),
          )?.videoUrl
      : undefined;

  const session = useQuery(accountSessionQuery(scope, 'course'));

  const reloadRemote = useCallback(() => {
    if (!scope || !courseId) return;
    client.setQueryData<CourseDetailsQueryData>(
      detailsKey,
      data => data && {...data, learningRead: null},
    );
    void client.refetchQueries({queryKey: detailsKey, exact: true});
  }, [client, courseId, detailsKey, scope]);

  const prepareLearningNavigation = useCallback(() => {
    // Read the entry itself: an ownership change or reload in this same tick
    // has already retired the prepared read.
    const read =
      client.getQueryData<CourseDetailsQueryData>(detailsKey)?.learningRead;
    if (!read || read.course.id !== courseId || savedCopyShown)
      return undefined;
    return learningNavigationHandoff.prepare(read);
  }, [client, courseId, detailsKey, savedCopyShown]);

  // A new owner or course starts without the previous one's local overlays.
  useEffect(() => {
    setOwnershipReloading(false);
  }, [courseId, scope]);

  const setRemoteCourse: Dispatch<SetStateAction<CourseDetailsDto | null>> =
    useCallback(
      update => {
        client.setQueryData<CourseDetailsQueryData>(detailsKey, data => {
          const next =
            typeof update === 'function'
              ? update(data?.course ?? null)
              : update;
          return next
            ? {
                course: next,
                learning: data?.learning ?? null,
                learningRead: null,
              }
            : data;
        });
      },
      [client, detailsKey],
    );

  // TanStack "Optimistic Updates": cancel the read in flight so a response
  // that predates the purchase cannot relock the course, apply the change,
  // then let the next read be authoritative again (a refund still relocks).
  const setRemoteOwned = useCallback(
    (owned: boolean) => {
      const current = client.getQueryData<CourseDetailsQueryData>(detailsKey);
      if (!current) return;
      const ownershipChanged = current.course.owned !== owned;
      void client.cancelQueries({queryKey: detailsKey, exact: true});
      client.setQueryData<CourseDetailsQueryData>(detailsKey, {
        course: {...current.course, owned},
        learning: ownershipChanged ? null : current.learning,
        learningRead: null,
      });
      if (ownershipChanged) {
        setOwnershipReloading(true);
        void client
          .refetchQueries({queryKey: detailsKey, exact: true})
          .finally(() => setOwnershipReloading(false));
      }
    },
    [client, detailsKey],
  );

  let remoteError = '';
  let remoteNotice = '';
  if (!courseId) {
    remoteError = 'عد إلى الرئيسية\nوافتح الكورس من هناك';
  } else if (scopeFailed) {
    remoteError = `تعذّر تجهيز تفاصيل الكورس\n${learnerCopy.retry}`;
  } else if (detailsError && !details.isFetching) {
    if (isAccountChange(detailsError)) {
      remoteError = `تغيّر الحساب\n${learnerCopy.retry}`;
    } else if (unavailable) {
      remoteError = UNAVAILABLE_ERROR;
    } else if (!detailsLoaded) {
      remoteError = friendlyNetworkMessage(detailsError, 'تفاصيل الكورس');
    } else if (!savedCopyShown) {
      remoteNotice = friendlyNetworkMessage(detailsError, 'تفاصيل الكورس');
    }
  }
  if (!remoteNotice && savedCopyShown && remoteCourse?.fromCache) {
    remoteNotice = CACHED_DETAILS_NOTICE;
  }
  const settled = Boolean(remoteError) || detailsLoaded;
  const ownerMatches = scope !== null || scopeFailed || !courseId;
  const remoteLoading =
    !settled ||
    ownershipReloading ||
    (!remoteError && !detailsLoaded && details.isFetching);

  return {
    course: {
      error: ownerMatches ? remoteError : '',
      loading: remoteLoading || !ownerMatches,
      notice: ownerMatches ? remoteNotice : '',
      reload: reloadRemote,
      prepareLearningNavigation,
      session: detailsLoaded ? session.data ?? null : null,
      setOwned: setRemoteOwned,
      setValue: setRemoteCourse,
      value: remoteCourse,
      learningValue: shownData?.learning ?? null,
      previewUrl,
    },
  };
};

export type CourseDetailsData = ReturnType<typeof useCourseDetailsData>;
