import {truncateToCodePointLimit} from '../../../utils/unicodeText';
import React from 'react';
import portfolioText from '../../../config/contracts/portfolio_text.json';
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
import {MetaPill, StatusView} from '../../../components/ui/PremiumUI';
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

import {PortfolioChipEditor} from './PortfolioChipEditor';
import {MAX_PORTFOLIO_BATCH_COUNT} from '../../../services/portfolioMediaPolicy';
import {portfolioCoverMedia} from '../../../services/api/portfolioContract';

import Svg, {Path} from 'react-native-svg';
function Mark({
  name,
  size = 20,
}: {
  name: 'image' | 'plus' | 'close';
  size?: number;
}) {
  return (
    <Svg width={size} height={size} viewBox="0 0 24 24" aria-hidden={true}>
      <Path
        d={
          {
            image: 'M3 5h18v14H3z M4 16l5-5 4 4 3-3 4 4 M15 8h.5',
            close: 'm6 6 12 12M18 6 6 18',
            plus: 'M12 5v14M5 12h14',
          }[name]
        }
        fill="none"
        stroke="#c7d6eb"
        strokeWidth={1.7}
        strokeLinejoin="round"
        strokeLinecap="round"
      />
    </Svg>
  );
}
const iconStyle = {
  minWidth: 44,
  minHeight: 44,
  alignItems: 'center',
  justifyContent: 'center',
} as const;
function Icon({name}: {name: 'more' | 'back' | 'share' | 'close'}) {
  return (
    <Svg width={22} height={22} viewBox="0 0 24 24" aria-hidden={true}>
      <Path
        d={
          {
            close: 'm6 6 12 12M18 6 6 18',
            back: 'm9 5 7 7-7 7',
            more: 'M4 12h.2m7.8 0h.2m7.8 0h.2',
            share: 'M12 16V3m-4.5 4.5L12 3l4.5 4.5M6 12H4v9h16v-9h-2',
          }[name]
        }
        fill="none"
        stroke="#e6eaf1"
        strokeWidth={name === 'more' ? 3.5 : 1.7}
        strokeLinecap="round"
        strokeLinejoin="round"
      />
    </Svg>
  );
}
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

export function PortfolioDetailHeader({
  controller,
  manage,
  editing,
  onToggle,
}: {
  controller: DetailActionsController;
  manage: boolean;
  editing: boolean;
  onToggle: () => void;
}) {
  return (
    <View
      style={{
        flexDirection: 'row',
        direction: 'rtl',
        alignItems: 'center',
        justifyContent: 'space-between',
        paddingHorizontal: 10,
        minHeight: 48,
        backgroundColor: '#101620',
      }}>
      <Pressable
        accessibilityRole="button"
        accessibilityState={{expanded: manage}}
        accessibilityLabel={manage ? 'الرجوع للمشروع' : 'خيارات المشروع'}
        disabled={controller.preparingSelectedUpload}
        onPress={onToggle}
        style={iconStyle}>
        <Icon name={manage ? 'back' : 'more'} />
      </Pressable>
      {manage && (
        <Text style={styles.detailSecondaryLabel}>خيارات المشروع</Text>
      )}
      <View style={{flexDirection: 'row', alignItems: 'center'}}>
        {controller.shareSelectedProject && !editing && !manage && (
          <Pressable
            accessibilityRole="button"
            accessibilityLabel="مشاركة المشروع"
            disabled={controller.saving}
            onPress={controller.shareSelectedProject}
            style={iconStyle}>
            <Icon name="share" />
          </Pressable>
        )}
        {!controller.canPauseSelectedUpload &&
          !controller.pausingSelectedUpload && (
            <Pressable
              accessibilityRole="button"
              accessibilityLabel="إغلاق تفاصيل المشروع"
              disabled={controller.preparingSelectedUpload}
              onPress={controller.closeProject}
              style={iconStyle}>
              <Icon name="close" />
            </Pressable>
          )}
      </View>
    </View>
  );
}

export const PortfolioDetailActions = ({
  manage,
  controller,
  fontScale,
}: {
  controller: DetailActionsController;
  manage?: boolean;
  fontScale: number;
}) => {
  const {
    addSelectedMedia,
    beginEdit,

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
    : selectedAction === 'upload' && !manage
    ? {label: 'إضافة صور أو فيديو', onPress: addSelectedMedia}
    : manage && selectedAction === 'share' && onSharePortfolio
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
      {selected?.hidden && (
        <Text style={styles.detailSecondaryLabel}>
          المشروع مخفي من رابط أعمالك
        </Text>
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
      {manage && (
        <>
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
                <Text style={styles.detailSecondaryLabel}>
                  إضافة صور أو فيديو
                </Text>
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
          </View>
          {selected && toggleSelectedVisibility && toggleSelectedFeatured && (
            <View style={styles.detailSecondaryActions}>
              <SecondaryAction
                disabled={actionsBusy}
                label={selected.hidden ? 'إظهار المشروع' : 'إخفاء المشروع'}
                onPress={toggleSelectedVisibility}
                stacked={fontScale >= 1.3}
              />
              <SecondaryAction
                disabled={actionsBusy}
                label={selected.featured ? 'إلغاء التثبيت' : 'تثبيت المشروع'}
                onPress={toggleSelectedFeatured}
                stacked={fontScale >= 1.3}
              />
              {moveSelectedProject &&
                (canMoveSelectedUp || canMoveSelectedDown) && (
                  <>
                    <SecondaryAction
                      disabled={actionsBusy || !canMoveSelectedUp}
                      label="نقل لأعلى"
                      onPress={() => void moveSelectedProject(-1)}
                      stacked={fontScale >= 1.3}
                    />
                    <SecondaryAction
                      disabled={actionsBusy || !canMoveSelectedDown}
                      label="نقل لأسفل"
                      onPress={() => void moveSelectedProject(1)}
                      stacked={fontScale >= 1.3}
                    />
                  </>
                )}
            </View>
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
          </View>
        </>
      )}
    </View>
  );
};

export const PortfolioGalleryView = ({
  controller,
  header,
}: {
  controller: PortfolioGalleryController;
  header?: React.ReactNode | ((add?: () => void) => React.ReactNode);
}) => {
  const [showDescription, setDescription] = React.useState(false);
  const [manage, setManage] = React.useState(false);
  React.useEffect(() => setManage(false), [controller.selected?.id]);
  const [sourceChange, setChange] = React.useState<{
    project: Parameters<typeof controller.chooseSourceProject>[0] | null;
  } | null>(null);
  React.useEffect(() => {
    setDescription(false);
    setChange(null);
  }, [controller.adding]);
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
      {typeof header === 'function'
        ? header(
            serverSession === true && projects.length
              ? openAddProject
              : undefined,
          )
        : header}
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
          showMark={false}
          onAction={() =>
            openGuestLogin(navigation, {
              name: 'Profile',
              params: {tab: 'portfolio'},
            })
          }
          state="empty"
          title="سجّل دخولك عشان تعرض شغلك"
        />
      ) : !projects.length && !hasMore ? (
        <StatusView
          showMark={false}
          actionLabel="إضافة مشروع"
          onAction={openAddProject}
          title="لسه مفيش مشاريع"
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
            <PortfolioDetailHeader
              controller={controller}
              manage={manage}
              editing={editing}
              onToggle={() => setManage(!manage)}
            />
            <ScrollView
              key={manage ? 'manage' : 'display'}
              contentInsetAdjustmentBehavior="automatic"
              showsVerticalScrollIndicator={false}>
              {selected && (
                <>
                  {manage && (
                    <View style={{paddingHorizontal: 18, paddingBottom: 12}}>
                      <PortfolioDetailActions
                        manage
                        controller={{
                          ...controller,
                          beginEdit: () => {
                            setManage(false);
                            controller.beginEdit();
                          },
                        }}
                        fontScale={fontScale}
                      />
                    </View>
                  )}
                  {!manage &&
                    (previewMedia?.type === 'video' && previewMedia.uri ? (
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
                    ))}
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
                          {manage &&
                            media.type === 'image' &&
                            !!media.uri &&
                            (selectedCoverId === media.id ? (
                              <Text style={styles.mediaThumbLabel}>الغلاف</Text>
                            ) : (
                              <Pressable
                                accessibilityLabel="تعيين كغلاف"
                                accessibilityRole="button"
                                disabled={saving}
                                onPress={() => chooseSelectedCover(media)}
                                style={styles.mediaDelete}>
                                <Text style={styles.mediaThumbLabel}>
                                  تعيين كغلاف
                                </Text>
                              </Pressable>
                            ))}
                          {manage && (
                            <Pressable
                              accessibilityLabel="حذف الملف"
                              accessibilityRole="button"
                              disabled={saving}
                              onPress={() => removeSelectedMedia(media)}
                              style={styles.mediaDelete}>
                              <Text style={styles.mediaDeleteText}>حذف</Text>
                            </Pressable>
                          )}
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
                    {selected.courseName && (
                      <Text style={styles.detailSecondaryLabel}>
                        {selected.courseName}
                      </Text>
                    )}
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
                              onChangeText={value =>
                                setEditRole(truncateToCodePointLimit(value, portfolioText.project_role_max_length))
                              }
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
                      !manage && (
                        <PortfolioDetailActions
                          manage={manage}
                          controller={{
                            ...controller,
                            beginEdit: () => {
                              setManage(false);
                              controller.beginEdit();
                            },
                          }}
                          fontScale={fontScale}
                        />
                      )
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
                <View
                  style={{
                    direction: 'rtl',
                    flexDirection: 'row',
                    alignItems: 'center',
                    justifyContent: 'space-between',
                  }}>
                  <Text style={[styles.detailTitle, {marginTop: 0}]}>
                    إضافة مشروع
                  </Text>
                  {!saving && (
                    <Pressable
                      accessibilityRole="button"
                      accessibilityLabel="إغلاق"
                      onPress={closeAddProject}
                      style={{
                        width: 44,
                        height: 44,
                        alignItems: 'center',
                        justifyContent: 'center',
                      }}>
                      <Mark name="close" />
                    </Pressable>
                  )}
                </View>
                {sourceChange && (
                  <View
                    style={{
                      padding: 12,
                      gap: 6,
                      backgroundColor: Palette.surface,
                      borderRadius: 12,
                    }}>
                    <Text accessibilityRole="alert" style={styles.fieldLabel}>
                      {draftMediaAssets.length
                        ? sourceChange.project
                          ? 'اختيار المشروع ده هيستبدل الاسم ويشيل الملفات اللي اخترتها'
                          : 'فصل المشروع هيشيل الملفات اللي اخترتها'
                        : 'اختيار المشروع ده هيستبدل الاسم اللي كتبته'}
                    </Text>
                    <View
                      style={{direction: 'rtl', flexDirection: 'row', gap: 16}}>
                      <Pressable
                        accessibilityRole="button"
                        onPress={() => {
                          sourceChange.project
                            ? chooseSourceProject(sourceChange.project)
                            : clearSelectedSourceProject();
                          setChange(null);
                        }}
                        style={{minHeight: 44, justifyContent: 'center'}}>
                        <Text style={styles.manualEntryLabel}>
                          {sourceChange.project
                            ? 'تغيير المشروع'
                            : 'فصل المشروع'}
                        </Text>
                      </Pressable>
                      <Pressable
                        accessibilityRole="button"
                        onPress={() => setChange(null)}
                        style={{minHeight: 44, justifyContent: 'center'}}>
                        <Text style={styles.detailSecondaryLabel}>إلغاء</Text>
                      </Pressable>
                    </View>
                  </View>
                )}
                {!sourceChange && (
                  <>
                    {!draftReady && (
                      <StatusView
                        state={draftLoadError ? 'error' : 'loading'}
                        title={
                          draftLoadError
                            ? 'تعذّرت استعادة المسودة'
                            : 'جارٍ استعادة المسودة'
                        }
                        actionLabel={
                          draftLoadError ? 'إعادة المحاولة' : undefined
                        }
                        onAction={draftLoadError ? retryDraftLoad : undefined}
                      />
                    )}
                    {draftReady &&
                      serverSession &&
                      (eligibleLoading ||
                        eligibleLoadFailed ||
                        eligibleProjects.length > 0 ||
                        selectedSourceProject) && (
                        <View style={styles.eligibleSection}>
                          <Text style={styles.fieldLabel}>
                            من مشاريع الكورس
                          </Text>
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
                                    accessibilityState={{selected: active}}
                                    disabled={
                                      saving || pickingMedia || !draftReady
                                    }
                                    key={project.projectId}
                                    onPress={() => {
                                      if (active) return;
                                      if (
                                        draftMediaAssets.length ||
                                        (draftTitle.trim() &&
                                          draftTitle !==
                                            selectedSourceProject?.title)
                                      )
                                        setChange({project});
                                      else chooseSourceProject(project);
                                    }}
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
                                        {formatAuthoredDisplayText(
                                          project.title,
                                        )}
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
                                    <ActivityIndicator
                                      color={Palette.primary}
                                    />
                                  ) : (
                                    <Text style={styles.manualEntryLabel}>
                                      {moreState === 'error'
                                        ? 'إعادة المحاولة'
                                        : 'عرض مشاريع أقدم'}
                                    </Text>
                                  )}
                                </Pressable>
                              )}
                            </ScrollView>
                          ) : null}
                          {selectedSourceProject && (
                            <Pressable
                              accessibilityRole="button"
                              disabled={saving || pickingMedia || !draftReady}
                              onPress={() =>
                                draftMediaAssets.length
                                  ? setChange({project: null})
                                  : clearSelectedSourceProject()
                              }
                              style={styles.manualEntryButton}>
                              <Text style={styles.manualEntryLabel}>
                                فصل المشروع عن الكورس
                              </Text>
                            </Pressable>
                          )}
                        </View>
                      )}
                    {draftReady && (
                      <>
                        <Pressable
                          accessibilityRole="button"
                          accessibilityLabel="اختيار صور وفيديوهات المشروع"
                          disabled={
                            saving ||
                            pickingMedia ||
                            !draftReady ||
                            draftMediaAssets.length >= MAX_PORTFOLIO_BATCH_COUNT
                          }
                          accessibilityState={{
                            busy: pickingMedia,
                            disabled:
                              saving ||
                              pickingMedia ||
                              !draftReady ||
                              draftMediaAssets.length >=
                                MAX_PORTFOLIO_BATCH_COUNT,
                          }}
                          onPress={pickDraftMedia}
                          style={[
                            styles.coverPicker,
                            {
                              minHeight: draftMediaAssets.length ? 48 : 84,
                              flexDirection: 'row',
                              direction: 'rtl',
                              gap: 8,
                              marginBottom: 6,
                              backgroundColor: Palette.surface,
                              borderStyle: 'solid',
                              borderColor: Palette.line,
                            },
                          ]}>
                          {pickingMedia ? (
                            <View style={styles.pickedMediaPreview}>
                              <ActivityIndicator color={Palette.primary} />
                              <Text style={styles.coverPickerLabel}>
                                جارٍ تجهيز الملفات
                              </Text>
                            </View>
                          ) : (
                            <>
                              <Mark name="image" />
                              <Text style={styles.coverPickerLabel}>
                                {draftMediaAssets.length >=
                                MAX_PORTFOLIO_BATCH_COUNT
                                  ? 'اكتمل عدد الملفات'
                                  : draftMediaAssets.length
                                  ? 'إضافة صور أو فيديوهات'
                                  : 'إضافة صور أو فيديو'}
                              </Text>
                            </>
                          )}
                        </Pressable>
                        <PortfolioDraftMediaList
                          files={draftMediaAssets}
                          disabled={saving || pickingMedia || !draftReady}
                          onRemove={removeDraftMedia}
                        />
                        <Text style={styles.fieldLabel}>اسم المشروع</Text>
                        <TextInput
                          accessibilityLabel="اسم المشروع"
                          editable={!saving && draftReady}
                          onChangeText={updateDraftTitle}
                          placeholder="مثلا إعلان مطعم مصري"
                          placeholderTextColor={Palette.textFaint}
                          style={styles.input}
                          value={draftTitle}
                        />
                        {showDescription || draftSummary ? (
                          <>
                            <Text style={styles.fieldLabel}>وصف المشروع</Text>
                            <TextInput
                              accessibilityLabel="وصف المشروع"
                              editable={!saving && draftReady}
                              multiline
                              onChangeText={updateDraftSummary}
                              placeholder=""
                              placeholderTextColor={Palette.textFaint}
                              style={[styles.input, styles.multiline]}
                              value={draftSummary}
                            />
                          </>
                        ) : (
                          <Pressable
                            accessibilityRole="button"
                            accessibilityLabel="إضافة وصف"
                            onPress={() => setDescription(true)}
                            style={{
                              direction: 'rtl',
                              flexDirection: 'row',
                              alignItems: 'center',
                              minHeight: 44,
                              gap: 6,
                            }}>
                            <Mark name="plus" size={16} />
                            <Text style={styles.manualEntryLabel}>
                              إضافة وصف
                            </Text>
                          </Pressable>
                        )}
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
                        {saving && (
                          <Button
                            disable={
                              (saving && !canPauseCreateUpload) ||
                              pausingCreateUpload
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
                        )}
                      </>
                    )}
                    {saving && (
                      <PortfolioUploadStatus progress={uploadProgress} />
                    )}
                    {draftReady && draftSaveError && !saving && (
                      <Text accessibilityRole="alert" style={styles.draftError}>
                        لم تُحفظ المسودة على الجهاز
                        {'\n'}يمكنك المتابعة أو تفريغ بعض المساحة
                      </Text>
                    )}
                  </>
                )}
              </View>
            </ScrollView>
          </View>
        </View>
      </Modal>
    </>
  );
};

export default PortfolioGalleryView;
