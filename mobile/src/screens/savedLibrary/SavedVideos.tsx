import {
  isWatchLaterFolderName,
  limitSavedFolderName,
  WATCH_LATER_LABEL,
} from '../../components/VideoPlayer/courseLearning/savedFolderNames';
import {BookmarkIcon} from '../../components/ui/BookmarkIcon';
import Svg, {Path} from 'react-native-svg';
import {useNavigation} from '@react-navigation/native';
import React from 'react';
import {
  Pressable,
  ScrollView,
  SectionList,
  Text,
  TextInput,
  View,
} from 'react-native';
import {Swipeable} from 'react-native-gesture-handler';

import {StatusView} from '../../components/ui/PremiumUI';
import {SavedLibrarySkeleton} from '../../components/ui/Skeleton';
import {
  formatAuthoredDisplayText,
  formatArabicNumber,
} from '../../constants/arabicFormatting';
import {Palette, Spacing} from '../../constants/designSystem';
import {openGuestLogin} from '../../navigation/journeyNavigation';
import type {RootNavigation} from '../../navigation/types';
import type {SavedLesson} from '../../services/roknApi';
import {savedRowKey} from '../../services/query/savedLibraryQueries';
import {SavedLessonRow} from './SavedLessonRow';
import {savedLibraryStyles as styles} from './styles';
import {useSavedLibrary} from './useSavedLibrary';

export default function SavedVideos({
  header,
  initialFolderId,
  paddingBottom = 0,
}: {
  header?: React.ReactNode;
  initialFolderId?: string;
  paddingBottom?: number;
}) {
  const navigation = useNavigation<RootNavigation>();
  const {
    actionError,
    activeFolderId,
    createFolder,
    creatingFolder,
    deleteActiveFolder,
    deletingFolder,
    error,
    folderCounts,
    folderError,
    folderLoadError,
    folderOptions,
    groupedSaved,
    identityOwned,
    loadMore,
    loading,
    loadingMore,
    loadMoreError,
    newFolderName,
    nextPage,
    removeSaved,
    removingSaved,
    retry,
    saved,
    selectFolder,
    serverSession,
    setNewFolderName,
    showCreateFolder,
    toggleCreateFolder,
    visibleSaved,
  } = useSavedLibrary(initialFolderId);

  const [menu, setMenu] = React.useState(false);
  React.useEffect(() => setMenu(false), [activeFolderId]);
  let blockingStatus: React.ReactNode = null;
  if (
    !identityOwned ||
    (loading &&
      !saved.length &&
      !folderOptions.length &&
      activeFolderId === 'all')
  ) {
    blockingStatus = <SavedLibrarySkeleton />;
  } else if (
    error &&
    !saved.length &&
    !folderOptions.length &&
    activeFolderId === 'all'
  ) {
    blockingStatus = (
      <StatusView
        actionLabel="إعادة المحاولة"
        description={error}
        onAction={() => retry()}
        state="error"
        title="معرفناش نحمّل المحفوظات"
      />
    );
  } else if (serverSession === false) {
    blockingStatus = (
      <StatusView
        actionLabel="تسجيل الدخول"
        description="سجّل الدخول لعرض محفوظاتك على أي جهاز"
        onAction={() => openGuestLogin(navigation, {name: 'SavedLibrary'})}
        state="empty"
        title="محفوظاتك مرتبطة بحسابك"
      />
    );
  }

  // A primary failure without rows already has its full error state below.
  // Folder/index failures remain recoverable beside successful lesson content.
  const partialReadError = saved.length
    ? error || folderLoadError
    : error
    ? ''
    : folderLoadError;

  const controls = blockingStatus ?? (
    <>
      {partialReadError ? (
        <Pressable
          accessibilityLabel="إعادة تحميل المحفوظات والقوائم"
          accessibilityRole="button"
          accessibilityState={{disabled: loading, busy: loading}}
          disabled={loading}
          onPress={() => retry()}
          style={({pressed}) => [
            styles.retryNotice,
            pressed && styles.pressed,
          ]}>
          <Text style={styles.retryNoticeText}>{partialReadError}</Text>
          <Text style={styles.retryNoticeAction}>
            {loading ? 'جارٍ التحديث' : 'إعادة المحاولة'}
          </Text>
        </Pressable>
      ) : null}
      {showCreateFolder ? (
        <View style={styles.createFolderCard}>
          <View style={styles.createFolderRow}>
            <TextInput
              accessibilityLabel="اسم القائمة الجديدة"
              autoFocus
              onChangeText={text => setNewFolderName(limitSavedFolderName(text))}
              onSubmitEditing={createFolder}
              placeholder="اسم القائمة"
              placeholderTextColor={Palette.textFaint}
              returnKeyType="done"
              selectionColor={Palette.primary}
              style={styles.folderInput}
              value={newFolderName}
            />
            <Pressable
              accessibilityRole="button"
              disabled={!newFolderName.trim() || creatingFolder}
              onPress={createFolder}
              style={({pressed}) => [
                styles.createButton,
                (!newFolderName.trim() || creatingFolder) &&
                  styles.createButtonDisabled,
                pressed && styles.pressed,
              ]}>
              <Text style={styles.createButtonText}>
                {creatingFolder ? 'جارٍ الإنشاء' : 'إنشاء'}
              </Text>
            </Pressable>
          </View>
          {!!folderError && (
            <Text accessibilityRole="alert" style={styles.inlineError}>
              {folderError}
            </Text>
          )}
        </View>
      ) : null}
      <View
        style={{flexDirection: 'row', direction: 'rtl', alignItems: 'center'}}>
        <ScrollView
          style={{flex: 1}}
          contentContainerStyle={styles.folderChips}
          horizontal
          showsHorizontalScrollIndicator={false}>
          <Pressable
            accessibilityRole="button"
            accessibilityState={{selected: activeFolderId === 'all'}}
            onPress={() => selectFolder('all')}
            style={[
              styles.folderChip,
              activeFolderId === 'all' && styles.folderChipActive,
            ]}>
            <Text
              style={[
                styles.folderChipText,
                activeFolderId === 'all' && styles.folderChipTextActive,
              ]}>
              الكل
            </Text>
          </Pressable>
          {folderOptions.map(folder => {
            const count = folderCounts.get(folder.id);
            return (
              <Pressable
                accessibilityRole="button"
                accessibilityState={{selected: activeFolderId === folder.id}}
                key={folder.id}
                onPress={() => selectFolder(folder.id)}
                style={[
                  styles.folderChip,
                  activeFolderId === folder.id && styles.folderChipActive,
                ]}>
                <Text
                  numberOfLines={1}
                  style={[
                    styles.folderChipText,
                    activeFolderId === folder.id && styles.folderChipTextActive,
                  ]}>
                  {isWatchLaterFolderName(folder.name)
                    ? WATCH_LATER_LABEL
                    : formatAuthoredDisplayText(folder.name)}
                  {count !== undefined ? ` · ${formatArabicNumber(count)}` : ''}
                </Text>
              </Pressable>
            );
          })}
        </ScrollView>
        {activeFolderId !== 'all' && (
          <Pressable
            accessibilityRole="button"
            accessibilityLabel="خيارات القائمة"
            accessibilityState={{expanded: menu}}
            onPress={() => setMenu(!menu)}
            style={{
              width: 48,
              height: 48,
              alignItems: 'center',
              justifyContent: 'center',
            }}>
            <Svg width={24} height={24} viewBox="0 0 24 24">
              <Path
                d="M5 12h.2m6.7 0h.2m6.7 0h.2"
                fill="none"
                stroke={Palette.text}
                strokeWidth={3}
                strokeLinecap="round"
              />
            </Svg>
          </Pressable>
        )}
      </View>

      {activeFolderId !== 'all' && menu ? (
        <Pressable
          accessibilityLabel="حذف القائمة المحددة"
          accessibilityRole="button"
          disabled={deletingFolder}
          onPress={deleteActiveFolder}
          style={({pressed}) => [
            styles.deleteFolderButton,
            pressed && styles.pressed,
          ]}>
          <Text style={styles.deleteFolderText}>
            {deletingFolder ? 'جارٍ حذف القائمة' : 'حذف هذه القائمة'}
          </Text>
        </Pressable>
      ) : null}

      {!!folderError && !showCreateFolder ? (
        <Text accessibilityRole="alert" style={styles.inlineError}>
          {folderError}
        </Text>
      ) : null}

      {!!actionError && (
        <Text accessibilityRole="alert" style={styles.actionError}>
          {actionError}
        </Text>
      )}

      {loading && !saved.length ? (
        <SavedLibrarySkeleton />
      ) : error && !saved.length ? (
        <StatusView
          actionLabel="إعادة المحاولة"
          description={error}
          onAction={() => retry()}
          state="error"
          title="معرفناش نحمّل المحفوظات"
        />
      ) : !saved.length && activeFolderId === 'all' ? (
        <StatusView
          description="اضغط احفظ وانت بتتفرج وهيتحفظ هنا"
          state="empty"
          title="لسه مفيش حاجة محفوظة"
        />
      ) : !visibleSaved.length ? (
        <StatusView
          description="بعد ما تحفظ درس اضغط غيّر واختار القائمة دي"
          state="empty"
          title="القائمة دي فاضية"
        />
      ) : null}
    </>
  );

  const renderSavedRow = ({item}: {item: SavedLesson}) => {
    const removalPending = removingSaved.has(savedRowKey(item));
    return (
      <View style={styles.rowClip}>
        <Swipeable
          enabled={!removalPending}
          friction={2}
          overshootLeft={false}
          overshootRight={false}
          renderRightActions={() => (
            <Pressable
              accessibilityLabel="إزالة من هذه القائمة"
              accessibilityRole="button"
              accessibilityState={{disabled: removalPending}}
              disabled={removalPending}
              onPress={() => void removeSaved(item)}
              style={styles.swipeDelete}>
              <Text style={styles.swipeDeleteText}>إزالة</Text>
            </Pressable>
          )}>
          <SavedLessonRow
            item={item}
            onPress={() =>
              navigation.navigate('Reels', {
                courseId: item.courseId,
                lessonId: item.id,
                fromSavedLibrary: true,
              })
            }
            trailing={
              <Pressable
                accessibilityLabel={
                  removalPending ? 'جارٍ الإزالة' : 'إزالة من هذه القائمة'
                }
                accessibilityRole="button"
                accessibilityState={{
                  busy: removalPending,
                  disabled: removalPending,
                }}
                disabled={removalPending}
                hitSlop={8}
                onPress={event => {
                  event.stopPropagation();
                  void removeSaved(item);
                }}
                style={styles.removeButton}>
                {removalPending ? (
                  <Text style={styles.removeText}>…</Text>
                ) : (
                  <BookmarkIcon filled size={20} color={Palette.primary} />
                )}
              </Pressable>
            }
          />
        </Swipeable>
      </View>
    );
  };

  return (
    <SectionList
      automaticallyAdjustKeyboardInsets
      contentContainerStyle={[
        styles.container,
        {paddingBottom: paddingBottom + (blockingStatus ? 0 : Spacing.xl)},
      ]}
      contentInsetAdjustmentBehavior="automatic"
      ItemSeparatorComponent={SavedRowDivider}
      keyboardDismissMode="interactive"
      keyboardShouldPersistTaps="handled"
      keyExtractor={savedRowKey}
      ListHeaderComponent={
        <>
          {React.isValidElement<{leftContent?: () => React.ReactNode}>(
            header,
          ) && !blockingStatus
            ? React.cloneElement(header, {
                leftContent: () => (
                  <Pressable
                    accessibilityRole="button"
                    accessibilityLabel={
                      showCreateFolder ? 'إلغاء إنشاء القائمة' : 'إنشاء قائمة'
                    }
                    onPress={toggleCreateFolder}
                    style={{
                      width: 48,
                      height: 48,
                      alignItems: 'center',
                      justifyContent: 'center',
                    }}>
                    <Svg width={24} height={24} viewBox="0 0 24 24">
                      <Path
                        d={
                          showCreateFolder
                            ? 'M6 6l12 12M18 6L6 18'
                            : 'M12 4v16M4 12h16'
                        }
                        fill="none"
                        stroke={Palette.text}
                        strokeWidth={1.8}
                        strokeLinecap="round"
                      />
                    </Svg>
                  </Pressable>
                ),
              })
            : header}
          {controls}
        </>
      }
      ListFooterComponent={
        !blockingStatus && nextPage ? (
          <View style={styles.moreWrap}>
            {loadMoreError ? (
              <Text accessibilityRole="alert" style={styles.moreError}>
                {loadMoreError}
              </Text>
            ) : null}
            <Pressable
              accessibilityLabel={
                loadingMore ? 'جارٍ تحميل المزيد' : 'عرض محفوظات أكثر'
              }
              accessibilityRole="button"
              disabled={loadingMore}
              onPress={loadMore}
              style={({pressed}) => [
                styles.moreButton,
                pressed && styles.pressed,
                loadingMore && styles.moreButtonDisabled,
              ]}>
              <Text style={styles.moreButtonText}>
                {loadingMore ? 'جارٍ تحميل المزيد' : 'عرض المزيد'}
              </Text>
            </Pressable>
          </View>
        ) : null
      }
      removeClippedSubviews={false}
      renderItem={renderSavedRow}
      renderSectionHeader={({section}) => (
        <View style={styles.folder}>
          {activeFolderId === 'all' ? (
            <Text style={styles.folderTitle}>
              {formatAuthoredDisplayText(section.name)}
            </Text>
          ) : null}
        </View>
      )}
      sections={blockingStatus ? [] : groupedSaved}
      stickySectionHeadersEnabled={false}
      windowSize={7}
    />
  );
}

const SavedRowDivider = () => <View style={styles.divider} />;
