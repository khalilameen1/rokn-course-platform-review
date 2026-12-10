import {
  AUTH_METHODS_MAX_AGE,
  decodeStoredMethods,
} from '../socialAuthMethodsContract';
import {roknApiUrl} from '../../constants/apiBaseUrl';
import {DEFAULT_MEDIA_COVER} from '../../assets/mediaArtwork';
import type {CoinTask} from '../api/coinTasks';
import type {CourseDetails} from '../api/courseContractTypes';
import type {PublishedCoursesPage} from '../api/courseContractTypes';
import {isApiRecord, numeric} from '../api/responseDecoding';
import {displayImageUrl} from '../api/courseFields';
import {
  cachedLearningCourseLimit,
  normalizeCachedLearningDashboard,
} from '../api/learningDashboardSnapshot';
import {PORTFOLIO_PAGE_SIZE} from '../api/portfolioContract';
import {z} from 'zod';
import type {Course} from '../../types/Course';
import {accountQueryKeys, isAccountScope, PUBLIC_QUERY_SCOPE} from './queryKeys';
import {
  PUBLIC_SETTINGS_MAX_AGE,
  revivePublicSettings,
} from '../publicAppSettingsContract';
import {
  PUBLIC_CONTENT_MAX_AGE,
  revivePublicContent,
} from '../publicContentContract';
import {
  MAX_FEATURE_SNAPSHOT_AGE,
  reviveProductFeatures,
} from '../productFeaturesContract';

/**
 * What each read persisted before TanStack Query, and for how long. The
 * device snapshot keeps exactly these reads and these ages; everything else
 * lives in memory only.
 *
 * `dehydrate` shapes data before it is written, `revive` validates and
 * rebuilds it on restore (returning `null` drops that entry, as the previous
 * hand-written readers did for damaged or foreign records).
 */
export type PersistedQueryPolicy = {
  maxAgeMs: number;
  /** Keep only the most recently updated entries of this family. */
  maxEntries?: number;
  accepts: (queryKey: readonly unknown[]) => boolean;
  dehydrate?: (data: unknown) => unknown;
  revive: (data: unknown, queryKey: readonly unknown[]) => unknown | null;
};

const HOUR = 60 * 60 * 1000;
const CATALOGUE_PAGE_LIMIT = 4;
export const CATALOGUE_CACHE_MAX_AGE_MS = 2 * HOUR;

type InfinitePages<T> = {pages: T[]; pageParams: unknown[]};

const isInfinitePages = (value: unknown): value is InfinitePages<unknown> =>
  isApiRecord(value) &&
  Array.isArray(value.pages) &&
  Array.isArray(value.pageParams) &&
  value.pages.length === value.pageParams.length;

const remoteImage = (image: unknown) => {
  const remoteUri = isApiRecord(image) ? displayImageUrl(image.uri) : undefined;
  return remoteUri ? {uri: remoteUri} : undefined;
};

/** Public catalogue: the first four browse pages for two hours, as before. */
const cataloguePolicy: PersistedQueryPolicy = {
  maxAgeMs: CATALOGUE_CACHE_MAX_AGE_MS,
  accepts: queryKey =>
    queryKey[0] === PUBLIC_QUERY_SCOPE &&
    queryKey[1] === 'catalogue' &&
    queryKey[2] === '',
  dehydrate: data => {
    if (!isInfinitePages(data)) return data;
    return {
      pages: (data.pages as PublishedCoursesPage[])
        .slice(0, CATALOGUE_PAGE_LIMIT)
        .map(page => ({
          ...page,
          // Bundled artwork ids are build-specific; keep only remote covers.
          courses: page.courses.map(course => {
            const publicCourse: Partial<Course> = {
              ...course,
              image: remoteImage(course.image),
            };
            delete publicCourse.owned;
            delete publicCourse.progress;
            return publicCourse;
          }),
        })),
      pageParams: data.pageParams.slice(0, CATALOGUE_PAGE_LIMIT),
    };
  },
  revive: data => {
    if (!isInfinitePages(data) || data.pages.length === 0) return null;
    const pages = data.pages as Array<Record<string, unknown>>;
    const first = pages[0];
    if (!isApiRecord(first) || first.page !== 1) return null;
    // One snapshot is one catalogue revision read from page one onward. A
    // page from another revision (or a gap) ends the usable prefix, as the
    // old per-page reader discarded a page whose revision did not match.
    const consistent: Array<Record<string, unknown>> = [];
    for (const [index, page] of pages.entries()) {
      if (
        !isApiRecord(page) ||
        page.page !== index + 1 ||
        !Number.isSafeInteger(page.revision) ||
        Number(page.revision) < 1 ||
        page.revision !== first.revision ||
        !Array.isArray(page.courses) ||
        !(page.courses as unknown[]).every(
          course =>
            isApiRecord(course) &&
            typeof course.id === 'string' &&
            typeof course.title === 'string' &&
            typeof course.isFree === 'boolean',
        )
      ) {
        break;
      }
      consistent.push(page);
    }
    if (!consistent.length) return null;
    return {
      pages: consistent.map(page => ({
        ...page,
        reset: false,
        courses: (page.courses as Array<Record<string, unknown>>).map(
          course => ({
            ...course,
            image: remoteImage(course.image) ?? DEFAULT_MEDIA_COVER,
            owned: false,
          }),
        ),
      })),
      pageParams: data.pageParams.slice(0, consistent.length),
    };
  },
};

/**
 * Course details were cached per account, but only a guest ever read them
 * back (signed-in failures stay errors, since details drive owned playback).
 * Keep the guest copy only, eight courses, 24 hours, without the learning
 * envelope.
 */
const courseDetailsPolicy: PersistedQueryPolicy = {
  maxAgeMs: 24 * HOUR,
  maxEntries: 8,
  accepts: queryKey =>
    typeof queryKey[0] === 'string' &&
    queryKey[0].startsWith('guest-') &&
    queryKey[1] === 'course-details',
  dehydrate: data =>
    isApiRecord(data)
      ? {course: data.course, learning: null, learningRead: null}
      : data,
  revive: (data, queryKey) => {
    if (!isApiRecord(data) || !isApiRecord(data.course)) return null;
    const course = data.course as CourseDetails;
    if (
      course.id !== queryKey[2] ||
      !Number.isInteger(course.publishedRevision) ||
      course.publishedRevision < 1 ||
      typeof course.title !== 'string' ||
      !Array.isArray(course.accessPlans)
    ) {
      return null;
    }
    return {
      course: {...course, fromCache: true},
      learning: null,
      learningRead: null,
    };
  },
};

const learningDashboardPolicy: PersistedQueryPolicy = {
  maxAgeMs: 6 * HOUR,
  accepts: queryKey =>
    isAccountScope(queryKey[0]) &&
    queryKey[1] === 'learning-dashboard' &&
    queryKey.length === 2,
  dehydrate: data => {
    if (!isApiRecord(data)) return data;
    // A partial read is persisted with the panels it kept, without its notice.
    const dashboard = {...data};
    delete dashboard.partialError;
    if (
      Array.isArray(dashboard.courses) &&
      dashboard.courses.length > cachedLearningCourseLimit &&
      isApiRecord(dashboard.shelf) &&
      Array.isArray(dashboard.shelf.remainingCourseIds)
    ) {
      const overflow = dashboard.courses.slice(cachedLearningCourseLimit);
      dashboard.shelf = {
        ...dashboard.shelf,
        remainingCourseIds: [
          ...new Set([
            ...overflow.filter(isApiRecord).map(course => course.id),
            ...dashboard.shelf.remainingCourseIds,
          ]),
        ],
      };
    }
    return {
      ...dashboard,
      courses: Array.isArray(dashboard.courses)
        ? dashboard.courses.slice(0, cachedLearningCourseLimit)
        : dashboard.courses,
    };
  },
  revive: data => normalizeCachedLearningDashboard(data),
};

const isNonNegativeFinite = (value: unknown) =>
  Number.isFinite(Number(value)) && Number(value) >= 0;

const balance = numeric.pipe(z.number().nonnegative());
const transaction = z.looseObject({
  id: z.string().min(1),
  label: z.string().refine(value => value.trim().length > 0),
  amount: numeric,
  occurred_at: z.string().optional(),
});
const walletSnapshot = z
  .looseObject({
    balance,
    paidBalance: balance,
    rewardBalance: balance,
    spendableBalance: balance.optional(),
    rewardContributionCap: balance.optional(),
    spendPolicy: z.literal('reward_first_then_paid').optional(),
    coinRules: z.array(z.string()),
    rewardRules: z.array(z.string()).optional(),
    transactions: z.array(transaction),
    rewardTransactions: z
      .array(
        transaction.extend({
          id: z.string().refine(value => value.trim().length > 0),
          amount: z.int().refine(value => value !== 0),
          category: z.string().optional(),
        }),
      )
      .optional(),
  })
  .refine(
    wallet =>
      wallet.paidBalance + wallet.rewardBalance === wallet.balance &&
      ((wallet.spendableBalance === undefined &&
        wallet.rewardContributionCap === undefined &&
        wallet.spendPolicy === undefined) ||
        (wallet.spendPolicy !== undefined &&
          wallet.rewardContributionCap !== undefined &&
          wallet.spendableBalance ===
            wallet.paidBalance +
              Math.min(wallet.rewardBalance, wallet.rewardContributionCap))),
  );

const validTasks = (value: unknown): value is CoinTask[] =>
  Array.isArray(value) &&
  value.every(
    item =>
      item &&
      typeof item.id === 'string' &&
      /^\d+$/.test(item.serverId) &&
      Number.isSafeInteger(Number(item.serverId)) &&
      Number(item.serverId) > 0 &&
      item.id === `production-${item.serverId}` &&
      typeof item.title === 'string' &&
      item.title.trim().length > 0 &&
      isNonNegativeFinite(item.reward) &&
      Number.isSafeInteger(Number(item.reward)) &&
      Number(item.reward) > 0 &&
      ['available', 'started', 'ready_to_claim', 'claimed'].includes(
        item.status,
      ) &&
      typeof item.actionKey === 'string' &&
      item.actionKey.trim().length > 0 &&
      typeof item.requiresExternalVisit === 'boolean' &&
      (item.url === undefined || typeof item.url === 'string'),
  );

/** The wallet snapshot had no age limit; it is replaced by every read. */
const walletPolicy = (
  keyFor: (scope: string) => readonly unknown[],
  revive: (value: unknown) => unknown | null,
): PersistedQueryPolicy => ({
  maxAgeMs: Number.POSITIVE_INFINITY,
  accepts: queryKey => {
    const [scope] = queryKey;
    if (!isAccountScope(scope)) return false;
    const expected = keyFor(scope);
    return (
      queryKey.length === expected.length &&
      expected.every((segment, index) => queryKey[index] === segment)
    );
  },
  revive,
});

const nonEmptyString = (value: unknown): value is string =>
  typeof value === 'string' && value.trim().length > 0;

const validSavedLesson = (value: unknown) =>
  isApiRecord(value) &&
  nonEmptyString(value.id) &&
  nonEmptyString(value.folderId) &&
  nonEmptyString(value.courseId) &&
  typeof value.folderName === 'string' &&
  typeof value.title === 'string' &&
  typeof value.courseTitle === 'string' &&
  typeof value.duration === 'string' &&
  (value.imageUrl === undefined || typeof value.imageUrl === 'string');

/**
 * Saved library: the first page of all saved lessons, 24 hours, per account,
 * as the previous page cache kept it. Offline the copy is one closed page (no
 * "عرض المزيد"); folder lists were never kept and still are not.
 */
const savedLessonsPolicy: PersistedQueryPolicy = {
  maxAgeMs: 24 * HOUR,
  accepts: queryKey =>
    isAccountScope(queryKey[0]) &&
    queryKey[1] === 'saved-lessons' &&
    queryKey[2] === 'all',
  dehydrate: data =>
    isInfinitePages(data)
      ? {pages: data.pages.slice(0, 1), pageParams: data.pageParams.slice(0, 1)}
      : data,
  revive: data => {
    if (!isInfinitePages(data) || data.pages.length === 0) return null;
    const first = data.pages[0];
    if (
      !isApiRecord(first) ||
      !Array.isArray(first.lessons) ||
      !first.lessons.every(validSavedLesson)
    ) {
      return null;
    }
    return {
      pages: [
        {
          lessons: first.lessons,
          page: 1,
          hasMore: false,
          total: first.lessons.length,
        },
      ],
      pageParams: [1],
    };
  },
};

const optional = (value: unknown, check: (value: unknown) => boolean) =>
  value === undefined || check(value);
const isString = (value: unknown) => typeof value === 'string';
const isBoolean = (value: unknown) => typeof value === 'boolean';
const isCount = (value: unknown) =>
  Number.isSafeInteger(value) && Number(value) >= 0;

const validPortfolioMedia = (value: unknown) =>
  isApiRecord(value) &&
  nonEmptyString(value.id) &&
  (value.type === 'image' || value.type === 'video') &&
  ['ready', 'processing', 'failed'].includes(String(value.status)) &&
  optional(value.uri, isString) &&
  optional(value.caption, isString) &&
  optional(value.urlExpiresAt, isString);

/** A gallery project as the screen models it, less its bundled cover asset. */
const validPortfolioProject = (value: unknown) =>
  isApiRecord(value) &&
  /^\d+$/.test(String(value.id)) &&
  typeof value.title === 'string' &&
  typeof value.summary === 'string' &&
  Array.isArray(value.tools) &&
  value.tools.every(isString) &&
  Array.isArray(value.media) &&
  value.media.every(validPortfolioMedia) &&
  typeof value.shareReady === 'boolean' &&
  (value.publicationState === undefined ||
    ['draft', 'uploading', 'published', 'deleting'].includes(
      String(value.publicationState),
    )) &&
  optional(value.publicId, isString) &&
  optional(value.coverMediaId, isString) &&
  optional(value.role, isString) &&
  optional(value.externalUrl, isString) &&
  optional(value.hidden, isBoolean) &&
  optional(value.featured, isBoolean) &&
  optional(value.sortOrder, isCount) &&
  optional(value.courseName, isString) &&
  optional(value.courseId, isString) &&
  optional(value.sourceProjectId, isString) &&
  optional(value.uploadedMediaCount, isCount) &&
  optional(value.expectedMediaCount, isCount);

const remoteCover = (cover: unknown) =>
  isApiRecord(cover) && nonEmptyString(cover.uri)
    ? {uri: cover.uri}
    : undefined;

/**
 * Keep one bounded portfolio page and migrate the previous flat snapshot.
 * Cursor continuation always starts from a fresh server page. Covers retain
 * only remote URLs because bundled artwork ids change between builds.
 */
const portfolioSnapshotPage = (data: unknown) => {
  if (Array.isArray(data)) {
    return {
      items: data.slice(0, PORTFOLIO_PAGE_SIZE),
      liveProjectCount: data.filter(
        project => isApiRecord(project) && project.shareReady === true,
      ).length,
    };
  }
  if (!isInfinitePages(data) || data.pageParams[0] !== null) return null;
  const first = data.pages[0];
  return isApiRecord(first) &&
    Array.isArray(first.items) &&
    isCount(first.liveProjectCount)
    ? {
        items: first.items.slice(0, PORTFOLIO_PAGE_SIZE),
        liveProjectCount: first.liveProjectCount,
      }
    : null;
};

const portfolioPolicy: PersistedQueryPolicy = {
  maxAgeMs: Number.POSITIVE_INFINITY,
  accepts: queryKey =>
    isAccountScope(queryKey[0]) && queryKey[1] === 'portfolio',
  dehydrate: data => {
    const page = portfolioSnapshotPage(data);
    if (!page) return data;
    return {
      pages: [
        {
          items: page.items.map(project =>
            isApiRecord(project)
              ? {...project, cover: remoteCover(project.cover)}
              : project,
          ),
          liveProjectCount: page.liveProjectCount,
          nextCursor: null,
        },
      ],
      pageParams: [null],
    };
  },
  revive: data => {
    const page = portfolioSnapshotPage(data);
    if (!page || !page.items.every(validPortfolioProject)) return null;
    const ids = new Set(page.items.map(project => String(project.id)));
    if (ids.size !== page.items.length) return null;
    return {
      pages: [
        {
          items: page.items.map(project => ({
            ...project,
            cover: remoteCover(project.cover) ?? DEFAULT_MEDIA_COVER,
            source: 'remote',
          })),
          liveProjectCount: page.liveProjectCount,
          nextCursor: null,
        },
      ],
      pageParams: [null],
    };
  },
};

const policies: Record<string, PersistedQueryPolicy> = {
  'app-settings': {
    get maxAgeMs() {
      return PUBLIC_SETTINGS_MAX_AGE;
    },
    accepts: key =>
      key[0] === PUBLIC_QUERY_SCOPE && key[2] === roknApiUrl && key[3] === 'ar',
    revive: data => revivePublicSettings(data),
  },
  'content-page': {
    get maxAgeMs() {
      return PUBLIC_CONTENT_MAX_AGE;
    },
    maxEntries: 5,
    accepts: key =>
      key[0] === PUBLIC_QUERY_SCOPE && key[2] === roknApiUrl && key[3] === 'ar',
    revive: data => revivePublicContent(data),
  },
  'product-features': {
    get maxAgeMs() {
      return MAX_FEATURE_SNAPSHOT_AGE;
    },
    accepts: key => key[0] === PUBLIC_QUERY_SCOPE && key[2] === roknApiUrl,
    revive: data => reviveProductFeatures(data),
  },
  'social-auth-methods': {
    maxAgeMs: AUTH_METHODS_MAX_AGE,
    accepts: key => key[0] === PUBLIC_QUERY_SCOPE && key[2] === roknApiUrl,
    revive: data => {
      try {
        const methods = decodeStoredMethods(data);
        return methods.providers.length ? methods : null;
      } catch {
        return null;
      }
    },
  },
  catalogue: cataloguePolicy,
  'course-details': courseDetailsPolicy,
  'learning-dashboard': learningDashboardPolicy,
  wallet: walletPolicy(
    scope => accountQueryKeys(scope).wallet(),
    data => walletSnapshot.safeParse(data).data ?? null,
  ),
  'coin-tasks': walletPolicy(
    scope => accountQueryKeys(scope).coinTasks(),
    data => (validTasks(data) ? data : null),
  ),
  'saved-lessons': savedLessonsPolicy,
  portfolio: portfolioPolicy,
};

export const persistedQueryPolicy = (
  queryKey: readonly unknown[],
): PersistedQueryPolicy | null => {
  const policy =
    typeof queryKey[1] === 'string' ? policies[queryKey[1]] : undefined;
  return policy && policy.accepts(queryKey) ? policy : null;
};

export const persistedQueryFamily = (queryKey: readonly unknown[]) =>
  `${String(queryKey[0])}:${String(queryKey[1])}`;
