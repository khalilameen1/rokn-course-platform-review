import {
  limitSavedFolderName,
  WATCH_LATER_LABEL,
} from './courseLearning/savedFolderNames';
import Svg, {Path} from 'react-native-svg';
import {
  BottomSheetBackdrop,
  type BottomSheetBackdropProps,
  BottomSheetModal,
  BottomSheetScrollView,
  BottomSheetFlatList,
} from '@gorhom/bottom-sheet';
import {displayFolderName} from './courseLearning/savedFolderNames';
import React, {useCallback, useEffect, useMemo, useRef, useState} from 'react';
import {
  ActivityIndicator,
  Pressable,
  Text,
  TextInput,
  useWindowDimensions,
  View,
} from 'react-native';
import {Palette, rtlRowStyle} from '../../constants/designSystem';
import {SavedFolderOption} from '../../services/courseLearningApi';
import {CourseLearningData, CourseReel} from './types';
import {CourseFiles} from './feedSideBar/CourseFiles';

import {useSafeAreaInsets} from 'react-native-safe-area-context';
import {useReducedMotion} from '../../hooks/useReducedMotion';
import FeedActions from './feedSideBar/FeedActions';
import {hasCourseLearningAccess} from './courseEntitlements';
import ProjectAccessPrompt from '../ProjectAccessPrompt';
import CourseIndex from './feedSideBar/CourseIndex';
import {feedSideBarStyles as styles} from './feedSideBar/styles';
import {useAttachmentPrompt} from './feedSideBar/useAttachmentPrompt';
import {useSavedFolderPicker} from './feedSideBar/useSavedFolderPicker';
import {useOneTapSave} from './feedSideBar/useOneTapSave';

import {ActionSnackbar} from '../ui/ActionSnackbar';
import {useFocusedOverlayBack} from './useFocusedOverlayBack';
import {learnerCopy} from '../../constants/learnerCopy';

function Mark({kind}: {kind: 'on' | 'off' | 'add'}) {
  const on = kind === 'on';
  return (
    <View
      accessible={false}
      style={{
        width: 22,
        height: 22,
        borderRadius: 6,
        borderWidth: kind === 'add' ? 0 : 1.5,
        borderColor: on ? '#3773dc' : '#8391a2',
        backgroundColor: on ? '#3773dc' : 'transparent',
        alignItems: 'center',
        justifyContent: 'center',
      }}>
      {kind !== 'off' && (
        <Svg width={18} height={18} viewBox="0 0 20 20">
          <Path
            d={on ? 'm4 10 4 4 8-9' : 'M4 10h12M10 4v12'}
            stroke={on ? '#fff' : '#bbc5d2'}
            strokeWidth={2}
            fill="none"
            strokeLinecap="round"
            strokeLinejoin="round"
          />
        </Svg>
      )}
    </View>
  );
}
interface FeedSideBarProps {
  course: CourseLearningData;
  currentReel: CourseReel;
  currentFeedKey: string;
  isSaved: boolean;
  savePending: boolean;
  bottomInset?: number;
  /** Resolves true when the server confirmed the save or removal. */
  onToggleSave: (folder?: SavedFolderOption | null) => Promise<boolean>;
  /**
   * Removes the lesson from one list only; resolves true when the server
   * confirmed. Without it the list rows stay add-only.
   */
  onBookmarkRead?: (isSaved: boolean) => void;
  onRemoveFromList?: (
    folder: SavedFolderOption,
    stillSavedElsewhere: boolean,
  ) => Promise<boolean>;
  onBeforeOpenSave: () => boolean;
  onOpenChat: () => void;
  onEntitlementChanged?: () => void | Promise<void>;
  onOverlayVisibilityChange?: (visible: boolean) => void;
  onSelectFeedItem: (key: string) => void;
  currentTime: number;
  /** Bottom edge of a letterboxed picture, when the player reports one. */
  videoContentBottom?: number;
}

const FeedSideBar = ({
  course,
  currentReel,
  currentFeedKey,
  isSaved,
  savePending,
  bottomInset = 0,
  onToggleSave,
  onBookmarkRead,
  onRemoveFromList,
  onBeforeOpenSave,
  onOpenChat,
  onEntitlementChanged,
  onOverlayVisibilityChange,
  onSelectFeedItem,
  currentTime,
  videoContentBottom,
}: FeedSideBarProps) => {
  const {height, fontScale} = useWindowDimensions();
  const insets = useSafeAreaInsets();
  const reducedMotion = useReducedMotion();
  const compact = height < 620 || fontScale > 1.25;
  const [creating, setCreating] = useState(false);
  const [projectPrompt, setProjectPrompt] = useState(false);
  const indexSheetRef = useRef<BottomSheetModal>(null);
  const saveSheetRef = useRef<BottomSheetModal>(null);
  const attachmentSheetRef = useRef<BottomSheetModal>(null);
  const openSheetsRef = useRef(new Set<'index' | 'save' | 'attachment'>());
  const snapPoints = useMemo(() => ['78%', '94%'], []);
  const saveSnapPoints = useMemo(() => ['52%', '72%'], []);
  const attachmentSnapPoints = useMemo(() => ['48%', '72%'], []);

  const presentAttachments = useCallback(
    () => attachmentSheetRef.current?.present(),
    [],
  );
  const presentSaveSheet = useCallback(
    () => saveSheetRef.current?.present(),
    [],
  );
  const dismissSaveSheet = useCallback(
    () => saveSheetRef.current?.dismiss(),
    [],
  );
  const {attachments, markAttachmentsVisible} = useAttachmentPrompt({
    course,
    currentTime,
    present: presentAttachments,
  });
  const saveScopeKey = `${course.id}:${currentFeedKey}`;
  const {
    close: closeSavedFolderPicker,
    createAndSave,
    creating: folderBusy,
    error: folderError,
    clearError: clearFolderError,
    folders,
    loading: foldersLoading,
    loadError: folderLoadError,
    membership: folderMembership,
    name: newFolderName,
    open: openSaveSheet,
    removingFolderId,
    retryFolders,
    saveInFolder,
    setName: setNewFolderName,
    toggleFolder,
    toggleWatchLater,
    watchLaterFolder,
  } = useSavedFolderPicker({
    scopeKey: saveScopeKey,
    dismiss: dismissSaveSheet,
    lessonId: currentReel.lessonId,
    onBeforeOpen: onBeforeOpenSave,
    onBookmarkRead,
    onRemoveFromList,
    onToggleSave,
    present: presentSaveSheet,
  });
  const {
    confirmationKey,
    dismissConfirmation,
    saveToWatchLater,
    savedToWatchLater,
  } = useOneTapSave({
    isSaved,
    onBeforeSave: onBeforeOpenSave,
    onToggleSave,
    scopeKey: saveScopeKey,
  });
  const openCollections = useCallback(() => {
    dismissConfirmation();
    openSaveSheet();
  }, [dismissConfirmation, openSaveSheet]);
  const pressSave = useCallback(() => {
    if (isSaved) openCollections();
    else void saveToWatchLater();
  }, [isSaved, openCollections, saveToWatchLater]);

  const reportSheetState = useCallback(
    (sheet: 'index' | 'save' | 'attachment', visible: boolean) => {
      if (visible) {
        openSheetsRef.current.add(sheet);
      } else {
        openSheetsRef.current.delete(sheet);
      }
      onOverlayVisibilityChange?.(openSheetsRef.current.size > 0);
    },
    [onOverlayVisibilityChange],
  );

  useFocusedOverlayBack(
    useCallback(() => {
      const sheet = Array.from(openSheetsRef.current).at(-1);
      if (!sheet) return false;
      const modal =
        sheet === 'index'
          ? indexSheetRef.current
          : sheet === 'save'
          ? saveSheetRef.current
          : attachmentSheetRef.current;
      if (!modal) return false;
      // Gorhom owns the closing animation and onDismiss cleanup. Do not drop
      // ownership here: another Back during dismissal still belongs to it.
      modal.dismiss();
      return true;
    }, []),
  );

  useEffect(() => {
    const openSheets = openSheetsRef.current;
    return () => {
      openSheets.clear();
      onOverlayVisibilityChange?.(false);
    };
  }, [onOverlayVisibilityChange]);
  // Rows reflect the lists that hold the lesson once they are known; until
  // then the watch-later row keeps the one-tap confirmation it already had.
  const membershipKnown = Boolean(folderMembership);
  const inWatchLater = folderMembership
    ? Boolean(watchLaterFolder && folderMembership.has(watchLaterFolder.id))
    : savedToWatchLater;
  const rowsBusy = savePending || removingFolderId !== null;

  const renderBackdrop = useCallback(
    (props: BottomSheetBackdropProps) => (
      <BottomSheetBackdrop
        {...props}
        appearsOnIndex={0}
        disappearsOnIndex={-1}
        opacity={0.55}
        pressBehavior="close"
      />
    ),
    [],
  );

  const handleSelect = (key: string) => {
    onSelectFeedItem(key);
    indexSheetRef.current?.dismiss();
  };

  return (
    <>
      {projectPrompt && (
        <ProjectAccessPrompt
          courseId={course.id}
          courseTitle={course.title}
          onClose={() => setProjectPrompt(false)}
          firstPurchase={!hasCourseLearningAccess(course.accessType)}
          canOffer={course.hasProjectOffer !== false}
          onUpgraded={onEntitlementChanged}
          onReturnToPlayer={() => indexSheetRef.current?.dismiss()}
        />
      )}
      <FeedActions
        bottomInset={bottomInset}
        compact={compact}
        contentBottom={videoContentBottom}
        currentReelNumber={currentReel.reelNumber}
        isSaved={isSaved}
        savePending={savePending}
        totalReels={course.totalReels}
        onOpenChat={onOpenChat}
        onOpenIndex={() => indexSheetRef.current?.present()}
        onPressSave={pressSave}
        onLongPressSave={openCollections}
      />

      {confirmationKey !== null && (
        <ActionSnackbar
          key={confirmationKey}
          actionHint="يفتح قوائمك"
          actionLabel={learnerCopy.changeList}
          message={`تم الحفظ ${WATCH_LATER_LABEL}`}
          onAction={openSaveSheet}
          onDismiss={dismissConfirmation}
          style={[
            styles.saveConfirmation,
            compact && styles.saveConfirmationCompact,
            {bottom: (compact ? 34 : 48) + bottomInset},
          ]}
        />
      )}

      <BottomSheetModal
        ref={indexSheetRef}
        snapPoints={snapPoints}
        animateOnMount={!reducedMotion}
        bottomInset={bottomInset}
        enableDynamicSizing={false}
        enablePanDownToClose
        topInset={insets.top}
        backdropComponent={renderBackdrop}
        onAnimate={(_fromIndex, toIndex) => {
          if (toIndex >= 0) reportSheetState('index', true);
        }}
        onChange={index => reportSheetState('index', index >= 0)}
        onDismiss={() => reportSheetState('index', false)}
        backgroundStyle={styles.sheetBackground}
        handleIndicatorStyle={styles.sheetIndicator}>
        <CourseIndex
          course={course}
          currentFeedKey={currentFeedKey}
          onBriefSubmit={() => setProjectPrompt(true)}
          onSelect={handleSelect}
        />
      </BottomSheetModal>

      <BottomSheetModal
        ref={attachmentSheetRef}
        snapPoints={attachmentSnapPoints}
        animateOnMount={!reducedMotion}
        bottomInset={bottomInset}
        enableDynamicSizing={false}
        enablePanDownToClose
        topInset={insets.top}
        backdropComponent={renderBackdrop}
        onAnimate={(_fromIndex, toIndex) => {
          if (toIndex >= 0) reportSheetState('attachment', true);
        }}
        onChange={index => {
          const visible = index >= 0;
          reportSheetState('attachment', visible);
          if (visible) markAttachmentsVisible();
        }}
        onDismiss={() => reportSheetState('attachment', false)}
        backgroundStyle={styles.sheetBackground}
        handleIndicatorStyle={styles.sheetIndicator}>
        <BottomSheetScrollView
          accessibilityViewIsModal
          showsVerticalScrollIndicator={false}
          contentContainerStyle={styles.attachmentSheetContent}>
          <CourseFiles
            course={course}
            attachments={attachments}
            currentFeedKey={currentFeedKey}
          />
        </BottomSheetScrollView>
      </BottomSheetModal>

      <BottomSheetModal
        ref={saveSheetRef}
        snapPoints={saveSnapPoints}
        android_keyboardInputMode="adjustResize"
        animateOnMount={!reducedMotion}
        bottomInset={bottomInset}
        enableBlurKeyboardOnGesture
        enableDynamicSizing={false}
        enablePanDownToClose
        keyboardBehavior="interactive"
        keyboardBlurBehavior="restore"
        topInset={insets.top}
        backdropComponent={renderBackdrop}
        onAnimate={(_fromIndex, toIndex) => {
          if (toIndex >= 0) reportSheetState('save', true);
        }}
        onChange={index => reportSheetState('save', index >= 0)}
        onDismiss={() => {
          setCreating(false);
          closeSavedFolderPicker();
          reportSheetState('save', false);
        }}
        backgroundStyle={styles.sheetBackground}
        handleIndicatorStyle={styles.sheetIndicator}>
        <BottomSheetFlatList
          accessibilityViewIsModal
          keyboardShouldPersistTaps="handled"
          showsVerticalScrollIndicator={false}
          contentContainerStyle={styles.saveSheetContent}
          data={creating || (foldersLoading && !folderLoadError) ? [] : folders}
          keyExtractor={(folder: SavedFolderOption) => folder.id}
          renderItem={({item: folder}: {item: SavedFolderOption}) => {
            const inFolder = folderMembership?.has(folder.id) ?? false;
            return (
              <Pressable
                accessibilityRole="button"
                key={folder.id}
                accessibilityState={{
                  busy: removingFolderId === folder.id,
                  disabled: rowsBusy,
                  selected: membershipKnown ? inFolder : undefined,
                }}
                disabled={rowsBusy}
                accessibilityLabel={displayFolderName(folder.name)}
                onPress={() => toggleFolder(folder)}
                style={({pressed}) => [
                  styles.folderRow,
                  {
                    backgroundColor: 'transparent',
                    borderRadius: 0,
                    borderBottomWidth: 1,
                    borderBottomColor: Palette.lineSoft,
                    paddingHorizontal: 2,
                  },
                  pressed && styles.pressed,
                ]}>
                <Text style={styles.folderRowText}>
                  {displayFolderName(folder.name)}
                </Text>
                <Mark
                  kind={inFolder ? 'on' : membershipKnown ? 'off' : 'add'}
                />
              </Pressable>
            );
          }}
          ListHeaderComponent={
            <>
              <View
                style={{
                  ...rtlRowStyle,
                  alignItems: 'center',
                  justifyContent: 'space-between',
                  minHeight: 52,
                  marginBottom: 10,
                }}>
                <Text
                  accessibilityRole="header"
                  style={[styles.saveSheetTitle, {marginBottom: 0}]}>
                  {creating ? 'قائمة جديدة' : 'حفظ في قائمة'}
                </Text>
                <Pressable
                  accessibilityRole="button"
                  accessibilityLabel={creating ? 'رجوع للقوائم' : 'إنشاء قائمة'}
                  style={{
                    minWidth: 48,
                    minHeight: 48,
                    alignItems: 'center',
                    justifyContent: 'center',
                  }}
                  disabled={folderBusy}
                  accessibilityState={{disabled: folderBusy}}
                  onPress={() => {
                    clearFolderError();
                    setCreating(!creating);
                  }}>
                  {creating ? (
                    <Text style={{fontSize: 25, color: '#ccd4df'}}>×</Text>
                  ) : (
                    <Mark kind="add" />
                  )}
                </Pressable>
              </View>
              {!creating && (
                <>
                  {foldersLoading && !folderLoadError ? (
                    <ActivityIndicator
                      color={Palette.primaryTint}
                      style={styles.folderLoader}
                    />
                  ) : (
                    <View style={styles.folderList}>
                      <Pressable
                        accessibilityRole="button"
                        accessibilityState={{
                          busy:
                            !!watchLaterFolder &&
                            removingFolderId === watchLaterFolder.id,
                          disabled:
                            rowsBusy || (!membershipKnown && inWatchLater),
                          selected:
                            membershipKnown || inWatchLater
                              ? inWatchLater
                              : undefined,
                        }}
                        disabled={
                          rowsBusy || (!membershipKnown && inWatchLater)
                        }
                        accessibilityLabel={WATCH_LATER_LABEL}
                        onPress={toggleWatchLater}
                        style={({pressed}) => [
                          styles.folderRow,
                          {
                            backgroundColor: 'transparent',
                            borderRadius: 0,
                            borderBottomWidth: 1,
                            borderBottomColor: Palette.lineSoft,
                            paddingHorizontal: 2,
                          },
                          pressed && styles.pressed,
                        ]}>
                        <Text style={styles.folderRowText}>
                          {WATCH_LATER_LABEL}
                        </Text>
                        <Mark
                          kind={
                            inWatchLater
                              ? 'on'
                              : membershipKnown
                              ? 'off'
                              : 'add'
                          }
                        />
                      </Pressable>
                    </View>
                  )}
                </>
              )}
            </>
          }
          ListFooterComponent={
            <>
              {!creating && (
                <>
                  {!!folderLoadError && (
                    <View style={styles.folderReadNotice}>
                      <Text
                        accessibilityRole="alert"
                        style={styles.folderError}>
                        {folderLoadError}
                      </Text>
                      <Pressable
                        accessibilityRole="button"
                        accessibilityLabel="إعادة تحميل القوائم"
                        accessibilityState={{
                          busy: foldersLoading,
                          disabled: foldersLoading || folderBusy,
                        }}
                        disabled={foldersLoading || folderBusy}
                        onPress={retryFolders}
                        style={({pressed}) => [
                          styles.folderRetryButton,
                          pressed && styles.pressed,
                        ]}>
                        <Text style={styles.folderRetryText}>
                          {foldersLoading ? 'جارٍ التحميل' : learnerCopy.retry}
                        </Text>
                      </Pressable>
                    </View>
                  )}
                </>
              )}
              {!!folderError && (
                <Text accessibilityRole="alert" style={styles.folderError}>
                  {folderError}
                </Text>
              )}
              {creating && (
                <View style={{gap: 10}}>
                  <TextInput
                    accessibilityLabel="اسم قائمة جديدة"
                    onChangeText={text =>
                      setNewFolderName(limitSavedFolderName(text))
                    }
                    onSubmitEditing={() => void createAndSave()}
                    autoFocus
                    placeholder="اسم القائمة"
                    placeholderTextColor="rgba(255,255,255,.38)"
                    returnKeyType="done"
                    style={[
                      styles.folderInput,
                      {flexBasis: 'auto', flexGrow: 0, minHeight: 52},
                    ]}
                    value={newFolderName}
                  />
                  <Pressable
                    accessibilityRole="button"
                    accessibilityState={{
                      busy: folderBusy,
                      disabled:
                        savePending || !newFolderName.trim() || folderBusy,
                    }}
                    disabled={
                      savePending || !newFolderName.trim() || folderBusy
                    }
                    onPress={() => void createAndSave()}
                    style={({pressed}) => [
                      styles.createFolderButton,
                      (!newFolderName.trim() || folderBusy) &&
                        styles.createFolderButtonDisabled,
                      pressed && styles.pressed,
                    ]}>
                    {folderBusy ? (
                      <ActivityIndicator color="#FFFFFF" size="small" />
                    ) : (
                      <Text style={styles.createFolderButtonText}>
                        إنشاء وحفظ
                      </Text>
                    )}
                  </Pressable>
                </View>
              )}
              {!creating && isSaved && (
                <Pressable
                  accessibilityRole="button"
                  accessibilityState={{disabled: rowsBusy}}
                  disabled={rowsBusy}
                  onPress={() => saveInFolder(null)}
                  style={({pressed}) => [
                    styles.removeSaveButton,
                    {alignSelf: 'center'},
                    pressed && styles.pressed,
                  ]}>
                  <Text style={styles.removeSaveText}>إزالة من المحفوظات</Text>
                </Pressable>
              )}
            </>
          }
        />
      </BottomSheetModal>
    </>
  );
};

export default FeedSideBar;
