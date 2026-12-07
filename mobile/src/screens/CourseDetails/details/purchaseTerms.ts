import {coursePlanPrice} from '../../../services/api/coursePlanPrice';
import type {CourseDetails} from '../../../services/roknApi';

export const courseRequiresWallet = (
  course: Pick<CourseDetails, 'price' | 'accessPlans'> | null,
): boolean =>
  Boolean(
    course &&
      (course.accessPlans.length
        ? course.accessPlans.some(plan => (coursePlanPrice(plan) ?? 0) > 0)
        : (course.price ?? 0) > 0),
  );
