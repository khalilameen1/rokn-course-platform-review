import React, {useEffect, useState} from 'react';
import {
  ActivityIndicator,
  Alert,
  Pressable,
  StyleSheet,
  Text,
  TextInput,
  View,
} from 'react-native';
import {RasterImage as Image} from '../../ui/RasterImage';
import Svg, {Path} from 'react-native-svg';
import {
  Palette,
  Type,
  rtlRowStyle,
  textDirection,
} from '../../../constants/designSystem';
import {Fonts} from '../../../constants/styleConstants';
import {openProjectInputAttachment} from '../courseLearningApi';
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

// Decorative marks stay inside labelled 48dp targets; all content still uses
// the OS font scale and the composer keeps its full-width, wrapping layout.
const AttachmentActionIcon = ({remove = false}: {remove?: boolean}) => (
  <View
    accessibilityElementsHidden
    importantForAccessibility="no-hide-descendants">
    <Svg width={22} height={22} viewBox="0 0 24 24">
      <Path
        d={remove ? 'm6 6 12 12M18 6 6 18' : 'M12 4v16M4 12h16'}
        stroke={Palette.text}
        strokeWidth={1.8}
        strokeLinecap="round"
        fill="none"
      />
    </Svg>
  </View>
);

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

const FeedbackMessage = ({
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
    <View
      style={[
        styles.messageBlock,
        !report && message.role === 'user' && styles.bubbleUser,
      ]}>
      {!report && message.role === 'assistant' && (
        <Text style={styles.senderLabel}>ركن</Text>
      )}
      {!!message.text && (
        <Text selectable={false} style={styles.message}>
          {formatAuthoredDisplayText(message.text)}
        </Text>
      )}
      {canCopy && (
        <View
          style={{
            ...rtlRowStyle,
            alignItems: 'center',
            gap: 4,
            flexWrap: 'wrap',
          }}>
          {canCopy && (
            <CopyButton
              value={copyValue}
              accessibilityLabel={report ? 'نسخ تقرير المشروع' : 'نسخ الرسالة'}
            />
          )}
          {message.role === 'assistant' &&
            copyValue &&
            message.status === 'completed' && (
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
  useEffect(() => setDiscussionOpen(false), [projectId, thread.id]);
  // The server retains the initial report at the head of the ordered thread,
  // even when older follow-ups fall outside its history window.
  const report =
    thread.messages[0]?.role === 'assistant' ? thread.messages[0] : undefined;
  const conversation = report ? thread.messages.slice(1) : thread.messages;
  const hasPendingAssistant = thread.messages.some(
    message =>
      message.role === 'assistant' &&
      ['queued', 'sent', 'streaming'].includes(message.status),
  );
  const quotaExhausted =
    feedbackLevel === 'enhanced' &&
    thread.status === 'ready' &&
    thread.canReply &&
    thread.transcriptIncluded !== false &&
    (thread.replyLimitReached === true || thread.remainingMessages <= 0);
  return (
    <View style={styles.thread}>
      <View style={styles.report}>
        {report && (
          <FeedbackMessage
            report
            message={report}
            projectId={projectId}
            sending={sending}
            threadId={thread.id}
            onRetry={onRetryMessage}
          />
        )}
      </View>

      {!!readError && onRetryRead && (
        <ProjectFeedbackReadRecovery
          error={readError}
          retrying={readRetrying}
          onRetry={onRetryRead}
        />
      )}

      <Pressable
        accessibilityRole="button"
        accessibilityLabel={discussionOpen ? 'إغلاق المناقشة' : 'هل لديك سؤال؟'}
        accessibilityState={{expanded: discussionOpen}}
        style={styles.discussionToggle}
        onPress={() => {
          if (
            !discussionOpen &&
            feedbackLevel === 'report' &&
            !conversation.length
          ) {
            onRequestDiscussionUpgrade?.();
            return;
          }
          setDiscussionOpen(value => !value);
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
        <Text style={styles.gateActionText}>
          {discussionOpen ? 'إغلاق المناقشة' : 'هل لديك سؤال؟'}
        </Text>
      </Pressable>

      {discussionOpen && (
        <View style={styles.discussionBody}>
          {(canReply || conversation.length > 0) && (
            <View style={styles.conversation}>
              {conversation.map(message => (
                <FeedbackMessage
                  key={message.id}
                  message={message}
                  projectId={projectId}
                  sending={sending}
                  threadId={thread.id}
                  onRetry={onRetryMessage}
                />
              ))}
            </View>
          )}

          {pending && !hasPendingAssistant && (
            <View accessibilityLiveRegion="polite" style={styles.pendingState}>
              <ActivityIndicator color={Palette.textMuted} size="small" />
              <Text style={styles.state}>جارٍ تجهيز الرد</Text>
            </View>
          )}

          {attachments.length > 0 && (
            <View style={styles.attachmentList}>
              {attachments.map(file => (
                <View key={file.uploadId} style={styles.attachmentChip}>
                  {file.type.startsWith('image/') && !!file.uri && (
                    <Image
                      progressiveRenderingEnabled
                      resizeMethod="resize"
                      source={{uri: file.uri}}
                      style={styles.attachmentPreview}
                    />
                  )}
                  <Text numberOfLines={1} style={styles.attachmentName}>
                    {file.name}
                  </Text>
                  <Pressable
                    accessibilityLabel={`إزالة ${file.name}`}
                    accessibilityRole="button"
                    disabled={sending}
                    style={styles.removeAction}
                    onPress={() => onRemoveAttachment(file)}>
                    <AttachmentActionIcon remove />
                  </Pressable>
                </View>
              ))}
            </View>
          )}

          {canReply &&
            !quotaExhausted &&
            thread.remainingMessages > 0 &&
            !pending && (
              <View style={styles.composer}>
                <TextInput
                  accessibilityLabel="استفسارك عن تقرير المشروع"
                  multiline
                  editable={!sending}
                  value={draft}
                  onChangeText={onChangeDraft}
                  placeholder="اسأل عن مشروعك"
                  placeholderTextColor="rgba(255,255,255,.38)"
                  style={styles.input}
                />
                <View style={styles.composerActions}>
                  {thread.attachmentsEnabled && (
                    <Pressable
                      accessibilityRole="button"
                      accessibilityLabel="إضافة مرفق"
                      disabled={
                        sending ||
                        attachments.length >= (thread.attachmentMaxFiles || 0)
                      }
                      style={styles.attach}
                      onPress={onPickAttachments}>
                      <AttachmentActionIcon />
                    </Pressable>
                  )}
                  <Pressable
                    accessibilityRole="button"
                    accessibilityLabel="إرسال الاستفسار"
                    accessibilityState={{busy: sending}}
                    disabled={
                      (!normalizedDraft && attachments.length === 0) || sending
                    }
                    onPress={onSend}
                    style={[
                      styles.send,
                      ((!normalizedDraft && attachments.length === 0) ||
                        sending) &&
                        styles.disabled,
                    ]}>
                    {sending ? (
                      <ActivityIndicator color={Palette.text} size="small" />
                    ) : (
                      <Text style={styles.sendText}>إرسال</Text>
                    )}
                  </Pressable>
                </View>
              </View>
            )}

          {!canReply && feedbackLevel === 'report' && (
            <View style={styles.reportGate}>
              <Pressable
                accessibilityRole="button"
                accessibilityLabel="ترقية الاشتراك للمناقشة"
                onPress={() => onRequestDiscussionUpgrade?.(false)}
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
                onUpgrade={() => onRequestDiscussionUpgrade?.(true)}
              />
            )}
          {(readRetrying || readHydrating) && !readError && (
            <View accessibilityLiveRegion="polite" style={styles.pendingState}>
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
        </View>
      )}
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
  discussionBody: {gap: 20},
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
  conversation: {
    gap: 24,
    paddingTop: 24,
    borderTopWidth: StyleSheet.hairlineWidth,
    borderTopColor: Palette.lineSoft,
  },
  title: {
    ...textDirection,
    color: Palette.text,
    fontFamily: Fonts.bold,
    fontSize: 18,
    lineHeight: 28,
  },
  conversationTitle: {
    ...textDirection,
    color: Palette.text,
    fontFamily: Fonts.semiBold,
    fontSize: 15,
    lineHeight: 24,
  },
  messageBlock: {alignSelf: 'stretch', gap: 10},
  senderLabel: {...Type.caption, ...textDirection, color: Palette.textMuted},
  bubbleUser: {
    alignSelf: 'flex-start',
    maxWidth: '90%',
    backgroundColor: Palette.surfaceRaised,
    borderRadius: 16,
    borderBottomStartRadius: 5,
    padding: 16,
  },
  message: {
    ...textDirection,
    color: Palette.text,
    fontFamily: Fonts.regular,
    fontSize: 15,
    lineHeight: 27,
  },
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
  attachmentList: {gap: 8},
  attachmentChip: {
    ...rtlRowStyle,
    alignItems: 'center',
    gap: 8,
    borderRadius: 12,
    paddingHorizontal: 10,
    paddingVertical: 7,
    backgroundColor: Palette.surfaceRaised,
  },
  attachmentName: {
    ...textDirection,
    flex: 1,
    minWidth: 0,
    color: Palette.text,
    fontFamily: Fonts.regular,
    fontSize: 12,
    lineHeight: 20,
  },
  removeAction: {
    minWidth: 48,
    minHeight: 48,
    alignItems: 'center',
    justifyContent: 'center',
  },
  attachmentPreview: {width: 34, height: 34, borderRadius: 8},
  attach: {
    minWidth: 48,
    minHeight: 48,
    borderRadius: 14,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: Palette.surfaceRaised,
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
  composer: {
    gap: 12,
    paddingTop: 20,
    borderTopWidth: StyleSheet.hairlineWidth,
    borderTopColor: Palette.lineSoft,
  },
  composerActions: {
    ...rtlRowStyle,
    gap: 12,
    alignItems: 'center',
    justifyContent: 'flex-end',
    flexWrap: 'wrap',
  },
  input: {
    ...textDirection,
    width: '100%',
    minHeight: 72,
    maxHeight: 160,
    borderRadius: 14,
    paddingHorizontal: 12,
    paddingVertical: 10,
    color: Palette.text,
    fontFamily: Fonts.regular,
    fontSize: 15,
    lineHeight: 24,
    textAlignVertical: 'top',
    backgroundColor: Palette.surface,
  },
  send: {
    minWidth: 88,
    minHeight: 48,
    paddingHorizontal: 20,
    paddingVertical: 12,
    borderRadius: 14,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: Palette.surfaceRaised,
  },
  sendText: {
    ...textDirection,
    textAlign: 'center',
    color: Palette.text,
    fontFamily: Fonts.semiBold,
    fontSize: 14,
    lineHeight: 24,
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
  disabled: {opacity: 0.38},
  error: {
    ...textDirection,
    color: Palette.danger,
    fontFamily: Fonts.regular,
    fontSize: 12,
    lineHeight: 20,
  },
});

export default ProjectFeedbackPanel;
