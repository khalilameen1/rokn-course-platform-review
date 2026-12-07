import {minimumCoursePrice} from '../../../services/api/coursePlanPrice';
import {CAN_START_COIN_CHECKOUT} from '../../../constants/distribution';
import type {
  CourseAccessPlan,
  CourseDetails as CourseDetailsDto,
} from '../../../services/roknApi';
import {courseRequiresWallet} from './purchaseTerms';

type CourseDetailsPresentationInput = {
  remoteCourse: CourseDetailsDto | null;
  remoteError: string;
  remoteLoading: boolean;
  remoteSession: boolean | null;
  selectedPlanCode: string;
};

export const selectCourseDetailsPresentation = ({
  remoteCourse,
  remoteError,
  remoteLoading,
  remoteSession,
  selectedPlanCode,
}: CourseDetailsPresentationInput) => {
  const baseCoursePrice = remoteCourse?.price ?? null;
  const accessPlans: CourseAccessPlan[] = remoteCourse?.accessPlans || [];
  const selectedPlan =
    accessPlans.find(plan => plan.code === selectedPlanCode) ||
    accessPlans.find(plan => plan.code === 'guided') ||
    accessPlans[0];
  const coursePrice = accessPlans.length
    ? minimumCoursePrice(accessPlans)
    : baseCoursePrice;
  const courseTitle = remoteCourse?.title || 'كورس ركن';
  const courseDescription = remoteCourse?.description || '';
  const reelCount = remoteCourse?.reelCount || 0;
  const projectCount = remoteCourse?.projectCount || 0;
  const previewReelCount = remoteCourse?.previewReelCount || 0;
  const hasPreview = previewReelCount > 0;

  // Course details is the only entitlement snapshot on this screen. Keeping
  // a second ownership boolean lets a late read turn a completed purchase
  // back into a buy CTA (or the reverse).
  const owned = remoteCourse?.owned === true;
  const pageReady = Boolean(remoteCourse) && !remoteLoading;
  const requiresWallet = courseRequiresWallet(remoteCourse);
  const started = owned && remoteCourse?.started === true;
  const primaryAction = remoteError
    ? ({kind: 'disabled', label: 'تعذّر تحميل التفاصيل'} as const)
    : !pageReady || remoteSession === null
    ? ({kind: 'disabled', label: 'جارٍ تجهيز الكورس'} as const)
    : owned
    ? started
      ? ({kind: 'resume', label: 'استكمل الكورس'} as const)
      : ({kind: 'start', label: 'ابدأ الكورس'} as const)
    : remoteSession === false && requiresWallet && CAN_START_COIN_CHECKOUT
    ? ({kind: 'login', label: 'اشترِ الآن'} as const)
    : remoteSession === false && hasPreview
    ? ({kind: 'preview', label: 'شاهد مجانًا'} as const)
    : remoteSession === false
    ? ({kind: 'login', label: 'سجّل الدخول لفتح الكورس'} as const)
    : coursePrice === null
    ? ({kind: 'price_unavailable', label: 'السعر لم يُنشر بعد'} as const)
    : !CAN_START_COIN_CHECKOUT && hasPreview
    ? ({kind: 'preview', label: 'شاهد مجانًا'} as const)
    : !CAN_START_COIN_CHECKOUT
    ? ({kind: 'checkout_unavailable', label: 'الشراء غير متاح الآن'} as const)
    : // Opening plan choices is not a debit. The sheet obtains an authoritative
    // quote before payment; unrelated wallet/store reads cannot block entry.
    accessPlans.length > 1
    ? ({
        kind: 'choose_plan',
        label: requiresWallet ? 'اشترِ الآن' : 'اختر الاشتراك',
      } as const)
    : coursePrice === 0
    ? ({kind: 'free', label: 'ابدأ التعلّم مجانًا'} as const)
    : ({kind: 'purchase', label: 'اشترِ الآن'} as const);
  const canChooseAccess =
    !owned && pageReady && !remoteError && remoteSession === true;
  const showSecondaryPreview =
    !owned &&
    hasPreview &&
    pageReady &&
    CAN_START_COIN_CHECKOUT &&
    primaryAction.kind !== 'preview';
  const ratingsCount = remoteCourse?.ratingsCount ?? 0;
  const ratingAverage = remoteCourse?.ratingAverage ?? null;
  const studentsCount = remoteCourse?.studentsCount ?? 0;
  const durationMinutes = remoteCourse?.durationMinutes ?? null;

  return {
    accessPlans,
    canChooseAccess,
    courseDescription,
    coursePrice,
    courseTitle,
    durationMinutes,
    hasPreview,
    owned,
    pageReady,
    previewReelCount,
    primaryAction,
    primaryActionDisabled: primaryAction.kind === 'disabled',
    primaryActionLabel: primaryAction.label,
    projectCount,
    ratingAverage,
    ratingsCount,
    reelCount,
    selectedPlan,
    showSecondaryPreview,
    started,
    studentsCount,
  };
};

export type CoursePrimaryAction = ReturnType<
  typeof selectCourseDetailsPresentation
>['primaryAction'];
