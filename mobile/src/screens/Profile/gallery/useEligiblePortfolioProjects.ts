import {
  ACCOUNT_CHANGED_DURING_REQUEST,
} from '../../../services/accountSessionErrors';
import {useInfiniteQuery} from '@tanstack/react-query';
import {useMemo} from 'react';
import type {AccountSessionBoundary} from '../../../services/accountStorage';
import {accountQueryKeys} from '../../../services/query/queryKeys';
import {getEligibleProjectPage, type EligibleProject} from '../../../services/roknApi';

export type PortfolioEditorVisit = {
  owner: AccountSessionBoundary;
  visit: number;
  sourceId?: string;
};

export function useEligiblePortfolioProjects(editor: PortfolioEditorVisit | null, usedSource?: string) {
  const query = useInfiniteQuery({
    queryKey: accountQueryKeys(editor?.owner.scope ?? null)
      .eligiblePortfolioProjects(editor?.owner.epoch ?? 0, editor?.visit ?? 0, editor?.sourceId),
    enabled: editor !== null,
    initialPageParam: 1,
    gcTime: 0,
    refetchOnWindowFocus: false,
    refetchOnReconnect: false,
    queryFn: async ({pageParam, signal}) => {
      if (!editor) throw new Error(ACCOUNT_CHANGED_DURING_REQUEST);
      const {owner, sourceId} = editor;
      const page = await getEligibleProjectPage(owner, {page: pageParam, signal});
      let source: EligibleProject | undefined;
      if (pageParam === 1 && sourceId) {
        source = page.items.find(item => item.projectId === sourceId);
        if (!source) {
          const match = await getEligibleProjectPage(owner, {sourceProjectId: sourceId, signal});
          source = match.items[0];
        }
      }
      return {...page, source};
    },
    getNextPageParam: page => page.nextPage ?? undefined,
  });

  const pages = query.data?.pages;
  const source = pages?.[0]?.source;
  const items = useMemo(() => {
    const projects = new Map<string, EligibleProject>();
    if (source && !pages?.[0]?.items.some(item => item.projectId === source.projectId)) {
      projects.set(source.projectId, source);
    }
    for (const page of pages ?? []) {
      for (const item of page.items) projects.set(item.projectId, item);
    }
    if (usedSource) projects.delete(usedSource);
    return [...projects.values()];
  }, [pages, source, usedSource]);

  return {
    items,
    source,
    nextPage: pages?.[pages.length - 1]?.nextPage ?? null,
    loading: !!editor && query.isPending,
    error: query.error,
    initialFailure: query.isError && !pages,
    moreState: query.isFetchingNextPage ? 'loading' : query.isFetchNextPageError ? 'error' : 'idle',
    loadMore: () => query.hasNextPage && query.fetchNextPage({cancelRefetch: false}),
    retry: query.refetch,
  };
}
