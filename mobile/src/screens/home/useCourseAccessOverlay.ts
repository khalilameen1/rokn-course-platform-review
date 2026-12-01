import {useQuery, useQueryClient} from '@tanstack/react-query';
import {useCallback} from 'react';
import {assertAccountSessionBoundary} from '../../services/accountStorage';
import {getLearningCourses, hasSession} from '../../services/roknApi';
import {
  captureScopedBoundary,
  useAccountQueryScope,
} from '../../services/query/accountQueryScope';
import {isRestoredSnapshot} from '../../services/query/queryClient';
import {accountQueryKeys} from '../../services/query/queryKeys';

type Params = {
  active: boolean;
  appIsActive: boolean;
  courseIds: string[];
  identityKey: string;
};

type Access = Awaited<ReturnType<typeof getLearningCourses>>[number];
const NO_COURSES: never[] = [];

/**
 * Account-owned facts used to decorate the public catalogue.
 *
 * This hook deliberately does not load or clear published courses. Restoring,
 * replacing, or losing a session must never make the guest catalogue vanish.
 * Both reads are keyed by the account scope, so another account's ownership
 * can never decorate this account's cards. They refresh on every return to
 * Home or to the app (`staleTime: 0`, resubscribed by `subscribed: active`).
 */
export const useCourseAccessOverlay = ({active, identityKey, courseIds}: Params) => {
  const {scope} = useAccountQueryScope(identityKey);
  const keys = accountQueryKeys(scope);
  const client = useQueryClient();

  const session = useQuery({
    queryKey: keys.session(),
    queryFn: () => hasSession().catch(() => false),
    enabled: scope !== null,
    subscribed: active,
    staleTime: 0,
  });
  const accessKey = [...keys.learningCourses(), courseIds] as const;
  const courses = useQuery({
    queryKey: accessKey,
    queryFn: async ({signal}) => {
      const boundary = await captureScopedBoundary(scope!);
      const itemKey = (id: string) => [...keys.learningCourses(), 'card', id] as const;
      // An existing group is being refreshed (focus, purchase or pull to refresh).
      // Only a newly expanded group may borrow recent, confirmed card reads.
      const expanding = client.getQueryData(accessKey) === undefined;
      const owned = new Map<string, Access>();
      const missing = courseIds.filter(id => {
        const state = expanding ? client.getQueryState<Access | null>(itemKey(id)) : undefined;
        if (!state || state.data === undefined || state.isInvalidated ||
            Date.now() - state.dataUpdatedAt > 60_000) return true;
        if (state.data) owned.set(id, state.data);
        return false;
      });
      for (let offset = 0; offset < missing.length; offset += 50) {
        const ids = missing.slice(offset, offset + 50);
        const results = await getLearningCourses({signal, courseIds: ids});
        assertAccountSessionBoundary(boundary);
        for (const course of results) owned.set(String(course.id), course);
        for (const id of ids) client.setQueryData(itemKey(id), owned.get(id) ?? null);
      }
      assertAccountSessionBoundary(boundary);
      return [...owned.values()];
    },
    // Course details owns the final access decision. A failed decorative
    // read keeps the last known decoration and never becomes an error screen.
    enabled: scope !== null && session.data === true,
    subscribed: active,
    staleTime: 0,
  });

  const refetchSession = session.refetch;
  const refetchCourses = courses.refetch;
  const refresh = useCallback(async () => {
    if (!scope) return;
    // `refetch` ignores `enabled`; a guest must never call the owned read.
    const latest = await refetchSession();
    if (latest.data === true) await refetchCourses();
  }, [refetchCourses, refetchSession, scope]);

  return {
    accessConfirmed:
      scope !== null &&
      session.data === true &&
      session.isSuccess &&
      courses.isSuccess &&
      courses.isFetchedAfterMount &&
      courses.fetchStatus === 'idle' &&
      !isRestoredSnapshot(client.getQueryCache().find({queryKey: accessKey, exact: true})),
    courses: session.data === true ? courses.data ?? NO_COURSES : NO_COURSES,
    refresh,
    session: scope === null ? null : session.data ?? null,
  };
};
