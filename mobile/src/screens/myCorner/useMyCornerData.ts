import {accountSessionQuery} from '../../services/query/accountSessionQuery';
import {useFocusEffect} from '@react-navigation/native';
import {
  useQuery,
  useQueryClient,
  type QueryFunctionContext,
} from '@tanstack/react-query';
import {useCallback, useMemo, useRef, useState} from 'react';

import {assertAccountSessionBoundary} from '../../services/accountStorage';
import {useAppForegroundState} from '../../hooks/useAppActiveState';
import {friendlyNetworkMessage} from '../../services/networkExperience';
import {
  LEARNING_SHELF_PAGE_SIZE,
  getLearningDashboard,
  getLearningCourses,
  type LearningDashboard,
} from '../../services/roknApi';
import {
  captureScopedBoundary,
  useAccountQueryScope,
} from '../../services/query/accountQueryScope';
import {isRestoredSnapshot} from '../../services/query/queryClient';
import {accountQueryKeys} from '../../services/query/queryKeys';
import {restoreBeforeFailing} from '../../services/query/queryPersistence';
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

  const session = useQuery(accountSessionQuery(scope));
  const signedIn = session.data === true;

  const dashboard = useQuery({
    queryKey: dashboardKey,
    queryFn: restoreBeforeFailing(
      async ({signal}: QueryFunctionContext<typeof dashboardKey>) => {
        const read = ++readSerialRef.current;
        const boundary = await captureScopedBoundary(scope!);
        const result = await getLearningDashboard({
          signal,
          previous:
            client.getQueryData<LearningDashboard>(dashboardKey) ?? null,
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
        // A shelf page can arrive while the secondary panels are still loading.
        const current = client.getQueryData<LearningDashboard>(dashboardKey);
        if (
          read === readSerialRef.current &&
          coursesReadSerialRef.current === read &&
          current?.shelf &&
          result.shelf
        ) {
          return {...result, courses: current.courses, shelf: current.shelf};
        }
        return result;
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
  const shelf = data?.shelf;
  const nextIds = shelf?.remainingCourseIds.slice(0, LEARNING_SHELF_PAGE_SIZE);
  const nextPage = useQuery({
    queryKey: [...dashboardKey, 'shelf-page', coursesReadSerial, nextIds ?? []],
    enabled: false,
    queryFn: async ({signal}) => {
      if (!scope || !shelf || !nextIds?.length) return false;
      const boundary = await captureScopedBoundary(scope);
      const courses = await getLearningCourses({courseIds: nextIds, signal});
      assertAccountSessionBoundary(boundary);
      if (signal.aborted || coursesReadSerial !== coursesReadSerialRef.current)
        return false;
      client.setQueryData<LearningDashboard>(dashboardKey, current => {
        if (!current || current.shelf !== shelf) return current;
        const byId = new Map(
          current.courses.map(course => [course.id, course]),
        );
        courses.forEach(course => byId.set(course.id, course));
        return {
          ...current,
          courses: [...byId.values()],
          shelf: {
            ...shelf,
            remainingCourseIds: shelf.remainingCourseIds.slice(nextIds.length),
          },
        };
      });
      return true;
    },
  });
  const loadMore = () => {
    if (
      signedIn &&
      scope &&
      nextIds?.length &&
      coursesReadSerial > 0 &&
      coursesReadSerial === readSerialRef.current
    ) {
      void nextPage.refetch({cancelRefetch: false});
    }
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
    dashboard: data,
    loadMore,
    moreFailed: nextPage.isError,
    dashboardError,
    dashboardLoading:
      signedIn && fetching && !(coursesFreshThisRead && data !== null),
    learningOwnershipFresh,
    owned: scope !== null || scopeFailed,
    reload,
    serverSession: scope === null ? null : session.data ?? null,
  };
};
