import {
  infiniteQueryOptions,
  useInfiniteQuery,
  useQueryClient,
} from '@tanstack/react-query';
import {useRef, useState} from 'react';

import {
  assertAccountSessionBoundary,
  type AccountSessionBoundary,
} from '../../services/accountStorage';

import {
  loadProductFeedbackCases,
  type FeedbackHistoryPage,
} from '../../services/productFeedback';
import {accountQueryKeys} from '../../services/query/queryKeys';

export const useFeedbackHistoryPages = (
  identityKey: string,
  routeCaseId: string,
) => {
  const client = useQueryClient();
  const [owner, setOwner] = useState<{
    identity: string;
    boundary: AccountSessionBoundary;
  }>();
  const active = owner?.identity === identityKey ? owner.boundary : undefined;
  const detailId = useRef('');
  const options = (boundary?: AccountSessionBoundary) =>
    infiniteQueryOptions({
      queryKey: accountQueryKeys(boundary?.scope ?? null).feedbackHistory(
        routeCaseId,
        boundary?.epoch,
      ),
      initialPageParam: undefined as FeedbackHistoryPage | undefined,
      queryFn: async ({pageParam, signal}) => {
        if (!boundary) throw new Error('SUPPORT_HISTORY_OWNER_UNAVAILABLE');
        assertAccountSessionBoundary(boundary);
        let next: FeedbackHistoryPage | undefined;
        let summarized = false;
        const cases = await loadProductFeedbackCases(boundary, {
          cursor: pageParam,
          signal,
          detailId: detailId.current,
          onPage: cursor => {
            next = cursor;
            summarized = true;
          },
        });
        return {cases, next, summarized};
      },
      getNextPageParam: page => page.next,
    });
  const history = useInfiniteQuery({...options(active), enabled: false});
  return {
    hasMore: Boolean(active && history.hasNextPage),
    read: async (
      boundary: AccountSessionBoundary,
      target: string,
      more: boolean,
    ) => {
      const sameOwner =
        active?.scope === boundary.scope && active.epoch === boundary.epoch;
      if (!sameOwner) setOwner({identity: identityKey, boundary});
      detailId.current = target;
      // A refresh starts at the newest page even after browsing older cases.
      const append = more && sameOwner;
      const data = append
        ? (
            await history.fetchNextPage({
              throwOnError: true,
              cancelRefetch: false,
            })
          ).data
        : await client.fetchInfiniteQuery({
            ...options(boundary),
            pages: 1,
            staleTime: 0,
          });
      const page = data?.pages[append ? data.pages.length - 1 : 0];
      if (!page) throw new Error('MISSING_SUPPORT_HISTORY_PAGE');
      return page;
    },
  };
};
