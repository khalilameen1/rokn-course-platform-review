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

export const getLearningCourses = async (
  options: {
    signal?: AbortSignal;
    retryDeadlineAt?: number;
    includeEarnedCertificates?: boolean;
    courseId?: string;
    courseIds?: string[];
  } = {},
): Promise<CourseProgress[]> => {
  const accountBoundary = await captureAccountSessionBoundary();
  const retryDeadlineAt =
    options.retryDeadlineAt ?? Date.now() + DEFAULT_READ_RECOVERY_BUDGET_MS;
  const courses: CourseProgress[] = [];
  const courseIds = new Set<string>();
  const cursors = new Set<string>();
  let cursor: string | undefined;

  for (let page = 0; page < 100; page += 1) {
    assertAccountSessionBoundary(accountBoundary);
    const data = payload<unknown>(
      await publicRequest.get('learning/courses', {
        signal: options.signal,
        params: {
          per_page: 100,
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
      courses.push(course);
    });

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
