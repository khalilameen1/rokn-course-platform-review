import React, {lazy, Suspense, useState} from 'react';
import {ActivityIndicator} from 'react-native';
import {CourseAccessNotice, CourseNoticeModal} from './CourseAccessNotice';
// Browsing an outline does not need the payment transport or its native providers.
const FirstCourseFeatureCheckout = lazy(
  () => import('./FirstCourseFeatureCheckout'),
);
const FullTrackUpgradeSheet = lazy(() => import('./FullTrackUpgradeSheet'));

type Props = {
  courseId: string;
  courseTitle: string;
  onClose: () => void;
  onReturnToPlayer?: () => void;
  firstPurchase?: boolean;
  onUpgraded?: () => void | Promise<void>;
  canOffer?: boolean;
};
export default function ProjectAccessPrompt({
  courseId,
  courseTitle,
  onClose,
  onReturnToPlayer,
  firstPurchase,
  onUpgraded,
  canOffer = true,
}: Props) {
  const [checkout, setCheckout] = useState(false);
  const dismiss = () => {
    onClose();
    onReturnToPlayer?.();
  };
  if (checkout) {
    return (
      <Suspense
        fallback={
          <ActivityIndicator accessibilityLabel="جارٍ عرض الاشتراكات" />
        }>
        {firstPurchase ? (
          <FirstCourseFeatureCheckout
            courseId={courseId}
            courseTitle={courseTitle}
            feature="project_submission"
            onClose={dismiss}
            onCompleted={onUpgraded}
          />
        ) : (
          <FullTrackUpgradeSheet
            visible
            courseId={courseId}
            courseTitle={courseTitle}
            requiredFeature="project_submission"
            onClose={dismiss}
            onUpgraded={onUpgraded}
          />
        )}
      </Suspense>
    );
  }
  return (
    <CourseNoticeModal visible onClose={dismiss}>
      {afterDismiss => (
        <CourseAccessNotice
          title="تسليم المشروع وتقييمه"
          body={
            canOffer ? 'متاح مع Plus أو Pro' : 'التسليم غير متاح في هذا الكورس'
          }
          action={canOffer ? 'عرض الاشتراكات' : undefined}
          onAction={() => afterDismiss(() => setCheckout(true))}
          dismiss={onReturnToPlayer ? 'متابعة المشاهدة' : 'رجوع للفهرس'}
          onClose={dismiss}
        />
      )}
    </CourseNoticeModal>
  );
}
