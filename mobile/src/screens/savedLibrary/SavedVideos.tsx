import {Chip} from 'react-native-paper';
import {
  displayFolderName,
  EMPTY_WATCH_LATER_ID,
  limitSavedFolderName,
} from '../../components/VideoPlayer/courseLearning/savedFolderNames';
import {BookmarkIcon} from '../../components/ui/BookmarkIcon';
import Ellipsis from 'lucide-react-native/icons/ellipsis';
import Plus from 'lucide-react-native/icons/plus';
import X from 'lucide-react-native/icons/x';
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
import {learnerCopy} from '../../constants/learnerCopy';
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
    deletingActiveFolder,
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
  const FolderActionIcon = showCreateFolder ? X : Plus;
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
              onChangeText={text =>
                setNewFolderName(limitSavedFolderName(text))
              }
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
          {[
            {id: 'all', label: 'الكل'},
            ...folderOptions.map(folder => {
              const count = folderCounts.get(folder.id);
              const name = formatAuthoredDisplayText(
                displayFolderName(folder.name),
              );
              return {
                id: folder.id,
                label:
                  count === undefined
                    ? name
                    : `${name} · ${formatArabicNumber(count)}`,
              };
            }),
          ].map(({id, label}) => {
            const selected = activeFolderId === id;
            return (
              <Chip
                key={id}
                hitSlop={{top: 8, bottom: 8}}
                selected={selected}
                showSelectedCheck={false}
                accessibilityLabel={label}
                accessibilityRole="button"
                onPress={() => selectFolder(id)}
                style={[styles.folderChip, selected && styles.folderChipActive]}
                textStyle={[
                  styles.folderChipText,
                  selected && styles.folderChipTextActive,
                ]}>
                {label}
              </Chip>
            );
          })}
        </ScrollView>
        {activeFolderId !== 'all' &&
          activeFolderId !== EMPTY_WATCH_LATER_ID && (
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
              <Ellipsis size={24} color={Palette.text} strokeWidth={3} />
            </Pressable>
          )}
      </View>

      {activeFolderId !== 'all' &&
      activeFolderId !== EMPTY_WATCH_LATER_ID &&
      menu ? (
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

      {deletingActiveFolder ? (
        <Text accessibilityRole="text" style={styles.folderChipText}>
          جارٍ حذف القائمة
        </Text>
      ) : loading && !saved.length ? (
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
          description={`بعد حفظ الدرس اختر «${learnerCopy.changeList}» ثم اختر هذه القائمة`}
          state="empty"
          title="القائمة دي فاضية"
        />
      ) : null}
    </>
  );

  const renderSavedRow = ({item}: {item: SavedLesson}) => {
    return (
      <View style={styles.rowClip}>
        <Swipeable
          friction={2}
          overshootLeft={false}
          overshootRight={false}
          renderRightActions={() => (
            <Pressable
              accessibilityLabel="إزالة من هذه القائمة"
              accessibilityRole="button"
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
                accessibilityLabel="إزالة من هذه القائمة"
                hitSlop={8}
                onPress={event => {
                  event.stopPropagation();
                  void removeSaved(item);
                }}
                style={styles.removeButton}>
                <BookmarkIcon filled size={20} color={Palette.primary} />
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
                    <FolderActionIcon size={24} color={Palette.text} strokeWidth={1.8} />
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
              {formatAuthoredDisplayText(displayFolderName(section.name))}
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
