import {ChatBackButton} from '../courseChat/ChatBackButton';
import React, {useEffect, useMemo, useRef, useState} from 'react';
import {
  ActivityIndicator,
  Alert,
  KeyboardAvoidingView,
  Modal,
  Platform,
  Pressable,
  StyleSheet,
  Text,
  View,
} from 'react-native';
import {CoachConversation, CoachReportText} from '../../ui/CoachConversation';
import {SafeAreaView} from 'react-native-safe-area-context';
import Svg, {Path} from 'react-native-svg';
import {
  Palette,
  rtlRowStyle,
  textDirection,
} from '../../../constants/designSystem';
import {Fonts} from '../../../constants/styleConstants';
import {openProjectInputAttachment} from '../../../services/courseLearningApi';
import {
  projectFeedbackFailureText,
  projectFeedbackMessageCanRetry,
  projectFeedbackMessageRequiresFreshAttachments,
} from '../projectFeedback/policy';
import type {
  ChatAttachmentDraft,
  ProjectFeedbackMessage,
  ProjectFeedbackThread,
} from '../types';
import {formatAuthoredDisplayText} from '../../../constants/arabicFormatting';
import {cleanUnicodeText} from '../../../utils/unicodeText';
import {CopyButton} from '../../ui/CopyButton';
import {AiResponseReportButton} from '../../ui/AiResponseReportButton';
import {ProjectFeedbackReadRecovery} from './ProjectFeedbackReadRecovery';
import {ProjectDiscussionUpgradeGate} from './ProjectDiscussionUpgradeGate';
import {learnerCopy} from '../../../constants/learnerCopy';

type Props = {
  active?: boolean;
  courseId?: string;
  attachments: ChatAttachmentDraft[];
  canReply: boolean;
  draft: string;
  error: string;
  readError?: string;
  readRetrying?: boolean;
  readHydrating?: boolean;
  onRetryRead?: () => void;
  draftRestoreError?: boolean;
  onRetryDraftRestore?: () => void;
  draftSaveError?: boolean;
  onRetryDraftSave?: () => void;
  feedbackLevel?: 'pass_only' | 'report' | 'enhanced';
  normalizedDraft: string;
  pending: boolean;
  projectId: string;
  sending: boolean;
  thread: ProjectFeedbackThread;
  onChangeDraft: (value: string) => void;
  onPickAttachments: () => void;
  onRemoveAttachment: (file: ChatAttachmentDraft) => void;
  onRetryMessage: (message: ProjectFeedbackMessage) => void;
  onSend: () => void;
  onRequestDiscussionUpgrade?: (quotaExhausted?: boolean) => void;
};

const MessageAttachments = ({
  message,
  projectId,
  threadId,
}: {
  message: ProjectFeedbackMessage;
  projectId: string;
  threadId: string;
}) =>
  message.attachments?.length ? (
    <View style={styles.messageAttachments}>
      {message.attachments.map(file => (
        <Pressable
          accessibilityLabel={`فتح ${file.name}`}
          accessibilityRole="button"
          key={file.serverId || file.uploadId}
          style={styles.messageAttachment}
          onPress={() =>
            void openProjectInputAttachment({
              projectId,
              threadId,
              file,
            }).catch(() => Alert.alert('تعذّر فتح الملف', learnerCopy.retry))
          }>
          <Text numberOfLines={1} style={styles.messageAttachmentName}>
            {formatAuthoredDisplayText(file.name)}
          </Text>
        </Pressable>
      ))}
    </View>
  ) : null;

const FeedbackDetails = ({
  message,
  projectId,
  sending,
  threadId,
  onRetry,
  report = false,
}: {
  message: ProjectFeedbackMessage;
  projectId: string;
  sending: boolean;
  threadId: string;
  onRetry: (message: ProjectFeedbackMessage) => void;
  report?: boolean;
}) => {
  const copyValue = cleanUnicodeText(message.text);
  const canCopy =
    message.role === 'assistant' &&
    Boolean(copyValue) &&
    ['completed', 'failed'].includes(message.status);

  return (
    <View style={styles.messageBlock}>
      {report && !!message.text && (
        <CoachReportText text={cleanUnicodeText(message.text)} />
      )}
      {report && canCopy && (
        <View
          style={{
            ...rtlRowStyle,
            alignItems: 'center',
            gap: 4,
            flexWrap: 'wrap',
          }}>
          <CopyButton
            value={copyValue}
            accessibilityLabel="نسخ تقرير المشروع"
          />
          {message.status === 'completed' && (
            <AiResponseReportButton
              target={{
                scope: 'project_feedback',
                thread_id: threadId,
                message_id: message.id,
              }}
            />
          )}
        </View>
      )}
      <MessageAttachments
        message={message}
        projectId={projectId}
        threadId={threadId}
      />
      {message.role === 'assistant' &&
        ['queued', 'sent', 'streaming'].includes(message.status) && (
          <View accessibilityLiveRegion="polite" style={styles.pendingState}>
            <ActivityIndicator color={Palette.textMuted} size="small" />
            <Text style={styles.state}>
              {message.status === 'streaming'
                ? 'يكتب الآن'
                : report
                ? 'جارٍ تجهيز التقرير'
                : 'جارٍ تجهيز الرد'}
            </Text>
          </View>
        )}
      {message.role === 'assistant' && message.status === 'failed' && (
        <Text style={styles.state}>
          {message.text?.trim()
            ? 'لم يكتمل الرد'
            : projectFeedbackFailureText(message.errorCode, message.canRetry)}
        </Text>
      )}
      {message.role === 'user' && message.status === 'queued' && (
        <Text style={styles.state}>جارٍ الإرسال</Text>
      )}
      {message.status === 'failed' &&
        message.role === 'user' &&
        projectFeedbackMessageCanRetry(message) && (
          <Pressable
            accessibilityRole="button"
            disabled={sending}
            style={styles.retryAction}
            onPress={() => onRetry(message)}>
            <Text style={styles.retry}>إرسال مرة أخرى</Text>
          </Pressable>
        )}
      {message.status === 'failed' &&
        message.role === 'user' &&
        projectFeedbackMessageRequiresFreshAttachments(message) && (
          <Text style={styles.state}>أضف الملف مرة أخرى ثم أرسل الرسالة</Text>
        )}
    </View>
  );
};

const ProjectFeedbackPanel = ({
  active = true,
  courseId,
  attachments,
  canReply,
  draft,
  error,
  readError,
  readRetrying = false,
  readHydrating = false,
  onRetryRead,
  draftRestoreError,
  onRetryDraftRestore,
  draftSaveError,
  onRetryDraftSave,
  feedbackLevel,
  normalizedDraft,
  pending,
  projectId,
  sending,
  thread,
  onChangeDraft,
  onPickAttachments,
  onRemoveAttachment,
  onRetryMessage,
  onSend,
  onRequestDiscussionUpgrade,
}: Props) => {
  const [discussionOpen, setDiscussionOpen] = useState(false);
  const upgradeAfterDismiss = useRef<boolean | undefined>(undefined);
  useEffect(() => {
    upgradeAfterDismiss.current = undefined;
    setDiscussionOpen(false);
  }, [projectId, thread.id]);
  const requestUpgrade = (quotaExhausted: boolean) => {
    if (Platform.OS === 'ios') upgradeAfterDismiss.current = quotaExhausted;
    setDiscussionOpen(false);
    if (Platform.OS !== 'ios') onRequestDiscussionUpgrade?.(quotaExhausted);
  };
  const finishDismiss = () => {
    const quotaExhausted = upgradeAfterDismiss.current;
    upgradeAfterDismiss.current = undefined;
    if (quotaExhausted !== undefined)
      onRequestDiscussionUpgrade?.(quotaExhausted);
  };
  // The server retains the initial report at the head of the ordered thread,
  // even when older follow-ups fall outside its history window.
  const report =
    thread.messages[0]?.role === 'assistant' ? thread.messages[0] : undefined;
  const conversation = useMemo(
    () =>
      (report ? thread.messages.slice(1) : thread.messages).map(m => ({
        _id: m.id,
        user: {_id: m.role},
        text: cleanUnicodeText(m.text || ''),
        createdAt: Date.parse(m.createdAt || '') || 0,
        streaming: m.status === 'streaming',
        source: m,
      })),
    [report, thread.messages],
  );
  const hasPendingAssistant = thread.messages.some(
    message =>
      message.role === 'assistant' &&
      ['queued', 'sent', 'streaming'].includes(message.status),
  );
  const quotaExhausted =
    !thread.replyCapacityPending &&
    feedbackLevel === 'enhanced' &&
    thread.status === 'ready' &&
    thread.canReply &&
    thread.transcriptIncluded !== false &&
    (thread.replyLimitReached === true || thread.remainingMessages <= 0);
  const readRecovery = !!readError && onRetryRead && (
    <ProjectFeedbackReadRecovery
      error={readError}
      retrying={readRetrying}
      onRetry={onRetryRead}
    />
  );
  const writeStatus = (
    <>
      {draftSaveError && (
        <View>
          <Text accessibilityRole="alert" style={styles.error}>
            تعذّر حفظ مسودة الرسالة على جهازك
          </Text>
          <Pressable
            accessibilityRole="button"
            accessibilityLabel="إعادة حفظ مسودة الرسالة"
            style={styles.retryAction}
            onPress={onRetryDraftSave}>
            <Text style={styles.retry}>إعادة الحفظ</Text>
          </Pressable>
        </View>
      )}
      {!!error && (
        <Text accessibilityRole="alert" style={styles.error}>
          {error}
        </Text>
      )}
    </>
  );
  return (
    <View style={styles.thread}>
      <View style={styles.report}>
        {report && (
          <FeedbackDetails
            report
            message={report}
            projectId={projectId}
            sending={sending || pending || !canReply}
            threadId={thread.id}
            onRetry={onRetryMessage}
          />
        )}
      </View>

      {!discussionOpen && readRecovery}
      {!discussionOpen &&
        (thread.status === 'ready' || conversation.length > 0) && (
          <Pressable
            accessibilityRole="button"
            accessibilityLabel="هل لديك سؤال؟"
            accessibilityState={{expanded: false}}
            style={styles.discussionToggle}
            onPress={() => {
              if (feedbackLevel === 'report' && !conversation.length) {
                onRequestDiscussionUpgrade?.();
                return;
              }
              setDiscussionOpen(true);
            }}>
            <Svg accessible={false} width={19} height={19} viewBox="0 0 24 24">
              <Path
                d="M20 4H4v13h4v4l5-4h7z"
                stroke="#b8c9df"
                strokeWidth={1.6}
                fill="none"
                strokeLinejoin="round"
              />
            </Svg>
            <Text style={styles.gateActionText}>هل لديك سؤال؟</Text>
          </Pressable>
        )}

      {(discussionOpen || upgradeAfterDismiss.current !== undefined) && (
        <Modal
          visible={active && discussionOpen}
          onDismiss={finishDismiss}
          onRequestClose={() => setDiscussionOpen(false)}
          animationType="slide">
          <SafeAreaView accessibilityViewIsModal style={styles.discussionBody}>
            <ChatBackButton
              label="الرجوع لتقرير المشروع"
              onPress={() => setDiscussionOpen(false)}
            />
            <KeyboardAvoidingView style={{flex: 1}} behavior="padding">
              <CoachConversation
                messages={conversation}
                draft={draft}
                onChange={onChangeDraft}
                emptyText="اسأل عن مشروعك"
                inputLabel="استفسارك عن تقرير المشروع"
                placeholder="اسأل عن مشروعك"
                sendLabel="إرسال الاستفسار"
                attachLabel="إضافة مرفق"
                editable={!sending}
                showComposer={
                  canReply &&
                  !quotaExhausted &&
                  thread.remainingMessages > 0 &&
                  !pending
                }
                canSend={
                  !sending && (!!normalizedDraft || attachments.length > 0)
                }
                onSend={onSend}
                attachments={attachments}
                canAttach={
                  !sending &&
                  attachments.length < (thread.attachmentMaxFiles || 0)
                }
                onAttach={
                  thread.attachmentsEnabled ? onPickAttachments : undefined
                }
                onRemove={onRemoveAttachment}
                onCopy={m =>
                  m.role === 'assistant' &&
                  ['completed', 'failed'].includes(m.status)
                }
                extra={message => (
                  <FeedbackDetails
                    message={message}
                    projectId={projectId}
                    threadId={thread.id}
                    sending={sending || pending || !canReply}
                    onRetry={onRetryMessage}
                  />
                )}
              />
            </KeyboardAvoidingView>
            {pending && !hasPendingAssistant && (
              <View
                accessibilityLiveRegion="polite"
                style={styles.pendingState}>
                <ActivityIndicator color={Palette.textMuted} size="small" />
                <Text style={styles.state}>
                  {thread.replyCapacityPending
                    ? 'ننتظر نتيجة سؤالك السابق'
                    : 'جارٍ تجهيز الرد'}
                </Text>
              </View>
            )}

            {!canReply && feedbackLevel === 'report' && (
              <View style={styles.reportGate}>
                <Pressable
                  accessibilityRole="button"
                  accessibilityLabel="ترقية الاشتراك للمناقشة"
                  onPress={() => requestUpgrade(false)}
                  style={styles.gateAction}>
                  <Text style={styles.gateActionText}>
                    ترقية الاشتراك للمناقشة
                  </Text>
                </Pressable>
              </View>
            )}

            {quotaExhausted &&
              !pending &&
              !sending &&
              !readRetrying &&
              !readHydrating &&
              !draftRestoreError &&
              !readError && (
                <ProjectDiscussionUpgradeGate
                  active={active}
                  courseId={onRequestDiscussionUpgrade ? courseId : undefined}
                  ownerKey={JSON.stringify([
                    projectId,
                    thread.id,
                    thread.remainingMessages,
                    thread.replyLimitReached,
                  ])}
                  onUpgrade={() => requestUpgrade(true)}
                />
              )}
            {(readRetrying || readHydrating) && !readError && (
              <View
                accessibilityLiveRegion="polite"
                style={styles.pendingState}>
                <ActivityIndicator color={Palette.textMuted} size="small" />
                <Text style={styles.state}>جارٍ تحديث المناقشة</Text>
              </View>
            )}
            {feedbackLevel === 'enhanced' &&
              !canReply &&
              !draftRestoreError &&
              !pending &&
              !readHydrating &&
              !readError &&
              !quotaExhausted && (
                <Text style={styles.state}>المناقشة غير متاحة الآن</Text>
              )}
            {draftRestoreError && (
              <View>
                <Text accessibilityRole="alert" style={styles.error}>
                  تعذّر استعادة مسودة الرسالة
                </Text>
                <Pressable
                  accessibilityRole="button"
                  accessibilityLabel="إعادة استعادة مسودة الرسالة"
                  style={styles.retryAction}
                  onPress={onRetryDraftRestore}>
                  <Text style={styles.retry}>إعادة المحاولة</Text>
                </Pressable>
              </View>
            )}
            {readRecovery}
            {writeStatus}
          </SafeAreaView>
        </Modal>
      )}
      {!discussionOpen && writeStatus}
    </View>
  );
};

const styles = StyleSheet.create({
  thread: {
    direction: 'rtl',
    width: '100%',
    marginTop: 0,
    gap: 24,
  },
  report: {gap: 16},
  discussionBody: {
    flex: 1,
    backgroundColor: Palette.canvas,
    paddingHorizontal: 12,
  },
  discussionToggle: {
    ...rtlRowStyle,
    alignSelf: 'flex-start',
    gap: 8,
    minHeight: 48,
    paddingHorizontal: 16,
    paddingVertical: 10,
    alignItems: 'center',
    justifyContent: 'center',
    borderRadius: 12,
    backgroundColor: Palette.surface,
  },
  messageBlock: {alignSelf: 'stretch', gap: 10},
  state: {
    ...textDirection,
    color: Palette.textMuted,
    fontFamily: Fonts.regular,
    fontSize: 12,
    lineHeight: 20,
    flexShrink: 1,
  },
  pendingState: {...rtlRowStyle, gap: 8, alignItems: 'center'},
  retryAction: {
    minHeight: 48,
    minWidth: 48,
    justifyContent: 'center',
    alignSelf: 'flex-start',
  },
  retry: {
    ...textDirection,
    color: Palette.text,
    fontFamily: Fonts.semiBold,
    fontSize: 12,
    lineHeight: 20,
  },
  messageAttachments: {gap: 8},
  messageAttachment: {
    minHeight: 48,
    minWidth: 48,
    justifyContent: 'center',
    borderRadius: 10,
    paddingHorizontal: 12,
    paddingVertical: 8,
    backgroundColor: Palette.surfaceRaised,
  },
  messageAttachmentName: {
    ...textDirection,
    color: Palette.text,
    fontFamily: Fonts.regular,
    fontSize: 12,
    lineHeight: 20,
  },
  reportGate: {gap: 8},
  gateAction: {
    minHeight: 48,
    minWidth: 48,
    justifyContent: 'center',
    alignSelf: 'flex-start',
  },
  gateActionText: {
    ...textDirection,
    color: Palette.text,
    fontFamily: Fonts.semiBold,
    fontSize: 14,
    lineHeight: 24,
  },
  error: {
    ...textDirection,
    color: Palette.danger,
    fontFamily: Fonts.regular,
    fontSize: 12,
    lineHeight: 20,
  },
});

export default ProjectFeedbackPanel;
