import {
  useFocusEffect,
  useIsFocused,
  useNavigation,
  useRoute,
} from '@react-navigation/native';
import React, {useCallback, useEffect, useRef, useState} from 'react';
import {NativeModules, Platform, Pressable, ScrollView, Text, View} from 'react-native';
import {useSelector} from 'react-redux';
import {useSafeAreaInsets} from 'react-native-safe-area-context';
import {useResponsiveLayout} from '../../constants/designSystem';
import {sessionIdentityKey} from '../../services/accountStorage';
import {useAppForegroundState} from '../../hooks/useAppActiveState';
import {goBackOrHome} from '../../navigation/rootNavigation';
import {openRootTab} from '../../navigation/rootRoutes';
import type {RootNavigation, RootRoute} from '../../navigation/types';
import {preloadReelsScreenWhenIdle} from '../../navigation/getReelsScreen';
import {trackProductEvent} from '../../services/productAnalytics';
import type {RootState} from '../../store/store';
import {
  CoursePurchaseDialog,
  CourseRetentionDialog,
} from './details/PurchaseDialogs';
import {
  CourseActionBar,
  CourseBody,
  CourseHero,
  CourseIntro,
  CourseRatingAction,
} from './details/sections';
import styles from './details/styles';
import {useCourseDetailsData} from './details/useCourseDetailsData';
import {useCoursePurchase} from './details/useCoursePurchase';
import {useCourseRating} from './details/useCourseRating';

export default function CourseDetails() {
  const route = useRoute<RootRoute<'CourseDetails'>>();
  const navigation = useNavigation<RootNavigation>();
  const insets = useSafeAreaInsets();
  const layout = useResponsiveLayout();
  const appIsActive = useAppForegroundState();
  const screenFocused = useIsFocused();
  const storedUser = useSelector((state: RootState) => state.auth.userData);
  const identityKey = sessionIdentityKey(storedUser);
  const courseId = String(route.params?.courseId || '');
  const [activeTab, setActiveTab] = useState<'about' | 'outline'>('about');
  useEffect(() => {
    if (route.params?.openFullTrackUpgrade) setActiveTab('outline');
  }, [route.params?.openFullTrackUpgrade]);
  const [notice, setNotice] = useState('');
  const courseDetailsFocusedOnceRef = useRef(false);
  const previousAppActiveRef = useRef(appIsActive);
  const reelsNavigationFlightRef = useRef(false);

  const details = useCourseDetailsData({courseId, identityKey});
  const {course} = details;
  const reloadCourse = course.reload;
  const prepareLearningNavigation = course.prepareLearningNavigation;

  const purchase = useCoursePurchase({
    courseId,
    data: details,
    identityKey,
    presentationActive: appIsActive && screenFocused,
    navigation,
    routeParams: route.params,
    setNotice,
  });

  const {
    courseTitle,
    durationMinutes,
    owned,
    pageReady,
    previewReelCount,
    primaryActionDisabled,
    primaryActionLabel,
    showSecondaryPreview,
    ratingAverage,
    ratingsCount,
    studentsCount,
  } = purchase.presentation;
  const runPrimaryAction = purchase.runPrimaryAction;

  const previewUrl = !owned && !course.value?.fromCache && course.learningValue?.id === courseId
    ? course.learningValue.modules
        .map(module => module.reels.find(reel => reel.isPreview && reel.videoUrl.trim()))
        .find(Boolean)?.videoUrl
    : undefined;
  useEffect(() => {
    if (!screenFocused || !appIsActive || !pageReady || (!owned && !previewReelCount)) return;
    const bridge = Platform.OS === 'android' && previewUrl?.startsWith('https://')
      ? NativeModules.RoknReelPreload : undefined;
    let warming = false;
    const cancelIdle = preloadReelsScreenWhenIdle(() => {
      if (bridge?.warmPreview && previewUrl) {
        warming = true;
        bridge.warmPreview(previewUrl);
      }
    });
    return () => {
      cancelIdle?.();
      if (warming) bridge.warmPreview('');
    };
  }, [appIsActive, owned, pageReady, previewReelCount, previewUrl, screenFocused]);

  useFocusEffect(
    useCallback(() => {
      reelsNavigationFlightRef.current = false;
      if (courseDetailsFocusedOnceRef.current) reloadCourse();
      courseDetailsFocusedOnceRef.current = true;
    }, [reloadCourse]),
  );

  useEffect(() => {
    const becameActive = appIsActive && !previousAppActiveRef.current;
    previousAppActiveRef.current = appIsActive;
    if (becameActive && screenFocused) reloadCourse();
  }, [appIsActive, reloadCourse, screenFocused]);

  const rating = useCourseRating({
    course: course.value,
    courseId,
    identityKey,
    owned,
    reload: reloadCourse,
    serverSession: course.session,
    setCourse: course.setValue,
    setNotice,
  });

  const startCourse = useCallback(
    (resumeAfterPurchase = false) => {
      if (reelsNavigationFlightRef.current) return;
      reelsNavigationFlightRef.current = true;
      const resumeReelId =
        resumeAfterPurchase && route.params?.resumeAfterPreview
          ? String(route.params?.resumeReelId || '').trim()
          : '';
      if (resumeAfterPurchase) {
        navigation.setParams({
          resumeAfterPreview: false,
          resumeReelId: undefined,
        });
      }
      navigation.navigate('Reels', {
        courseId,
        learningHandoffKey: prepareLearningNavigation(),
        reelId: undefined,
        lessonId: undefined,
        projectId: undefined,
        continueAfterReelId: resumeReelId || undefined,
        preview: false,
        previewCount: undefined,
        initialReelIndex: undefined,
        initialPositionSeconds: undefined,
      });
    },
    [
      courseId,
      navigation,
      prepareLearningNavigation,
      route.params?.resumeAfterPreview,
      route.params?.resumeReelId,
    ],
  );

  const startPreview = useCallback(
    (reelId?: string) => {
      if (reelsNavigationFlightRef.current) return;
      reelsNavigationFlightRef.current = true;
      void trackProductEvent({
        event_name: 'sample_started',
        screen_key: 'course_details',
        course_id: courseId,
      });
      navigation.navigate('Reels', {
        courseId,
        learningHandoffKey: prepareLearningNavigation(),
        reelId: reelId || undefined,
        lessonId: undefined,
        projectId: undefined,
        preview: true,
        previewCount: previewReelCount,
        initialReelIndex: undefined,
        initialPositionSeconds: undefined,
      });
    },
    [courseId, navigation, prepareLearningNavigation, previewReelCount],
  );

  const handlePrimaryAction = useCallback(() => {
    runPrimaryAction({
      onPreview: () => startPreview(),
      onStart: () => startCourse(),
    });
  }, [runPrimaryAction, startCourse, startPreview]);

  // Reuse the route intent that Reels and login use to open the subscription
  // sheet; it already handles guests, plan restore and unavailable checkout.
  const openPaywallForLockedItem = useCallback(() => {
    navigation.setParams({openPurchase: true, purchasePlanCode: undefined});
  }, [navigation]);
  const handleFullTrackUpgradePrompt = useCallback(() => {
    navigation.setParams({openFullTrackUpgrade: false});
  }, [navigation]);

  const openCertificates = useCallback(() => {
    navigation.navigate('CourseCertificate', {courseId: String(courseId)});
  }, [courseId, navigation]);

  const heroHeight = Math.min(
    440,
    (layout.contentWidth - layout.gutter * 2) * 0.625,
  );

  return (
    <View style={[styles.screen, {paddingTop: insets.top}]}>
      <ScrollView
        style={styles.scroll}
        contentContainerStyle={styles.scrollContent}
        showsVerticalScrollIndicator={false}>
        <CourseHero
          onPreview={() => startPreview()}
          previewAvailable={showSecondaryPreview}
          remoteError={course.error}
          courseTitle={courseTitle}
          gutter={layout.gutter}
          heroHeight={heroHeight}
          maxContentWidth={layout.maxContentWidth}
          onBack={() => goBackOrHome(navigation)}
          remoteCourse={course.value}
        />

        <View
          style={[
            styles.content,
            {
              paddingHorizontal: layout.gutter,
              maxWidth: layout.maxContentWidth,
            },
          ]}>
          {!!course.value && (
            <CourseIntro
              courseTitle={courseTitle}
              durationMinutes={durationMinutes}
              onPreview={() => startPreview()}
              pageReady={pageReady}
              ratingAverage={ratingAverage}
              ratingsCount={ratingsCount}
              remoteCourse={course.value}
              remoteError={course.error}
              showSecondaryPreview={showSecondaryPreview}
              studentsCount={studentsCount}
            />
          )}
          {course.value?.fromCache === true && (
            <Pressable
              accessibilityRole="button"
              onPress={reloadCourse}
              style={({pressed}) => [
                styles.cachedDetailsNotice,
                pressed && styles.pressed,
              ]}>
              <Text style={styles.cachedDetailsText}>
                نعرض آخر تفاصيل محفوظة
              </Text>
              <Text style={styles.cachedDetailsAction}>إعادة المحاولة</Text>
            </Pressable>
          )}
          {!!(notice || course.notice) &&
            purchase.dialog.dialogStep === null && (
              <Text style={[styles.notice, styles.inlineNotice]}>
                {notice || course.notice}
              </Text>
            )}
          <CourseBody
            activeTab={activeTab}
            onFullTrackUpgradeHandled={handleFullTrackUpgradePrompt}
            onLockedSelect={openPaywallForLockedItem}
            onOpenCertificates={openCertificates}
            onPreviewSelect={startPreview}
            onRetry={reloadCourse}
            onTabChange={setActiveTab}
            openFullTrackUpgrade={route.params?.openFullTrackUpgrade}
            owned={owned}
            learningCourse={course.learningValue}
            remoteCourse={course.value}
            remoteError={course.error}
            remoteLoading={course.loading}
          />
          <CourseRatingAction
            busy={rating.busy}
            editable={owned && course.value?.ratingEligible === true}
            onDelete={rating.remove}
            onRate={rating.submit}
            rating={rating.rating}
            visible={
              activeTab === 'about' &&
              pageReady &&
              course.session === true &&
              ((owned && course.value?.ratingEligible === true) || rating.rating !== null)
            }
          />
        </View>
      </ScrollView>

      {!course.error && (
        <CourseActionBar
          bottomInset={insets.bottom}
          gutter={layout.gutter}
          maxContentWidth={layout.maxContentWidth}
          onPrimaryAction={handlePrimaryAction}
          pageReady={pageReady}
          primaryActionDisabled={primaryActionDisabled}
          primaryActionLabel={primaryActionLabel}
        />
      )}

      <CoursePurchaseDialog
        {...purchase.dialog}
        courseTitle={courseTitle}
        projectCount={course.value?.projectCount ?? 0}
        notice={notice}
        onSuccessStart={() => {
          purchase.closeSuccess();
          startCourse(true);
        }}
      />

      <CourseRetentionDialog
        bottomInset={insets.bottom}
        isTablet={layout.isTablet}
        onClose={purchase.retention.close}
        onOpenWallet={() => {
          openRootTab(navigation, 'Wallet');
          void trackProductEvent({event_name: 'earn_tasks_opened', course_id: courseId, screen_key: 'course_details'});
        }}
        owned={owned}
        retentionVisible={purchase.retention.visible}
      />
    </View>
  );
}
