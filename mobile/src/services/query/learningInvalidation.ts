import type {QueryFilters, QueryKey} from '@tanstack/react-query';
import {accountScopeStore} from './accountQueryScope';
import {queryClient} from './queryClient';
import {accountQueryKeys} from './queryKeys';

/** A server denial supersedes even an owned snapshot already on screen. */
export const retireDeniedCourseDetails = (
  identityKey: string,
  courseId: string,
) => {
  const owner = accountScopeStore(queryClient).getSnapshot();
  if (owner.identityKey !== identityKey || !owner.scope) return;

  queryClient.removeQueries({
    queryKey: accountQueryKeys(owner.scope).courseDetails(courseId),
    exact: true,
  });
};

/**
 * A confirmed purchase, grant or learning write changes the account's course
 * access or progress on the server. Mark the
 * related account-scoped reads stale instead of each feature refreshing its own
 * copy (ARCHITECTURE.md M1/M2). Inactive queries refetch on their next mount.
 */
export const invalidateLearningProgress = (
  scope: string,
  courseId?: string,
) => {
  const keys = accountQueryKeys(scope);
  const targets: QueryKey[] = [
    keys.learningCourses(),
    keys.learningDashboard(),
  ];
  if (courseId) targets.push(keys.courseDetails(courseId));
  invalidateProgressQueries(targets);
};

export const invalidateCheckinDashboard = (scope: string) =>
  invalidateProgressQueries([accountQueryKeys(scope).learningDashboard()]);

const invalidateProgressQueries = (targets: QueryKey[]) => {
  void Promise.all(
    targets.map(async queryKey => {
      const initialReads: QueryFilters = {
        queryKey,
        predicate: query => query.state.data === undefined,
      };
      // TanStack reuses a pending first fetch during invalidation. Cancel it
      // so a response read before the write cannot become the fresh snapshot.
      if (queryClient.isFetching(initialReads)) {
        await queryClient.cancelQueries(initialReads);
      }
      await queryClient.invalidateQueries({queryKey});
    }),
  ).catch(() => undefined);
};
