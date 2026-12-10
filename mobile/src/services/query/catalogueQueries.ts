import {
  infiniteQueryOptions,
  replaceEqualDeep,
  type InfiniteData,
  type QueryFunctionContext,
  type QueryClient,
} from '@tanstack/react-query';
import type {Course} from '../../types/Course';
import {getPublishedCoursesPage} from '../roknApi';
import type {PublishedCoursesPage} from '../api/courseContractTypes';
import {publicQueryKeys} from './queryKeys';
import {restoreBeforeFailing} from './queryPersistence';
import {CATALOGUE_CACHE_MAX_AGE_MS} from './persistedQueryPolicies';
import {keepPagesFromLastReset} from './cataloguePagination';

export type CataloguePageParam = {page: number; revision?: number};
export type CataloguePage = PublishedCoursesPage;
export type CatalogueData = InfiniteData<CataloguePage>;

/** Previous foreground rule: a successful read stays current for 2 minutes. */
export const CATALOGUE_STALE_TIME_MS = 2 * 60 * 1000;

/**
 * Published discovery, one infinite query per normalized search (TanStack
 * "Infinite Queries" guide). Later pages carry the revision of the pages
 * already shown; the server answers a revision change with page one again
 * (`reset`), which `keepPagesFromLastReset` turns into a fresh list.
 */
type CatalogueKey = ReturnType<typeof publicQueryKeys.cataloguePages>;

export const catalogueQueryOptions = (
  search: string,
  classificationId?: string,
) =>
  infiniteQueryOptions<
    CataloguePage,
    Error,
    CatalogueData,
    CatalogueKey,
    CataloguePageParam
  >({
    queryKey: publicQueryKeys.cataloguePages(search, classificationId),
    queryFn: restoreBeforeFailing(
      async ({
        pageParam,
        signal,
      }: QueryFunctionContext<
        CatalogueKey,
        CataloguePageParam
      >): Promise<CataloguePage> =>
        getPublishedCoursesPage({
          page: pageParam.page,
          perPage: 30,
          revision: pageParam.page > 1 ? pageParam.revision : undefined,
          search,
          classificationId,
          signal,
        }),
    ),
    structuralSharing: (previous, incoming) =>
      replaceEqualDeep(
        previous,
        keepPagesFromLastReset(incoming as CatalogueData),
      ),
    initialPageParam: {page: 1} as CataloguePageParam,
    getNextPageParam: lastPage =>
      lastPage.hasMore
        ? {page: lastPage.page + 1, revision: lastPage.revision}
        : undefined,
    staleTime: CATALOGUE_STALE_TIME_MS,
    ...(search ? {} : {gcTime: CATALOGUE_CACHE_MAX_AGE_MS}),
    // A failed refresh keeps the list; foreground retries it immediately.
    refetchOnWindowFocus: query =>
      query.state.status === 'error' ? 'always' : true,
  });

/** Pages merge by course id: a repeated course keeps its first position. */
export const catalogueCourses = (data: CatalogueData | undefined) => {
  if (!data) return null;
  const merged = new Map<string, Course>();
  data.pages.forEach(page =>
    page.courses.forEach(course => merged.set(course.id, course)),
  );
  return [...merged.values()];
};

/**
 * A course answered 404/410 by its details read. Remove it from every loaded
 * catalogue list (and therefore from the device snapshot). A list read that
 * was already in flight is restarted, so its older response cannot bring the
 * course back; other lists are marked stale and confirm on their next read.
 */
export const removeUnavailableCourse = async (
  client: QueryClient,
  courseId: string,
) => {
  const filters = {queryKey: publicQueryKeys.catalogue()};
  const inFlight = client
    .getQueryCache()
    .findAll({...filters, fetchStatus: 'fetching'})
    .map(query => query.queryKey);
  await client.cancelQueries(filters);
  client.setQueriesData<CatalogueData>(
    filters,
    data =>
      data && {
        ...data,
        pages: data.pages.map(page => ({
          ...page,
          courses: page.courses.filter(course => course.id !== courseId),
        })),
      },
  );
  await client.invalidateQueries({...filters, refetchType: 'none'});
  await Promise.all(
    inFlight.map(queryKey => client.refetchQueries({queryKey, exact: true})),
  );
};

/** Courses from the browse list already in memory or restored from device. */
export const knownCatalogueCourses = (client: QueryClient) =>
  catalogueCourses(
    client.getQueryData<CatalogueData>(publicQueryKeys.cataloguePages('')),
  ) ?? [];
