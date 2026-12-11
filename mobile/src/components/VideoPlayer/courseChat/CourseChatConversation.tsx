import React, {useMemo} from 'react';
import {ActivityIndicator, Pressable, Text, View} from 'react-native';
import {CoachConversation} from '../../ui/CoachConversation';
import {cleanUnicodeText} from '../../../utils/unicodeText';
import {
  courseChatTurnHasRetryAction,
  courseChatTurnShowsActivity,
} from './policy';
import type {ChatAttachmentDraft, ChatMessage} from '../types';
import type {AssistantPresence} from './conversation';
import {courseChatStyles as styles} from './styles';

export const CourseChatConversation = ({
  answerPending,
  attachmentLimit,
  attachments,
  attachmentsEnabled,
  bottomInset,
  hasSendableInput,
  input,
  composerLocked = false,
  inputMaxHeight = 110,
  messages,
  onInputChange,
  onOpenAttachment,
  onPickAttachments,
  onRemoveAttachment,
  onRetry,
  onSend,
  onStop,
  sending,
}: {
  answerPending: boolean;
  assistantPresence: AssistantPresence;
  attachmentLimit: number;
  attachments: ChatAttachmentDraft[];
  attachmentsEnabled: boolean;
  bottomInset: number;
  hasSendableInput: boolean;
  input: string;
  composerLocked?: boolean;
  inputMaxHeight?: number;
  messages: ChatMessage[];
  onInputChange: (text: string) => void;
  onOpenAttachment: (file: ChatAttachmentDraft) => void;
  onPickAttachments: () => void;
  onRemoveAttachment: (file: ChatAttachmentDraft) => void;
  onRetry: (clientRequestId: string) => void;
  onSend: () => void;
  onStop: () => void;
  sending: boolean;
}) => {
  const rows = useMemo(
    () =>
      messages
        .filter(item => !item.id.startsWith('welcome-'))
        .map(item => ({
          _id: item.id,
          user: {_id: item.role},
          createdAt: item.createdAt,
          text: cleanUnicodeText(item.text),
          streaming: item.deliveryStatus === 'streaming',
          source: item,
        })),
    [messages],
  );
  return (
    <View style={{flex: 1}}>
      <CoachConversation
        messages={rows}
        draft={input}
        onChange={onInputChange}
        placeholder="رسالة"
        inputLabel="اكتب سؤالك عن الكورس"
        sendLabel="إرسال"
        attachLabel="إضافة صورة أو ملف"
        emptyText="إيه اللي وقف معاك في الشرح؟"
        editable={!composerLocked}
        canSend={hasSendableInput && !sending}
        onSend={onSend}
        onStop={
          answerPending && !rows.some(row => row.streaming) ? onStop : undefined
        }
        onAttach={
          attachmentsEnabled && attachmentLimit > 0
            ? onPickAttachments
            : undefined
        }
        canAttach={!sending && attachments.length < attachmentLimit}
        attachments={attachments}
        onRemove={onRemoveAttachment}
        inputMaxHeight={inputMaxHeight}
        bottomInset={bottomInset}
        removingDisabled={sending}
        submitOnReturn
        onCopy={m =>
          m.role === 'assistant' &&
          !courseChatTurnShowsActivity(m.deliveryStatus) &&
          m.deliveryStatus !== 'cancelled' &&
          m.deliveryStatus !== 'failed'
        }
        extra={(m, text) => (
          <>
            {m.attachments?.map(file => (
              <Pressable
                accessibilityRole="button"
                key={file.uploadId || file.serverId}
                accessibilityLabel={`فتح ${file.name}`}
                disabled={!file.serverId && !file.downloadUrl}
                style={styles.messageAttachmentAction}
                onPress={() => onOpenAttachment(file)}>
                <Text style={styles.messageAttachment}>{file.name}</Text>
              </Pressable>
            ))}
            {courseChatTurnShowsActivity(m.deliveryStatus) && !text && (
              <ActivityIndicator accessibilityLabel="جارٍ تجهيز الرد" />
            )}
            {m.role === 'assistant' &&
            m.clientRequestId &&
            courseChatTurnHasRetryAction(
              m.deliveryStatus,
              m.errorCode,
              m.canRetry,
            ) ? (
              <Pressable
                accessibilityRole="button"
                disabled={sending}
                style={styles.retryAction}
                onPress={() => onRetry(m.clientRequestId!)}>
                <Text style={styles.retryText}>
                  {[
                    'chat_answer_in_progress',
                    'interrupted_turn',
                    'client_timeout',
                  ].includes(m.errorCode || '')
                    ? 'استعد الرد'
                    : 'إعادة المحاولة'}
                </Text>
              </Pressable>
            ) : null}
          </>
        )}
      />
    </View>
  );
};
