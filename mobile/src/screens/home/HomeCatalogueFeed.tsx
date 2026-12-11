import {CourseArtwork} from '../../components/ui/CourseArtwork';
import {formatAuthoredDisplayText} from '../../constants/arabicFormatting';
import {courseCatalogueLabel} from '../../components/view/courseCatalogueLabel';
import React, {memo} from 'react';
import {
  ActivityIndicator,
  Pressable,
  StyleSheet,
  Text,
  View,
} from 'react-native';
import CourseCarousel from '../../components/view/CourseCarousel';
import CoursesSection from '../../components/view/CoursesSection';
import {
  ResponsiveFrame,
  SectionHeading,
  StatusView,
} from '../../components/ui/PremiumUI';
import {CatalogueSkeleton} from '../../components/ui/Skeleton';
import {
  Accessibility,
  Palette,
  Radius,
  Spacing,
  Type,
  textDirection,
} from '../../constants/designSystem';
import type {Course} from '../../types/Course';
import type {HomeCourseSection} from './homeCatalogue';

type HomeCatalogueFeedProps = {
  active: boolean;
  error: string;
  hasMore: boolean;
  hasSearchQuery: boolean;
  heroCourses: Course[];
  loadMoreError: string;
  loading: boolean;
  loadingMore: boolean;
  searchMatches: Course[];
  sections: HomeCourseSection[];
  staleNotice: string;
  onLoadMore: () => void;
  onOpenCourse: (course: Course) => void;
  onOpenRow: (title: string, classificationId: string) => void;
  onRefresh: () => void | Promise<void>;
};

const RetryNotice = ({
  message,
  onPress,
}: {
  message: string;
  onPress: () => void | Promise<void>;
}) => (
  <ResponsiveFrame>
    <Pressable
      accessibilityRole="button"
      onPress={() => void onPress()}
      style={({pressed}) => [styles.notice, pressed && styles.pressed]}>
      <Text style={styles.noticeText}>{message}</Text>
      <Text style={styles.noticeAction}>إعادة المحاولة</Text>
    </Pressable>
  </ResponsiveFrame>
);

const HomeCatalogueFeed = memo<HomeCatalogueFeedProps>(
  ({
    active,
    error,
    hasMore,
    hasSearchQuery,
    heroCourses,
    loadMoreError,
    loading,
    loadingMore,
    searchMatches,
    sections,
    staleNotice,
    onLoadMore,
    onOpenCourse,
    onOpenRow,
    onRefresh,
  }) => (
    <>
      {loading ? (
        hasSearchQuery ? null : (
          <CatalogueSkeleton />
        )
      ) : error && !hasSearchQuery ? (
        <ResponsiveFrame>
          <StatusView
            actionLabel="إعادة المحاولة"
            description={error}
            onAction={onRefresh}
            state="error"
            title="تعذّر تحميل الكورسات"
          />
        </ResponsiveFrame>
      ) : !heroCourses.length && !sections.length && !hasSearchQuery ? (
        <ResponsiveFrame>
          <StatusView
            description="ستظهر الكورسات هنا فور نشرها"
            state="empty"
            title="الجديد في الطريق"
          />
        </ResponsiveFrame>
      ) : !hasSearchQuery ? (
        <CourseCarousel
          active={active}
          data={heroCourses}
          onButtonPress={onOpenCourse}
        />
      ) : null}

      {!!staleNotice && !error && (
        <RetryNotice message={staleNotice} onPress={onRefresh} />
      )}

      {!loading && !error && !hasSearchQuery ? (
        <>
          {sections.map(section =>
            section.data.length ? (
              <CoursesSection
                data={section.data}
                key={section.id}
                onCoursePress={onOpenCourse}
                title={section.title}
              />
            ) : (
              <ResponsiveFrame key={section.id}>
                <SectionHeading
                  title={section.title}
                  actionLabel="عرض الكورسات"
                  onAction={() =>
                    onOpenRow(section.title, section.classificationId)
                  }
                />
              </ResponsiveFrame>
            ),
          )}
        </>
      ) : null}

      {hasSearchQuery && !loading && !error && searchMatches.length ? (
        <ResponsiveFrame>
          <View accessibilityRole="list">
            {searchMatches.map(item => {
              const title = formatAuthoredDisplayText(item.title),
                label = courseCatalogueLabel(item, 'نتائج البحث');
              return (
                <Pressable
                  accessibilityRole="button"
                  accessibilityLabel={[title, label].filter(Boolean).join('، ')}
                  key={item.id}
                  onPress={() => onOpenCourse(item)}
                  style={{
                    flexDirection: 'row',
                    direction: 'rtl',
                    alignItems: 'center',
                    gap: 14,
                    paddingVertical: 10,
                    borderBottomWidth: 1,
                    borderColor: Palette.lineSoft,
                  }}>
                  <CourseArtwork
                    source={item.image}
                    style={{
                      width: 88,
                      height: 72,
                      borderRadius: 8,
                      overflow: 'hidden',
                    }}
                  />
                  <View style={{flex: 1, minWidth: 0}}>
                    <Text
                      style={[
                        Type.bodyStrong,
                        textDirection,
                        {color: Palette.text},
                      ]}>
                      {title}
                    </Text>
                    {!!label && (
                      <Text
                        style={[
                          Type.caption,
                          textDirection,
                          {color: Palette.textMuted},
                        ]}>
                        {label}
                      </Text>
                    )}
                  </View>
                </Pressable>
              );
            })}
          </View>
        </ResponsiveFrame>
      ) : hasSearchQuery && !loading && !error ? (
        <ResponsiveFrame>
          <StatusView state="empty" title="مفيش نتائج للبحث ده" />
        </ResponsiveFrame>
      ) : null}

      {hasSearchQuery && !loading && error ? (
        <ResponsiveFrame>
          <StatusView
            actionLabel="إعادة المحاولة"
            description={error}
            onAction={onRefresh}
            state="error"
            title="تعذّر البحث الآن"
          />
        </ResponsiveFrame>
      ) : null}

      {!!loadMoreError && !error && (
        <RetryNotice message={loadMoreError} onPress={onLoadMore} />
      )}

      {active &&
        hasMore &&
        !loading &&
        !error &&
        !loadingMore &&
        !loadMoreError && (
          <ResponsiveFrame>
            <Pressable
              accessibilityRole="button"
              onPress={onLoadMore}
              style={({pressed}) => [styles.more, pressed && styles.pressed]}>
              <Text style={styles.moreText}>عرض المزيد</Text>
            </Pressable>
          </ResponsiveFrame>
        )}

      {loadingMore && !loadMoreError && (
        <View accessibilityRole="progressbar" style={styles.loadingMore}>
          <ActivityIndicator color={Palette.primary} />
        </View>
      )}
    </>
  ),
);

const styles = StyleSheet.create({
  notice: {
    minHeight: Accessibility.minTouchTarget,
    marginTop: Spacing.md,
    paddingHorizontal: Spacing.md,
    paddingVertical: Spacing.sm,
    borderRadius: Radius.md,
    borderWidth: 1,
    borderColor: Palette.lineSoft,
    backgroundColor: Palette.surface,
  },
  noticeText: {
    ...Type.caption,
    ...textDirection,
    color: Palette.textMuted,
  },
  noticeAction: {
    ...Type.caption,
    ...textDirection,
    color: Palette.primaryText,
    marginTop: Spacing.xxs,
  },
  pressed: {opacity: 0.78},
  more: {
    minHeight: Accessibility.minTouchTarget,
    justifyContent: 'center',
    alignItems: 'center',
    marginVertical: Spacing.sm,
  },
  moreText: {...Type.body, ...textDirection, color: Palette.primaryText},
  loadingMore: {alignItems: 'center', paddingVertical: Spacing.lg},
});

HomeCatalogueFeed.displayName = 'HomeCatalogueFeed';
export default HomeCatalogueFeed;
