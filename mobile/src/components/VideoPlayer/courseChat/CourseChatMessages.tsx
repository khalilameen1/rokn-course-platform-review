import React, {memo, useEffect, useRef, useState} from 'react';
import {ActivityIndicator, Animated, Pressable, Text, View} from 'react-native';
import Svg, {Path} from 'react-native-svg';
import {useReducedMotion} from '../../../hooks/useReducedMotion';
import {cleanUnicodeText} from '../../../utils/unicodeText';
import {CopyButton} from '../../ui/CopyButton';
import {AiResponseReportButton} from '../../ui/AiResponseReportButton';
import type {ChatMessage, ChatAttachmentDraft} from '../types';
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

export const CourseChatMessages = memo(function MessageHistory({
  messages,
  assistantPresence,
  courseId,
  onLeaveChat,
  onOpenAttachment,
  onRetry,
  sending,
}: {
  messages: ChatMessage[];
  assistantPresence: AssistantPresence;
  courseId: string;
  onLeaveChat?: () => void;
  onOpenAttachment: (file: ChatAttachmentDraft) => void;
  onRetry: (clientRequestId: string) => void;
  sending: boolean;
}) {
  const [actionId, actions] = useState<string | null>(null);
  return (
    <>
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
                alignSelf: message.role === 'user' ? 'flex-start' : 'flex-end',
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
                {courseChatTurnIsActuallyStreaming(message.deliveryStatus) && (
                  <WorkingIndicator />
                )}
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
    </>
  );
});
