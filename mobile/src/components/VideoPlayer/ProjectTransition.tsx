import React, {useEffect, useState} from 'react';
import {useNavigation} from '@react-navigation/native';
import type {RootNavigation} from '../../navigation/types';
import {
  ActivityIndicator,
  KeyboardAvoidingView,
  Platform,
  Pressable,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';
import Svg, {Path} from 'react-native-svg';
import {formatAuthoredDisplayText} from '../../constants/arabicFormatting';
import {ArrowRight} from '../../assets/SVG';
import {
  Accessibility,
  fixedIconSlot,
  Palette,
  Radius,
  Spacing,
  Type,
  rtlRowStyle,
  textDirection,
} from '../../constants/designSystem';
import {goBackOrHome} from '../../navigation/rootNavigation';
import {openRootTab} from '../../navigation/rootRoutes';
import type {ProjectSubmissionOutcome} from './courseLearningApi';
import type {ProjectResolution} from './courseLearning/projectRemote';
import type {CourseProject, SelectedProjectFile} from './types';
import ProjectFeedbackPanel from './projectTransition/ProjectFeedbackPanel';
import {ProjectFeedbackReadRecovery} from './projectTransition/ProjectFeedbackReadRecovery';
import ProjectSubmissionEditor from './projectTransition/ProjectSubmissionEditor';
import FullTrackUpgradeSheet from '../FullTrackUpgradeSheet';
import {useProjectTransitionController} from './projectTransition/useProjectTransitionController';
import {
  projectUploadStatus,
  useProjectUploadProgress,
} from './courseLearning/projectSubmissionProgress';
import {PortfolioUploadStatus} from '../../screens/Profile/gallery/PortfolioUploadStatus';
import {learnerCopy} from '../../constants/learnerCopy';

interface ProjectTransitionProps {
  active: boolean;
  project: CourseProject;
  moduleTitle: string;
  width: number;
  height: number;
  topInset?: number;
  bottomInset?: number;
  onSubmit: (
    files: SelectedProjectFile[],
    note?: string,
  ) => Promise<ProjectSubmissionOutcome>;
  onContinue?: () => void;
  onReviewResolution?: (resolution: ProjectResolution) => void;
  courseId?: string;
  courseTitle?: string;
  onEntitlementChanged?: () => void | Promise<void>;
}

type StatusTone = 'progress' | 'success' | 'danger' | 'edit';

const StatusHeading = ({
  busy = false,
  description,
  title,
  tone,
}: {
  busy?: boolean;
  description?: string;
  title: string;
  tone: StatusTone;
}) => {
  const color =
    tone === 'success'
      ? Palette.success
      : tone === 'danger'
      ? Palette.danger
      : tone === 'edit'
      ? '#f1b89f'
      : Palette.primary;

  return (
    <View style={styles.statusHeading}>
      <View
        style={[
          styles.statusMark,
          tone === 'success' && styles.successMark,
          tone === 'danger' && styles.dangerMark,
          tone === 'edit' && {backgroundColor: '#30231e'},
          tone === 'progress' && styles.progressMark,
        ]}>
        {busy ? (
          <ActivityIndicator color={color} size="small" />
        ) : (
          <Svg
            accessible={false}
            accessibilityElementsHidden
            importantForAccessibility="no-hide-descendants"
            width={24}
            height={24}
            viewBox="0 0 24 24">
            <Path
              d={
                tone === 'success'
                  ? 'm5 12 4 4L19 6'
                  : tone === 'edit'
                  ? 'm4 16 11-11 4 4L8 20H4zm9-9 4 4'
                  : 'M12 4v9m0 5h.01'
              }
              fill="none"
              stroke={color}
              strokeWidth={2.2}
              strokeLinecap="round"
              strokeLinejoin="round"
            />
          </Svg>
        )}
      </View>
      <View style={styles.statusCopy}>
        <Text accessibilityRole="header" style={styles.statusTitle}>
          {title}
        </Text>
        {!!description && (
          <Text style={styles.statusDescription}>{description}</Text>
        )}
      </View>
    </View>
  );
};

const ProjectBrief = ({
  expanded,
  onToggle,
  project,
}: {
  expanded: boolean;
  onToggle: () => void;
  project: CourseProject;
}) => (
  <View style={styles.brief}>
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={
        expanded ? 'إخفاء تفاصيل المشروع' : 'عرض تفاصيل المشروع'
      }
      accessibilityState={{expanded}}
      onPress={onToggle}
      style={styles.briefToggle}>
      <Text style={styles.briefToggleText}>تفاصيل المشروع</Text>
      <Svg
        accessible={false}
        accessibilityElementsHidden
        importantForAccessibility="no-hide-descendants"
        width={22}
        height={22}
        viewBox="0 0 24 24">
        <Path
          d={expanded ? 'M5 12h14' : 'M5 12h14M12 5v14'}
          fill="none"
          stroke={Palette.textMuted}
          strokeWidth={1.8}
          strokeLinecap="round"
        />
      </Svg>
    </Pressable>
    {expanded && (
      <View style={styles.briefBody}>
        <Text style={styles.briefTitle}>
          {formatAuthoredDisplayText(project.title)}
        </Text>
        <Text style={styles.briefRequirements}>
          {formatAuthoredDisplayText(project.requirements)}
        </Text>
      </View>
    )}
  </View>
);

const ProjectTransition = ({
  active,
  project,
  moduleTitle,
  width,
  height,
  topInset = 0,
  bottomInset = 0,
  onSubmit,
  onContinue,
  onReviewResolution,
  courseId,
  courseTitle = '',
  onEntitlementChanged,
}: ProjectTransitionProps) => {
  const navigation = useNavigation<RootNavigation>();
  const [briefExpanded, setBriefExpanded] = useState(false);
  const [discussionUpgrade, setDiscussionUpgrade] = useState<{
    quotaExhausted: boolean;
  } | null>(null);
  const controller = useProjectTransitionController({
    active,
    project,
    onSubmit,
    onReviewResolution,
  });
  const uploadProgress = useProjectUploadProgress(project.id);

  useEffect(() => {
    setBriefExpanded(false);
  }, [project.id]);
  useEffect(() => {
    setDiscussionUpgrade(null);
  }, [active, courseId, project.id, controller.feedbackThread?.id]);

  const hasInterruptedReport =
    ['failed', 'failed_retryable'].includes(controller.reportViewState) &&
    controller.feedbackThread?.messages.some(
      message => message.role === 'assistant' && Boolean(message.text?.trim()),
    );
  const feedbackPanel =
    (controller.reportViewState === 'ready' || hasInterruptedReport) &&
    controller.feedbackThread ? (
      <ProjectFeedbackPanel
        key={`${project.id}:${controller.feedbackThread.id}`}
        active={active}
        courseId={courseId}
        attachments={controller.feedbackAttachments}
        canReply={controller.canReplyToFeedback}
        draft={controller.feedbackDraft}
        error={controller.feedbackError}
        readError={controller.feedbackReadError}
        readRetrying={controller.feedbackReadRetrying}
        readHydrating={controller.feedbackHydrating}
        onRetryRead={controller.retryFeedbackRead}
        draftRestoreError={controller.feedbackDraftRestoreError}
        onRetryDraftRestore={controller.retryFeedbackDraftRestore}
        draftSaveError={controller.feedbackDraftSaveError}
        onRetryDraftSave={controller.retryFeedbackDraftSave}
        feedbackLevel={controller.feedbackLevel}
        normalizedDraft={controller.normalizedFeedbackDraft}
        pending={controller.feedbackPending}
        projectId={project.id}
        sending={controller.feedbackSending}
        thread={controller.feedbackThread}
        onChangeDraft={controller.changeFeedbackDraft}
        onPickAttachments={() => void controller.pickFeedbackAttachments()}
        onRemoveAttachment={controller.removeFeedbackAttachment}
        onRetryMessage={message =>
          void controller.retryFeedbackMessage(message)
        }
        onSend={() => void controller.sendFeedback()}
        onRequestDiscussionUpgrade={(quotaExhausted = false) =>
          setDiscussionUpgrade({quotaExhausted})
        }
      />
    ) : null;
  const canContinue = controller.canContinue && Boolean(onContinue);
  const showProjectBrief =
    controller.journeyState !== 'draft' &&
    controller.journeyState !== 'submitting';
  const showSubmitAction =
    controller.journeyState === 'draft' &&
    !controller.submissionRevisionMessage;
  const showContinueAction =
    controller.journeyState === 'passed' && canContinue;
  const showEditAction = controller.journeyState === 'needs_changes';
  const reviewActions = (
    <>
      {!!controller.reviewRecoveryError && (
        <Text style={styles.reportError}>{controller.reviewRecoveryError}</Text>
      )}
      {(controller.reviewRetryAvailable ||
        controller.reviewRecoveryRequired) && (
        <Pressable
          accessibilityRole="button"
          accessibilityState={{disabled: controller.reviewRetrying}}
          disabled={controller.reviewRetrying}
          style={[
            styles.primaryButton,
            controller.reviewRetrying && styles.disabledButton,
          ]}
          onPress={() => void controller.retryReview()}>
          <Text style={styles.primaryButtonText}>
            {controller.reviewRetrying
              ? 'نحدّث المراجعة'
              : controller.reviewRecoveryRequired
              ? 'تحديث حالة المراجعة'
              : 'إعادة المراجعة'}
          </Text>
        </Pressable>
      )}
      {controller.humanReviewAvailable &&
        !controller.reviewRecoveryRequired && (
          <Pressable
            accessibilityRole="button"
            accessibilityState={{disabled: controller.reviewRetrying}}
            disabled={controller.reviewRetrying}
            style={styles.secondaryButton}
            onPress={() => void controller.requestHumanReview()}>
            <Text style={styles.secondaryButtonText}>
              اطلب مراجعة من فريق ركن
            </Text>
          </Pressable>
        )}
    </>
  );

  return (
    <>
      <KeyboardAvoidingView
        // Padding preserves the measured page height instead of KAV's initial frame.
        // Android starts edge-to-edge at y=0; safe-area spacing is inside this page.
        behavior="padding"
        keyboardVerticalOffset={Platform.OS === 'ios' ? topInset : 0}
        style={[styles.page, {width, height}]}>
        <View style={[styles.navigation, {paddingTop: topInset + 6}]}>
          <Pressable
            accessibilityRole="button"
            accessibilityLabel="العودة"
            style={styles.backButton}
            onPress={() => goBackOrHome(navigation)}>
            <ArrowRight accessible={false} />
          </Pressable>
          <Text style={styles.navigationTitle}>
            {controller.journeyState === 'draft'
              ? 'تسليم المشروع'
              : feedbackPanel
              ? 'تقرير المشروع'
              : 'المشروع'}
          </Text>
        </View>
        <ScrollView
          style={styles.scroll}
          keyboardDismissMode="on-drag"
          keyboardShouldPersistTaps="handled"
          showsVerticalScrollIndicator={false}
          contentContainerStyle={[
            styles.content,
            {
              paddingTop: Spacing.md,
              paddingBottom:
                showSubmitAction || showContinueAction || showEditAction
                  ? Spacing.section
                  : bottomInset + Spacing.section,
            },
          ]}>
          <View style={styles.context}>
            <View style={{...rtlRowStyle, alignItems: 'center', gap: 7}}>
              <Svg
                width={19}
                height={19}
                viewBox="0 0 24 24"
                accessible={false}>
                {/* Heroicons clipboard-document-list, MIT (Tailwind Labs). */}
                <Path
                  d="M9 12h3.75M9 15h3.75M9 18h3.75m3 .75H18a2.25 2.25 0 0 0 2.25-2.25V6.108c0-1.135-.845-2.098-1.976-2.192a48.424 48.424 0 0 0-1.123-.08m-5.801 0c-.065.21-.1.433-.1.664 0 .414.336.75.75.75h4.5a.75.75 0 0 0 .75-.75 2.25 2.25 0 0 0-.1-.664m-5.8 0A2.251 2.251 0 0 1 13.5 2.25H15c1.012 0 1.867.668 2.15 1.586m-5.8 0c-.376.023-.75.05-1.124.08C9.095 4.01 8.25 4.973 8.25 6.108V8.25m0 0H4.875c-.621 0-1.125.504-1.125 1.125v11.25c0 .621.504 1.125 1.125 1.125h9.75c.621 0 1.125-.504 1.125-1.125V9.375c0-.621-.504-1.125-1.125-1.125H8.25ZM6.75 12h.008v.008H6.75V12Zm0 3h.008v.008H6.75V15Zm0 3h.008v.008H6.75V18Z"
                  fill="none"
                  stroke="#f1b89f"
                  strokeWidth={1.5}
                  strokeLinecap="round"
                  strokeLinejoin="round"
                />
              </Svg>
              <Text style={[styles.projectKind, {color: '#f1b89f'}]}>
                {project.isGraduationProject ? 'مشروع التخرج' : 'مشروع عملي'}
              </Text>
            </View>
            {[
              'passed',
              'needs_changes',
              'reviewing',
              'review_unavailable',
            ].includes(controller.journeyState) && (
              <Text style={[styles.projectTitle, {marginTop: 8}]}>
                {formatAuthoredDisplayText(project.title)}
              </Text>
            )}
            {!!moduleTitle && (
              <Text style={styles.moduleTitle}>
                {formatAuthoredDisplayText(moduleTitle)}
              </Text>
            )}
          </View>

          {controller.journeyState === 'draft' && (
            <View style={styles.instructions}>
              <Text accessibilityRole="header" style={styles.projectTitle}>
                {formatAuthoredDisplayText(project.title)}
              </Text>
              <Text style={styles.projectRequirements}>
                {formatAuthoredDisplayText(project.requirements)}
              </Text>
            </View>
          )}

          <View
            style={[
              styles.lifecycle,
              controller.journeyState === 'draft' && styles.draftLifecycle,
            ]}>
            {controller.journeyState === 'passed' ? (
              <>
                <StatusHeading title="اجتزت المشروع" tone="success" />
                {!!controller.syncNote && (
                  <Text style={styles.syncNote}>{controller.syncNote}</Text>
                )}

                {!controller.feedbackReadError &&
                  (controller.reportViewState === 'preparing' ||
                    controller.reportViewState === 'loading') && (
                    <View style={styles.reportLoading}>
                      <ActivityIndicator color={Palette.primary} size="small" />
                      <Text style={styles.reportState}>
                        {controller.reportViewState === 'preparing'
                          ? 'نجهّز تقرير مشروعك'
                          : 'نحمّل تقرير مشروعك'}
                      </Text>
                    </View>
                  )}
                {!!controller.feedbackReadError && !feedbackPanel && (
                  <ProjectFeedbackReadRecovery
                    error={controller.feedbackReadError}
                    retrying={controller.feedbackReadRetrying}
                    onRetry={controller.retryFeedbackRead}
                  />
                )}
                {!controller.feedbackReadError &&
                  controller.reportViewState === 'failed_retryable' && (
                    <Pressable
                      accessibilityRole="button"
                      accessibilityState={{disabled: controller.reportRetrying}}
                      disabled={controller.reportRetrying}
                      onPress={() => void controller.retryReport()}
                      style={styles.reportRetry}>
                      <Text style={styles.reportRetryText}>
                        {controller.reportRetrying
                          ? 'جارٍ التحديث'
                          : controller.reportRecoveryRequired
                          ? 'تحديث حالة التقرير'
                          : `تعذّر تجهيز التقرير  ${learnerCopy.retry}`}
                      </Text>
                    </Pressable>
                  )}
                {!controller.feedbackReadError &&
                  controller.reportViewState === 'failed' && (
                    <Text style={styles.reportError}>تعذّر تجهيز التقرير</Text>
                  )}
                {feedbackPanel && (
                  <View style={styles.reportSection}>{feedbackPanel}</View>
                )}
                {project.outputEnabled && (
                  <View style={styles.actionGroup}>
                    <Pressable
                      accessibilityRole="button"
                      accessibilityLabel="أضف مشروعك إلى البورتفوليو"
                      style={styles.secondaryButton}
                      onPress={() =>
                        // Opens the add sheet with this project chosen and
                        // its files (or the photo picker) instead of a blank
                        // portfolio tab, like Coursera/Domestika "share project".
                        openRootTab(navigation, 'Profile', {
                          tab: 'portfolio',
                          addPortfolioProjectId: project.id,
                        })
                      }>
                      <Text style={styles.secondaryButtonText}>
                        أضف إلى أعمالي
                      </Text>
                    </Pressable>
                  </View>
                )}
              </>
            ) : controller.journeyState === 'submitting' ? (
              <>
                <Text accessibilityRole="header" style={styles.projectTitle}>
                  {formatAuthoredDisplayText(project.title)}
                </Text>
                {uploadProgress ? (
                  <PortfolioUploadStatus
                    progress={projectUploadStatus(uploadProgress)}
                  />
                ) : (
                  <StatusHeading
                    busy
                    title="جارٍ تسليم مشروعك"
                    tone="progress"
                  />
                )}
              </>
            ) : controller.journeyState === 'reviewing' ? (
              <>
                <StatusHeading
                  busy
                  description="مشروعك قيد المراجعة"
                  title="تم تسليم المشروع"
                  tone="progress"
                />
                {!!controller.syncNote && (
                  <Text style={styles.syncNote}>{controller.syncNote}</Text>
                )}
              </>
            ) : controller.journeyState === 'review_unavailable' ? (
              <>
                <StatusHeading
                  description={
                    controller.humanReviewRequested
                      ? 'هتظهر النتيجة هنا بعد المراجعة'
                      : 'تسليمك محفوظ ولم تكتمل مراجعته'
                  }
                  title={
                    controller.humanReviewRequested
                      ? 'طلب المراجعة عند فريق ركن'
                      : 'تعذّرت مراجعة المشروع'
                  }
                  tone="progress"
                />
                {reviewActions}
              </>
            ) : controller.journeyState === 'needs_changes' ? (
              <>
                <StatusHeading
                  description={
                    controller.reviewFeedback
                      ? formatAuthoredDisplayText(controller.reviewFeedback)
                      : undefined
                  }
                  title="عدّل المشروع وأعد تسليمه"
                  tone="edit"
                />
                {reviewActions}
              </>
            ) : controller.journeyState === 'details' ? (
              <>
                <StatusHeading
                  busy={!controller.submissionDraftRestoreError}
                  description={
                    controller.submissionDraftRestoreError
                      ? `${learnerCopy.retry} لاستعادة النص والملفات`
                      : 'نجهّز بيانات التسليم'
                  }
                  title={
                    controller.submissionDraftRestoreError
                      ? 'تعذّر استعادة المسودة'
                      : 'نحمّل المشروع'
                  }
                  tone="progress"
                />
                {controller.submissionDraftRestoreError && (
                  <Pressable
                    accessibilityRole="button"
                    accessibilityLabel="إعادة استعادة مسودة المشروع"
                    style={styles.primaryButton}
                    onPress={controller.retrySubmissionDraftRestore}>
                    <Text style={styles.primaryButtonText}>إعادة المحاولة</Text>
                  </Pressable>
                )}
              </>
            ) : (
              <ProjectSubmissionEditor
                showSubmitAction={false}
                draftSaveError={controller.submissionDraftSaveError}
                revisionMessage={controller.submissionRevisionMessage}
                revisionUpdating={controller.submissionRevisionUpdating}
                canReviewUpdatedProject={controller.canReviewUpdatedProject}
                revisionActionLabel={controller.revisionActionLabel}
                onReviewUpdatedProject={() =>
                  void controller.reviewUpdatedProject()
                }
                draftCompatibilityMessage={controller.draftCompatibilityMessage}
                fileSubmissionEnabled={controller.fileSubmissionEnabled}
                filePickerDisabled={controller.filePickerDisabled}
                fileTypesLabel={controller.fileTypesLabel}
                maximumFiles={controller.submissionMaximumFiles}
                maximumFileSizeLabel={controller.submissionMaximumFileSizeLabel}
                note={controller.submissionNote}
                shortNoteMinimum={controller.shortNoteMinimum}
                selectedFiles={controller.selectedFiles}
                sending={controller.submissionSending}
                submitDisabled={controller.submitDisabled}
                textSubmissionEnabled={controller.textSubmissionEnabled}
                onChangeNote={controller.changeSubmissionNote}
                onChooseFile={() => void controller.chooseProjectFile()}
                onRemoveFile={controller.removeSubmissionFile}
                onSubmit={() => void controller.submit()}
              />
            )}
          </View>

          {showProjectBrief && (
            <ProjectBrief
              expanded={briefExpanded}
              project={project}
              onToggle={() => setBriefExpanded(value => !value)}
            />
          )}
        </ScrollView>
        {(showSubmitAction || showContinueAction || showEditAction) && (
          <View
            style={[styles.footer, {paddingBottom: Math.max(bottomInset, 12)}]}>
            <View style={styles.footerContent}>
              {showSubmitAction && (
                <Pressable
                  accessibilityRole="button"
                  accessibilityState={{
                    busy: controller.submissionSending,
                    disabled: controller.submitDisabled,
                  }}
                  disabled={controller.submitDisabled}
                  onPress={() => void controller.submit()}
                  style={[
                    styles.primaryButton,
                    controller.submitDisabled && styles.disabledButton,
                  ]}>
                  <Text style={styles.primaryButtonText}>
                    {controller.submissionSending
                      ? 'جارٍ التسليم'
                      : 'سلّم المشروع'}
                  </Text>
                </Pressable>
              )}
              {showContinueAction && (
                <Pressable
                  accessibilityRole="button"
                  accessibilityLabel="أكمل الكورس"
                  style={styles.primaryButton}
                  onPress={onContinue!}>
                  <Text style={styles.primaryButtonText}>كمّل الكورس</Text>
                </Pressable>
              )}
              {showEditAction && (
                <Pressable
                  accessibilityRole="button"
                  accessibilityLabel="عدّل التسليم"
                  accessibilityState={{disabled: !controller.submissionAllowed}}
                  disabled={!controller.submissionAllowed}
                  onPress={controller.editRetry}
                  style={[
                    styles.primaryButton,
                    !controller.submissionAllowed && styles.disabledButton,
                  ]}>
                  <Text style={styles.primaryButtonText}>عدّل التسليم</Text>
                </Pressable>
              )}
            </View>
          </View>
        )}
      </KeyboardAvoidingView>
      {active && discussionUpgrade && courseId && (
        <FullTrackUpgradeSheet
          visible
          courseId={courseId}
          courseTitle={courseTitle}
          requiredFeature="project_discussion"
          quotaExhausted={discussionUpgrade.quotaExhausted}
          onClose={() => setDiscussionUpgrade(null)}
          onUpgraded={async () => {
            // Refresh allowance even when both old/new plans are enhanced.
            // Course metadata alone omits quota and cannot confirm this receipt.
            controller.refreshFeedbackRead();
            await onEntitlementChanged?.();
          }}
        />
      )}
    </>
  );
};

export default ProjectTransition;

const styles = StyleSheet.create({
  page: {
    flex: 1,
    backgroundColor: Palette.canvas,
  },
  navigation: {
    ...rtlRowStyle,
    alignItems: 'center',
    gap: 12,
    paddingHorizontal: Spacing.xl,
    paddingBottom: 8,
    backgroundColor: Palette.canvas,
  },
  navigationTitle: {
    ...Type.caption,
    ...textDirection,
    color: Palette.textMuted,
    flex: 1,
  },
  scroll: {flex: 1},
  footer: {
    paddingTop: 12,
    borderTopWidth: StyleSheet.hairlineWidth,
    borderTopColor: Palette.lineSoft,
    backgroundColor: Palette.canvas,
  },
  footerContent: {
    width: '100%',
    maxWidth: 700,
    alignSelf: 'center',
    paddingHorizontal: Spacing.xl,
  },
  backButton: {
    ...fixedIconSlot,
    borderRadius: Radius.md,
  },
  content: {
    direction: 'rtl',
    flexGrow: 1,
    width: '100%',
    maxWidth: 700,
    alignSelf: 'center',
    paddingHorizontal: Spacing.xl,
  },
  context: {
    alignItems: 'flex-start',
  },
  projectKind: {
    ...textDirection,
    ...Type.bodyStrong,
    color: Palette.textMuted,
  },
  moduleTitle: {
    ...textDirection,
    ...Type.caption,
    color: Palette.textMuted,
    marginTop: 2,
  },
  instructions: {
    marginTop: Spacing.lg,
  },
  projectTitle: {
    ...textDirection,
    ...Type.title,
    color: Palette.text,
  },
  projectRequirements: {
    ...textDirection,
    ...Type.body,
    color: Palette.textMuted,
    marginTop: Spacing.xs,
  },
  lifecycle: {
    width: '100%',
    marginTop: Spacing.xl,
  },
  draftLifecycle: {
    marginTop: 0,
  },
  statusHeading: {
    ...rtlRowStyle,
    width: '100%',
    alignItems: 'flex-start',
    gap: Spacing.sm,
  },
  statusMark: {
    width: 48,
    height: 48,
    borderRadius: Radius.sm,
    alignItems: 'center',
    justifyContent: 'center',
  },
  successMark: {
    backgroundColor: 'rgba(72,185,138,.10)',
  },
  dangerMark: {
    backgroundColor: 'rgba(240,100,105,.10)',
  },
  progressMark: {
    backgroundColor: Palette.surface,
  },
  statusCopy: {
    flex: 1,
    minWidth: 0,
    alignItems: 'flex-start',
  },
  statusTitle: {
    ...textDirection,
    ...Type.title,
    color: Palette.text,
  },
  statusDescription: {
    ...textDirection,
    ...Type.body,
    color: Palette.textMuted,
    marginTop: 2,
  },
  syncNote: {
    ...textDirection,
    ...Type.caption,
    color: Palette.textMuted,
    marginTop: Spacing.sm,
  },
  reportSection: {
    width: '100%',
    alignSelf: 'stretch',
    marginTop: Spacing.xl,
    borderTopWidth: StyleSheet.hairlineWidth,
    borderTopColor: Palette.lineSoft,
    paddingTop: Spacing.lg,
  },
  reportLoading: {
    ...rtlRowStyle,
    minHeight: Accessibility.minTouchTarget,
    alignItems: 'center',
    gap: Spacing.sm,
    marginTop: Spacing.md,
  },
  reportState: {
    flexShrink: 1,
    ...textDirection,
    ...Type.body,
    color: Palette.textMuted,
  },
  reportError: {
    ...textDirection,
    ...Type.body,
    color: Palette.danger,
    marginTop: Spacing.md,
  },
  reportRetry: {
    minHeight: Accessibility.minTouchTarget,
    alignSelf: 'flex-start',
    justifyContent: 'center',
    marginTop: Spacing.sm,
  },
  reportRetryText: {
    ...textDirection,
    ...Type.bodyStrong,
    color: Palette.text,
  },
  actionGroup: {
    width: '100%',
    gap: Spacing.sm,
    marginTop: Spacing.xl,
  },
  primaryButton: {
    width: '100%',
    minHeight: 56,
    borderRadius: Radius.md,
    paddingHorizontal: Spacing.lg,
    paddingVertical: Spacing.sm,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: Palette.primary,
  },
  disabledButton: {
    opacity: 0.38,
  },
  primaryButtonText: {
    ...Type.button,
    ...textDirection,
    color: Palette.text,
    textAlign: 'center',
  },
  secondaryButton: {
    width: '100%',
    minHeight: Accessibility.minTouchTarget,
    borderRadius: Radius.md,
    paddingHorizontal: Spacing.lg,
    paddingVertical: Spacing.sm,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: Palette.surface,
  },
  secondaryButtonText: {
    ...Type.bodyStrong,
    ...textDirection,
    color: Palette.text,
    textAlign: 'center',
  },
  brief: {
    width: '100%',
    marginTop: Spacing.xl,
    borderTopWidth: 1,
    borderTopColor: Palette.lineSoft,
  },
  briefToggle: {
    ...rtlRowStyle,
    minHeight: Accessibility.minTouchTarget,
    alignItems: 'center',
    justifyContent: 'space-between',
  },
  briefToggleText: {
    ...textDirection,
    ...Type.bodyStrong,
    color: Palette.textMuted,
    flexShrink: 1,
  },
  briefBody: {
    paddingBottom: Spacing.sm,
  },
  briefTitle: {
    ...textDirection,
    ...Type.section,
    color: Palette.text,
  },
  briefRequirements: {
    ...textDirection,
    ...Type.body,
    color: Palette.textMuted,
    marginTop: Spacing.xs,
  },
});
