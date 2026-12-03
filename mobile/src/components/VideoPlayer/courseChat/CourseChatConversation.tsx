import React, {useEffect, useRef} from 'react';
import type {RefObject} from 'react';
import {
  ActivityIndicator,
  Animated,
  Pressable,
  ScrollView,
  Text,
  TextInput,
  View,
} from 'react-native';
import {RasterImage as Image} from '../../ui/RasterImage';
import Svg, {Path} from 'react-native-svg';
import {useReducedMotion} from '../../../hooks/useReducedMotion';
import {cleanUnicodeText} from '../../../utils/unicodeText';
import {CopyButton} from '../../ui/CopyButton';
import {AiResponseReportButton} from '../../ui/AiResponseReportButton';
import type {ChatAttachmentDraft, ChatMessage} from '../types';
import {
  courseChatTurnHasRetryAction,
  courseChatTurnIsActuallyStreaming,
  courseChatTurnShowsActivity,
} from './policy';
import {courseChatStyles as styles} from './styles';
import type {AssistantPresence} from './conversation';
import {learnerCopy} from '../../../constants/learnerCopy';

const canCopyMessage = (message: ChatMessage): boolean =>
  message.role === 'assistant' &&
  Boolean(cleanUnicodeText(message.text)) &&
  !message.id.startsWith('welcome-') &&
  !courseChatTurnShowsActivity(message.deliveryStatus);

// These are decorative controls, not text: keep glyph geometry stable while
// their labelled buttons and the surrounding learner text remain accessible.
const AttachmentActionIcon = ({remove = false}: {remove?: boolean}) => (
  <View
    accessibilityElementsHidden
    importantForAccessibility="no-hide-descendants">
    <Svg width={remove ? 20 : 24} height={remove ? 20 : 24} viewBox="0 0 24 24">
      <Path
        d={remove ? 'm6 6 12 12M18 6 6 18' : 'M12 4v16M4 12h16'}
        stroke="#FFFFFF"
        strokeWidth={1.8}
        strokeLinecap="round"
        fill="none"
      />
    </Svg>
  </View>
);

const WorkingIndicator = () => {
  const dots = useRef([
    new Animated.Value(0.32),
    new Animated.Value(0.32),
    new Animated.Value(0.32),
  ]).current;
  const reduceMotion = useReducedMotion();

  useEffect(() => {
    if (reduceMotion) return undefined;
    const animation = Animated.loop(
      Animated.stagger(
        140,
        dots.map(dot =>
          Animated.sequence([
            Animated.timing(dot, {
              toValue: 1,
              duration: 280,
              useNativeDriver: true,
            }),
            Animated.timing(dot, {
              toValue: 0.32,
              duration: 280,
              useNativeDriver: true,
            }),
          ]),
        ),
      ),
    );
    animation.start();
    return () => animation.stop();
  }, [dots, reduceMotion]);

  return (
    <View
      accessible
      accessibilityLiveRegion="polite"
      accessibilityRole="text"
      accessibilityLabel="ركن يكتب الآن"
      style={styles.workingIndicator}>
      {dots.map((opacity, index) => (
        <Animated.View
          key={index}
          style={[styles.workingDot, {opacity: reduceMotion ? 0.72 : opacity}]}
        />
      ))}
    </View>
  );
};

export const CourseChatConversation = ({
  courseId,
  answerPending,
  assistantPresence,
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
  onLeaveChat,
  onPickAttachments,
  onRemoveAttachment,
  onRetry,
  onSend,
  onStop,
  scrollRef,
  sending,
}: {
  courseId: string;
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
  onLeaveChat?: () => void;
  onOpenAttachment: (file: ChatAttachmentDraft) => void;
  onPickAttachments: () => void;
  onRemoveAttachment: (file: ChatAttachmentDraft) => void;
  onRetry: (clientRequestId: string) => void;
  onSend: () => void;
  onStop: () => void;
  scrollRef: RefObject<ScrollView | null>;
  sending: boolean;
}) => {
  const [actionId, actions] = React.useState<string | null>(null);
  const stickToEndRef = useRef(true);

  return (
    <>
      <ScrollView
        accessibilityLabel="محادثة استفسارات الكورس"
        ref={scrollRef}
        style={styles.messages}
        contentContainerStyle={[
          styles.messagesContent,
          {gap: 10, paddingHorizontal: 12, paddingVertical: 16},
        ]}
        keyboardShouldPersistTaps="always"
        showsVerticalScrollIndicator={false}
        scrollEventThrottle={32}
        onScroll={event => {
          const {contentOffset, contentSize, layoutMeasurement} =
            event.nativeEvent;
          stickToEndRef.current =
            contentOffset.y + layoutMeasurement.height >=
            contentSize.height - 48;
        }}
        onContentSizeChange={() => {
          if (stickToEndRef.current) {
            scrollRef.current?.scrollToEnd({animated: false});
          }
        }}
        onLayout={() => {
          if (stickToEndRef.current) {
            scrollRef.current?.scrollToEnd({animated: false});
          }
        }}>
        {messages.length === 1 && messages[0].id.startsWith('welcome-') && (
          <Text
            style={[
              styles.bubbleText,
              {textAlign: 'center', marginVertical: 24},
            ]}>
            إيه اللي وقف معاك في الشرح؟
          </Text>
        )}
        {messages
          .filter(message => !message.id.startsWith('welcome-'))
          .map(message => (
            <View
              key={message.id}
              style={[
                styles.bubble,
                message.role === 'user'
                  ? styles.userBubble
                  : styles.assistantBubble,
                {
                  alignSelf:
                    message.role === 'user' ? 'flex-start' : 'flex-end',
                  maxWidth: '85%',
                  backgroundColor:
                    message.role === 'user' ? '#193c62' : '#232d35',
                  paddingVertical: 8,
                  paddingHorizontal: 12,
                  minHeight: 38,
                  borderRadius: 12,
                  ...(message.role === 'user'
                    ? {borderTopRightRadius: 3}
                    : {borderTopLeftRadius: 3}),
                },
              ]}>
              {courseChatTurnShowsActivity(message.deliveryStatus) &&
              !cleanUnicodeText(message.text) ? (
                assistantPresence === 'working' ? (
                  <WorkingIndicator />
                ) : (
                  <ActivityIndicator color="#FFFFFF" size="small" />
                )
              ) : (
                <>
                  {message.role === 'assistant' &&
                    ['interrupted', 'failed'].includes(
                      message.deliveryStatus ?? '',
                    ) && (
                      <View
                        accessible={false}
                        style={{alignSelf: 'flex-start', marginBottom: 6}}>
                        <Svg width={21} height={21} viewBox="0 0 24 24">
                          <Path
                            d="M12 4 2.5 20h19L12 4z M12 9v5 M12 16v1"
                            stroke="#EBC28B"
                            strokeWidth={1.7}
                            strokeLinejoin="round"
                            strokeLinecap="round"
                            fill="none"
                          />
                        </Svg>
                      </View>
                    )}
                  <Text
                    selectable={false}
                    onLongPress={() =>
                      message.role === 'assistant' && actions(message.id)
                    }
                    style={[styles.bubbleText, {lineHeight: 25, fontSize: 15}]}>
                    {cleanUnicodeText(message.text)}
                  </Text>
                  {courseChatTurnIsActuallyStreaming(
                    message.deliveryStatus,
                  ) && <WorkingIndicator />}
                  {message.attachments?.map(file => (
                    <Pressable
                      accessibilityRole="button"
                      accessibilityLabel={`فتح ${cleanUnicodeText(
                        file.name,
                        false,
                      )}`}
                      key={file.serverId || file.uploadId}
                      disabled={!file.serverId && !file.downloadUrl}
                      style={styles.messageAttachmentAction}
                      onPress={() => onOpenAttachment(file)}>
                      <Text numberOfLines={2} style={styles.messageAttachment}>
                        {cleanUnicodeText(file.name, false)}
                      </Text>
                    </Pressable>
                  ))}
                  {message.role === 'assistant' &&
                    message.deliveryStatus === 'completed' &&
                    !!cleanUnicodeText(message.text) && (
                      <Pressable
                        accessibilityRole="button"
                        accessibilityLabel="إجراءات الرد"
                        accessibilityState={{expanded: actionId === message.id}}
                        onPress={() =>
                          actions(actionId === message.id ? null : message.id)
                        }
                        style={{
                          alignSelf: 'flex-end',
                          width: 44,
                          minHeight: 32,
                          alignItems: 'center',
                          justifyContent: 'center',
                        }}>
                        <Svg width={20} height={18} viewBox="0 0 24 20">
                          <Path
                            d="M5 10h.2m6.8 0h.2m6.8 0h.2"
                            fill="none"
                            stroke="#acb6bd"
                            strokeWidth={3}
                            strokeLinecap="round"
                          />
                        </Svg>
                      </Pressable>
                    )}
                  {(actionId === message.id ||
                    message.deliveryStatus !== 'completed') && (
                    <View
                      style={{
                        direction: 'rtl',
                        flexDirection: 'row',
                        alignItems: 'center',
                        flexWrap: 'wrap',
                      }}>
                      {canCopyMessage(message) &&
                        !['failed', 'cancelled'].includes(
                          message.deliveryStatus ?? '',
                        ) && (
                          <CopyButton
                            accessibilityLabel="نسخ الرسالة"
                            value={cleanUnicodeText(message.text)}
                          />
                        )}
                      {message.role === 'assistant' &&
                        message.clientRequestId &&
                        message.deliveryStatus === 'completed' &&
                        cleanUnicodeText(message.text) && (
                          <AiResponseReportButton
                            beforeFollow={onLeaveChat}
                            target={{
                              scope: 'course_chat',
                              course_id: courseId,
                              client_request_id: message.clientRequestId,
                            }}
                          />
                        )}
                    </View>
                  )}
                  {message.role === 'assistant' &&
                    message.clientRequestId &&
                    courseChatTurnHasRetryAction(
                      message.deliveryStatus,
                      message.errorCode,
                      message.canRetry,
                    ) && (
                      <Pressable
                        accessibilityRole="button"
                        disabled={sending}
                        style={[
                          styles.retryAction,
                          {
                            paddingHorizontal: 14,
                            borderRadius: 12,
                            backgroundColor: '#1a2331',
                            alignItems: 'center',
                          },
                        ]}
                        onPress={() => onRetry(message.clientRequestId!)}>
                        <Text style={styles.retryText}>
                          {[
                            'chat_answer_in_progress',
                            'client_timeout',
                            'interrupted_turn',
                          ].includes(message.errorCode || '')
                            ? 'استعد الرد'
                            : learnerCopy.retry}
                        </Text>
                      </Pressable>
                    )}
                </>
              )}
            </View>
          ))}
        {attachments.length > 0 && (
          <ScrollView
            horizontal
            keyboardShouldPersistTaps="always"
            style={styles.attachmentStrip}
            showsHorizontalScrollIndicator={false}>
            {attachments.map(file => (
              <View key={file.uploadId} style={styles.attachmentChip}>
                {file.type.startsWith('image/') && file.uri !== '' && (
                  <Image
                    source={{uri: file.uri}}
                    style={styles.attachmentPreview}
                  />
                )}
                <Text numberOfLines={1} style={styles.attachmentName}>
                  {cleanUnicodeText(file.name, false)}
                </Text>
                <Pressable
                  accessibilityRole="button"
                  accessibilityLabel={`حذف ${file.name}`}
                  accessibilityState={{disabled: sending}}
                  disabled={sending}
                  style={styles.attachmentRemoveButton}
                  onPress={() => onRemoveAttachment(file)}>
                  <AttachmentActionIcon remove />
                </Pressable>
              </View>
            ))}
          </ScrollView>
        )}
      </ScrollView>
      <View
        style={[
          styles.composer,
          {
            backgroundColor: '#10161b',
            borderTopWidth: 0,
            gap: 6,
            minHeight: 66,
            alignItems: 'center',
          },
          {paddingBottom: Math.max(10, bottomInset + 6)},
        ]}>
        <View
          style={{
            flex: 1,
            minHeight: 48,
            borderRadius: 26,
            flexDirection: 'row',
            direction: 'rtl',
            alignItems: 'center',
            backgroundColor: '#242e37',
            overflow: 'hidden',
          }}>
          <TextInput
            accessibilityLabel="اكتب سؤالك عن الكورس"
            value={input}
            editable={!composerLocked}
            onChangeText={onInputChange}
            placeholder="رسالة"
            placeholderTextColor="rgba(255,255,255,.42)"
            multiline
            style={[
              styles.input,
              {maxHeight: inputMaxHeight, backgroundColor: 'transparent'},
            ]}
            onSubmitEditing={onSend}
            blurOnSubmit={false}
          />
          {attachmentsEnabled && attachmentLimit > 0 && (
            <Pressable
              accessibilityRole="button"
              accessibilityLabel="إضافة صورة أو ملف"
              disabled={sending || attachments.length >= attachmentLimit}
              style={[
                styles.attachButton,
                {backgroundColor: 'transparent', borderRadius: 24},
              ]}
              onPress={onPickAttachments}>
              <Svg width={22} height={22} viewBox="0 0 24 24">
                <Path
                  d="m9 14 6.5-6.5a2 2 0 0 1 2.8 2.8l-8 8a4 4 0 0 1-5.7-5.7l9-9"
                  fill="none"
                  stroke="#adb9c0"
                  strokeWidth={1.8}
                  strokeLinecap="round"
                />
              </Svg>
            </Pressable>
          )}
        </View>
        {answerPending ? (
          <Pressable
            accessibilityRole="button"
            accessibilityLabel="إيقاف الرد"
            onPress={onStop}
            style={[
              styles.sendButton,
              {borderRadius: 24, backgroundColor: '#356adb'},
            ]}>
            <View
              style={{
                width: 14,
                height: 14,
                borderRadius: 3,
                backgroundColor: '#fff',
              }}
            />
          </Pressable>
        ) : (
          <Pressable
            accessibilityRole="button"
            accessibilityLabel="إرسال"
            accessibilityState={{
              busy: sending,
              disabled: !hasSendableInput || sending || answerPending,
            }}
            disabled={!hasSendableInput || sending || answerPending}
            style={[
              styles.sendButton,
              {borderRadius: 24, backgroundColor: '#356adb'},
              (!hasSendableInput || sending || answerPending) &&
                styles.sendButtonDisabled,
            ]}
            onPress={onSend}>
            <Svg width={22} height={22} viewBox="0 0 24 24">
              <Path d="M21 3 2 12l19 9-3-8-10-1 10-1z" fill="#fff" />
            </Svg>
          </Pressable>
        )}
      </View>
    </>
  );
};
