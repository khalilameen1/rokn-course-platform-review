import {useIsFocused, useNavigation} from '@react-navigation/native';
import type {ReelsRouteParams, RootNavigation} from '../navigation/types';
import React, {useCallback, useEffect, useMemo, useRef, useState} from 'react';
import {
  Alert,
  Pressable,
  StyleSheet,
  Text,
  TextInput,
  View,
} from 'react-native';
import {RasterImage as Image} from '../components/ui/RasterImage';
import {useTranslation} from 'react-i18next';
import {NotificationIcon, SearchIcon, ArrowRight} from '../assets/SVG';
import {
  Container,
  Content,
  TAB_SCREEN_EDGES,
} from '../components/containers/Containers';
import {ResponsiveFrame} from '../components/ui/PremiumUI';
import {
  Accessibility,
  fixedIconSlot,
  flexibleTextColumn,
  Palette,
  Radius,
  Spacing,
  Type,
  rtlRowStyle,
  textDirection,
} from '../constants/designSystem';
import type {Course} from '../types/Course';
import {sessionIdentityKey} from '../services/accountStorage';
import {normalizeText} from '../utils/searchText';
import SearchAssist from '../components/search/SearchAssist';
import {trackProductEvent} from '../services/productAnalytics';
import {
  buildHomeSections,
  buildQuickSearches,
  searchHomeCatalogue,
  selectHeroCourses,
  withoutHeroInFirstRail,
} from './home/homeCatalogue';
import {useHomeCatalogue} from './home/useHomeCatalogue';
import HomeCatalogueFeed from './home/HomeCatalogueFeed';
import {HomeOverlays} from './home/HomeOverlays';
import {
  useAppActiveState,
  useAppForegroundState,
} from '../hooks/useAppActiveState';
import {useSelector} from 'react-redux';
import type {RootState} from '../store/store';
import {useHomeScrollMemory} from './home/useHomeScrollMemory';
import {useHomeEngagement} from './home/useHomeEngagement';
import {useHomeSearch} from './home/useHomeSearch';
import {useHomeStartupHandoff} from './appInitializer/StartupExperience';

const Home = () => {
  const navigation = useNavigation<RootNavigation>();
  const screenFocused = useIsFocused();
  const appIsActive = useAppForegroundState();
  const appIsInteractive = useAppActiveState();
  const storedUser = useSelector((state: RootState) => state.auth.userData);
  const identityKey = sessionIdentityKey(storedUser);
  const {t} = useTranslation();
  const search = useHomeSearch(identityKey);
  const [searchOpen, setSearchOpen] = useState(false);
  const [campaignId, setCampaignId] = useState<string>();
  const searchInputRef = useRef<TextInput>(null);
  const courseNavigationFlightRef = useRef(false);

  useEffect(() => {
    if (screenFocused) courseNavigationFlightRef.current = false;
  }, [screenFocused]);

  const navigateToCourseOnce = useCallback(
    (course: Pick<Course, 'id'>, playback?: ReelsRouteParams | null) => {
      if (courseNavigationFlightRef.current) return false;
      courseNavigationFlightRef.current = true;
      if (playback) navigation.navigate('Reels', playback);
      else navigation.navigate('CourseDetails', {courseId: course.id});
      return true;
    },
    [navigation],
  );

  const {
    campaignPlaybackTarget,
    catalogue,
    error: catalogueError,
    handleScroll: handleCatalogueScroll,
    hasMore,
    loadMore: loadMoreCatalogue,
    loading: catalogueLoading,
    loadingMore,
    loadMoreError,
    loadedSearchQuery,
    searchResultsReady,
    serverSession,
    refresh: refreshCatalogue,
    remoteCourses,
    staleNotice,
  } = useHomeCatalogue({
    active: screenFocused,
    appIsActive,
    campaignId,
    identityKey,
    searchQuery: search.query,
    classificationId: search.classificationId,
  });
  const homeScroll = useHomeScrollMemory({
    active: screenFocused && appIsActive,
    identityKey,
    loading: catalogueLoading,
    searchQuery: search.query,
    setSearchQuery: search.setQuery,
  });
  const openCampaignCourse = useCallback(
    (course: Pick<Course, 'id'>) => {
      const target = campaignPlaybackTarget(course.id);
      if (!navigateToCourseOnce(course, target)) return false;
      return target ? ('reels' as const) : ('course_details' as const);
    },
    [campaignPlaybackTarget, navigateToCourseOnce],
  );
  const engagement = useHomeEngagement({
    active: screenFocused && appIsActive,
    identityKey,
    loading: catalogueLoading,
    navigation,
    openCourse: openCampaignCourse,
    serverSession,
  });
  const offeredCourseId = engagement.campaign?.courseId;
  useEffect(() => {
    setCampaignId(offeredCourseId ? String(offeredCourseId) : undefined);
  }, [offeredCourseId]);
  useHomeStartupHandoff(screenFocused, catalogueLoading);

  useEffect(() => {
    void trackProductEvent({event_name: 'home_viewed', screen_key: 'home'});
  }, []);

  const heroCourses = useMemo(() => selectHeroCourses(catalogue), [catalogue]);

  const homeSections = useMemo(
    () => withoutHeroInFirstRail(buildHomeSections({catalogue}), heroCourses),
    [catalogue, heroCourses],
  );

  const quickSearches = useMemo(
    () => buildQuickSearches(catalogue, []),
    [catalogue],
  );

  const searchMatches = useMemo(
    () =>
      searchHomeCatalogue({
        catalogue,
        remoteCourses,
        searchQuery: search.query,
        loadedSearchQuery,
      }),
    [catalogue, loadedSearchQuery, remoteCourses, search.query],
  );

  const normalizedSearchQuery = normalizeText(search.query);
  const hasSearchQuery = Boolean(normalizedSearchQuery);

  const handleHomeScroll = useCallback(
    (event: Parameters<typeof handleCatalogueScroll>[0]) => {
      handleCatalogueScroll(event);
      homeScroll.record(event.nativeEvent.contentOffset.y);
    },
    [handleCatalogueScroll, homeScroll],
  );

  useEffect(() => {
    if (searchResultsReady && searchMatches.length === 0) {
      void trackProductEvent({
        event_name: 'search_zero_results',
        screen_key: 'search',
        value: Math.min(normalizedSearchQuery.length, 200),
      });
    }
  }, [searchResultsReady, searchMatches.length, normalizedSearchQuery]);

  const openCourse = useCallback(
    (course: Course) => {
      if (course.published === false) {
        Alert.alert('قريبًا', 'هذا الكورس قيد الإعداد');
        return;
      }
      if (!navigateToCourseOnce(course)) return;
      void trackProductEvent({
        event_name: 'course_opened',
        screen_key: 'home',
        course_id: course.id,
      });
    },
    [navigateToCourseOnce],
  );

  return (
    <Container edges={TAB_SCREEN_EDGES} noPadding>
      <Content
        controls={homeScroll.bind}
        noPadding
        onScroll={handleHomeScroll}
        onScrollBeginDrag={homeScroll.markUserMoved}
        scrollEventThrottle={250}>
        <ResponsiveFrame style={styles.headerFrame}>
          {!(searchOpen || search.query) && (
            <View style={styles.topView}>
              <View style={styles.brandCopy}>
                <Image
                  source={require('../assets/images/logo.png')}
                  style={styles.logo}
                />
              </View>
              <View style={styles.headerActions}>
                <Pressable
                  accessibilityLabel="البحث عن كورس"
                  accessibilityRole="button"
                  accessibilityState={{
                    expanded: searchOpen || Boolean(search.query),
                  }}
                  onPress={() => {
                    setSearchOpen(true);
                    searchInputRef.current?.focus();
                  }}
                  style={({pressed}) => [
                    styles.iconButton,
                    pressed && styles.pressed,
                  ]}>
                  <SearchIcon color={Palette.text} />
                </Pressable>
                <Pressable
                  accessibilityLabel={t('Notifications')}
                  accessibilityRole="button"
                  hitSlop={6}
                  onPress={() => navigation.navigate('Notifications')}
                  style={({pressed}) => [
                    styles.iconButton,
                    pressed && styles.pressed,
                  ]}>
                  <NotificationIcon />
                </Pressable>
              </View>
            </View>
          )}

          {(searchOpen || Boolean(search.query)) && (
            <View style={styles.searchContainer}>
              <Pressable
                accessibilityRole="button"
                accessibilityLabel="العودة للرئيسية"
                style={styles.clearSearch}
                onPress={() => {
                  search.setQuery('');
                  search.blur();
                  setSearchOpen(false);
                }}>
                <ArrowRight accessible={false} />
              </Pressable>
              <TextInput
                ref={searchInputRef}
                accessibilityLabel={t('Search')}
                autoCorrect={false}
                autoFocus={searchOpen}
                onBlur={search.blur}
                onChangeText={search.setQuery}
                onFocus={search.focus}
                onSubmitEditing={() =>
                  search.commit(search.query, search.classificationId)
                }
                placeholder="ابحث عن مهارة أو كورس"
                placeholderTextColor={Palette.textFaint}
                returnKeyType="search"
                selectionColor={Palette.primary}
                style={styles.searchInput}
                value={search.query}
              />
              {!!search.query && (
                <Pressable
                  accessibilityRole="button"
                  accessibilityLabel="مسح البحث"
                  style={styles.clearSearch}
                  onPress={() => {
                    search.setQuery('');
                    searchInputRef.current?.focus();
                  }}>
                  <Text style={styles.clearSearchText}>×</Text>
                </Pressable>
              )}
            </View>
          )}
          <SearchAssist
            onClearRecent={search.clearHistory}
            onSelect={search.commit}
            recent={search.history}
            searching={hasSearchQuery && catalogueLoading}
            suggestions={quickSearches}
            visible={(searchOpen || search.focused) && !hasSearchQuery}
          />
        </ResponsiveFrame>

        {(!searchOpen || hasSearchQuery) && (
          <HomeCatalogueFeed
            active={screenFocused && appIsInteractive}
            error={catalogueError}
            hasMore={hasMore}
            hasSearchQuery={hasSearchQuery}
            heroCourses={heroCourses}
            loadMoreError={loadMoreError}
            loading={catalogueLoading}
            loadingMore={loadingMore}
            onLoadMore={loadMoreCatalogue}
            onOpenCourse={openCourse}
            onRefresh={refreshCatalogue}
            searchMatches={searchMatches}
            sections={homeSections}
            staleNotice={staleNotice}
          />
        )}
      </Content>
      <HomeOverlays
        campaign={engagement.campaign}
        campaignImageFailed={engagement.campaignImageFailed}
        onCampaignImageError={engagement.markCampaignImageFailed}
        onDismissCampaign={open => {
          void engagement.dismissCampaign(open).catch(() => undefined);
        }}
        guestPrompt={engagement.guestPrompt}
        onDismissGuestPrompt={engagement.dismissGuest}
        onOpenGuestPrompt={engagement.openGuest}
      />
    </Container>
  );
};

const styles = StyleSheet.create({
  headerFrame: {paddingHorizontal: 20},
  topView: {
    minHeight: 56,
    ...rtlRowStyle,
    alignItems: 'center',
    justifyContent: 'space-between',
    paddingTop: 16,
    paddingBottom: 22,
  },
  brandCopy: {
    ...flexibleTextColumn,
    direction: 'rtl',
    alignItems: 'flex-start',
    justifyContent: 'center',
  },
  logo: {width: 104, height: 35, resizeMode: 'contain'},
  headerActions: {...rtlRowStyle, alignItems: 'center', gap: Spacing.xxs},
  iconButton: {
    ...fixedIconSlot,
    borderRadius: Radius.md,
    alignItems: 'center',
    justifyContent: 'center',
  },
  searchContainer: {
    alignItems: 'center',
    backgroundColor: Palette.surface,
    marginTop: Spacing.md,
    borderRadius: Radius.md,
    ...rtlRowStyle,
    minHeight: 52,
    marginBottom: Spacing.lg,
    paddingHorizontal: Spacing.md,
  },
  searchInput: {
    ...Type.body,
    ...textDirection,
    color: Palette.text,
    flex: 1,
    minWidth: 0,
    minHeight: 50,
    marginHorizontal: Spacing.sm,
    paddingVertical: 0,
    textAlignVertical: 'center',
  },
  searchIconSlot: {
    ...fixedIconSlot,
    width: 30,
    minWidth: 30,
  },
  clearSearch: {
    alignItems: 'center',
    height: Accessibility.minTouchTarget,
    justifyContent: 'center',
    width: Accessibility.minTouchTarget,
  },
  clearSearchText: {color: Palette.textMuted, fontSize: 24, lineHeight: 28},
  pressed: {opacity: 0.75},
});

export default Home;
