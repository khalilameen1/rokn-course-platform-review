import courseRatingScale from '../../../config/contracts/course_rating_scale.json';
import {isCourseRatingInRange, maxCourseRating} from '../../../services/api/courseFields';
import {ContentFiles} from './ContentFiles';
import OutlineProjectCard from '../../../components/OutlineProjectCard';
import ProjectAccessPrompt from '../../../components/ProjectAccessPrompt';
import React, {useMemo, useState} from 'react';
import {ActivityIndicator, Pressable, Text, View} from 'react-native';
import Svg, {Path} from 'react-native-svg';
import {
  AccordionArrowDown,
  AccordionArrowUp,
  ArrowRight,
} from '../../../assets/SVG';
import {CourseDetailsSkeleton} from '../../../components/ui/Skeleton';
import {StatusView} from '../../../components/ui/PremiumUI';
import {CourseArtwork} from '../../../components/ui/CourseArtwork';
import {Palette} from '../../../constants/designSystem';
import {
  formatArabicMinutes,
  formatArabicCount,
  formatArabicNumber,
  formatArabicRatings,
  formatArabicStudents,
  formatAuthoredDisplayText,
} from '../../../constants/arabicFormatting';
import type {CourseDetails as CourseDetailsDto} from '../../../services/roknApi';
import type {CourseLearningData} from '../../../components/VideoPlayer/types';
import type {CourseDetailsRouteParams} from '../../../navigation/types';
import Lessons from '../Lessons';
import styles from './styles';
import {CourseAbout, InstructorByline} from './CourseAbout';
export {CourseAbout} from './CourseAbout';

/** Locked rows open the paywall for the plan that unlocks them, the shipped
 * Udemy/Duolingo "tap a locked lesson, see the offer" pattern. */
export const LockedOutline = ({
  details,
  onPreviewSelect,
  onPurchased,
  onLockedSelect,
}: {
  details?: CourseDetailsDto | null;
  onPurchased?: () => void;
  onPreviewSelect: (reelId: string) => void;
  onLockedSelect?: () => void;
}) => {
  const [projectPrompt, setProjectPrompt] = useState(false);
  const [expandedModuleId, setExpandedModuleId] = useState<string | null>(null);
  const modules = useMemo(() => details?.modules || [], [details]);
  return (
    <View style={styles.lockedOutline}>
      {details && projectPrompt && (
        <ProjectAccessPrompt
          courseId={String(details.id)}
          courseTitle={details.title}
          onClose={() => setProjectPrompt(false)}
          canOffer={details.accessPlans.some(
            plan => plan.projectsEnabled === true,
          )}
          firstPurchase
          onUpgraded={onPurchased}
        />
      )}
      {details && !modules.length && (
        <Text style={styles.lockedNote}>لم تُنشر خريطة هذا الكورس بعد</Text>
      )}
      {modules.map((module, index) => {
        const expanded = expandedModuleId === module.id;
        return (
          <View key={module.id} style={styles.modulePreview}>
            <Pressable
              accessibilityRole="button"
              accessibilityState={{expanded}}
              onPress={() => setExpandedModuleId(expanded ? null : module.id)}
              style={({pressed}) => [
                styles.moduleHeader,
                pressed && styles.pressed,
              ]}>
              <Text style={styles.moduleNumber}>
                {formatArabicNumber(index + 1, {
                  minimumIntegerDigits: 2,
                  useGrouping: false,
                })}
              </Text>
              <View style={styles.moduleCopy}>
                <Text style={styles.moduleTitle}>
                  {formatAuthoredDisplayText(module.title)}
                </Text>
                <Text style={styles.moduleMeta}>
                  {formatArabicCount(module.reelCount, {
                    one: 'مقطع',
                    two: 'مقطعين',
                    few: 'مقاطع',
                    many: 'مقطع',
                    other: 'مقطع',
                  })}
                  {module.projectCount
                    ? ` · ${formatArabicCount(module.projectCount, {
                        one: 'مشروع',
                        two: 'مشروعين',
                        few: 'مشاريع',
                        many: 'مشروع',
                        other: 'مشروع',
                      })}`
                    : ''}
                </Text>
              </View>
              {expanded ? (
                <AccordionArrowUp accessible={false} />
              ) : (
                <AccordionArrowDown accessible={false} />
              )}
            </Pressable>
            {expanded && (
              <View style={styles.outlineItems}>
                {module.items.map(item => {
                  if (item.type === 'project')
                    return (
                      <OutlineProjectCard
                        key={item.id}
                        title={item.title}
                        requirements={item.requirements || ''}
                        onSubmit={() => setProjectPrompt(true)}
                      />
                    );
                  const canPreview = item.type === 'reel' && item.isPreview;
                  const opensPaywall = !canPreview && Boolean(onLockedSelect);
                  return (
                    <Pressable
                      accessible
                      accessibilityLabel={`${formatAuthoredDisplayText(
                        item.title,
                      )} ${canPreview ? 'شاهد مجانًا' : 'مغلق'}`}
                      accessibilityRole={
                        canPreview || opensPaywall ? 'button' : undefined
                      }
                      accessibilityHint={
                        opensPaywall ? 'يفتح مع الاشتراك' : undefined
                      }
                      disabled={!canPreview && !opensPaywall}
                      key={item.id}
                      onPress={() => {
                        if (!canPreview) {
                          onLockedSelect?.();
                          return;
                        }
                        onPreviewSelect(
                          'reelId' in item && item.reelId
                            ? item.reelId
                            : item.id,
                        );
                      }}
                      style={({pressed}) => [
                        styles.outlineItem,
                        canPreview && styles.outlineItemPreview,
                        pressed && styles.pressed,
                      ]}>
                      <View style={styles.outlineItemCopy}>
                        <Text style={styles.outlineItemTitle}>
                          {formatAuthoredDisplayText(item.title)}
                        </Text>
                      </View>
                      <View
                        style={[
                          styles.itemStatus,
                          canPreview && styles.itemStatusOpen,
                        ]}>
                        {item.type === 'reel' && !canPreview ? (
                          <Svg
                            accessible={false}
                            width={20}
                            height={20}
                            viewBox="0 0 24 24">
                            <Path
                              d="M7 10V7a5 5 0 0 1 10 0v3M5 10h14v11H5zM12 14v3"
                              fill="none"
                              stroke={Palette.textMuted}
                              strokeWidth={1.6}
                              strokeLinejoin="round"
                              strokeLinecap="round"
                            />
                          </Svg>
                        ) : (
                          <Text
                            style={[
                              styles.itemStatusText,
                              canPreview && styles.itemStatusTextOpen,
                            ]}>
                            {canPreview ? 'شاهد' : 'مغلق'}
                          </Text>
                        )}
                      </View>
                    </Pressable>
                  );
                })}
              </View>
            )}
          </View>
        );
      })}
    </View>
  );
};

type CourseHeroProps = {
  previewAvailable?: boolean;
  remoteError?: string;
  onPreview?: () => void;
  courseTitle: string;
  gutter: number;
  heroHeight: number;
  maxContentWidth: number;
  onBack: () => void;
  remoteCourse: CourseDetailsDto | null;
};

export const CourseHero = ({
  previewAvailable,
  remoteError,
  onPreview,
  courseTitle,
  gutter,
  heroHeight,
  maxContentWidth,
  onBack,
  remoteCourse,
}: CourseHeroProps) => (
  <View style={styles.hero}>
    <View
      style={[
        styles.heroFrame,
        {
          paddingHorizontal: gutter,
          maxWidth: maxContentWidth,
        },
      ]}>
      <View style={styles.heroNavigation}>
        <Pressable
          accessibilityLabel="العودة"
          accessibilityRole="button"
          onPress={onBack}
          style={({pressed}) => [styles.backButton, pressed && styles.pressed]}>
          <ArrowRight accessible={false} />
        </Pressable>
        <Text style={styles.heroNavigationTitle}>تفاصيل الكورس</Text>
      </View>
      {!!remoteCourse && (
        <View style={[styles.heroArtwork, {height: heroHeight}]}>
          <View
            accessible
            accessibilityLabel={`غلاف ${formatAuthoredDisplayText(
              courseTitle,
            )}`}
            accessibilityRole="image"
            style={[styles.heroArtwork, {height: heroHeight}]}>
            <CourseArtwork
              source={
                remoteCourse?.imageUrl
                  ? {uri: remoteCourse.imageUrl}
                  : undefined
              }
              style={styles.heroImage}
            />
          </View>
          {previewAvailable && !remoteError && onPreview && (
            <Pressable
              accessibilityLabel="معاينة الكورس"
              accessibilityRole="button"
              onPress={onPreview}
              style={({pressed}) => [
                styles.previewButton,
                {
                  position: 'absolute',
                  right: 10,
                  bottom: 10,
                  backgroundColor: '#101722',
                  marginTop: 0,
                },
                pressed && styles.pressed,
              ]}>
              <Text style={styles.previewButtonText}>معاينة الكورس</Text>
              <Svg
                accessible={false}
                accessibilityElementsHidden
                importantForAccessibility="no-hide-descendants"
                width={12}
                height={12}
                viewBox="0 0 12 12">
                <Path d="M2 1L11 6L2 11Z" fill={Palette.text} />
              </Svg>
            </Pressable>
          )}
        </View>
      )}
    </View>
  </View>
);

type CourseIntroProps = {
  courseTitle: string;
  durationMinutes: number | null;
  onPreview: () => void;
  pageReady: boolean;
  ratingAverage: number | null;
  ratingsCount: number;
  remoteCourse: CourseDetailsDto | null;
  remoteError: string;
  showSecondaryPreview: boolean;
  studentsCount: number;
};

export const CourseIntro = ({
  courseTitle,
  durationMinutes,

  pageReady,
  ratingAverage,
  ratingsCount,
  remoteCourse,

  studentsCount,
}: CourseIntroProps) => (
  <View style={styles.courseIntro}>
    <Text accessibilityRole="header" style={styles.heroTitle}>
      {formatAuthoredDisplayText(courseTitle)}
    </Text>
    {!!remoteCourse?.instructor && (
      <InstructorByline key={remoteCourse.id} details={remoteCourse} />
    )}
    {pageReady && (
      <View style={styles.socialProofRow}>
        {durationMinutes !== null && (
          <Text style={styles.socialProofText}>
            {formatArabicMinutes(durationMinutes)}
          </Text>
        )}
        {Number.isSafeInteger(ratingsCount) &&
        ratingsCount > 0 &&
        typeof ratingAverage === 'number' &&
        isCourseRatingInRange(ratingAverage) ? (
          <View
            accessible
            accessibilityRole="text"
            accessibilityLabel={`التقييم ${formatArabicNumber(ratingAverage, {
              minimumFractionDigits: 1,
              maximumFractionDigits: 1,
            })} من ${formatArabicNumber(maxCourseRating)}، ${formatArabicRatings(ratingsCount)}`}
            style={styles.ratingGroup}>
            <Text style={styles.ratingText}>
              ★{' '}
              {formatArabicNumber(ratingAverage, {
                minimumFractionDigits: 1,
                maximumFractionDigits: 1,
              })}
            </Text>
            <Text style={styles.socialProofText}>
              {formatArabicRatings(ratingsCount)}
            </Text>
          </View>
        ) : null}
        {Number.isSafeInteger(studentsCount) && studentsCount > 0 && (
          <Text style={styles.socialProofText}>
            {formatArabicStudents(studentsCount)}
          </Text>
        )}
      </View>
    )}
  </View>
);

export const CourseActionBar = ({
  bottomInset,
  gutter,
  maxContentWidth,
  onPrimaryAction,
  pageReady,
  primaryActionDisabled,
  primaryActionLabel,
}: {
  bottomInset: number;
  gutter: number;
  maxContentWidth: number;
  onPrimaryAction: () => void;
  pageReady: boolean;
  primaryActionDisabled: boolean;
  primaryActionLabel: string;
}) => (
  <View style={[styles.actionBar, {paddingBottom: Math.max(bottomInset, 12)}]}>
    <View
      style={[
        styles.actionBarContent,
        {paddingHorizontal: gutter, maxWidth: maxContentWidth},
      ]}>
      <Pressable
        accessibilityLabel={primaryActionLabel}
        accessibilityRole="button"
        accessibilityState={{
          busy: !pageReady || primaryActionDisabled,
          disabled: !pageReady || primaryActionDisabled,
        }}
        disabled={!pageReady || primaryActionDisabled}
        onPress={onPrimaryAction}
        style={({pressed}) => [
          styles.primaryButton,
          pressed && styles.primaryButtonPressed,
          (!pageReady || primaryActionDisabled) && styles.disabled,
        ]}>
        {(!pageReady || primaryActionDisabled) && (
          <ActivityIndicator color={Palette.text} />
        )}
        <Text style={styles.primaryButtonText}>{primaryActionLabel}</Text>
      </Pressable>
    </View>
  </View>
);

type CourseRatingActionProps = {
  busy: boolean;
  editable: boolean;
  onDelete: () => void;
  onRate: (rating: number) => void;
  rating: number | null;
  visible: boolean;
};

export const CourseRatingAction = ({
  busy,
  editable,
  onDelete,
  onRate,
  rating,
  visible,
}: CourseRatingActionProps) => {
  if (!visible) return null;

  return (
    <View style={styles.ratingAction}>
      <Text style={styles.ratingActionTitle}>
        {rating ? 'تقييمك للكورس' : 'قيّم الكورس'}
      </Text>
      <View style={styles.ratingStars}>
        {courseRatingScale.map(value => (
          <Pressable
            accessibilityLabel={`${value} من ${maxCourseRating}`}
            accessibilityRole="button"
            accessibilityState={{
              selected: rating === value,
              disabled: busy || !editable,
            }}
            disabled={busy || !editable}
            key={value}
            onPress={() => onRate(value)}
            style={({pressed}) => [
              styles.ratingStarButton,
              !editable && styles.disabled,
              pressed && styles.pressed,
            ]}>
            <Svg
              accessible={false}
              accessibilityElementsHidden
              importantForAccessibility="no-hide-descendants"
              width={26}
              height={26}
              viewBox="0 0 24 24">
              <Path
                d="M12 2L15.09 8.26L22 9.27L17 14.14L18.18 21.02L12 17.77L5.82 21.02L7 14.14L2 9.27L8.91 8.26Z"
                fill={value <= (rating ?? 0) ? Palette.text : Palette.textFaint}
              />
            </Svg>
          </Pressable>
        ))}
        {busy && <ActivityIndicator color={Palette.primary} size="small" />}
      </View>
      {rating && !busy ? (
        <Pressable
          accessibilityLabel="حذف تقييمي"
          accessibilityRole="button"
          onPress={onDelete}
          style={({pressed}) => [
            styles.ratingDeleteButton,
            pressed && styles.pressed,
          ]}>
          <Text style={styles.ratingDeleteText}>حذف تقييمي</Text>
        </Pressable>
      ) : null}
    </View>
  );
};

type CourseBodyProps = {
  activeTab: 'about' | 'outline';
  onFullTrackUpgradeHandled: () => void;
  onLockedSelect?: () => void;
  onOpenCertificates: () => void;
  onPreviewSelect: (reelId?: string) => void;
  onRetry: () => void;
  onTabChange: (tab: 'about' | 'outline') => void;
  openFullTrackUpgrade: CourseDetailsRouteParams['openFullTrackUpgrade'];
  owned: boolean;
  learningCourse: CourseLearningData | null;
  remoteCourse: CourseDetailsDto | null;
  remoteError: string;
  remoteLoading: boolean;
};

export const CourseBody = ({
  activeTab,
  onFullTrackUpgradeHandled,
  onLockedSelect,
  onOpenCertificates,
  onPreviewSelect: startPreview,
  onRetry,
  onTabChange,
  openFullTrackUpgrade,
  owned,
  learningCourse,
  remoteCourse,
  remoteError,
  remoteLoading,
}: CourseBodyProps) => (
  <>
    {remoteLoading ? (
      <CourseDetailsSkeleton />
    ) : remoteError ? (
      <StatusView
        actionLabel="إعادة المحاولة"
        description={remoteError}
        onAction={onRetry}
        state="error"
        title="تعذّر فتح تفاصيل الكورس"
      />
    ) : (
      <>
        {Boolean(remoteCourse?.description?.trim()) && (
          <View style={styles.tabs} accessibilityRole="tablist">
            <Pressable
              accessibilityRole="tab"
              accessibilityState={{selected: activeTab === 'about'}}
              onPress={() => onTabChange('about')}
              style={[styles.tab, activeTab === 'about' && styles.tabActive]}>
              <Text
                style={[
                  styles.tabText,
                  activeTab === 'about' && styles.tabTextActive,
                ]}>
                عن الكورس
              </Text>
            </Pressable>
            <Pressable
              accessibilityRole="tab"
              accessibilityState={{selected: activeTab === 'outline'}}
              onPress={() => onTabChange('outline')}
              style={[styles.tab, activeTab === 'outline' && styles.tabActive]}>
              <Text
                style={[
                  styles.tabText,
                  activeTab === 'outline' && styles.tabTextActive,
                ]}>
                المحتوى
              </Text>
            </Pressable>
          </View>
        )}
        {activeTab === 'about' && Boolean(remoteCourse?.description?.trim()) ? (
          <CourseAbout details={remoteCourse} />
        ) : owned ? (
          <>
            <ContentFiles course={learningCourse} />
            <Lessons
              course={learningCourse}
              loading={remoteLoading}
              loadError={remoteError}
              onFullTrackUpgradeHandled={onFullTrackUpgradeHandled}
              onOpenCertificates={onOpenCertificates}
              onRetry={onRetry}
              openFullTrackUpgrade={openFullTrackUpgrade}
            />
          </>
        ) : (
          <LockedOutline
            details={remoteCourse}
            onLockedSelect={onLockedSelect}
            onPurchased={onRetry}
            onPreviewSelect={startPreview}
          />
        )}
      </>
    )}
  </>
);
