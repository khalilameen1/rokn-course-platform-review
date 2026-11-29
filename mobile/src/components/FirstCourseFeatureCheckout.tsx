import React from 'react';
import {useNavigation} from '@react-navigation/native';
import FullTrackUpgradeSheet from './FullTrackUpgradeSheet';
import {openGuestLogin} from '../navigation/journeyNavigation';
import type {RootNavigation} from '../navigation/types';

export default function FirstCourseFeatureCheckout({
  courseId,
  courseTitle,
  feature,
  onClose,
  onCompleted,
}: {
  courseId: string;
  courseTitle: string;
  feature: 'chat' | 'project_submission';
  onClose: () => void;
  onCompleted?: () => void | Promise<void>;
}) {
  const navigation = useNavigation<RootNavigation>();
  return (
    <FullTrackUpgradeSheet
      visible
      firstPurchase
      courseId={courseId}
      courseTitle={courseTitle}
      requiredFeature={feature}
      onClose={onClose}
      onUpgraded={onCompleted}
      onGuestCheckout={planCode => {
        onClose();
        openGuestLogin(navigation, {
          name: 'CourseDetails',
          params: {courseId, openPurchase: true, purchasePlanCode: planCode},
        });
      }}
    />
  );
}
