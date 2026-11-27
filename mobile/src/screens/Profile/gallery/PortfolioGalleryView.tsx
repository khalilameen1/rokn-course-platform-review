import React from 'react';
import {useNavigation} from '@react-navigation/native';
import type {RootNavigation} from '../../../navigation/types';
import {openGuestLogin} from '../../../navigation/journeyNavigation';
import {
  ActivityIndicator,
  Modal,
  Pressable,
  ScrollView,
  Text,
  TextInput,
  View,
} from 'react-native';
import {RasterImage as Image} from '../../../components/ui/RasterImage';
import Video from 'react-native-video';
import {useSafeAreaInsets} from 'react-native-safe-area-context';
import {useReducedMotion} from '../../../hooks/useReducedMotion';
import Button from '../../../components/touchables/Button';
import {
  MetaPill,
  SectionHeading,
  StatusView,
} from '../../../components/ui/PremiumUI';
import {
  Palette,
  Spacing,
  useResponsiveLayout,
} from '../../../constants/designSystem';
import {formatAuthoredDisplayText} from '../../../constants/arabicFormatting';
import type {PortfolioGalleryController} from './usePortfolioGalleryController';
import {galleryStyles as styles} from './galleryStyles';
import {PortfolioProjectGrid} from './PortfolioProjectGrid';
import {PortfolioUploadStatus} from './PortfolioUploadStatus';
import {PortfolioDraftMediaList} from './PortfolioDraftMediaList';
import {PortfolioProfileEditorSheet} from './PortfolioProfileEditorSheet';
import {PortfolioChipEditor} from './PortfolioChipEditor';
import {MAX_PORTFOLIO_MEDIA_COUNT} from '../../../services/portfolioMediaPolicy';
import {portfolioCoverMedia} from '../../../services/api/portfolioContract';

type DetailActionsController = Pick<
  PortfolioGalleryController,
  | 'addSelectedMedia'
  | 'beginEdit'
  | 'closeProject'
  | 'confirmDeleteSelectedProject'
  | 'finalizeSelectedProject'
  | 'onSharePortfolio'
  | 'saving'
  | 'mediaUploadProgress'
  | 'canPauseSelectedUpload'
  | 'pausingSelectedUpload'
  | 'pauseSelectedUpload'
  | 'preparingSelectedUpload'
  | 'pendingUploadsReady'
  | 'pendingUploadsError'
  | 'hasPendingUploads'
  | 'selectedUploadPaused'
  | 'retryPendingUploads'
  | 'resumeSelectedUploads'
  | 'selectedAction'
  | 'selectedMediaSlots'
> &
  Partial<
    Pick<
      PortfolioGalleryController,
      | 'selected'
      | 'shareSelectedProject'
      | 'toggleSelectedVisibility'
      | 'toggleSelectedFeatured'
      | 'moveSelectedProject'
      | 'canMoveSelectedUp'
      | 'canMoveSelectedDown'
    >
  >;

const SecondaryAction = ({
  label,
  onPress,
  disabled,
  stacked,
}: {
  label: string;
  onPress: () => void;
  disabled: boolean;
  stacked: boolean;
}) => (
  <Pressable
    accessibilityLabel={label}
    accessibilityRole="button"
    accessibilityState={{disabled}}
    disabled={disabled}
    onPress={onPress}
    style={({pressed}) => [
      styles.detailSecondaryAction,
      stacked && styles.detailSecondaryActionStacked,
      disabled && styles.detailActionDisabled,
      pressed && styles.detailActionPressed,
    ]}>
    <Text style={styles.detailSecondaryLabel}>{label}</Text>
  </Pressable>
);

export const PortfolioDetailActions = ({
  controller,
  fontScale,
}: {
  controller: DetailActionsController;
  fontScale: number;
}) => {
  const {
    addSelectedMedia,
    beginEdit,
    closeProject,
    confirmDeleteSelectedProject,
    finalizeSelectedProject,
    onSharePortfolio,
    saving,
    mediaUploadProgress,
    canPauseSelectedUpload,
    pausingSelectedUpload,
    pauseSelectedUpload,
    preparingSelectedUpload,
    pendingUploadsReady,
    pendingUploadsError,
    hasPendingUploads,
    selectedUploadPaused,
    retryPendingUploads,
    resumeSelectedUploads,
    selectedAction,
    selectedMediaSlots,
    selected,
    shareSelectedProject,
    toggleSelectedVisibility,
    toggleSelectedFeatured,
    moveSelectedProject,
    canMoveSelectedUp,
    canMoveSelectedDown,
  } = controller;
  const primaryAction = pendingUploadsError
    ? {label: 'إعادة المحاولة', onPress: retryPendingUploads}
    : !pendingUploadsReady
    ? null
    : hasPendingUploads
    ? {label: 'استكمال الرفع', onPress: resumeSelectedUploads}
    : selectedAction === 'complete'
    ? {label: 'إتمام المشروع', onPress: finalizeSelectedProject}
    : selectedAction === 'share' && onSharePortfolio
    ? {label: 'مشاركة البورتفوليو', onPress: onSharePortfolio}
    : null;
  const actionsBusy = saving || preparingSelectedUpload;
  const mediaDisabled =
    actionsBusy ||
    !pendingUploadsReady ||
    hasPendingUploads ||
    selectedMediaSlots === 0;

  return (
    <View style={styles.detailActions}>
      {selectedUploadPaused && !saving && (
        <Text style={styles.detailSecondaryLabel}>الرفع متوقف</Text>
      )}
      {saving && mediaUploadProgress && (
        <PortfolioUploadStatus progress={mediaUploadProgress} />
      )}
      {(canPauseSelectedUpload || pausingSelectedUpload) && (
        <Pressable
          accessibilityRole="button"
          accessibilityLabel={
            pausingSelectedUpload ? 'جار الإيقاف' : 'إيقاف الرفع'
          }
          disabled={pausingSelectedUpload}
          accessibilityState={{
            busy: pausingSelectedUpload,
            disabled: pausingSelectedUpload,
          }}
          onPress={() => void pauseSelectedUpload()}
          style={({pressed}) => [
            styles.detailSecondaryAction,
            pausingSelectedUpload && styles.detailActionDisabled,
            pressed && styles.detailActionPressed,
          ]}>
          <Text style={styles.detailSecondaryLabel}>
            {pausingSelectedUpload ? 'جار الإيقاف' : 'إيقاف الرفع'}
          </Text>
        </Pressable>
      )}
      {primaryAction && (
        <Pressable
          accessibilityLabel={primaryAction.label}
          accessibilityRole="button"
          accessibilityState={{busy: actionsBusy, disabled: actionsBusy}}
          disabled={actionsBusy}
          onPress={() => void primaryAction.onPress()}
          style={({pressed}) => [
            styles.detailPrimaryAction,
            actionsBusy && styles.detailActionDisabled,
            pressed && styles.detailActionPressed,
          ]}>
          {actionsBusy ? (
            <ActivityIndicator color={Palette.text} size="small" />
          ) : (
            <Text style={styles.detailPrimaryLabel}>{primaryAction.label}</Text>
          )}
        </Pressable>
      )}
      <View style={styles.detailSecondaryActions}>
        <Pressable
          accessibilityLabel="إضافة صور أو فيديو"
          accessibilityRole="button"
          accessibilityState={{busy: actionsBusy, disabled: mediaDisabled}}
          disabled={mediaDisabled}
          onPress={addSelectedMedia}
          style={({pressed}) => [
            styles.detailSecondaryAction,
            fontScale >= 1.3 && styles.detailSecondaryActionStacked,
            mediaDisabled && styles.detailActionDisabled,
            pressed && styles.detailActionPressed,
          ]}>
          {actionsBusy ? (
            <ActivityIndicator color={Palette.textMuted} size="small" />
          ) : (
            <Text style={styles.detailSecondaryLabel}>إضافة صور أو فيديو</Text>
          )}
        </Pressable>
        <Pressable
          accessibilityLabel="تعديل المشروع"
          accessibilityRole="button"
          accessibilityState={{disabled: actionsBusy}}
          disabled={actionsBusy}
          onPress={beginEdit}
          style={({pressed}) => [
            styles.detailSecondaryAction,
            fontScale >= 1.3 && styles.detailSecondaryActionStacked,
            actionsBusy && styles.detailActionDisabled,
            pressed && styles.detailActionPressed,
          ]}>
          <Text style={styles.detailSecondaryLabel}>تعديل</Text>
        </Pressable>
        {shareSelectedProject && (
          <SecondaryAction
            disabled={actionsBusy}
            label="شارك المشروع"
            onPress={() => void shareSelectedProject()}
            stacked={fontScale >= 1.3}
          />
        )}
      </View>
      {selected && toggleSelectedVisibility && toggleSelectedFeatured && (
        <View style={styles.detailSecondaryActions}>
          <SecondaryAction
            disabled={actionsBusy}
            label={selected.hidden ? 'اظهر المشروع' : 'اخفي المشروع'}
            onPress={toggleSelectedVisibility}
            stacked={fontScale >= 1.3}
          />
          <SecondaryAction
            disabled={actionsBusy}
            label={selected.featured ? 'شيل التثبيت' : 'ثبّته في الأول'}
            onPress={toggleSelectedFeatured}
            stacked={fontScale >= 1.3}
          />
          {moveSelectedProject &&
            (canMoveSelectedUp || canMoveSelectedDown) && (
              <>
                <SecondaryAction
                  disabled={actionsBusy || !canMoveSelectedUp}
                  label="طلّعه لفوق"
                  onPress={() => void moveSelectedProject(-1)}
                  stacked={fontScale >= 1.3}
                />
                <SecondaryAction
                  disabled={actionsBusy || !canMoveSelectedDown}
                  label="نزّله لتحت"
                  onPress={() => void moveSelectedProject(1)}
                  stacked={fontScale >= 1.3}
                />
              </>
            )}
        </View>
      )}
      {selected?.hidden && (
        <Text style={styles.detailSecondaryLabel}>
          المشروع مخفي من رابط أعمالك
        </Text>
      )}
      <View style={styles.detailUtilityActions}>
        <Pressable
          accessibilityLabel="حذف المشروع"
          accessibilityRole="button"
          accessibilityState={{busy: actionsBusy, disabled: actionsBusy}}
          disabled={actionsBusy}
          onPress={confirmDeleteSelectedProject}
          style={({pressed}) => [
            styles.detailUtilityAction,
            actionsBusy && styles.detailActionDisabled,
            pressed && styles.detailActionPressed,
          ]}>
          {actionsBusy ? (
            <ActivityIndicator color={Palette.danger} size="small" />
          ) : (
            <Text style={styles.detailDeleteLabel}>حذف المشروع</Text>
          )}
        </Pressable>
        {!canPauseSelectedUpload && !pausingSelectedUpload && (
          <Pressable
            accessibilityLabel="إغلاق تفاصيل المشروع"
            accessibilityRole="button"
            accessibilityState={{disabled: preparingSelectedUpload}}
            disabled={preparingSelectedUpload}
            onPress={closeProject}
            style={({pressed}) => [
              styles.detailUtilityAction,
              preparingSelectedUpload && styles.detailActionDisabled,
              pressed && styles.detailActionPressed,
            ]}>
            <Text style={styles.detailCloseLabel}>إغلاق</Text>
          </Pressable>
        )}
      </View>
    </View>
  );
};

export const PortfolioGalleryView = ({
  controller,
  header,
}: {
  controller: PortfolioGalleryController;
  header?: React.ReactNode;
}) => {
  const navigation = useNavigation<RootNavigation>();
  const insets = useSafeAreaInsets();
  const reducedMotion = useReducedMotion();
  const {fontScale, gridGap} = useResponsiveLayout();
  const {
    addEditTool,
    addProject,
    adding,
    appActive,
    cancelEditing,
    chooseSelectedCover,
    chooseSourceProject,
    clearSelectedSourceProject,
    closeAddProject,
    canPauseCreateUpload,
    pausingCreateUpload,
    closeProject,
    detailLoading,
    draftMediaAssets,
    draftLoadError,
    draftReady,
    draftSaveError,
    draftSummary,
    draftTitle,
    editExternalUrl,
    editRole,
    editSummary,
    editTitle,
    editToolInput,
    editTools,
    editing,
    eligibleLoading,
    eligibleLoadFailed,
    retryEligibleProjects,
    nextEligiblePage,
    moreState,
    loadMoreEligibleProjects,
    eligibleProjects,
    handleMediaDeliveryError,
    handleMediaDeliverySuccess,
    handleProjectCoverError,
    handleProjectCoverLoad,
    hasMore,
    loadError,
    loadMore,
    loadMoreError,
    loading,
    loadingMore,
    loadProjects,
    markAddSheetShown,
    openAddProject,
    openProfileEditor,
    openProject,
    pickDraftMedia,
    removeDraftMedia,
    pickingMedia,
    previewMedia,
    projects,
    removeEditTool,
    removeSelectedMedia,
    retryDraftLoad,
    saveProjectEdits,
    saving,
    selectPreviewMedia,
    selected,
    selectedSourceProject,
    serverSession,
    setEditExternalUrl,
    setEditRole,
    setEditSummary,
    setEditTitle,
    setEditToolInput,
    updateDraftSummary,
    updateDraftTitle,
    uploadProgress,
  } = controller;
  const selectedCoverId = selected
    ? portfolioCoverMedia(selected.media, selected.coverMediaId)?.id
    : undefined;
  const listHeader = (
    <>
      {header}
      <SectionHeading
        actionLabel={
          loading || serverSession === false ? undefined : 'إضافة مشروع'
        }
        onAction={openAddProject}
        title="مشاريعي"
      />
      {serverSession === true && !!openProfileEditor && (
        <Pressable
          accessibilityRole="button"
          accessibilityLabel="مهاراتك وروابط التواصل"
          onPress={openProfileEditor}
          style={styles.manualEntryButton}>
          <Text style={styles.manualEntryLabel}>مهاراتك</Text>
        </Pressable>
      )}
      {loading && !projects.length ? (
        <StatusView state="loading" title="جارٍ تحميل مشروعاتك" />
      ) : loadError && !projects.length ? (
        <StatusView
          actionLabel="إعادة المحاولة"
          description={loadError}
          onAction={loadProjects}
          state="error"
          title="تعذّر تحميل البورتفوليو"
        />
      ) : serverSession === false ? (
        <StatusView
          actionLabel="تسجيل الدخول"
          description="سجّل الدخول لإضافة مشروعاتك ومشاركة البورتفوليو"
          onAction={() =>
            openGuestLogin(navigation, {
              name: 'Profile',
              params: {tab: 'portfolio'},
            })
          }
          state="empty"
          title="بورتفوليوك مرتبط بحسابك"
        />
      ) : !projects.length && !hasMore ? (
        <StatusView
          description="أضف عملًا أو اختر مشروعًا أكملته"
          title="لا توجد مشروعات"
        />
      ) : loadError ? (
        <Text accessibilityRole="alert" style={styles.loadNotice}>
          {loadError}
        </Text>
      ) : null}
    </>
  );
  const listFooter = hasMore ? (
    <View style={styles.moreProjects}>
      {!!loadMoreError && (
        <Text accessibilityRole="alert" style={styles.loadNotice}>
          {loadMoreError}
        </Text>
      )}
      <Button
        accessibilityLabel={
          loadingMore ? 'جارٍ تحميل المشروعات' : 'عرض المزيد من المشروعات'
        }
        loader={loadingMore}
        onPress={loadMore}
        title={loadMoreError ? 'إعادة المحاولة' : 'عرض المزيد'}
        useGradient={false}
      />
    </View>
  ) : null;

  return (
    <>
      <PortfolioProjectGrid
        fontScale={fontScale}
        footer={listFooter}
        gap={gridGap}
        header={listHeader}
        onCoverError={handleProjectCoverError}
        onCoverLoad={handleProjectCoverLoad}
        onOpen={openProject}
        projects={projects}
      />

      <Modal
        animationType={reducedMotion ? 'none' : 'slide'}
        onRequestClose={closeProject}
        statusBarTranslucent
        transparent
        visible={!!selected}>
        <View style={styles.overlay}>
          <View accessibilityViewIsModal style={styles.sheet}>
            <ScrollView
              contentInsetAdjustmentBehavior="automatic"
              showsVerticalScrollIndicator={false}>
              {selected && (
                <>
                  {previewMedia?.type === 'video' && previewMedia.uri ? (
                    <Video
                      controls
                      onError={() => handleMediaDeliveryError(previewMedia)}
                      onReadyForDisplay={() =>
                        handleMediaDeliverySuccess(previewMedia)
                      }
                      paused={!appActive}
                      resizeMode="contain"
                      source={{uri: previewMedia.uri}}
                      style={styles.detailCover}
                    />
                  ) : (
                    <Image
                      accessible={false}
                      importantForAccessibility="no"
                      onError={
                        previewMedia?.type === 'image'
                          ? () => handleMediaDeliveryError(previewMedia)
                          : undefined
                      }
                      onLoad={
                        previewMedia?.type === 'image'
                          ? () => handleMediaDeliverySuccess(previewMedia)
                          : undefined
                      }
                      progressiveRenderingEnabled
                      resizeMethod="resize"
                      source={
                        previewMedia?.type === 'image' && previewMedia.uri
                          ? {uri: previewMedia.uri}
                          : selected.cover
                      }
                      style={styles.detailCover}
                    />
                  )}
                  {detailLoading && (
                    <ActivityIndicator
                      color={Palette.primary}
                      style={styles.detailLoader}
                    />
                  )}
                  {!!selected.media.length && (
                    <ScrollView
                      horizontal
                      contentContainerStyle={styles.mediaStrip}
                      showsHorizontalScrollIndicator={false}>
                      {selected.media.map(media => (
                        <View key={media.id} style={styles.mediaThumbGroup}>
                          <Pressable
                            accessibilityLabel={
                              media.type === 'video'
                                ? 'عرض الفيديو'
                                : 'عرض الصورة'
                            }
                            accessibilityRole="button"
                            onPress={() => selectPreviewMedia(media)}
                            style={[
                              styles.mediaThumb,
                              previewMedia?.id === media.id &&
                                styles.mediaThumbActive,
                            ]}>
                            {media.type === 'image' && media.uri ? (
                              <Image
                                onError={() => handleMediaDeliveryError(media)}
                                onLoad={() => handleMediaDeliverySuccess(media)}
                                progressiveRenderingEnabled
                                resizeMethod="resize"
                                source={{uri: media.uri}}
                                style={styles.mediaThumbImage}
                              />
                            ) : (
                              <View style={styles.mediaThumbPlaceholder}>
                                <Text style={styles.mediaThumbLabel}>
                                  {media.status === 'processing'
                                    ? 'يُجهز'
                                    : media.type === 'video'
                                    ? 'فيديو'
                                    : 'ملف'}
                                </Text>
                              </View>
                            )}
                          </Pressable>
                          {media.type === 'image' &&
                            !!media.uri &&
                            (selectedCoverId === media.id ? (
                              <Text style={styles.mediaThumbLabel}>الغلاف</Text>
                            ) : (
                              <Pressable
                                accessibilityLabel="خليها صورة الغلاف"
                                accessibilityRole="button"
                                disabled={saving}
                                onPress={() => chooseSelectedCover(media)}
                                style={styles.mediaDelete}>
                                <Text style={styles.mediaThumbLabel}>
                                  خليها الغلاف
                                </Text>
                              </Pressable>
                            ))}
                          <Pressable
                            accessibilityLabel="حذف الملف"
                            accessibilityRole="button"
                            disabled={saving}
                            onPress={() => removeSelectedMedia(media)}
                            style={styles.mediaDelete}>
                            <Text style={styles.mediaDeleteText}>حذف</Text>
                          </Pressable>
                        </View>
                      ))}
                    </ScrollView>
                  )}
                  <View
                    style={[
                      styles.detailCopy,
                      {
                        paddingBottom: Math.max(
                          Spacing.xl,
                          insets.bottom + Spacing.md,
                        ),
                        paddingLeft: Math.max(
                          Spacing.xl,
                          insets.left + Spacing.md,
                        ),
                        paddingRight: Math.max(
                          Spacing.xl,
                          insets.right + Spacing.md,
                        ),
                      },
                    ]}>
                    <MetaPill
                      label={
                        selected.courseName
                          ? `من كورس ${selected.courseName}`
                          : 'مشروع مهني'
                      }
                      tone="primary"
                    />
                    {editing ? (
                      <>
                        <Text style={styles.fieldLabel}>اسم المشروع</Text>
                        <TextInput
                          accessibilityLabel="اسم المشروع"
                          editable={!saving}
                          onChangeText={setEditTitle}
                          style={styles.input}
                          value={editTitle}
                        />
                        <Text style={styles.fieldLabel}>وصف مختصر</Text>
                        <TextInput
                          accessibilityLabel="وصف المشروع"
                          editable={!saving}
                          multiline
                          onChangeText={setEditSummary}
                          placeholder="احكي عملت ايه وليه"
                          placeholderTextColor={Palette.textFaint}
                          style={[styles.input, styles.multiline]}
                          value={editSummary}
                        />
                        <Pressable
                          accessibilityRole="button"
                          accessibilityState={{
                            expanded: controller.detailsExpanded,
                          }}
                          onPress={() =>
                            controller.setDetailsExpanded(value => !value)
                          }
                          style={styles.detailsToggle}>
                          <Text style={styles.detailsToggleText}>
                            تفاصيل المشروع
                          </Text>
                          <Text
                            accessible={false}
                            style={styles.detailsToggleText}>
                            {controller.detailsExpanded ? '−' : '+'}
                          </Text>
                        </Pressable>
                        {controller.detailsExpanded && (
                          <>
                            <Text style={styles.fieldLabel}>
                              دورك في المشروع
                            </Text>
                            <TextInput
                              accessibilityLabel="دورك في المشروع"
                              editable={!saving}
                              maxLength={255}
                              onChangeText={setEditRole}
                              placeholder="صممت الهوية كاملة"
                              placeholderTextColor={Palette.textFaint}
                              style={styles.input}
                              value={editRole}
                            />
                            <PortfolioChipEditor
                              addLabel="ضيف أداة"
                              chips={editTools}
                              disabled={saving}
                              input={editToolInput}
                              label="الأدوات"
                              onAdd={addEditTool}
                              onChangeInput={setEditToolInput}
                              onRemove={removeEditTool}
                              placeholder="فوتوشوب"
                            />
                            <Text style={styles.fieldLabel}>رابط المشروع</Text>
                            <TextInput
                              accessibilityLabel="رابط المشروع"
                              autoCapitalize="none"
                              autoCorrect={false}
                              editable={!saving}
                              keyboardType="url"
                              onChangeText={setEditExternalUrl}
                              placeholder="https://"
                              placeholderTextColor={Palette.textFaint}
                              style={styles.input}
                              value={editExternalUrl}
                            />
                          </>
                        )}
                      </>
                    ) : (
                      <>
                        <Text style={styles.detailTitle}>
                          {formatAuthoredDisplayText(selected.title)}
                        </Text>
                        {!!selected.role && (
                          <Text style={styles.detailSummary}>
                            {formatAuthoredDisplayText(selected.role)}
                          </Text>
                        )}
                        <Text style={styles.detailSummary}>
                          {formatAuthoredDisplayText(selected.summary)}
                        </Text>
                        {!!selected.externalUrl && (
                          <Text numberOfLines={1} style={styles.detailSummary}>
                            {selected.externalUrl}
                          </Text>
                        )}
                      </>
                    )}
                    {!editing && (
                      <View style={styles.skillsRow}>
                        {selected.tools.map(tool => (
                          <MetaPill key={tool} label={tool} />
                        ))}
                      </View>
                    )}
                    {editing ? (
                      <>
                        <Button
                          disable={!editTitle.trim() || saving}
                          loader={saving}
                          onPress={saveProjectEdits}
                          title="حفظ التعديل"
                        />
                        <Button
                          disable={saving}
                          onPress={cancelEditing}
                          title="إلغاء"
                          useGradient={false}
                        />
                      </>
                    ) : (
                      <PortfolioDetailActions
                        controller={controller}
                        fontScale={fontScale}
                      />
                    )}
                  </View>
                </>
              )}
            </ScrollView>
          </View>
        </View>
      </Modal>

      <Modal
        animationType={reducedMotion ? 'none' : 'slide'}
        onRequestClose={closeAddProject}
        onShow={markAddSheetShown}
        statusBarTranslucent
        transparent
        visible={adding}>
        <View style={styles.overlay}>
          <View accessibilityViewIsModal style={styles.sheet}>
            <ScrollView
              automaticallyAdjustKeyboardInsets
              contentInsetAdjustmentBehavior="automatic"
              keyboardDismissMode="interactive"
              keyboardShouldPersistTaps="handled">
              <View
                style={[
                  styles.detailCopy,
                  {
                    paddingBottom: Math.max(
                      Spacing.xl,
                      insets.bottom + Spacing.md,
                    ),
                    paddingLeft: Math.max(Spacing.xl, insets.left + Spacing.md),
                    paddingRight: Math.max(
                      Spacing.xl,
                      insets.right + Spacing.md,
                    ),
                  },
                ]}>
                <Text style={styles.detailTitle}>أضف مشروعًا</Text>
                {!draftReady && (
                  <StatusView
                    state={draftLoadError ? 'error' : 'loading'}
                    title={
                      draftLoadError
                        ? 'تعذّرت استعادة المسودة'
                        : 'جارٍ استعادة المسودة'
                    }
                    actionLabel={draftLoadError ? 'إعادة المحاولة' : undefined}
                    onAction={draftLoadError ? retryDraftLoad : undefined}
                  />
                )}
                {serverSession && (
                  <View style={styles.eligibleSection}>
                    <Text style={styles.fieldLabel}>من مشروعاتك المكتملة</Text>
                    {eligibleLoading ? (
                      <ActivityIndicator
                        color={Palette.primary}
                        style={styles.eligibleLoader}
                      />
                    ) : eligibleLoadFailed ? (
                      <StatusView
                        state="error"
                        title="تعذّر تحميل مشروعاتك"
                        actionLabel="إعادة المحاولة"
                        onAction={retryEligibleProjects}
                      />
                    ) : eligibleProjects.length ? (
                      <ScrollView
                        horizontal
                        contentContainerStyle={styles.eligibleList}
                        showsHorizontalScrollIndicator={false}>
                        {eligibleProjects.map(project => {
                          const active =
                            selectedSourceProject?.projectId ===
                            project.projectId;
                          return (
                            <Pressable
                              accessibilityRole="button"
                              disabled={saving || pickingMedia || !draftReady}
                              key={project.projectId}
                              onPress={() => chooseSourceProject(project)}
                              style={({pressed}) => [
                                styles.eligibleCard,
                                active && styles.eligibleCardActive,
                                pressed && styles.pressed,
                              ]}>
                              {project.courseImage ? (
                                <Image
                                  progressiveRenderingEnabled
                                  resizeMethod="resize"
                                  source={{uri: project.courseImage}}
                                  style={styles.eligibleImage}
                                />
                              ) : null}
                              <View style={styles.eligibleCopy}>
                                <Text
                                  numberOfLines={1}
                                  style={styles.eligibleCourse}>
                                  {formatAuthoredDisplayText(
                                    project.courseName,
                                  )}
                                </Text>
                                <Text
                                  numberOfLines={2}
                                  style={styles.eligibleTitle}>
                                  {formatAuthoredDisplayText(project.title)}
                                </Text>
                              </View>
                            </Pressable>
                          );
                        })}
                        {nextEligiblePage !== null && (
                          <Pressable
                            accessibilityRole="button"
                            accessibilityLabel="عرض مشاريع أقدم"
                            disabled={moreState === 'loading' || saving}
                            onPress={loadMoreEligibleProjects}
                            style={styles.manualEntryButton}>
                            {moreState === 'loading' ? (
                              <ActivityIndicator color={Palette.primary} />
                            ) : (
                              <Text style={styles.manualEntryLabel}>
                                {moreState === 'error' ? 'إعادة المحاولة' : 'عرض مشاريع أقدم'}
                              </Text>
                            )}
                          </Pressable>
                        )}
                      </ScrollView>
                    ) : (
                      <Text style={styles.eligibleEmpty}>
                        أي مشروع تجتازه سيظهر هنا لتضيفه بضغطة
                      </Text>
                    )}
                    {selectedSourceProject && (
                      <Pressable
                        accessibilityRole="button"
                        disabled={saving || pickingMedia || !draftReady}
                        onPress={clearSelectedSourceProject}
                        style={styles.manualEntryButton}>
                        <Text style={styles.manualEntryLabel}>
                          إضافة مشروع مستقل بدلًا منه
                        </Text>
                      </Pressable>
                    )}
                  </View>
                )}
                <Text style={styles.fieldLabel}>اسم المشروع</Text>
                <TextInput
                  accessibilityLabel="اسم المشروع"
                  editable={!saving && draftReady}
                  onChangeText={updateDraftTitle}
                  placeholder="هوية لمقهى محلي"
                  placeholderTextColor={Palette.textFaint}
                  style={styles.input}
                  value={draftTitle}
                />
                <Pressable
                  accessibilityRole="button"
                  accessibilityLabel="اختيار صور وفيديوهات المشروع"
                  disabled={
                    saving ||
                    pickingMedia ||
                    !draftReady ||
                    draftMediaAssets.length >= MAX_PORTFOLIO_MEDIA_COUNT
                  }
                  accessibilityState={{
                    busy: pickingMedia,
                    disabled:
                      saving ||
                      pickingMedia ||
                      !draftReady ||
                      draftMediaAssets.length >= MAX_PORTFOLIO_MEDIA_COUNT,
                  }}
                  onPress={pickDraftMedia}
                  style={[
                    styles.coverPicker,
                    !draftMediaAssets.length && styles.requiredPicker,
                  ]}>
                  {pickingMedia ? (
                    <View style={styles.pickedMediaPreview}>
                      <ActivityIndicator color={Palette.primary} />
                      <Text style={styles.coverPickerLabel}>
                        جارٍ تجهيز الملفات
                      </Text>
                    </View>
                  ) : (
                    <Text style={styles.coverPickerLabel}>
                      {draftMediaAssets.length >= MAX_PORTFOLIO_MEDIA_COUNT
                        ? 'اكتمل عدد الملفات'
                        : draftMediaAssets.length
                        ? 'إضافة صور أو فيديوهات'
                        : 'أضف صورة أو فيديو للمتابعة'}
                    </Text>
                  )}
                </Pressable>
                <PortfolioDraftMediaList
                  files={draftMediaAssets}
                  disabled={saving || pickingMedia || !draftReady}
                  onRemove={removeDraftMedia}
                />
                <Text style={styles.fieldLabel}>وصف مختصر (اختياري)</Text>
                <TextInput
                  accessibilityLabel="وصف المشروع"
                  editable={!saving && draftReady}
                  multiline
                  onChangeText={updateDraftSummary}
                  placeholder="احكي عملت ايه وليه"
                  placeholderTextColor={Palette.textFaint}
                  style={[styles.input, styles.multiline]}
                  value={draftSummary}
                />
                <Button
                  disable={
                    !draftReady ||
                    !draftTitle.trim() ||
                    !draftMediaAssets.length ||
                    pickingMedia ||
                    saving
                  }
                  loader={saving}
                  onPress={addProject}
                  title="إضافة للبورتفوليو"
                />
                <Button
                  disable={
                    (saving && !canPauseCreateUpload) || pausingCreateUpload
                  }
                  onPress={closeAddProject}
                  title={
                    pausingCreateUpload
                      ? 'جار الإيقاف'
                      : canPauseCreateUpload
                      ? 'إيقاف الرفع'
                      : 'إلغاء'
                  }
                  useGradient={false}
                />
                {saving && <PortfolioUploadStatus progress={uploadProgress} />}
                {draftReady && draftSaveError && !saving && (
                  <Text accessibilityRole="alert" style={styles.draftError}>
                    لم تُحفظ المسودة على الجهاز
                    {'\n'}يمكنك المتابعة أو تفريغ بعض المساحة
                  </Text>
                )}
              </View>
            </ScrollView>
          </View>
        </View>
      </Modal>
      {!!controller.profileEditor && (
        <PortfolioProfileEditorSheet controller={controller} />
      )}
    </>
  );
};

export default PortfolioGalleryView;
