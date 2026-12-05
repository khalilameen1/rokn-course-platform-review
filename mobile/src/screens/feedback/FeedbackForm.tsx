import {
  FEEDBACK_MESSAGE_LIMIT,
  MIN_REPORT_LENGTH,
  feedbackLength,
  reportLongEnough,
  limitFeedbackText,
} from '../../services/productFeedback/contracts';
import React from 'react';
import {Pressable, Text, TextInput, View} from 'react-native';
import {RasterImage as Image} from '../../components/ui/RasterImage';
import Svg, {Path} from 'react-native-svg';

import {StatusView} from '../../components/ui/PremiumUI';
import {toArabicDigits} from '../../constants/arabicFormatting';
import {Palette} from '../../constants/designSystem';
import {learnerCopy} from '../../constants/learnerCopy';
import type {
  FeedbackAttachment,
  ProductFeedbackCategory,
} from '../../services/productFeedback';
import {styles} from './styles';

const CATEGORIES: Array<{key: ProductFeedbackCategory; label: string}> = [
  {key: 'problem', label: 'مشكلة'},
  {key: 'idea', label: 'اقتراح'},
  {key: 'content', label: 'محتوى الكورس'},
  {key: 'playback', label: 'تشغيل الفيديو'},
];

const minimumHint = `اكتب ${toArabicDigits(MIN_REPORT_LENGTH)} أحرف على الأقل`;

type Props = {
  attachment?: FeedbackAttachment;
  preparingAttachment?: boolean;
  busy: boolean;
  canSubmit: boolean;
  category: ProductFeedbackCategory;
  draftSaveError: boolean;
  draftRestoreError?: boolean;
  onRetryRestore?: () => void;
  error: string;
  includeDiagnostics: boolean;
  message: string;
  onChooseAttachment: () => void;
  onMessageChange: (value: string) => void;
  onRemoveAttachment: () => void;
  onSelectCategory: (value: ProductFeedbackCategory) => void;
  onToggleDiagnostics: (value: boolean) => void;
  onSubmit: () => void;
  ready: boolean;
};

export const FeedbackForm = ({
  attachment,
  preparingAttachment = false,
  busy,
  canSubmit,
  category,
  draftSaveError,
  draftRestoreError,
  onRetryRestore,
  error,
  includeDiagnostics,
  message,
  onChooseAttachment,
  onMessageChange,
  onRemoveAttachment,
  onSelectCategory,
  onToggleDiagnostics,
  onSubmit,
  ready,
}: Props) =>
  !ready ? (
    <StatusView
      state={draftRestoreError ? 'error' : 'loading'}
      title={
        draftRestoreError ? 'تعذّر استعادة المسودة' : 'جارٍ استعادة المسودة'
      }
      actionLabel={draftRestoreError ? 'إعادة المحاولة' : undefined}
      onAction={draftRestoreError ? onRetryRestore : undefined}
    />
  ) : (
    <>
      <View style={styles.form}>
        <TextInput
          accessibilityHint={minimumHint}
          accessibilityLabel="رسالتك"
          multiline

          editable={ready && !busy}
          onChangeText={value => onMessageChange(limitFeedbackText(value))}
          placeholder="اكتب رسالتك"
          placeholderTextColor={Palette.textFaint}
          selectionColor={Palette.primary}
          style={[styles.input, {minHeight: 120}]}
          textAlignVertical="top"
          value={message}
        />
        {message.length > 0 && !reportLongEnough(message) && (
          <Text accessibilityLiveRegion="polite" style={styles.diagnosticsHint}>
            {minimumHint}
          </Text>
        )}
        {feedbackLength(message) >= FEEDBACK_MESSAGE_LIMIT - 200 && (
          <Text style={styles.counter}>
            {toArabicDigits(feedbackLength(message))} من {toArabicDigits(FEEDBACK_MESSAGE_LIMIT)}
          </Text>
        )}

        {attachment ? (
          <View style={styles.attachmentRow}>
            <Image
              accessibilityLabel="الصورة المرفقة"
              source={{uri: attachment.uri}}
              style={styles.attachmentImage}
            />
            <View style={styles.attachmentCopy}>
              <Text
                style={styles.attachmentTitle}
                accessibilityLiveRegion="polite">
                {preparingAttachment ? 'جارٍ تجهيز الصورة' : 'الصورة المرفقة'}
              </Text>
              <Pressable
                accessibilityLabel="حذف الصورة المرفقة"
                accessibilityRole="button"
                accessibilityState={{
                  disabled: busy || !ready || preparingAttachment,
                }}
                disabled={busy || !ready || preparingAttachment}
                hitSlop={8}
                onPress={onRemoveAttachment}
                style={styles.removeAttachmentButton}>
                <Svg
                  accessible={false}
                  width={18}
                  height={18}
                  viewBox="0 0 24 24">
                  <Path
                    d="m6 6 12 12M18 6 6 18"
                    fill="none"
                    stroke="#c3cbd7"
                    strokeWidth={1.7}
                    strokeLinecap="round"
                  />
                </Svg>
              </Pressable>
            </View>
          </View>
        ) : (
          <Pressable
            accessibilityLabel="إضافة صورة"
            accessibilityRole="button"
            accessibilityState={{
              busy: preparingAttachment,
              disabled: busy || !ready || preparingAttachment,
            }}
            disabled={busy || !ready || preparingAttachment}
            onPress={onChooseAttachment}
            style={({pressed}) => [
              styles.attachmentButton,
              {
                alignSelf: 'flex-start',
                direction: 'rtl',
                flexDirection: 'row',
                alignItems: 'center',
                gap: 8,
                paddingHorizontal: 4,
                marginTop: 2,
              },
              pressed && styles.pressed,
            ]}>
            <Svg accessible={false} width={19} height={19} viewBox="0 0 24 24">
              <Path
                d="m8 12 6-6a3.5 3.5 0 0 1 5 5l-8 8a5 5 0 0 1-7-7l8-8m-6 10 7-7"
                stroke="#a6bde9"
                strokeWidth={1.7}
                fill="none"
                strokeLinecap="round"
              />
            </Svg>
            <Text
              style={styles.attachmentButtonText}
              accessibilityLiveRegion="polite">
              {preparingAttachment ? 'جارٍ تجهيز الصورة' : 'إضافة صورة'}
            </Text>
          </Pressable>
        )}

        <View
          accessibilityLabel="نوع الرسالة"
          accessibilityRole="radiogroup"
          style={styles.categories}>
          {CATEGORIES.map(item => {
            const selected = item.key === category;
            return (
              <Pressable
                accessibilityLabel={item.label}
                accessibilityRole="radio"
                accessibilityState={{
                  checked: selected,
                  disabled: busy || !ready,
                }}
                disabled={busy || !ready}
                key={item.key}
                onPress={() => onSelectCategory(item.key)}
                style={({pressed}) => [
                  styles.category,
                  {
                    width: 'auto',
                    flexGrow: 0,
                    minHeight: 44,
                    paddingHorizontal: 9,
                  },
                  selected && styles.categorySelected,
                  pressed && styles.pressed,
                ]}>
                <Text
                  style={[
                    styles.categoryText,
                    selected && styles.categoryTextSelected,
                  ]}>
                  {item.label}
                </Text>
              </Pressable>
            );
          })}
        </View>

        <Pressable
          accessibilityLabel="إرفاق معلومات التشغيل"
          accessibilityRole="checkbox"
          accessibilityState={{
            checked: includeDiagnostics,
            disabled: busy || !ready,
          }}
          disabled={busy || !ready}
          onPress={() => onToggleDiagnostics(!includeDiagnostics)}
          style={({pressed}) => [
            styles.diagnosticsRow,
            pressed && styles.pressed,
          ]}>
          <View
            style={[
              styles.diagnosticsCheck,
              includeDiagnostics && styles.diagnosticsCheckSelected,
            ]}>
            {includeDiagnostics && (
              <Svg width={14} height={14} viewBox="0 0 16 16">
                <Path
                  d="M3 8l3 3 7-7"
                  fill="none"
                  stroke={Palette.text}
                  strokeWidth={2}
                  strokeLinecap="round"
                  strokeLinejoin="round"
                />
              </Svg>
            )}
          </View>
          <View style={styles.diagnosticsCopy}>
            <Text style={styles.diagnosticsTitle}>إرفاق معلومات التشغيل</Text>
            <Text style={styles.diagnosticsHint}>
              زي إصدار التطبيق ونظام الموبايل
            </Text>
          </View>
        </Pressable>
      </View>

      {!!error && (
        <Text accessibilityRole="alert" style={styles.error}>
          {error}
        </Text>
      )}
      {draftSaveError && !error && (
        <Text accessibilityRole="alert" style={styles.error}>
          لم تُحفظ المسودة على الجهاز
          {'\n'}حرر مساحة و{learnerCopy.retry}
        </Text>
      )}
      <Pressable
        accessibilityLabel="إرسال الملاحظة"
        accessibilityRole="button"
        accessibilityState={{
          busy: busy || preparingAttachment,
          disabled: !canSubmit || preparingAttachment,
        }}
        disabled={!canSubmit || preparingAttachment}
        onPress={onSubmit}
        style={({pressed}) => [
          styles.submit,
          (!canSubmit || preparingAttachment) && styles.submitDisabled,
          pressed && styles.pressed,
        ]}>
        <Text style={styles.submitText}>{busy ? 'جارٍ الإرسال' : 'إرسال'}</Text>
      </Pressable>
    </>
  );
