import React from 'react';
import {CourseAccessNotice} from '../../CourseAccessNotice';
import {subscriptionMessages} from '../../../constants/subscriptionMessages';
import type {CourseChatUpgradeStatus} from './useCourseChatUpgrade';
import {learnerCopy} from '../../../constants/learnerCopy';

export const CourseChatGate = ({
  accessUnavailable,
  grant,
  onClose,
  courseAccessRequired,
  courseChatUnavailable,
  onOpenCourseAccess,
  onUpgrade,
  planLimitReached,
  upgradeStatus,
  onRetryUpgrade,
}: {
  accessUnavailable: boolean;
  grant?: boolean;
  onClose?: () => void;
  courseAccessRequired: boolean;
  courseChatUnavailable: boolean;
  onOpenCourseAccess: () => void;
  onUpgrade: () => void;
  planLimitReached: boolean;
  upgradeStatus: CourseChatUpgradeStatus;
  onRetryUpgrade: () => void;
}) => {
  const message = courseAccessRequired
    ? subscriptionMessages.chatSubscribe
    : planLimitReached
    ? subscriptionMessages.chatExhausted
    : grant
    ? {
        title: 'الشات مش متاح في اشتراكك',
        body: 'تقدر تكمّل مشاهدة الكورس كله مجانًا\nولو حابب تسأل مدرب رُكن تقدر تشترك في Plus أو Pro',
        action: 'عرض الاشتراكات',
      }
    : subscriptionMessages.chatUpgrade;
  const needsUpgrade =
    !accessUnavailable && !courseChatUnavailable && !courseAccessRequired;
  const checking = needsUpgrade && ['idle', 'loading'].includes(upgradeStatus);
  const unavailable = needsUpgrade && upgradeStatus === 'unavailable';
  const failed = needsUpgrade && upgradeStatus === 'error';
  const upgradeTitle = checking
    ? 'نتحقق من خيارات اشتراكك'
    : failed
    ? 'تعذّر التحقق من الترقية'
    : unavailable && !planLimitReached
    ? 'الشات غير متاح في اشتراكك'
    : message.title;
  const upgradeBody = checking
    ? 'جارٍ التحقق من الترقية المتاحة'
    : failed
    ? learnerCopy.retry
    : unavailable
    ? planLimitReached
      ? 'لا يوجد اشتراك أعلى يتيح رسائل إضافية لهذا الكورس'
      : 'لا توجد ترقية للشات متاحة لهذا الكورس'
    : message.body;
  const actionLabel = failed ? 'إعادة المحاولة' : message.action;
  const canAct =
    !accessUnavailable &&
    !courseChatUnavailable &&
    (courseAccessRequired || upgradeStatus === 'available' || failed);
  return (
    <CourseAccessNotice
      title={
        accessUnavailable
          ? 'الشات غير متاح الآن'
          : courseChatUnavailable
          ? 'الشات غير متاح في هذا الكورس'
          : needsUpgrade
          ? upgradeTitle
          : message.title
      }
      body={
        accessUnavailable
          ? 'أغلق الشات وحدّث الكورس قبل المحاولة مرة أخرى'
          : courseChatUnavailable
          ? 'يمكنك متابعة مشاهدة الكورس'
          : needsUpgrade
          ? upgradeBody
          : message.body
      }
      action={canAct ? actionLabel : undefined}
      onAction={
        courseAccessRequired
          ? onOpenCourseAccess
          : failed
          ? onRetryUpgrade
          : onUpgrade
      }
      dismiss="متابعة المشاهدة"
      onClose={onClose}
    />
  );
};
