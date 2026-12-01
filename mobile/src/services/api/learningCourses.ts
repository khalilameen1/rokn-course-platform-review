import {
  DEFAULT_READ_RECOVERY_BUDGET_MS,
  publicRequest,
  type RoknRequestConfig,
} from '../../constants/api';
import {
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
} from '../accountStorage';
import {firstBoolean, isApiRecord, payload} from './responseDecoding';
import {
  mapLearningCoursesPayload,
  type CourseProgress,
} from './courseContracts';

export const LEARNING_SHELF_PAGE_SIZE = 24;

export type LearningShelf = {
  remainingCourseIds: string[];
  hasActive: boolean;
  allCompleted: boolean;
};

export const getLearningCourses = async (
  options: {
    signal?: AbortSignal;
    retryDeadlineAt?: number;
    includeEarnedCertificates?: boolean;
    courseId?: string;
    courseIds?: string[];
    onShelf?: (shelf: LearningShelf) => void;
  } = {},
): Promise<CourseProgress[]> => {
  const accountBoundary = await captureAccountSessionBoundary();
  const retryDeadlineAt =
    options.retryDeadlineAt ?? Date.now() + DEFAULT_READ_RECOVERY_BUDGET_MS;
  const courses: CourseProgress[] = [];
  const courseIds = new Set<string>();
  const requested = options.courseIds ? new Set(options.courseIds) : null;
  const cursors = new Set<string>();
  let cursor: string | undefined;

  for (let page = 0; page < 100; page += 1) {
    assertAccountSessionBoundary(accountBoundary);
    const data = payload<unknown>(
      await publicRequest.get('learning/courses', {
        signal: options.signal,
        params: {
          per_page: options.onShelf ? LEARNING_SHELF_PAGE_SIZE : 100,
          ...(options.onShelf ? {shelf: 1} : {}),
          ...(options.courseIds ? {course_ids: options.courseIds} : {}),
          ...(options.courseId ? {course_id: options.courseId} : {}),
          ...(cursor ? {cursor} : {}),
          ...(options.includeEarnedCertificates
            ? {include_earned_certificates: 1}
            : {}),
        },
        roknNetworkRetryDeadlineAt: retryDeadlineAt,
      } as RoknRequestConfig),
    );
    assertAccountSessionBoundary(accountBoundary);

    const pageCourses = mapLearningCoursesPayload(data, options.includeEarnedCertificates);
    if (!isApiRecord(data) || !isApiRecord(data.pagination)) {
      throw new Error('LEARNING_COURSES_PAGINATION_CONTRACT_INVALID');
    }
    const hasMore = firstBoolean(data.pagination.has_more);
    const nextCursor =
      typeof data.pagination.next_cursor === 'string'
        ? data.pagination.next_cursor.trim()
        : '';
    if (hasMore === undefined || (hasMore && !nextCursor)) {
      throw new Error('LEARNING_COURSES_PAGINATION_CONTRACT_INVALID');
    }

    pageCourses.forEach(course => {
      if (courseIds.has(course.id)) {
        throw new Error('LEARNING_COURSES_PAGINATION_CONTRACT_INVALID');
      }
      courseIds.add(course.id);
      if (!requested || requested.has(course.id)) courses.push(course);
    });

    if (options.onShelf && isApiRecord(data.shelf)) {
      const {remaining_course_ids: ids, has_active: active, all_completed: complete} = data.shelf;
      if (!Array.isArray(ids) || !ids.every(id => Number.isSafeInteger(id) && Number(id) > 0) ||
          typeof active !== 'boolean' || typeof complete !== 'boolean') {
        throw new Error('LEARNING_COURSES_PAGINATION_CONTRACT_INVALID');
      }
      options.onShelf({remainingCourseIds: ids.map(String), hasActive: active, allCompleted: complete});
      return courses;
    }
    if (requested && courses.length === requested.size) return courses;
    if (options.courseId) {
      // Older servers can return unscoped pages. Once the requested course
      // has arrived, its eligibility no longer depends on any later page.
      const course = pageCourses.find(item => item.id === options.courseId);
      if (course) return [course];
    }
    if (!hasMore) return options.courseId ? [] : courses;
    if (cursors.has(nextCursor)) {
      throw new Error('LEARNING_COURSES_PAGINATION_CONTRACT_INVALID');
    }
    cursors.add(nextCursor);
    cursor = nextCursor;
  }

  throw new Error('LEARNING_COURSES_PAGE_LIMIT_EXCEEDED');
};
