import {FEEDBACK_MESSAGE_LIMIT} from '../../services/productFeedback/contracts';
import Svg, {Path} from 'react-native-svg';
import React from 'react';
import {
  ActivityIndicator,
  Modal,
  Pressable,
  Text,
  TextInput,
  View,
} from 'react-native';
import {RasterImage as Image} from '../../components/ui/RasterImage';

import {StatusView} from '../../components/ui/PremiumUI';
import {Palette} from '../../constants/designSystem';

import type {
  FeedbackAttachment,
  ProductFeedbackArtifact,
  ProductFeedbackCase,
} from '../../services/productFeedback';
import {styles} from './styles';

const CASE_STATUS: Record<string, string> = {
  received: 'وصلنا طلبك',
  in_progress: 'قيد المراجعة',
  waiting_for_you: 'بانتظار ردك',
  resolved: 'تم الحل',
  closed: 'مغلق',
};

type Props = {
  onCompose?: () => void;
  cases: ProductFeedbackCase[];
  casesBusy: boolean;
  casesError: string;
  onChooseReplyAttachment: () => void;
  onCloseArtifact: () => void;
  onArtifactLoadError: (artifactId: string) => void;
  onOpenArtifact: (
    artifact: ProductFeedbackArtifact,
    forceRefresh?: boolean,
  ) => void;
  onRefresh: () => void;
  onLoadMore?: () => void;
  onRemoveReplyAttachment: () => void;
  onReplyChange: (value: string) => void;
  onSelectCase: (id: string) => void;
  onSendReply: () => void;
  previewArtifact?: ProductFeedbackArtifact;
  previewLoadFailed: boolean;
  previewBusy?: boolean;
  previewRequestKey?: number;
  replyAttachment?: FeedbackAttachment;
  replyAttachmentBusy?: boolean;
  replyBusy: boolean;
  replyError: string;
  replyReady?: boolean;
  replyRestoreError?: boolean;
  onRetryReplyRestore?: () => void;
  replyMessage: string;
  selectedCase?: ProductFeedbackCase;
  selectedCaseId: string;
};

export const FeedbackConversation = ({
  cases,
  onCompose,
  casesBusy,
  casesError,
  onChooseReplyAttachment,
  onCloseArtifact,
  onArtifactLoadError,
  onOpenArtifact,
  onRefresh,
  onLoadMore,
  onRemoveReplyAttachment,
  onReplyChange,
  onSelectCase,
  onSendReply,
  previewArtifact,
  previewLoadFailed,
  previewBusy = false,
  previewRequestKey,
  replyAttachment,
  replyAttachmentBusy = false,
  replyBusy,
  replyError,
  replyReady = true,
  replyRestoreError,
  onRetryReplyRestore,
  replyMessage,
  selectedCase,
  selectedCaseId,
}: Props) => (
  <>
    <View style={styles.casesCard}>
      {(selectedCase || cases.length > 0 || casesError || casesBusy) && (
        <View style={styles.casesHeader}>
          <View style={styles.casesHeadingCopy}>
            <Text accessibilityRole="header" style={styles.caseHeading}>
              {selectedCase
                ? CASE_STATUS[selectedCase.status] || 'قيد المتابعة'
                : 'طلباتك'}
            </Text>
          </View>

          <Pressable
            accessibilityLabel="تحديث الطلبات"
            accessibilityRole="button"
            disabled={casesBusy || replyBusy}
            onPress={onRefresh}
            style={styles.caseHeaderAction}>
            {casesBusy ? (
              <ActivityIndicator color={Palette.textMuted} />
            ) : (
              <Svg width={20} height={20} viewBox="0 0 24 24">
                <Path
                  d="M20 9a8 8 0 1 0 0 6M20 4v5h-5"
                  fill="none"
                  stroke={Palette.textMuted}
                  strokeWidth={1.7}
                  strokeLinecap="round"
                  strokeLinejoin="round"
                />
              </Svg>
            )}
          </Pressable>
        </View>
      )}
      {!selectedCase &&
        (casesBusy && cases.length === 0 ? (
          <Text style={styles.caseMuted}>جارٍ تحميل الطلبات</Text>
        ) : !cases.length && !casesError ? (
          <View style={{paddingVertical: 24, alignItems: 'center', gap: 8}}>
            <Text style={styles.caseMuted}>لسه مبعتّش أي طلب</Text>
            <Pressable
              accessibilityRole="button"
              onPress={onCompose}
              style={[styles.replyButton, {paddingHorizontal: 32}]}>
              <Text style={styles.submitText}>رسالة جديدة</Text>
            </Pressable>
          </View>
        ) : (
          cases.map(item => {
            const selected = item.publicId === selectedCaseId;
            return (
              <Pressable
                accessibilityLabel={`الطلب ${item.caseNumber} ${
                  CASE_STATUS[item.status] || 'قيد المتابعة'
                }`}
                accessibilityRole="button"
                disabled={replyBusy}
                key={item.publicId}
                onPress={() => onSelectCase(selected ? '' : item.publicId)}
                style={({pressed}) => [
                  styles.caseRow,
                  selected && styles.caseRowSelected,
                  pressed && styles.pressed,
                ]}>
                <View style={styles.caseCopy}>
                  <Text numberOfLines={2} style={styles.caseSubject}>
                    {item.message}
                  </Text>
                  <Text style={styles.caseNumber}>الطلب {item.caseNumber}</Text>
                </View>
                <Text
                  style={[
                    styles.caseStatus,
                    {
                      color:
                        item.status === 'waiting_for_you'
                          ? Palette.primaryTintSelected
                          : Palette.textMuted,
                    },
                  ]}>
                  {CASE_STATUS[item.status] || 'قيد المتابعة'}
                </Text>
              </Pressable>
            );
          })
        ))}
      {!selectedCase && onLoadMore && (
        <Pressable
          accessibilityRole="button"
          disabled={casesBusy}
          onPress={onLoadMore}
          style={styles.caseHeaderAction}>
          <Text style={styles.refreshCases}>طلبات أقدم</Text>
        </Pressable>
      )}
      {!!casesError && (
        <Text accessibilityRole="alert" style={styles.error}>
          {casesError}
        </Text>
      )}

      {!!selectedCase && (
        <View style={styles.timeline}>
          {selectedCase.messages.map(item => (
            <View
              key={item.publicId}
              style={[
                styles.timelineMessage,
                item.author === 'support' && styles.timelineSupport,
              ]}>
              <Text style={styles.timelineAuthor}>
                {item.author === 'support' ? 'فريق الدعم' : 'أنت'}
              </Text>
              <Text style={styles.timelineText}>{item.text}</Text>
              {item.attachments.map(file => (
                <Pressable
                  accessibilityLabel="فتح الصورة المرفقة"
                  accessibilityRole="button"
                  key={file.id}
                  onPress={() => onOpenArtifact(file)}
                  style={({pressed}) => [
                    styles.timelineAttachment,
                    pressed && styles.pressed,
                  ]}>
                  <Image
                    accessibilityIgnoresInvertColors
                    source={{uri: file.url}}
                    style={styles.timelineAttachmentImage}
                  />
                  <Text style={styles.timelineAttachmentLabel}>فتح الصورة</Text>
                </Pressable>
              ))}
            </View>
          ))}
          {!replyReady ? (
            <StatusView
              state={replyRestoreError ? 'error' : 'loading'}
              title={
                replyRestoreError
                  ? 'تعذّر استعادة مسودة الرد'
                  : 'جارٍ استعادة مسودة الرد'
              }
              actionLabel={replyRestoreError ? 'إعادة المحاولة' : undefined}
              onAction={replyRestoreError ? onRetryReplyRestore : undefined}
            />
          ) : (
            <>
              <TextInput
                accessibilityLabel="ردك"
                maxLength={FEEDBACK_MESSAGE_LIMIT}
                editable={!replyBusy}
                multiline
                onChangeText={onReplyChange}
                placeholder="اكتب ردك"
                placeholderTextColor={Palette.textFaint}
                style={styles.replyInput}
                textAlignVertical="top"
                value={replyMessage}
              />
              {replyAttachment ? (
                <View style={styles.attachmentRow}>
                  <Image
                    accessibilityLabel="الصورة المرفقة بالرد"
                    source={{uri: replyAttachment.uri}}
                    style={styles.attachmentImage}
                  />
                  <View style={styles.attachmentCopy}>
                    {replyAttachmentBusy && (
                      <Text
                        accessibilityLiveRegion="polite"
                        style={styles.attachmentTitle}>
                        جارٍ تجهيز الصورة
                      </Text>
                    )}
                    <Pressable
                      accessibilityLabel="حذف صورة الرد"
                      accessibilityRole="button"
                      accessibilityState={{
                        disabled: casesBusy || replyBusy || replyAttachmentBusy,
                      }}
                      disabled={casesBusy || replyBusy || replyAttachmentBusy}
                      onPress={onRemoveReplyAttachment}
                      style={styles.removeAttachmentButton}>
                      <Text style={styles.removeAttachment}>حذف الصورة</Text>
                    </Pressable>
                  </View>
                </View>
              ) : (
                <Pressable
                  accessibilityLabel="إضافة صورة إلى الرد"
                  accessibilityRole="button"
                  accessibilityState={{
                    busy: replyAttachmentBusy,
                    disabled: casesBusy || replyBusy || replyAttachmentBusy,
                  }}
                  disabled={casesBusy || replyBusy || replyAttachmentBusy}
                  onPress={onChooseReplyAttachment}
                  style={({pressed}) => [
                    styles.replyAttachmentButton,
                    pressed && styles.pressed,
                  ]}>
                  <Text
                    style={styles.attachmentButtonText}
                    accessibilityLiveRegion="polite">
                    {replyAttachmentBusy ? 'جارٍ تجهيز الصورة' : 'أضف صورة'}
                  </Text>
                </Pressable>
              )}
              {!!replyError && (
                <Text accessibilityRole="alert" style={styles.error}>
                  {replyError}
                </Text>
              )}
              <Pressable
                accessibilityRole="button"
                accessibilityState={{
                  busy: replyBusy || replyAttachmentBusy,
                  disabled:
                    casesBusy ||
                    replyBusy ||
                    replyAttachmentBusy ||
                    !replyMessage.trim(),
                }}
                disabled={
                  casesBusy ||
                  replyBusy ||
                  replyAttachmentBusy ||
                  !replyMessage.trim()
                }
                onPress={onSendReply}
                style={({pressed}) => [
                  styles.replyButton,
                  (casesBusy ||
                    replyBusy ||
                    replyAttachmentBusy ||
                    !replyMessage.trim()) &&
                    styles.submitDisabled,
                  pressed && styles.pressed,
                ]}>
                <Text style={styles.submitText}>
                  {replyBusy ? 'جارٍ الإرسال' : 'إرسال الرد'}
                </Text>
              </Pressable>
            </>
          )}
        </View>
      )}
    </View>

    <Modal
      animationType="fade"
      onRequestClose={onCloseArtifact}
      transparent
      visible={Boolean(previewArtifact)}>
      <View
        accessibilityViewIsModal
        importantForAccessibility="yes"
        style={{
          flex: 1,
          backgroundColor: '#07090e',
          paddingTop: 8,
          paddingBottom: 8,
        }}>
        <View
          style={{height: 48, alignItems: 'flex-end', paddingHorizontal: 8}}>
          <Pressable
            accessibilityLabel="إغلاق الصورة"
            accessibilityRole="button"
            onPress={onCloseArtifact}
            style={{
              width: 48,
              height: 48,
              alignItems: 'center',
              justifyContent: 'center',
            }}>
            <Svg width={22} height={22} viewBox="0 0 24 24">
              <Path
                d="m6 6 12 12M18 6 6 18"
                fill="none"
                stroke="#eef2f8"
                strokeWidth={1.8}
                strokeLinecap="round"
              />
            </Svg>
          </Pressable>
        </View>
        <View
          style={{
            flex: 1,
            justifyContent: 'center',
            alignItems: 'center',
            marginBottom: 48,
          }}>
          {previewArtifact && !previewBusy && !previewLoadFailed && (
            <Image
              key={previewRequestKey}
              resizeMethod="resize"
              accessibilityLabel={previewArtifact.name}
              accessibilityIgnoresInvertColors
              onError={() => onArtifactLoadError(previewArtifact.id)}
              resizeMode="contain"
              source={{uri: previewArtifact.url}}
              style={{width: '100%', height: '100%'}}
            />
          )}
          {previewArtifact && previewBusy && (
            <ActivityIndicator
              accessibilityLabel="جارٍ تحميل الصورة"
              accessibilityLiveRegion="polite"
              color="#FFFFFF"
            />
          )}
          {previewArtifact && previewLoadFailed && !previewBusy && (
            <View style={{alignItems: 'center', gap: 12}}>
              <Svg width={30} height={30} viewBox="0 0 24 24">
                <Path
                  d="M4 4h16v16H4zM4 16l5-5 4 4 2-2 5 5M15 8h.01"
                  fill="none"
                  stroke="#8e9db2"
                  strokeWidth={1.5}
                  strokeLinejoin="round"
                  strokeLinecap="round"
                />
              </Svg>
              <Text accessibilityRole="alert" style={styles.previewRetryText}>
                تعذّر فتح الصورة
              </Text>
              <Pressable
                accessibilityLabel="إعادة المحاولة"
                accessibilityRole="button"
                onPress={() => onOpenArtifact(previewArtifact, true)}
                style={({pressed}) => ({
                  width: 48,
                  height: 48,
                  borderRadius: 24,
                  backgroundColor: pressed ? '#293444' : '#1c2532',
                  alignItems: 'center',
                  justifyContent: 'center',
                })}>
                <Svg
                  accessible={false}
                  width={22}
                  height={22}
                  viewBox="0 0 24 24">
                  <Path
                    d="M20 8a8 8 0 1 0 .2 7M20 3v5h-5"
                    fill="none"
                    stroke="#edf4ff"
                    strokeWidth={1.8}
                    strokeLinecap="round"
                    strokeLinejoin="round"
                  />
                </Svg>
              </Pressable>
            </View>
          )}
        </View>
      </View>
    </Modal>
  </>
);
