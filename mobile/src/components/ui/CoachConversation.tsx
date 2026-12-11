import React, {useMemo} from 'react';
import {Alert, Pressable, ScrollView, Text, View} from 'react-native';
import {LinkifyIt} from 'linkify-it';
import Clipboard from '@react-native-clipboard/clipboard';
import {
  Chat,
  Composer,
  InputToolbar,
  Send,
  LinkParser,
  type IMessage,
} from '@kesha-antonov/react-native-chat';
import Copy from 'lucide-react-native/icons/copy';
import Paperclip from 'lucide-react-native/icons/paperclip';
import Square from 'lucide-react-native/icons/square';
import X from 'lucide-react-native/icons/x';
import {RasterImage} from './RasterImage';
import {Palette, textDirection} from '../../constants/designSystem';
import {Fonts} from '../../constants/styleConstants';
import {openExternalUrlOnce} from '../../services/systemActions';
import type {ChatAttachmentDraft} from '../VideoPlayer/types';
import {courseChatStyles as styles} from '../VideoPlayer/courseChat/styles';

const student = {_id: 'user'};
const theme = {
  sendButton: {size: 48},
  colors: {
    background: Palette.canvas,
    accent: '#76a6ff',
    incomingBubble: '#232d35',
    outgoingBubble: '#193c62',
    inputBarBackground: Palette.canvas,
  },
};
const hidden = () => null;

const webLinks = new LinkifyIt();

function linkActions(candidate: string) {
  const url = webLinks.matchAtStart(candidate)?.url ?? '';
  if (!/^https?:\/\//i.test(url)) return;
  Alert.alert('الرابط', url, [
    {
      text: 'فتح الرابط',
      onPress: () => {
        void openExternalUrlOnce(url).catch(() =>
          Alert.alert('تعذّر فتح الرابط'),
        );
      },
    },
    {text: 'نسخ الرابط', onPress: () => Clipboard.setString(url)},
    {text: 'إلغاء', style: 'cancel'},
  ]);
}

export function CoachReportText({text}: {text: string}) {
  return (
    <LinkParser
      text={text}
      email={false}
      phone={false}
      onPress={linkActions}
      stripPrefix={false}
      textStyle={[styles.bubbleText, {fontSize: 15}]}
      linkStyle={{color: theme.colors.accent, textDecorationLine: 'underline'}}
    />
  );
}

export type CoachMessage<T> = IMessage & {source: T};
type Props<T> = {
  messages: CoachMessage<T>[];
  extra: (item: T, text: string) => React.ReactNode;
  onCopy: (item: T) => boolean;
  placeholder: string;
  inputLabel: string;
  sendLabel: string;
  attachLabel: string;
  emptyText?: string;
  draft: string;
  onChange: (value: string) => void;
  editable: boolean;
  canSend: boolean;
  onSend: () => void;
  onStop?: () => void;
  attachments: ChatAttachmentDraft[];
  onAttach?: () => void;
  canAttach: boolean;
  onRemove: (file: ChatAttachmentDraft) => void;
  showComposer?: boolean;
  inputMaxHeight?: number;
  submitOnReturn?: boolean;
  bottomInset?: number;
  removingDisabled?: boolean;
};

export function CoachConversation<T>(props: Props<T>) {
  const {messages, extra, onCopy, onSend, onStop} = props;
  const newestFirst = useMemo(() => [...messages].reverse(), [messages]);
  return (
    <Chat<CoachMessage<T>>
      messages={newestFirst}
      user={student}
      locale="ar"
      forceRTL
      colorScheme="dark"
      darkTheme={theme}
      enableKeyboardProvider={false}
      keyboardAvoidingViewProps={{enabled: false}}
      listProps={{
        keyboardShouldPersistTaps: 'always',
        accessibilityLabel: 'رسائل المحادثة',
      }}
      renderAvatar={null}
      renderDay={hidden}
      renderTime={hidden}
      isDayAnimationEnabled={false}
      renderChatEmpty={() =>
        props.emptyText ? (
          <Text style={styles.emptyText}>{props.emptyText}</Text>
        ) : null
      }
      messageTextProps={{
        markdown: false,
        phone: false,
        email: false,
        customTextStyle: {fontFamily: Fonts.regular, ...textDirection},
        onPress: (_, url) => linkActions(url),
      }}
      messageActions={message =>
        message.text && onCopy(message.source)
          ? [
              {
                label: 'نسخ',
                icon: iconProps => <Copy {...iconProps} />,
                onPress: () => Clipboard.setString(message.text),
              },
            ]
          : []
      }
      isCustomViewBottom
      renderCustomView={({currentMessage}) =>
        extra(currentMessage.source, currentMessage.text)
      }
      text={props.draft}
      textInputProps={{
        accessibilityLabel: props.inputLabel,
        placeholder: props.placeholder,
        editable: props.editable,
        style: {
          maxHeight: props.inputMaxHeight ?? 160,
          fontFamily: Fonts.regular,
          ...textDirection,
        },
        ...(props.submitOnReturn
          ? {
              submitBehavior: 'submit',
              onSubmitEditing: () => {
                if (props.canSend) onSend();
              },
            }
          : {}),
      }}
      // Bind edits at the actual input. Chat also emits an empty change on its first layout.
      renderComposer={composer => (
        <Composer
          {...composer}
          textInputProps={{
            ...composer.textInputProps,
            onChangeText: props.onChange,
          }}
        />
      )}
      onSend={() => {
        if (props.canSend) onSend();
      }}
      renderInputToolbar={toolbar =>
        props.showComposer === false ? null : (
          <InputToolbar
            {...toolbar}
            containerStyle={{
              paddingBottom: Math.max(10, (props.bottomInset ?? 0) + 6),
            }}
          />
        )
      }
      renderActions={() =>
        props.onAttach ? (
          <Pressable
            accessibilityRole="button"
            accessibilityLabel={props.attachLabel}
            disabled={!props.canAttach}
            style={styles.attachmentRemoveButton}
            onPress={props.onAttach}>
            <Paperclip
              accessible={false}
              accessibilityElementsHidden
              size={22}
              color={Palette.textMuted}
            />
          </Pressable>
        ) : null
      }
      renderSend={send =>
        onStop ? (
          <Pressable
            accessibilityRole="button"
            accessibilityLabel="إيقاف الرد"
            style={styles.attachmentRemoveButton}
            onPress={onStop}>
            <Square size={18} color={Palette.text} />
          </Pressable>
        ) : (
          <Send
            isTextOptional={props.canSend}
            onSend={message => send.onSend?.(message, false)}
            sendButtonProps={{
              accessibilityLabel: props.sendLabel,
              style: styles.attachmentRemoveButton,
              accessibilityState: {
                disabled: !props.canSend,
                busy: props.removingDisabled ?? !props.editable,
              },
            }}
          />
        )
      }
      renderChatFooter={() =>
        props.attachments.length ? (
          <ScrollView
            horizontal
            keyboardShouldPersistTaps="always"
            style={styles.attachmentStrip}>
            {props.attachments.map(file => (
              <View style={styles.attachmentChip} key={file.uploadId}>
                {file.uri && file.type.startsWith('image/') ? (
                  <RasterImage
                    source={{uri: file.uri}}
                    style={styles.attachmentPreview}
                  />
                ) : null}
                <Text style={styles.attachmentName} numberOfLines={1}>
                  {file.name}
                </Text>
                <Pressable
                  accessibilityRole="button"
                  accessibilityLabel={`حذف ${file.name}`}
                  disabled={props.removingDisabled ?? !props.editable}
                  accessibilityState={{
                    disabled: props.removingDisabled ?? !props.editable,
                  }}
                  onPress={() => props.onRemove(file)}
                  style={styles.attachmentRemoveButton}>
                  <X
                    accessible={false}
                    accessibilityElementsHidden
                    size={20}
                    color={Palette.text}
                  />
                </Pressable>
              </View>
            ))}
          </ScrollView>
        ) : null
      }
    />
  );
}
