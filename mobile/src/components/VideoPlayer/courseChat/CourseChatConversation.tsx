import React, {useRef} from 'react';
import type {RefObject} from 'react';
import {Pressable, ScrollView, Text, TextInput, View} from 'react-native';
import {RasterImage as Image} from '../../ui/RasterImage';
import Svg, {Path} from 'react-native-svg';
import {cleanUnicodeText} from '../../../utils/unicodeText';
import type {ChatAttachmentDraft, ChatMessage} from '../types';
import {CourseChatMessages} from './CourseChatMessages';
import {courseChatStyles as styles} from './styles';
import type {AssistantPresence} from './conversation';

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
        <CourseChatMessages
          messages={messages}
          assistantPresence={assistantPresence}
          courseId={courseId}
          onLeaveChat={onLeaveChat}
          onOpenAttachment={onOpenAttachment}
          onRetry={onRetry}
          sending={sending}
        />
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
