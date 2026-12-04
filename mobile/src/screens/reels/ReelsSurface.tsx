import React, {useMemo} from 'react';
import {StyleSheet, View} from 'react-native';
import ReelsPager from './ReelsPager';
import CourseChatOverlay from '../../components/VideoPlayer/CourseChatOverlay';
import NotificationPermissionPrimer from '../../components/ui/NotificationPermissionPrimer';
import {
  ReelsConnectionNote,
  ReelsLoadingState,
  ReelsPreviewGate,
  ReelsUnavailableState,
} from './ReelsPresentation';
import type {ReelsController} from './useReelsController';
import {ReelsFeedContext} from './useReelsFeedRenderer';
import {useReelsCaptureProtection} from './useReelsCaptureProtection';

const ReelsSurface = (controller: ReelsController) => {
  const {course, feedItems, insets, layout, loadError, loading} = controller;
  const containsPaidReels = useMemo(
    () => feedItems.some(item => item.type === 'reel' && !item.reel.isPreview),
    [feedItems],
  );
  const capture = useReelsCaptureProtection(
    controller.feedState.screenFocused && containsPaidReels,
  );

  return (
    <View style={styles.screen} onLayout={controller.onLayout}>
      {loading || (!course && !loadError) || !layout.height ? (
        <ReelsLoadingState />
      ) : loadError || !course ? (
        <ReelsUnavailableState
          message={loadError}
          onPrimary={controller.onReload}
          onSecondary={controller.onBack}
          primaryLabel="إعادة المحاولة"
          secondaryLabel="العودة للكورسات"
          title="تعذّر فتح الكورس"
        />
      ) : !feedItems.length ? (
        <ReelsUnavailableState
          message="لا توجد مقاطع منشورة أو مشروع مفتوح لهذا الكورس"
          onPrimary={controller.onReload}
          onSecondary={controller.onEmptyCourseDetails}
          primaryLabel="تحديث المحتوى"
          secondaryLabel="فتح تفاصيل الكورس"
          title="لا يوجد مقطع متاح الآن"
        />
      ) : capture.failed ? (
        <ReelsUnavailableState
          message="حاول فتح الدرس مرة تانية"
          onPrimary={capture.retry}
          onSecondary={controller.onBack}
          primaryLabel="إعادة المحاولة"
          secondaryLabel="العودة للكورسات"
          title="تعذّر تشغيل الدرس"
        />
      ) : !capture.ready ? (
        <ReelsLoadingState />
      ) : (
        <ReelsFeedContext.Provider value={controller.feedState}>
          <ReelsPager
            key={`reels:${controller.identityKey}:${course.id}`}
            ref={controller.pagerRef}
            data={feedItems}
            renderItem={controller.renderItem}
            height={layout.height}
            initialIndex={Math.min(controller.currentIndex, feedItems.length - 1)}
            enabled={controller.scrollEnabled}
            onStart={controller.onPagingStarted}
            onSettle={controller.onPagingSettled}
          />
          {controller.previewGateVisible && (
            <ReelsPreviewGate
              bottomInset={insets.bottom}
              onBackToDetails={() => controller.showCourseDetails(false)}
              onStartLearning={() => controller.showCourseDetails(true)}
              topInset={insets.top}
            />
          )}
          {!!controller.connectionNote && !controller.previewGateVisible && (
            <ReelsConnectionNote
              message={controller.connectionNote}
              onPress={controller.onConnectionNotePress}
              topInset={insets.top}
            />
          )}
          {controller.canOpenCourseAssistant && (
            <CourseChatOverlay
              visible={controller.chatVisible}
              course={course}
              reel={controller.currentReel}
              onClose={controller.closeChat}
              onEntitlementChanged={controller.refreshCourseEntitlements}
            />
          )}
          <NotificationPermissionPrimer
            context="course"
            key={controller.reminderNudgeScopeKey}
            onClose={controller.closeReminderNudge}
            onEnable={controller.enableRemindersFromNudge}
            visible={controller.reminderNudgeVisible}
          />
        </ReelsFeedContext.Provider>
      )}
    </View>
  );
};

export default ReelsSurface;

const styles = StyleSheet.create({
  screen: {
    flex: 1,
    backgroundColor: '#000000',
  },
});
