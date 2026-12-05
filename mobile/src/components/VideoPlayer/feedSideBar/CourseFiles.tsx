import promptCopy from '../../../config/contracts/attachment_prompt_copy.json';
import React, {useEffect, useRef, useState, useMemo} from 'react';
import {
  Text,
  Pressable,
  View,
  ActivityIndicator,
  AccessibilityInfo,
} from 'react-native';
import Svg, {Path} from 'react-native-svg';
import {Palette, rtlRowStyle} from '../../../constants/designSystem';
import {CopyIcon} from '../../ui/CopyIcon';
import {AttachmentIcon} from './FeedActions';
import {feedSideBarStyles as styles} from './styles';
import {openCourseAttachment} from '../attachmentActions';
import {useAttachmentDownloadCancellation} from '../attachmentDownloadNotice';
import type {CourseAttachment, CourseLearningData} from '../types';
const shortType = (t?: string) =>
  t && /^[a-z0-9]{1,5}$/i.test(t) ? t.toUpperCase() : undefined;
export function CourseFiles({
  course,
  currentFeedKey,
  attachments,
}: {
  course: CourseLearningData;
  currentFeedKey: string;
  attachments: CourseAttachment[];
}) {
  const cancellationForAttachment = useAttachmentDownloadCancellation();
  const prompt = course.attachmentPrompt;
  const authoredTitle =
    prompt?.title !== promptCopy.title && prompt?.title;
  const authoredBody =
    prompt?.body &&
    ![
      'حمّل الملفات واستخدمها مع محتوى الكورس',
      promptCopy.body,
    ].includes(prompt.body) &&
    prompt.body;
  const customAction =
    prompt?.buttonText &&
    ![promptCopy.button_text, 'عرض المرفقات'].includes(prompt.buttonText) &&
    prompt.buttonText;
  const pendingAttachmentsRef = useRef(new Set<string>());
  const [pendingAttachments, setPendingAttachments] = useState(
    new Set<string>(),
  );
  const attachmentVisit = useMemo(
    () => ({courseId: course.id, feedKey: currentFeedKey}),
    [course.id, currentFeedKey],
  );
  const [copyReceipt, setCopyReceipt] = useState<{
    key: string;
    visit: typeof attachmentVisit;
  } | null>(null);
  const activeAttachmentVisit = useRef(attachmentVisit);
  activeAttachmentVisit.current = attachmentVisit;
  useEffect(() => {
    if (!copyReceipt) return;
    const timer = setTimeout(() => setCopyReceipt(null), 2000);
    return () => clearTimeout(timer);
  }, [copyReceipt]);
  const mountedRef = useRef(true);
  useEffect(() => {
    mountedRef.current = true;
    return () => {
      mountedRef.current = false;
    };
  }, []);
  const handleAttachment = async (attachment: CourseAttachment) => {
    const key = `${course.id}:${attachment.id}`;
    if (pendingAttachmentsRef.current.has(key)) return;
    pendingAttachmentsRef.current.add(key);
    setPendingAttachments(new Set(pendingAttachmentsRef.current));
    try {
      const result = await openCourseAttachment(attachment);
      if (
        result.copied &&
        mountedRef.current &&
        activeAttachmentVisit.current === attachmentVisit
      ) {
        setCopyReceipt({key, visit: attachmentVisit});
        AccessibilityInfo.announceForAccessibility('تم النسخ');
      }
    } catch {
      // The attachment action owns error feedback; this row only owns its busy state.
    } finally {
      pendingAttachmentsRef.current.delete(key);
      if (mountedRef.current) {
        setPendingAttachments(new Set(pendingAttachmentsRef.current));
      }
    }
  };
  return (
    <>
      <View
        style={{
          ...rtlRowStyle,
          alignItems: 'center',
          gap: 8,
          marginBottom: 10,
        }}>
        <Svg accessible={false} width={22} height={22} viewBox="0 0 24 24">
          <Path
            d="M21.4 11.6 12 21a6 6 0 0 1-8.5-8.5L14.3 1.8a4 4 0 0 1 5.7 5.7L9.9 17.6a2 2 0 0 1-2.8-2.8l9-9"
            fill="none"
            stroke="#d5e2f5"
            strokeWidth={1.8}
            strokeLinecap="round"
            strokeLinejoin="round"
          />
        </Svg>
        <Text accessibilityRole="header" style={styles.attachmentTitle}>
          {authoredTitle || 'ملفات الكورس'}
        </Text>
      </View>
      {!!authoredBody && (
        <Text style={styles.attachmentBody}>{authoredBody}</Text>
      )}
      <View style={styles.attachmentList}>
        {attachments.map(attachment => {
          const direct = attachment.external && Boolean(attachment.sourceUrl);
          const copyLabel = direct
            ? 'نسخ رابط التحميل المباشر'
            : 'نسخ رابط الملف';
          const copied =
            copyReceipt?.visit === attachmentVisit &&
            copyReceipt.key === `${course.id}:${attachment.id}`;
          const cancelDownload = cancellationForAttachment(attachment);
          const busy =
            Boolean(cancelDownload) ||
            pendingAttachments.has(`${course.id}:${attachment.id}`);
          return (
            <Pressable
              accessibilityRole="button"
              accessibilityLabel={`${
                cancelDownload
                  ? 'إلغاء تنزيل'
                  : attachment.platform === 'computer'
                  ? copyLabel
                  : 'تنزيل'
              } ${attachment.title}`}
              accessibilityValue={copied ? {text: 'تم النسخ'} : undefined}
              accessibilityState={{busy, disabled: busy && !cancelDownload}}
              disabled={busy && !cancelDownload}
              key={attachment.id}
              onPress={
                cancelDownload || (() => void handleAttachment(attachment))
              }
              style={({pressed}) => [
                styles.attachmentRow,
                pressed && styles.pressed,
              ]}>
              <View style={styles.attachmentGlyph}>
                {shortType(attachment.fileType) ? (
                  <Text
                    style={{fontSize: 11, fontWeight: '700', color: '#b8cfff'}}>
                    {shortType(attachment.fileType)}
                  </Text>
                ) : (
                  <AttachmentIcon />
                )}
              </View>
              <View style={styles.attachmentCopy}>
                <Text style={styles.attachmentName}>{attachment.title}</Text>
                <Text style={styles.attachmentMeta}>
                  {attachment.platform === 'computer'
                    ? direct
                      ? 'ملف للكمبيوتر'
                      : 'ملف للكمبيوتر يفتح بحسابك في رُكن'
                    : attachment.fileSize ||
                      (!shortType(attachment.fileType)
                        ? attachment.fileType
                        : null) ||
                      ''}
                </Text>
                {attachment.platform === 'computer' && (
                  <View
                    style={{
                      ...rtlRowStyle,
                      alignItems: 'center',
                      gap: 6,
                      marginTop: 7,
                    }}>
                    <CopyIcon
                      copied={copied}
                      color={copied ? '#8ed5b9' : '#aecbff'}
                    />
                    <Text
                      accessibilityLiveRegion="polite"
                      style={[
                        styles.attachmentAction,
                        {
                          fontSize: 13,
                          maxWidth: 240,
                          flexShrink: 1,
                          color: copied ? '#8ed5b9' : '#aecbff',
                        },
                      ]}>
                      {copied ? 'تم النسخ' : copyLabel}
                    </Text>
                  </View>
                )}
              </View>
              {cancelDownload ? (
                <Text style={styles.attachmentAction}>إلغاء التنزيل</Text>
              ) : busy ? (
                <ActivityIndicator color={Palette.primaryTint} size="small" />
              ) : attachment.platform === 'computer' ? null : (
                <View
                  style={{
                    ...rtlRowStyle,
                    minWidth: 36,
                    minHeight: 36,
                    alignItems: 'center',
                    justifyContent: 'center',
                    gap: 6,
                  }}>
                  <Svg
                    accessible={false}
                    width={21}
                    height={21}
                    viewBox="0 0 24 24">
                    <Path
                      d="M12 3v12m-5-5 5 5 5-5M4 16v4h16v-4"
                      fill="none"
                      stroke="#d5e2f5"
                      strokeWidth={1.8}
                      strokeLinecap="round"
                      strokeLinejoin="round"
                    />
                  </Svg>
                  {customAction && (
                    <Text style={styles.attachmentAction}>{customAction}</Text>
                  )}
                </View>
              )}
            </Pressable>
          );
        })}
      </View>
    </>
  );
}
