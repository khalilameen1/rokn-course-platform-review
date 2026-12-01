import {extractApiToken} from '../accountStorage';
import {peekSecureSession} from '../secureSession';

export {getPublishedCourses, getPublishedCoursesPage} from './courseCatalogue';
export {
  getCourseDetails,
  getCourseDetailsSnapshot,
  isCourseUnavailableError,
  type CourseDetailsSnapshot,
} from './courseDetails';
export {getLearningCourses, LEARNING_SHELF_PAGE_SIZE} from './learningCourses';
export {
  deleteCourseRating,
  rateCourse,
  type CourseRatingResult,
} from './courseRatings';
export type {
  CourseAccessPlan,
  CourseDetails,
  CourseModulePreview,
  CourseProgress,
  PublishedCoursesPage,
} from './courseContracts';

export const hasSession = async () => {
  const snapshot = peekSecureSession();
  return snapshot.ready && Boolean(extractApiToken(snapshot.session));
};
