import {
  BottomSheetBackdrop,
  type BottomSheetBackdropProps,
  BottomSheetModal,
  BottomSheetScrollView,
} from '@gorhom/bottom-sheet';
import React, {useCallback, useEffect, useMemo, useRef, useState} from 'react';
import {
  AccessibilityInfo,
  ActivityIndicator,
  Pressable,
  Text,
  TextInput,
  useWindowDimensions,
  View,
} from 'react-native';
import {formatArabicNumber} from '../../constants/arabicFormatting';
import {Palette} from '../../constants/designSystem';
import {SavedFolderOption} from './courseLearningApi';
import {CourseAttachment, CourseLearningData, CourseReel} from './types';
import {openCourseAttachment} from './attachmentActions';
import {useAttachmentDownloadCancellation} from './attachmentDownloadNotice';
import {useSafeAreaInsets} from 'react-native-safe-area-context';
import {useReducedMotion} from '../../hooks/useReducedMotion';
import {courseLearningProgress} from './courseLearning/sequence';
import FeedActions, {AttachmentIcon} from './feedSideBar/FeedActions';
import {hasCourseLearningAccess} from './courseEntitlements';
import ProjectAccessPrompt from '../ProjectAccessPrompt';
import CourseIndexModule from './feedSideBar/CourseIndexModule';
import {feedSideBarStyles as styles} from './feedSideBar/styles';
import {useAttachmentPrompt} from './feedSideBar/useAttachmentPrompt';
import {useSavedFolderPicker} from './feedSideBar/useSavedFolderPicker';
import {useOneTapSave} from './feedSideBar/useOneTapSave';
import {CopyIcon} from '../ui/CopyIcon';
import {ActionSnackbar} from '../ui/ActionSnackbar';
import {useFocusedOverlayBack} from './useFocusedOverlayBack';
import {learnerCopy} from '../../constants/learnerCopy';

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
  const [projectPrompt, setProjectPrompt] = useState(false);
  const indexSheetRef = useRef<BottomSheetModal>(null);
  const saveSheetRef = useRef<BottomSheetModal>(null);
  const attachmentSheetRef = useRef<BottomSheetModal>(null);
  const pendingAttachmentsRef = useRef(new Set<string>());
  const [pendingAttachments, setPendingAttachments] = useState(
    new Set<string>(),
  );
  const attachmentVisit = useMemo(
    () => ({courseId: course.id, feedKey: currentFeedKey}),
    [course.id, currentFeedKey],
  );
  const [copyReceipt, setCopyReceipt] = useState<{
    key: string;
    visit: typeof attachmentVisit;
  } | null>(null);
  const activeAttachmentVisit = useRef(attachmentVisit);
  activeAttachmentVisit.current = attachmentVisit;
  useEffect(() => {
    if (!copyReceipt) return;
    const timer = setTimeout(() => setCopyReceipt(null), 2000);
    return () => clearTimeout(timer);
  }, [copyReceipt]);
  const mountedRef = useRef(true);
  const openSheetsRef = useRef(new Set<'index' | 'save' | 'attachment'>());
  const snapPoints = useMemo(() => ['78%', '94%'], []);
  const saveSnapPoints = useMemo(() => ['52%', '72%'], []);
  const attachmentSnapPoints = useMemo(() => ['48%', '72%'], []);
  const cancellationForAttachment = useAttachmentDownloadCancellation();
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
  useEffect(() => {
    mountedRef.current = true;
    return () => {
      mountedRef.current = false;
    };
  }, []);
  const handleAttachment = async (attachment: CourseAttachment) => {
    const key = `${course.id}:${attachment.id}`;
    if (pendingAttachmentsRef.current.has(key)) return;
    pendingAttachmentsRef.current.add(key);
    setPendingAttachments(new Set(pendingAttachmentsRef.current));
    try {
      const result = await openCourseAttachment(attachment);
      if (
        result.copied &&
        mountedRef.current &&
        activeAttachmentVisit.current === attachmentVisit
      ) {
        setCopyReceipt({key, visit: attachmentVisit});
        AccessibilityInfo.announceForAccessibility('تم النسخ');
      }
    } catch {
      // The attachment action owns error feedback; this row only owns its busy state.
    } finally {
      pendingAttachmentsRef.current.delete(key);
      if (mountedRef.current) {
        setPendingAttachments(new Set(pendingAttachmentsRef.current));
      }
    }
  };
  const progress = courseLearningProgress(course.modules);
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
          actionLabel="غيّر"
          message="اتحفظ في المشاهدة لاحقًا"
          onAction={openCollections}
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
        <BottomSheetScrollView
          accessibilityViewIsModal
          showsVerticalScrollIndicator={false}
          contentContainerStyle={styles.sheetContent}>
          <View style={styles.sheetHeader}>
            <View style={styles.sheetHeaderCopy}>
              <Text style={styles.sheetEyebrow}>فهرس الكورس</Text>
              <Text accessibilityRole="header" style={styles.sheetTitle}>
                {course.title}
              </Text>
            </View>
            <View style={styles.progressPill}>
              <Text style={styles.progressText}>
                {formatArabicNumber(progress.completed)}/
                {formatArabicNumber(progress.total)}
              </Text>
            </View>
          </View>
          <View style={styles.progressTrack}>
            <View
              style={[
                styles.progressFill,
                {
                  width: `${Math.min(
                    100,
                    (progress.completed / Math.max(1, progress.total)) * 100,
                  )}%`,
                },
              ]}
            />
          </View>

          {course.modules.map(module => (
            <CourseIndexModule
              key={module.id}
              module={module}
              currentFeedKey={currentFeedKey}
              onBriefSubmit={() => setProjectPrompt(true)}
              onSelect={handleSelect}
            />
          ))}
        </BottomSheetScrollView>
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
          <Text style={styles.sheetEyebrow}>ملفات الكورس</Text>
          <Text accessibilityRole="header" style={styles.attachmentTitle}>
            {course.attachmentPrompt?.title || 'مرفقات تساعدك في التطبيق'}
          </Text>
          <Text style={styles.attachmentBody}>
            {course.attachmentPrompt?.body ||
              'حمّل الملفات واستخدمها مع محتوى الكورس'}
          </Text>
          <View style={styles.attachmentList}>
            {attachments.map(attachment => {
              const copied =
                copyReceipt?.visit === attachmentVisit &&
                copyReceipt.key === `${course.id}:${attachment.id}`;
              const cancelDownload = cancellationForAttachment(attachment);
              const busy =
                Boolean(cancelDownload) ||
                pendingAttachments.has(`${course.id}:${attachment.id}`);
              return (
                <Pressable
                  accessibilityRole="button"
                  accessibilityLabel={`${
                    cancelDownload
                      ? 'إلغاء تنزيل'
                      : attachment.platform === 'computer'
                      ? 'نسخ رابط'
                      : 'تنزيل'
                  } ${attachment.title}`}
                  accessibilityValue={copied ? {text: 'تم النسخ'} : undefined}
                  accessibilityState={{busy, disabled: busy && !cancelDownload}}
                  disabled={busy && !cancelDownload}
                  key={attachment.id}
                  onPress={
                    cancelDownload || (() => void handleAttachment(attachment))
                  }
                  style={({pressed}) => [
                    styles.attachmentRow,
                    pressed && styles.pressed,
                  ]}>
                  <View style={styles.attachmentGlyph}>
                    <AttachmentIcon />
                  </View>
                  <View style={styles.attachmentCopy}>
                    <Text style={styles.attachmentName}>
                      {attachment.title}
                    </Text>
                    <Text style={styles.attachmentMeta}>
                      {attachment.platform === 'computer'
                        ? attachment.temporary &&
                          !(attachment.external && attachment.sourceUrl)
                          ? 'افتحه على الكمبيوتر بنفس حساب رُكن'
                          : 'يُفتح من الكمبيوتر'
                        : attachment.fileSize ||
                          attachment.fileType ||
                          'ملف مرفق'}
                    </Text>
                  </View>
                  {cancelDownload ? (
                    <Text style={styles.attachmentAction}>إلغاء التنزيل</Text>
                  ) : busy ? (
                    <ActivityIndicator
                      color={Palette.primaryTint}
                      size="small"
                    />
                  ) : copied ? (
                    <Text style={styles.attachmentAction}>تم النسخ</Text>
                  ) : attachment.platform === 'computer' ? (
                    <CopyIcon />
                  ) : (
                    <Text style={styles.attachmentAction}>
                      {course.attachmentPrompt?.buttonText || 'تحميل'}
                    </Text>
                  )}
                </Pressable>
              );
            })}
          </View>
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
          closeSavedFolderPicker();
          reportSheetState('save', false);
        }}
        backgroundStyle={styles.sheetBackground}
        handleIndicatorStyle={styles.sheetIndicator}>
        <BottomSheetScrollView
          accessibilityViewIsModal
          keyboardShouldPersistTaps="handled"
          showsVerticalScrollIndicator={false}
          contentContainerStyle={styles.saveSheetContent}>
          <Text style={styles.sheetEyebrow}>المحفوظات</Text>
          <Text accessibilityRole="header" style={styles.saveSheetTitle}>
            تحفظه فين؟
          </Text>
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
                  disabled: rowsBusy || (!membershipKnown && inWatchLater),
                  selected: inWatchLater,
                }}
                disabled={rowsBusy || (!membershipKnown && inWatchLater)}
                onPress={toggleWatchLater}
                style={({pressed}) => [
                  styles.folderRow,
                  pressed && styles.pressed,
                ]}>
                <Text style={styles.folderRowText}>المشاهدة لاحقًا</Text>
                <Text style={styles.folderRowAction}>
                  {inWatchLater ? 'اتحفظ' : 'حفظ'}
                </Text>
              </Pressable>
              {folders.map(folder => {
                const inFolder = folderMembership?.has(folder.id) ?? false;
                return (
                  <Pressable
                    accessibilityRole="button"
                    key={folder.id}
                    accessibilityState={{
                      busy: removingFolderId === folder.id,
                      disabled: rowsBusy,
                      selected: inFolder,
                    }}
                    disabled={rowsBusy}
                    onPress={() => toggleFolder(folder)}
                    style={({pressed}) => [
                      styles.folderRow,
                      pressed && styles.pressed,
                    ]}>
                    <Text style={styles.folderRowText}>{folder.name}</Text>
                    <Text style={styles.folderRowAction}>
                      {inFolder ? 'اتحفظ' : isSaved ? 'ضيفه' : 'حفظ'}
                    </Text>
                  </Pressable>
                );
              })}
            </View>
          )}
          {!!folderLoadError && (
            <View style={styles.folderReadNotice}>
              <Text accessibilityRole="alert" style={styles.folderError}>
                {folderLoadError}
              </Text>
              <Pressable
                accessibilityRole="button"
                accessibilityLabel="حمّل قوائمك تاني"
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
                  {foldersLoading ? 'بنحمّل' : learnerCopy.retry}
                </Text>
              </Pressable>
            </View>
          )}
          {!!folderError && (
            <Text accessibilityRole="alert" style={styles.folderError}>
              {folderError}
            </Text>
          )}
          <View style={styles.newFolderRow}>
            <TextInput
              accessibilityLabel="اسم قائمة جديدة"
              maxLength={60}
              onChangeText={setNewFolderName}
              onSubmitEditing={() => void createAndSave()}
              placeholder="اسم قائمة جديدة"
              placeholderTextColor="rgba(255,255,255,.38)"
              returnKeyType="done"
              style={styles.folderInput}
              value={newFolderName}
            />
            <Pressable
              accessibilityRole="button"
              accessibilityState={{
                busy: folderBusy,
                disabled: savePending || !newFolderName.trim() || folderBusy,
              }}
              disabled={savePending || !newFolderName.trim() || folderBusy}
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
                  اعمل قائمة واحفظ
                </Text>
              )}
            </Pressable>
          </View>
          {isSaved && (
            <Pressable
              accessibilityRole="button"
              accessibilityState={{disabled: rowsBusy}}
              disabled={rowsBusy}
              onPress={() => saveInFolder(null)}
              style={({pressed}) => [
                styles.removeSaveButton,
                pressed && styles.pressed,
              ]}>
              <Text style={styles.removeSaveText}>شيله من المحفوظات</Text>
            </Pressable>
          )}
        </BottomSheetScrollView>
      </BottomSheetModal>
    </>
  );
};

export default FeedSideBar;
