import min from 'lodash/min';
import type {CourseAccessPlan} from './courseContractTypes';

type PriceFields = Pick<CourseAccessPlan, 'priceEgp'>;

export const coursePlanPrice = (plan: PriceFields) =>
  plan.priceEgp ?? null;

export const minimumCoursePrice = (plans: PriceFields[]) =>
  min(plans.map(coursePlanPrice).filter((price): price is number => price !== null)) ?? null;
