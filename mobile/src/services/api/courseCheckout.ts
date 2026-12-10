import {errorCode} from '../../utils/errorPayload';
import {publicRequest} from '../../constants/api';
import {
  captureAccountSessionBoundary,
  assertAccountSessionBoundary,
  type AccountSessionBoundary,
} from '../accountStorage';
import {invalidateLearningProgress} from '../query/learningInvalidation';
import {
  canonicalAccessPlanCode,
  isCourseCheckoutFeature,
  type CourseCheckoutFeature,
  numericCourseId,
} from './courseAccessValidation';
import {isApiRecord, payload} from './responseDecoding';

const COURSE_CHECKOUT_CHANNEL = 'direct';

export type CourseCheckoutMode = 'purchase' | 'upgrade';
export type {CourseCheckoutFeature} from './courseAccessValidation';
export type CourseCheckoutStatus =
  | 'quoted'
  | 'pending_payment'
  | 'completed'
  | 'cancelled'
  | 'expired'
  | 'reconfirm_required';
export type CourseCheckout = {
  id: string;
  channel: typeof COURSE_CHECKOUT_CHANNEL;
  fundingMode: 'course_payment';
  orderRef?: string;
  paymentUrl?: string;
  status: CourseCheckoutStatus;
  courseId: string;
  planCode: string;
  requiredFeature?: CourseCheckoutFeature;
  purchaseAccessActive?: boolean;
  courseRevision: number;
  originalPrice: number;
  discountAmount: number;
  finalPrice: number;
  paidCoins: number;
  rewardCoins: number;
  paidBalance?: number;
  rewardBalance: number;
  deficit: number;
  remainingPaidCoins?: number;
  remainingRewardCoins: number;
  expiresAt: string;
  canResumePayment?: boolean;
  paymentExpiresAt?: string;
};

const integer = (value: unknown) => {
  if (
    value === null ||
    value === undefined ||
    value === '' ||
    !Number.isSafeInteger(Number(value)) ||
    Number(value) < 0
  ) {
    throw new Error('API_CONTRACT_INVALID_COURSE_CHECKOUT');
  }
  return Number(value);
};

export function mapCourseCheckout(value: unknown): CourseCheckout {
  if (!isApiRecord(value) || !isApiRecord(value.allocation))
    throw new Error('API_CONTRACT_INVALID_COURSE_CHECKOUT');
  const id = String(value.id || '');
  const status = String(value.status || '') as CourseCheckoutStatus;
  const expiresAt = String(value.expires_at || '');
  const originalPrice = integer(value.original_price);
  const discountAmount = integer(value.discount_amount);
  const finalPrice = integer(value.final_price);
  const paidCoins = integer(value.allocation.paid_coins ?? 0);
  const rewardCoins = integer(value.allocation.reward_coins);
  const rewardBalance = integer(value.reward_balance);
  const deficit = integer(value.deficit ?? 0);
  const fundingMode = value.funding_mode;
  const purchase = isApiRecord(value.purchase) ? value.purchase : undefined;
  if (
    !/^[a-zA-Z0-9-]{1,100}$/.test(id) ||
    ![
      'quoted',
      'pending_payment',
      'completed',
      'cancelled',
      'expired',
      'reconfirm_required',
    ].includes(status) ||
    !Number.isFinite(Date.parse(expiresAt)) ||
    originalPrice !== finalPrice + discountAmount ||
    finalPrice < 1 ||
    paidCoins !== 0 ||
    deficit !== 0 ||
    value.currency !== 'EGP' ||
    value.channel !== COURSE_CHECKOUT_CHANNEL ||
    fundingMode !== 'course_payment' ||
    rewardCoins * integer(value.reward_coin_piastres) !== discountAmount ||
    rewardCoins > rewardBalance ||
    integer(value.course_revision) < 1
  ) {
    throw new Error('API_CONTRACT_INVALID_COURSE_CHECKOUT');
  }
  return {
    id,
    channel: value.channel,
    status,
    fundingMode: fundingMode,
    expiresAt,
    originalPrice,
    discountAmount,
    finalPrice,
    paidCoins,
    rewardCoins,
    ...(value.purchased_balance != null ? {paidBalance: integer(value.purchased_balance)} : {}),
    rewardBalance,
    deficit,
    courseId: String(numericCourseId(String(value.course_id))),
    planCode: canonicalAccessPlanCode(String(value.access_plan_code)),
    ...(isCourseCheckoutFeature(value.required_feature)
      ? {requiredFeature: value.required_feature}
      : {}),
    ...(typeof purchase?.access_active === 'boolean'
      ? {purchaseAccessActive: purchase.access_active}
      : {}),
    courseRevision: integer(value.course_revision),
    ...(value.remaining_purchased_balance != null
      ? {remainingPaidCoins: integer(value.remaining_purchased_balance)}
      : {}),
    remainingRewardCoins: integer(value.remaining_reward_balance),
    orderRef:
      isApiRecord(value.payment) && typeof value.payment.order_ref === 'string'
        ? value.payment.order_ref
        : undefined,
    paymentUrl:
      isApiRecord(value.payment) &&
      typeof value.payment.checkout_url === 'string'
        ? value.payment.checkout_url
        : undefined,
    canResumePayment:
      isApiRecord(value.payment) && value.payment.can_resume === true,
    paymentExpiresAt:
      isApiRecord(value.payment) && typeof value.payment.expires_at === 'string'
        ? value.payment.expires_at
        : undefined,
  };
}

type CheckoutIdentity = {id: string} | {courseId: string};

const observeCourseCheckout = (
  value: unknown,
  scope: string,
  expected: CheckoutIdentity,
): CourseCheckout => {
  const checkout = mapCourseCheckout(value);
  const matches =
    'id' in expected
      ? checkout.id === expected.id
      : checkout.courseId === expected.courseId;
  if (!matches) throw new Error('API_CONTRACT_INVALID_COURSE_CHECKOUT');
  if (checkout.status === 'completed') {
    // A receipt can outlive the sheet and its access may since be refunded.
    // Refresh current entitlements from the server for this account.
    invalidateLearningProgress(scope, checkout.courseId);
  }
  return checkout;
};

const scoped = async (
  expected: CheckoutIdentity,
  request: (boundary: AccountSessionBoundary) => Promise<unknown>,
) => {
  const boundary = await captureAccountSessionBoundary();
  const response = await request(boundary);
  assertAccountSessionBoundary(boundary);
  return observeCourseCheckout(payload(response), boundary.scope, expected);
};

export const quoteCourseCheckout = async (input: {
  courseId: string;
  planCode: string;
  mode: CourseCheckoutMode;
  requiredFeature?: CourseCheckoutFeature;
}) => {
  const courseId = numericCourseId(input.courseId);
  return scoped({courseId: String(courseId)}, () =>
    publicRequest.post('course-checkouts', {
      course_id: courseId,
      access_plan_code: canonicalAccessPlanCode(input.planCode),
      mode: input.mode,
      ...(input.requiredFeature
        ? {required_feature: input.requiredFeature}
        : {}),
      channel: COURSE_CHECKOUT_CHANNEL,
      funding_mode: 'course_payment',
    }),
  );
};

export const getCourseCheckout = (id: string) =>
  scoped({id}, () =>
    publicRequest.get(`course-checkouts/${encodeURIComponent(id)}`),
  );
export const resumeCourseCheckout = async (id: string) => {
  const path = `course-checkouts/${encodeURIComponent(id)}`;
  let readOnly = false;
  const checkout = await scoped({id}, async boundary => {
    try {
      return await publicRequest.post(`${path}/resume`);
    } catch (error) {
      const code = errorCode(error);
      if (
        code !== 'recovery_in_progress' &&
        code !== 'feature_temporarily_unavailable'
      )
        throw error;
      assertAccountSessionBoundary(boundary);
      readOnly = true;
      return publicRequest.get(path);
    }
  });
  return readOnly ? {...checkout, canResumePayment: false} : checkout;
};
export const getLatestCourseCheckout = async (
  courseId: string,
): Promise<CourseCheckout | null> => {
  const expectedCourseId = numericCourseId(courseId);
  const boundary = await captureAccountSessionBoundary();
  const response = await publicRequest.get('course-checkouts', {
    params: {course_id: expectedCourseId},
  });
  assertAccountSessionBoundary(boundary);
  const value = payload(response);
  return value === null
    ? null
    : observeCourseCheckout(value, boundary.scope, {
        courseId: String(expectedCourseId),
      });
};
export const authorizeCourseCheckout = (id: string) =>
  scoped({id}, () =>
    publicRequest.post(`course-checkouts/${encodeURIComponent(id)}/authorize`),
  );
export const cancelCourseCheckout = (id: string) =>
  scoped({id}, () =>
    publicRequest.post(`course-checkouts/${encodeURIComponent(id)}/cancel`),
  );
