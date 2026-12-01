import {useFocusEffect} from '@react-navigation/native';
import {
  useInfiniteQuery,
  useQuery,
  useQueryClient,
  type QueryFunctionContext,
} from '@tanstack/react-query';
import {useCallback, useMemo, useRef, useState} from 'react';

import {assertAccountSessionBoundary} from '../../services/accountStorage';
import {useAppForegroundState} from '../../hooks/useAppActiveState';
import {friendlyNetworkMessage} from '../../services/networkExperience';
import {
  getLearningDashboard,
  getLearningCourses,
  hasSession,
  type LearningDashboard,
} from '../../services/roknApi';
import {
  captureScopedBoundary,
  useAccountQueryScope,
} from '../../services/query/accountQueryScope';
import {isRestoredSnapshot} from '../../services/query/queryClient';
import {accountQueryKeys} from '../../services/query/queryKeys';
import {restoreBeforeFailing} from '../../services/query/queryPersistence';
import {LEARNING_SHELF_PAGE_SIZE} from '../../services/api/learningCourses';
import {learnerCopy} from '../../constants/learnerCopy';

const EMPTY_PANELS = {
  paths: [],
  badges: [],
  activityDays: [],
  currentStreakDays: 0,
} satisfies Omit<LearningDashboard, 'courses'>;

const isAccountChange = (error: unknown) =>
  error instanceof Error && error.message === 'ACCOUNT_CHANGED_DURING_REQUEST';

/**
 * ركني's learning dashboard as one account-scoped query.
 *
 * - The authoritative network read always starts; the device snapshot (6 h)
 *   only improves first paint while it runs.
 * - Courses are delivered into the query as soon as they arrive
 *   (`onCoursesReady`), before profile, streak and paths settle.
 * - Every focus of ركني and every return to the app refreshes (TanStack
 *   React Native guide, "Refresh on Screen focus"); a refresh joins one
 *   already running instead of starting another.
 */
export const useMyCornerData = (identityKey: string) => {
  const client = useQueryClient();
  const appIsActive = useAppForegroundState();
  const {scope, failed: scopeFailed} = useAccountQueryScope(identityKey);
  const keys = useMemo(() => accountQueryKeys(scope), [scope]);
  const dashboardKey = useMemo(() => keys.learningDashboard(), [keys]);
  const [readyScope, setReadyScope] = useState<string | null>(null);
  const focusRef = useRef<symbol | null>(null);
  /** Serial of the latest read; its courses are the fresh ownership facts. */
  const readSerialRef = useRef(0);
  const coursesReadSerialRef = useRef(0);
  const [coursesReadSerial, setCoursesReadSerial] = useState(0);

  const session = useQuery({
    queryKey: keys.session(),
    queryFn: () => hasSession(),
    enabled: scope !== null,
    staleTime: 0,
    refetchOnWindowFocus: false,
  });
  const signedIn = session.data === true;

  const dashboard = useQuery({
    queryKey: dashboardKey,
    queryFn: restoreBeforeFailing(
      async ({signal}: QueryFunctionContext<typeof dashboardKey>) => {
        const read = ++readSerialRef.current;
        const boundary = await captureScopedBoundary(scope!);
        return getLearningDashboard({
          signal,
          previous: client.getQueryData<LearningDashboard>(dashboardKey) ?? null,
          onCoursesReady: (courses, shelf) => {
            // The early publication is a separate cache write, so it must
            // observe TanStack's cancellation as well as the account boundary.
            if (signal.aborted || read !== readSerialRef.current) return;
            try {
              assertAccountSessionBoundary(boundary);
            } catch {
              return;
            }
            client.setQueryData<LearningDashboard>(dashboardKey, current => ({
              ...EMPTY_PANELS,
              ...current,
              courses,
              shelf,
              partialError: undefined,
            }));
            coursesReadSerialRef.current = read;
            setCoursesReadSerial(read);
          },
        });
      },
    ),
    // A focused, verified dashboard must participate in learning invalidation.
    // For example, a queued project report can settle while its first read runs.
    enabled:
      scope !== null && readyScope === scope && signedIn && appIsActive,
    staleTime: 0,
    refetchOnWindowFocus: false,
    refetchOnReconnect: false,
  });

  const refetchSession = session.refetch;
  const refetchDashboard = dashboard.refetch;

  useFocusEffect(
    useCallback(() => {
      const focus = Symbol();
      focusRef.current = focus;
      if (scope !== null && appIsActive) {
        void refetchSession({cancelRefetch: false}).then(result => {
          if (focusRef.current === focus && result.data === true) {
            setReadyScope(scope);
          }
        });
      }
      return () => {
        focusRef.current = null;
        setReadyScope(null);
      };
    }, [appIsActive, refetchSession, scope]),
  );

  const reload = useCallback(() => {
    const focus = focusRef.current;
    if (scope === null || !focus || !appIsActive) return;
    void refetchSession({cancelRefetch: false}).then(result => {
      if (focusRef.current !== focus || result.data !== true) return;
      if (readyScope !== scope) {
        setReadyScope(scope);
        return;
      }
      // Join an outstanding course read, but replace a read whose courses
      // already arrived and is still waiting for the secondary panels.
      const coursesDelivered =
        coursesReadSerialRef.current === readSerialRef.current &&
        client.isFetching({queryKey: dashboardKey, exact: true}) > 0;
      void refetchDashboard({cancelRefetch: coursesDelivered});
    });
  }, [appIsActive, client, dashboardKey, readyScope, refetchDashboard, refetchSession, scope]);

  const dashboardQuery = client
    .getQueryCache()
    .find({queryKey: dashboardKey, exact: true});
  const data = signedIn ? dashboard.data ?? null : null;
  const remaining = data?.shelf?.remainingCourseIds;
  const extra = useInfiniteQuery({
    queryKey: [...dashboardKey, 'shelf-pages', coursesReadSerial, remaining ?? []],
    enabled: false,
    initialPageParam: 0,
    queryFn: async ({pageParam, signal}) => {
      const boundary = await captureScopedBoundary(scope!);
      const ids = (remaining ?? []).slice(pageParam, pageParam + LEARNING_SHELF_PAGE_SIZE);
      const courses = await getLearningCourses({signal, courseIds: ids});
      assertAccountSessionBoundary(boundary);
      return courses;
    },
    getNextPageParam: (_last, _pages, offset) => {
      const next = offset + LEARNING_SHELF_PAGE_SIZE;
      return next < (remaining?.length ?? 0) ? next : undefined;
    },
  });
  const shelfData = useMemo(() => {
    if (!data || !extra.data) return data;
    const courses = new Map(data.courses.map(course => [course.id, course]));
    for (const page of extra.data.pages) {
      for (const course of page) courses.set(course.id, course);
    }
    return {...data, courses: [...courses.values()]};
  }, [data, extra.data]);
  const loadMore = () => {
    if (signedIn && scope && remaining?.length && !extra.isFetching &&
        (!extra.data || extra.hasNextPage)) void extra.fetchNextPage({cancelRefetch: false});
  };
  const error = dashboard.isError ? dashboard.error : null;
  const fetching = dashboard.isFetching;
  const coursesFreshThisRead =
    coursesReadSerial > 0 && coursesReadSerial === readSerialRef.current;
  const learningOwnershipFresh = Boolean(
    data &&
      !isRestoredSnapshot(dashboardQuery) &&
      (fetching ? coursesFreshThisRead : !error || coursesFreshThisRead),
  );

  let dashboardError = '';
  if (scopeFailed) {
    dashboardError = `تعذّر تجهيز بيانات ركني\n${learnerCopy.retry}`;
  } else if (session.isError && !session.isFetching) {
    dashboardError = `${friendlyNetworkMessage(
      session.error,
      'كورساتك',
    )}\nتقدمك محفوظ`;
  } else if (signedIn && !fetching && error) {
    dashboardError = isAccountChange(error)
      ? 'تغيّر الحساب\nافتح ركني من جديد'
      : coursesFreshThisRead
      ? 'تعذّر تحديث بعض بيانات تقدمك\nكورساتك جاهزة للاستكمال'
      : data
      ? 'نعرض آخر تقدم محفوظ\nسنحدّثه عند عودة الاتصال'
      : `${friendlyNetworkMessage(error, 'كورساتك')}\nتقدمك محفوظ`;
  } else if (signedIn && !fetching && data?.partialError) {
    dashboardError = data.partialError;
  }

  return {
    dashboard: shelfData,
    loadMore,
    moreFailed: extra.isError,
    dashboardError,
    dashboardLoading:
      signedIn && fetching && !(coursesFreshThisRead && data !== null),
    learningOwnershipFresh,
    owned: scope !== null || scopeFailed,
    reload,
    serverSession: scope === null ? null : session.data ?? null,
  };
};
