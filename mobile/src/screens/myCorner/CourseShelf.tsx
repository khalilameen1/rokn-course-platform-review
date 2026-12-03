import React, {useCallback} from 'react';
import {
  FlatList,
  type ListRenderItemInfo,
  Pressable,
  Text,
  View,
} from 'react-native';
import {CourseArtwork} from '../../components/ui/CourseArtwork';
import {
  formatArabicDisplayText,
  formatAuthoredDisplayText,
} from '../../constants/arabicFormatting';
import type {LearningCourse} from '../../services/roknApi';
import {learningResumeTarget, type LearningResumeTarget} from './model';
import {styles} from './styles';
import {Spacing, useResponsiveLayout} from '../../constants/designSystem';

type Props = {
  error: string;
  onLoadMore?: () => void;
  moreFailed?: boolean;
  largeText: boolean;
  learningOwnershipFresh: boolean;
  onResume: (target: LearningResumeTarget) => void;
  onRetry: () => void;
  orderedCourses: LearningCourse[];
};

const CourseSeparator = () => <View style={styles.courseSeparator} />;
const courseKey = (course: LearningCourse) => course.id;

export const CourseShelf = ({
  error,
  largeText,
  learningOwnershipFresh,
  onLoadMore,
  moreFailed,
  onResume,
  onRetry,
  orderedCourses,
}: Props) => {
  const {contentWidth, fontScale, gutter, isTablet} = useResponsiveLayout();
  const cardWidth = Math.floor(
    Math.min(
      280,
      Math.max(1, (contentWidth - gutter * 2) * 0.8),
      Math.max(
        176 * Math.max(1, fontScale / 1.3),
        contentWidth * (isTablet ? 0.3 : 0.56),
      ),
    ),
  );

  const itemStride = cardWidth + Spacing.sm;
  const itemLayout = useCallback(
    (_: ArrayLike<LearningCourse> | null | undefined, index: number) => ({
      index,
      length: cardWidth,
      offset: index * itemStride,
    }),
    [cardWidth, itemStride],
  );
  const renderCourse = useCallback(
    ({item: course}: ListRenderItemInfo<LearningCourse>) => {
      const resumeTarget = learningResumeTarget(course, learningOwnershipFresh);
      const progress = Math.max(0, Math.min(100, course.progress));
      const completed = progress >= 100;
      const progressLabel = completed
        ? 'مكتمل'
        : course.started
        ? progress > 0
          ? `اكتمل ${Math.round(progress)}٪`
          : 'بدأت التعلّم'
        : 'جاهز للبدء';

      return (
        <Pressable
          accessibilityRole="button"
          accessibilityLabel={`استكمل ${formatAuthoredDisplayText(
            course.title,
          )}`}
          accessibilityValue={{text: formatArabicDisplayText(progressLabel)}}
          onPress={() => onResume(resumeTarget ?? {courseId: course.id})}
          style={({pressed}) => [
            styles.courseCard,
            {width: cardWidth},
            pressed && styles.pressed,
          ]}>
          <View style={styles.courseDetails}>
            <CourseArtwork
              source={course.imageUrl ? {uri: course.imageUrl} : undefined}
              style={styles.courseCover}
            />
            <View style={styles.courseCopy}>
              <Text
                numberOfLines={largeText ? 4 : 2}
                style={styles.courseTitle}>
                {formatAuthoredDisplayText(course.title)}
              </Text>
              {course.started &&
                !completed &&
                !!(course.nextSectionTitle || course.lastLessonTitle) && (
                  <Text
                    numberOfLines={largeText ? 3 : 2}
                    style={styles.nextLesson}>
                    {completed
                      ? 'راجع أي مقطع وقتما تريد'
                      : course.nextSectionTitle
                      ? formatAuthoredDisplayText(course.nextSectionTitle)
                      : course.lastLessonTitle
                      ? `أكمل بعد ${formatAuthoredDisplayText(
                          course.lastLessonTitle,
                        )}`
                      : 'أكمل من مكانك'}
                  </Text>
                )}
            </View>
          </View>
          <Text style={styles.progressLabel}>
            {completed
              ? 'مكتمل'
              : formatArabicDisplayText(Math.round(progress) + '٪')}
          </Text>
          <View
            accessibilityRole="progressbar"
            aria-valuemin={0}
            aria-valuemax={100}
            aria-valuenow={Math.round(progress)}
            style={[
              styles.progressTrack,
              {direction: 'ltr', alignItems: 'flex-end'},
            ]}>
            <View style={[styles.progressFill, {width: `${progress}%`}]} />
          </View>
          <View style={styles.resumeAction}>
            <View style={styles.resumeButton}>
              <Text style={styles.resumeButtonText}>استكمل</Text>
            </View>
          </View>
        </Pressable>
      );
    },
    [cardWidth, largeText, learningOwnershipFresh, onResume],
  );

  return (
    <View style={styles.courseShelf}>
      {!!error && (
        <View accessibilityRole="alert" style={styles.offlineNote}>
          <Text style={styles.offlineNoteText}>{error}</Text>
          <Pressable
            accessibilityRole="button"
            accessibilityLabel="إعادة المحاولة"
            onPress={onRetry}
            style={styles.offlineRetry}>
            <Text style={styles.offlineRetryText}>إعادة المحاولة</Text>
          </Pressable>
        </View>
      )}
      <FlatList
        accessibilityLabel="كورساتك، الأحدث نشاطًا أولًا"
        accessibilityRole="list"
        contentContainerStyle={styles.courseRail}
        data={orderedCourses}
        onEndReached={onLoadMore}
        onEndReachedThreshold={0.4}
        ListFooterComponent={
          moreFailed ? (
            <Pressable
              accessibilityRole="button"
              onPress={onLoadMore}
              style={styles.resumeButton}>
              <Text style={styles.resumeButtonText}>إعادة المحاولة</Text>
            </Pressable>
          ) : null
        }
        decelerationRate="fast"
        disableIntervalMomentum
        getItemLayout={itemLayout}
        horizontal
        initialNumToRender={5}
        ItemSeparatorComponent={CourseSeparator}
        keyExtractor={courseKey}
        maxToRenderPerBatch={6}
        nestedScrollEnabled
        renderItem={renderCourse}
        showsHorizontalScrollIndicator={false}
        snapToAlignment="start"
        snapToInterval={itemStride}
        windowSize={5}
      />
    </View>
  );
};
