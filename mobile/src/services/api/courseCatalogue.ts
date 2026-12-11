import {
  DEFAULT_READ_RECOVERY_BUDGET_MS,
  publicRequest,
  type RoknRequestConfig,
} from '../../constants/api';
import pageLimits from '../../config/contracts/catalogue_page_limits.json';
import {catalogueSearchTerm} from '../../utils/searchText';
import {payload} from './responseDecoding';
import {catalogueHomeRows} from './courseCatalogueContract';
import {
  mapCatalogueCoursesPayload,
  type PublishedCoursesPage,
} from './courseContracts';

type CatalogueFailure = {
  code?: unknown;
  status?: unknown;
  data?: {code?: unknown; data?: {code?: unknown}};
  response?: {
    status?: unknown;
    data?: {code?: unknown; data?: {code?: unknown}};
  };
};

const isCatalogueChanged = (error: unknown) => {
  const failure = error as CatalogueFailure;
  const status = Number(failure.status ?? failure.response?.status ?? 0);
  const code = String(
    failure.data?.code ??
      failure.data?.data?.code ??
      failure.response?.data?.code ??
      failure.response?.data?.data?.code ??
      '',
  );
  return (
    failure.code === 'catalogue_changed' ||
    (status === 409 && code === 'catalogue_changed')
  );
};

export const getPublishedCoursesPage = async ({
  page = 1,
  perPage = 30,
  search = '',
  classificationId,
  revision,
  signal,
  revisionConflictRetry = true,
}: {
  page?: number;
  perPage?: number;
  search?: string;
  classificationId?: string;
  revision?: number;
  signal?: AbortSignal;
  revisionConflictRetry?: boolean;
} = {}): Promise<PublishedCoursesPage> => {
  const safePage = Math.max(1, Math.floor(page));
  const normalizedSearch = catalogueSearchTerm(search);
  const searching = Boolean(classificationId || normalizedSearch);
  const expectedRevision =
    Number.isSafeInteger(revision) && Number(revision) > 0
      ? Number(revision)
      : undefined;
  const safePerPage = Math.max(
    1,
    Math.min(
      searching ? pageLimits.search : pageLimits.browse,
      Math.floor(perPage),
    ),
  );
  const retryDeadlineAt = Date.now() + DEFAULT_READ_RECOVERY_BUDGET_MS;

  try {
    const response = await publicRequest.get(
      searching ? 'search/courses' : 'courses/list',
      {
        // Published discovery is account-neutral. Binding it to an optional
        // bearer makes a cold-start guest request fail if secure-session
        // restore finishes while the response is in flight. Ownership is
        // applied independently by useCourseAccessOverlay after bootstrap.
        skipAuthorization: true,
        roknNetworkRetryDeadlineAt: retryDeadlineAt,
        signal,
        params: {
          page: safePage,
          per_page: safePerPage,
          ...(classificationId
            ? {classification_id: classificationId}
            : normalizedSearch
            ? {q: normalizedSearch}
            : {}),
          ...(safePage > 1 && expectedRevision
            ? {catalogue_revision: expectedRevision}
            : {}),
        },
      } as RoknRequestConfig,
    );
    const data = payload(response);
    const responseRevision = Number(data?.catalogue_revision);
    if (!Number.isSafeInteger(responseRevision) || responseRevision < 1) {
      throw new Error('COURSE_CATALOGUE_CONTRACT_INVALID');
    }
    if (
      safePage > 1 &&
      expectedRevision !== undefined &&
      responseRevision !== expectedRevision
    ) {
      throw Object.assign(new Error('CATALOGUE_CHANGED'), {
        code: 'catalogue_changed',
      });
    }
    const list = searching ? data?.items : data?.courses;
    const pagination = data?.pagination;
    if (!Array.isArray(list) || !pagination || typeof pagination !== 'object') {
      throw new Error('COURSE_CATALOGUE_CONTRACT_INVALID');
    }
    const pageRecord = pagination as Record<string, unknown>;
    const currentPage = Number(pageRecord.current_page);
    const lastPage = Number(pageRecord.last_page);
    const total = Number(pageRecord.total);
    if (
      !Number.isSafeInteger(currentPage) ||
      currentPage !== safePage ||
      !Number.isSafeInteger(lastPage) ||
      lastPage < 1 ||
      !Number.isSafeInteger(total) ||
      total < 0
    ) {
      throw new Error('COURSE_CATALOGUE_CONTRACT_INVALID');
    }
    return {
      courses: mapCatalogueCoursesPayload(list, searching),
      ...(!searching && currentPage === 1 && Array.isArray(data.home_rows)
        ? {homeRows: catalogueHomeRows(data.home_rows)}
        : {}),
      page: currentPage,
      hasMore: currentPage < lastPage,
      total,
      revision: responseRevision,
    };
  } catch (error) {
    // A later page from another catalogue revision restarts at page one; the
    // caller replaces its pages with that reset page.
    const catalogueChanged = !signal?.aborted && isCatalogueChanged(error);
    if (catalogueChanged && revisionConflictRetry) {
      const replacement = await getPublishedCoursesPage({
        page: safePage > 1 ? 1 : safePage,
        perPage: safePerPage,
        search: normalizedSearch,
        classificationId,
        signal,
        revisionConflictRetry: false,
      });
      return safePage > 1 ? {...replacement, reset: true} : replacement;
    }
    throw error;
  }
};
