import React from 'react';
import {Pressable, StyleSheet, Text, TextInput, View} from 'react-native';
import {RasterImage as Image} from '../../ui/RasterImage';
import Svg, {Path} from 'react-native-svg';
import {
  Palette,
  Type,
  rtlRowStyle,
  textDirection,
} from '../../../constants/designSystem';
import {Fonts} from '../../../constants/styleConstants';
import type {SelectedProjectFile} from '../types';

type Props = {
  showSubmitAction?: boolean;
  draftSaveError: boolean;
  revisionMessage?: string;
  revisionUpdating?: boolean;
  canReviewUpdatedProject?: boolean;
  revisionActionLabel?: string;
  onReviewUpdatedProject?: () => void;
  draftCompatibilityMessage?: string;
  fileSubmissionEnabled: boolean;
  filePickerDisabled: boolean;
  fileTypesLabel: string;
  maximumFiles: number;
  maximumFileSizeLabel?: string;
  note: string;
  selectedFiles: SelectedProjectFile[];
  sending: boolean;
  submitDisabled: boolean;
  textSubmissionEnabled: boolean;
  onChangeNote: (value: string) => void;
  onChooseFile: () => void;
  onRemoveFile: (file: SelectedProjectFile) => void;
  onSubmit: () => void;
};

import {cleanUnicodeText} from '../../../utils/unicodeText';
import {toArabicDigits} from '../../../constants/arabicFormatting';
const AttachmentIcon = () => (
  <Svg width={22} height={22} viewBox="0 0 24 24">
    <Path
      d="m8 12 6-6a3.5 3.5 0 0 1 5 5l-8 8a5 5 0 0 1-7-7l8-8m-6 10 7-7"
      fill="none"
      stroke={Palette.textMuted}
      strokeWidth={1.7}
      strokeLinecap="round"
      strokeLinejoin="round"
    />
  </Svg>
);

const ProjectSubmissionEditor = ({
  showSubmitAction = true,
  draftSaveError,
  revisionMessage,
  revisionUpdating,
  canReviewUpdatedProject,
  revisionActionLabel,
  onReviewUpdatedProject,
  draftCompatibilityMessage,
  fileSubmissionEnabled,
  filePickerDisabled,
  fileTypesLabel,
  maximumFiles,
  maximumFileSizeLabel,
  note,
  selectedFiles,
  sending,
  submitDisabled,
  textSubmissionEnabled,
  onChangeNote,
  onChooseFile,
  onRemoveFile,
  onSubmit,
}: Props) => (
  <View style={styles.uploadBlock}>
    <Text accessibilityRole="header" style={styles.sectionTitle}>
      {textSubmissionEnabled && fileSubmissionEnabled
        ? 'نص أو ملف'
        : textSubmissionEnabled
        ? 'إجابتك'
        : 'ملفات المشروع'}
    </Text>
    {!!revisionMessage && (
      <View style={styles.noteField}>
        <Text accessibilityRole="alert" style={styles.fieldLabel}>
          {revisionMessage}
        </Text>
        {canReviewUpdatedProject && (
          <Pressable
            accessibilityRole="button"
            accessibilityState={{
              busy: revisionUpdating,
              disabled: revisionUpdating,
            }}
            disabled={revisionUpdating}
            style={styles.primaryButton}
            onPress={onReviewUpdatedProject}>
            <Text style={styles.primaryButtonText}>
              {revisionUpdating
                ? 'نجهّز المسودة'
                : revisionActionLabel || 'راجع المشروع المحدّث'}
            </Text>
          </Pressable>
        )}
      </View>
    )}
    {(textSubmissionEnabled || Boolean(note)) && (
      <View style={styles.noteField}>
        {!textSubmissionEnabled && (
          <Text style={styles.uploadHint}>
            المتطلبات الحالية لا تقبل النص أزله قبل التسليم
          </Text>
        )}
        <TextInput
          accessibilityLabel="إجابتك"
          multiline
          editable={!sending && !revisionUpdating}
          value={note}
          onChangeText={onChangeNote}
          placeholder={'اكتب إجابتك هنا'}
          placeholderTextColor={Palette.textFaint}
          textAlignVertical="top"
          style={styles.submissionNoteInput}
        />
        {textSubmissionEnabled &&
          !!note &&
          cleanUnicodeText(note).length < 10 &&
          (!fileSubmissionEnabled || selectedFiles.length === 0) && (
            <Text accessibilityLiveRegion="polite" style={styles.uploadHint}>
              التسليم بنص يبدأ من ١٠ أحرف
            </Text>
          )}
      </View>
    )}
    {fileSubmissionEnabled && (
      <Pressable
        accessibilityRole="button"
        accessibilityLabel="إضافة ملف"
        accessibilityState={{disabled: filePickerDisabled}}
        disabled={filePickerDisabled}
        style={[
          styles.uploadTarget,
          filePickerDisabled && styles.disabledButton,
        ]}
        onPress={onChooseFile}>
        <View style={styles.attachmentIcon}>
          <AttachmentIcon />
        </View>
        <View style={styles.uploadCopy}>
          <Text style={styles.uploadTitle}>إضافة ملف</Text>
          <Text style={styles.uploadHint}>
            {[
              fileTypesLabel,
              maximumFileSizeLabel
                ? 'حتى ' + maximumFileSizeLabel + ' للملف'
                : null,
            ]
              .filter(Boolean)
              .join('   ·   ')}
          </Text>
          {maximumFiles > 1 && selectedFiles.length < maximumFiles && (
            <Text style={styles.uploadHint}>
              {selectedFiles.length ? 'المتبقي' : 'عدد الملفات المتاح'}{' '}
              {toArabicDigits(maximumFiles - selectedFiles.length)}
            </Text>
          )}
          {selectedFiles.length > 0 && selectedFiles.length >= maximumFiles && (
            <Text style={styles.uploadHint}>اكتمل عدد الملفات</Text>
          )}
        </View>
      </Pressable>
    )}
    {selectedFiles.length > 0 && (
      <View style={styles.attachmentList}>
        {selectedFiles.map(file => (
          <View key={`${file.uri}:${file.name}`} style={styles.attachmentChip}>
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
              accessibilityState={{disabled: sending || revisionUpdating}}
              disabled={sending || revisionUpdating}
              style={styles.removeButton}
              onPress={() => onRemoveFile(file)}>
              <Svg
                accessible={false}
                accessibilityElementsHidden
                importantForAccessibility="no-hide-descendants"
                width={20}
                height={20}
                viewBox="0 0 24 24">
                <Path
                  d="m6 6 12 12M6 18 18 6"
                  fill="none"
                  stroke={Palette.textMuted}
                  strokeWidth={1.8}
                  strokeLinecap="round"
                />
              </Svg>
            </Pressable>
          </View>
        ))}
      </View>
    )}
    {!!draftCompatibilityMessage && (
      <Text accessibilityRole="alert" style={styles.draftSaveError}>
        {draftCompatibilityMessage}
      </Text>
    )}
    {draftSaveError && (
      <Text accessibilityRole="alert" style={styles.draftSaveError}>
        تعذّر حفظ المسودة على الجهاز
        {'\n'}اترك الصفحة مفتوحة حتى تسلّم المشروع
      </Text>
    )}
    {showSubmitAction && !revisionMessage && (
      <Pressable
        accessibilityRole="button"
        accessibilityState={{busy: sending, disabled: submitDisabled}}
        disabled={submitDisabled}
        style={[styles.primaryButton, submitDisabled && styles.disabledButton]}
        onPress={onSubmit}>
        <Text style={styles.primaryButtonText}>
          {sending ? 'جارٍ التسليم' : 'سلّم المشروع'}
        </Text>
      </Pressable>
    )}
  </View>
);

const styles = StyleSheet.create({
  uploadBlock: {
    marginTop: 28,
    gap: 12,
    paddingTop: 18,
    borderTopWidth: StyleSheet.hairlineWidth,
    borderTopColor: Palette.lineSoft,
  },
  sectionTitle: {
    ...Type.section,
    ...textDirection,
    color: Palette.text,
  },
  noteField: {gap: 8},
  fieldLabel: {
    ...textDirection,
    color: Palette.textMuted,
    fontFamily: Fonts.medium,
    fontSize: 14,
    lineHeight: 22,
  },
  uploadTarget: {
    minHeight: 52,
    paddingVertical: 4,
    ...rtlRowStyle,
    alignItems: 'center',
    gap: 10,
  },
  submissionNoteInput: {
    ...textDirection,
    minHeight: 88,
    maxHeight: 176,
    borderRadius: 16,
    paddingHorizontal: 14,
    paddingVertical: 12,
    color: Palette.text,
    fontFamily: Fonts.regular,
    fontSize: 15,
    lineHeight: 24,
    backgroundColor: Palette.surface,
  },
  attachmentIcon: {
    width: 48,
    height: 48,
    flexShrink: 0,
    alignItems: 'center',
    justifyContent: 'center',
    borderRadius: 14,
    backgroundColor: Palette.surface,
  },
  uploadCopy: {flex: 1, minWidth: 0},
  uploadTitle: {
    ...textDirection,
    color: Palette.text,
    fontFamily: Fonts.semiBold,
    fontSize: 14,
    lineHeight: 22,
  },
  uploadHint: {
    ...textDirection,
    color: Palette.textMuted,
    fontFamily: Fonts.regular,
    fontSize: 12,
    lineHeight: 20,
    marginTop: 2,
  },
  primaryButton: {
    width: '100%',
    minHeight: 56,
    borderRadius: 16,
    paddingHorizontal: 18,
    paddingVertical: 13,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: Palette.primary,
  },
  disabledButton: {opacity: 0.38},
  primaryButtonText: {
    ...textDirection,
    color: Palette.text,
    fontFamily: Fonts.bold,
    fontSize: 15,
    lineHeight: 24,
    textAlign: 'center',
  },
  draftSaveError: {
    ...textDirection,
    color: Palette.danger,
    fontFamily: Fonts.medium,
    fontSize: 12,
    lineHeight: 19,
  },
  attachmentList: {gap: 8},
  attachmentChip: {
    ...rtlRowStyle,
    alignItems: 'center',
    gap: 8,
    borderRadius: 0,
    paddingHorizontal: 8,
    paddingVertical: 4,
    borderBottomWidth: StyleSheet.hairlineWidth,
    borderBottomColor: Palette.lineSoft,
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
  removeButton: {
    width: 48,
    minHeight: 48,
    flexShrink: 0,
    alignItems: 'center',
    justifyContent: 'center',
  },
  attachmentPreview: {width: 34, height: 34, borderRadius: 8},
});

export default ProjectSubmissionEditor;
