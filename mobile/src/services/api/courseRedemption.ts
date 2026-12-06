import courseAccessCode from '../../config/contracts/course_access_code.json';
import {publicRequest} from '../../constants/api';
import {
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
} from '../accountStorage';
import {normalizeHumanIdentifier} from '../../utils/unicodeText';
import {invalidateLearningProgress} from '../query/learningInvalidation';
import {numericCourseId} from './courseAccessValidation';
import {payload, valueAsBoolean} from './responseDecoding';

type CourseRedemptionDto = {
  code?: unknown;
  type?: unknown;
  access_type?: unknown;
  learning_access?: unknown;
  already_enrolled?: unknown;
  chat_available?: unknown;
  certificate_available?: unknown;
  projects_available?: unknown;
  course?: {id?: unknown; name?: unknown};
};

export const redeemCourseCode = async (
  code: string,
  expectedCourseId?: string,
) => {
  const normalizedCode = normalizeHumanIdentifier(code);
  if (
    !normalizedCode ||
    Array.from(normalizedCode).length > courseAccessCode.maximum_length
  ) {
    throw new Error('INVALID_COURSE_CODE');
  }
  const expectedCourseIdValue = expectedCourseId
    ? numericCourseId(expectedCourseId)
    : undefined;
  const boundary = await captureAccountSessionBoundary();
  const data = payload<CourseRedemptionDto>(
    await publicRequest.post('course-codes/redeem', {
      code: normalizedCode,
      course_id: expectedCourseIdValue,
    }),
  );
  assertAccountSessionBoundary(boundary);
  const returnedCourseId =
    data.course?.id === null || data.course?.id === undefined
      ? null
      : String(data.course.id);
  if (
    expectedCourseIdValue !== undefined &&
    returnedCourseId !== String(expectedCourseIdValue)
  ) {
    throw new Error('COURSE_CODE_CONTRACT_MISMATCH');
  }
  const learningAccess = valueAsBoolean(data.learning_access);
  if (learningAccess) {
    invalidateLearningProgress(boundary.scope, returnedCourseId ?? undefined);
  }
  return {
    code: normalizeHumanIdentifier(data.code || normalizedCode),
    type: String(data.type || ''),
    accessType: data.access_type ? String(data.access_type) : undefined,
    learningAccess,
    alreadyEnrolled: valueAsBoolean(data.already_enrolled),
    chatAvailable: valueAsBoolean(data.chat_available),
    projectsAvailable: valueAsBoolean(data.projects_available),
    certificateAvailable:
      data.certificate_available === undefined
        ? undefined
        : valueAsBoolean(data.certificate_available),
    courseId: returnedCourseId,
    courseName: data.course?.name ? String(data.course.name) : '',
  };
};
