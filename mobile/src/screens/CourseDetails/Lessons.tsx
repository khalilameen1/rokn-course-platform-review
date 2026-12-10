import {SettingsTermsIcon, MoreSectionArrowLeft} from '../../assets/SVG';
import React, {useEffect, useState} from 'react';
import {
  ActivityIndicator,
  Pressable,
  StyleSheet,
  Text,
  View,
} from 'react-native';
import {CourseLearningData} from '../../components/VideoPlayer/types';
import {
  includesCourseCertificate,
  isGrantCourseAccess,
} from '../../components/VideoPlayer/courseEntitlements';
import Module from '../../components/view/Module';
import ProjectAccessPrompt from '../../components/ProjectAccessPrompt';
import FullTrackUpgradeSheet from '../../components/FullTrackUpgradeSheet';
import {
  Palette,
  Type,
  rtlRowStyle,
  textDirection,
} from '../../constants/designSystem';
import {Fonts} from '../../constants/styleConstants';
import type {CourseDetailsRouteParams} from '../../navigation/types';

type CourseOutlineProps = {
  course: CourseLearningData | null;
  loading: boolean;
  loadError: string;
  openFullTrackUpgrade: CourseDetailsRouteParams['openFullTrackUpgrade'];
  onFullTrackUpgradeHandled: () => void;
  onOpenCertificates: () => void;
  onRetry: () => void;
};

export default function CourseOutline({
  course,
  loading,
  loadError,
  openFullTrackUpgrade,
  onFullTrackUpgradeHandled,
  onOpenCertificates,
  onRetry,
}: CourseOutlineProps) {
  const [projectPrompt, setProjectPrompt] = useState(false);
  const [upgradeIntent, setUpgradeIntent] =
    useState<CourseOutlineProps['openFullTrackUpgrade']>(false);

  useEffect(() => {
    if (!course || !openFullTrackUpgrade) return;
    setUpgradeIntent(openFullTrackUpgrade);
    onFullTrackUpgradeHandled();
  }, [course, onFullTrackUpgradeHandled, openFullTrackUpgrade]);

  if (loading && !course) {
    return (
      <View style={styles.loading}>
        <ActivityIndicator color="#76A9FF" />
        <Text style={styles.loadingText}>جارٍ تحميل خريطة الكورس</Text>
      </View>
    );
  }

  if (!course) {
    return (
      <View style={styles.loading}>
        <Text style={styles.errorTitle}>تعذّر فتح خريطة الكورس</Text>
        <Text style={styles.loadingText}>{loadError}</Text>
        <Pressable
          accessibilityRole="button"
          style={styles.retryButton}
          onPress={onRetry}>
          <Text style={styles.retryText}>إعادة المحاولة</Text>
        </Pressable>
      </View>
    );
  }

  const grantAccess = isGrantCourseAccess(course.accessType);
  const moduleProjects = (module: (typeof course.modules)[number]) =>
    module.projects || [];
  const hasProjects = course.modules.some(
    module => moduleProjects(module).length > 0,
  );
  const courseCompleted = course.modules.every(
    module =>
      module.reels.every(reel => reel.isCompleted) &&
      moduleProjects(module).every(project => project.status === 'passed'),
  );
  const certificateIncluded = includesCourseCertificate(course);
  const certificateUpgrade =
    !course.certificateRevoked &&
    !certificateIncluded &&
    (course.certificateUpgradeAvailable ?? grantAccess);
  const certificateReady =
    !course.certificateRevoked &&
    certificateIncluded &&
    course.certificateAvailable === true;
  const firstPendingModuleIndex = course.modules.findIndex(
    module =>
      !module.isLocked &&
      (module.reels.some(reel => !reel.isCompleted) ||
        moduleProjects(module).some(project => project.status !== 'passed')),
  );
  const lastUnlockedModuleIndex = course.modules.reduce(
    (lastIndex, module, index) => (module.isLocked ? lastIndex : index),
    0,
  );
  const expandedModuleIndex =
    firstPendingModuleIndex >= 0
      ? firstPendingModuleIndex
      : lastUnlockedModuleIndex;

  return (
    <View style={styles.container}>
      {course.modules.map((module, index) => (
        <Module
          key={module.id}
          courseId={course.id}
          module={module}
          onBriefSubmit={() => setProjectPrompt(true)}
          initiallyExpanded={index === expandedModuleIndex}
        />
      ))}

      <Pressable
        accessibilityRole={
          certificateUpgrade || certificateReady ? 'button' : undefined
        }
        accessibilityLabel={
          certificateUpgrade
            ? 'عرض الاشتراكات اللي تشمل الشهادة'
            : certificateReady
            ? 'فتح شهادتك'
            : undefined
        }
        disabled={!certificateUpgrade && !certificateReady}
        onPress={() => {
          if (certificateUpgrade) {
            setUpgradeIntent('certificate');
            return;
          }
          onOpenCertificates();
        }}
        style={[
          styles.certificateCard,
          certificateReady && styles.certificateCardReady,
          certificateUpgrade && styles.certificateCardUpgrade,
        ]}>
        <View style={styles.certificateIcon}>
          <SettingsTermsIcon width={22} height={22} />
        </View>
        <View style={styles.certificateCopy}>
          <Text style={styles.certificateTitle}>
            {grantAccess
              ? 'شهادة اجتياز الكورس'
              : certificateReady
              ? 'شهادتك جاهزة'
              : 'شهادة إتمام الكورس'}
          </Text>
          <Text style={styles.certificateDescription}>
            {certificateUpgrade
              ? 'اعرض الاشتراكات اللي تشمل الشهادة'
              : certificateReady
              ? 'افتح الشهادة'
              : course.certificateRevoked
              ? 'الشهادة اتلغت'
              : !certificateIncluded
              ? 'اشتراكك لا يشمل الشهادة'
              : hasProjects
              ? 'تفتح بعد إكمال الكورس واجتياز مشروع العبور'
              : 'تفتح بعد إكمال الكورس'}
          </Text>
        </View>
        {(certificateUpgrade || certificateReady) && (
          <MoreSectionArrowLeft width={16} height={16} />
        )}
      </Pressable>
      {projectPrompt && (
        <ProjectAccessPrompt
          courseId={course.id}
          courseTitle={course.title}
          canOffer={course.hasProjectOffer !== false}
          onUpgraded={onRetry}
          onClose={() => setProjectPrompt(false)}
        />
      )}
      <FullTrackUpgradeSheet
        requiredFeature={
          typeof upgradeIntent === 'string' ? upgradeIntent : undefined
        }
        completed={courseCompleted}
        courseId={course.id}
        courseTitle={course.title}
        onClose={() => setUpgradeIntent(false)}
        onUpgraded={onRetry}
        visible={Boolean(upgradeIntent)}
      />
    </View>
  );
}

const styles = StyleSheet.create({
  container: {
    width: '100%',
    paddingBottom: 20,
  },
  loading: {
    minHeight: 260,
    alignItems: 'center',
    justifyContent: 'center',
    gap: 10,
  },
  loadingText: {
    ...Type.body,
    ...textDirection,
    color: Palette.textMuted,
    textAlign: 'center',
  },
  errorTitle: {
    color: '#FFFFFF',
    fontFamily: Fonts.bold,
    fontSize: 17,
    textAlign: 'center',
  },
  retryButton: {
    minWidth: 170,
    minHeight: 48,
    borderRadius: 15,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: Palette.surfacePressed,
    marginTop: 10,
    paddingHorizontal: 18,
    paddingVertical: 12,
  },
  retryText: {
    color: '#FFFFFF',
    fontFamily: Fonts.bold,
    fontSize: 13,
  },
  intro: {
    width: '100%',
    maxWidth: 760,
    alignSelf: 'center',
    marginBottom: 18,
  },
  eyebrow: {
    ...textDirection,
    color: '#76A9FF',
    fontFamily: Fonts.semiBold,
    fontSize: 11,
  },
  heading: {
    ...Type.section,
    ...textDirection,
    color: '#FFFFFF',
    marginTop: 4,
  },
  introCopy: {
    ...Type.caption,
    ...textDirection,
    color: Palette.textMuted,
    marginTop: 3,
  },
  note: {
    width: '100%',
    maxWidth: 760,
    minHeight: 42,
    alignSelf: 'center',
    borderRadius: 14,
    paddingHorizontal: 12,
    ...rtlRowStyle,
    alignItems: 'center',
    gap: 8,
    backgroundColor: 'rgba(75,142,247,.08)',
    borderWidth: 1,
    borderColor: 'rgba(118,169,255,.15)',
    marginBottom: 12,
  },
  noteDot: {
    width: 6,
    height: 6,
    borderRadius: 3,
    backgroundColor: '#76A9FF',
  },
  noteText: {
    ...textDirection,
    flex: 1,
    color: 'rgba(255,255,255,.7)',
    fontFamily: Fonts.regular,
    fontSize: 10,
  },
  certificateCard: {
    width: '100%',
    maxWidth: 760,
    minHeight: 86,
    alignSelf: 'center',
    paddingVertical: 22,
    ...rtlRowStyle,
    alignItems: 'flex-start',
    gap: 12,
    borderTopWidth: StyleSheet.hairlineWidth,
    borderTopColor: Palette.lineSoft,
  },
  certificateCardReady: {
    opacity: 1,
  },
  certificateCardUpgrade: {
    opacity: 1,
  },
  certificateIcon: {
    width: 46,
    height: 46,
    borderRadius: 15,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: 'rgba(255,255,255,.05)',
  },
  certificateSymbol: {
    color: '#FFFFFF',
    fontSize: 22,
  },
  certificateCopy: {
    flex: 1,
    minWidth: 0,
  },
  certificateTitle: {
    ...Type.bodyStrong,
    ...textDirection,
    color: '#FFFFFF',
  },
  certificateDescription: {
    ...Type.caption,
    ...textDirection,
    color: Palette.textMuted,
    marginTop: 6,
  },
  certificateState: {
    minHeight: 28,
    paddingHorizontal: 10,
    borderRadius: 14,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: 'rgba(255,255,255,.06)',
    alignSelf: 'flex-start',
    marginTop: 10,
    paddingVertical: 4,
  },
  certificateStateText: {
    ...Type.caption,
    ...textDirection,
    color: Palette.textMuted,
  },
});
