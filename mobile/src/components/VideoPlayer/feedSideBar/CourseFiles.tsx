import Download from 'lucide-react-native/icons/download';
import Paperclip from 'lucide-react-native/icons/paperclip';
import promptCopy from '../../../config/contracts/attachment_prompt_copy.json';
import React, {useEffect, useRef, useState, useMemo} from 'react';
import {
  Text,
  Pressable,
  View,
  ActivityIndicator,
  AccessibilityInfo,
} from 'react-native';
import {Palette, rtlRowStyle} from '../../../constants/designSystem';
import {CopyIcon} from '../../ui/CopyIcon';
import {AttachmentIcon} from './FeedActions';
import {feedSideBarStyles as styles} from './styles';
import {attachmentDisplayType} from '../attachmentMetadata';
import {openCourseAttachment} from '../attachmentActions';
import {
  attachmentDownloadIdentity,
  useAttachmentDownloadCancellation,
} from '../attachmentDownloadNotice';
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
  const files = useMemo(
    () =>
      attachments.map(file => {
        const attachment = file.courseId ? file : {...file, courseId: course.id};
        return {attachment, identity: attachmentDownloadIdentity(attachment)};
      }),
    [attachments, course.id],
  );
  const currentFiles = useRef(files);
  currentFiles.current = files;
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
  const handleAttachment = async (
    attachment: CourseAttachment,
    identity: string,
  ) => {
    const ownsRow = () =>
      mountedRef.current &&
      activeAttachmentVisit.current === attachmentVisit &&
      currentFiles.current.some(file => file.identity === identity);
    if (!ownsRow() || pendingAttachmentsRef.current.has(identity)) return;
    pendingAttachmentsRef.current.add(identity);
    setPendingAttachments(new Set(pendingAttachmentsRef.current));
    try {
      const result = await openCourseAttachment(attachment);
      if (result.copied && ownsRow()) {
        setCopyReceipt({key: identity, visit: attachmentVisit});
        AccessibilityInfo.announceForAccessibility('تم النسخ');
      }
    } catch {
      // The attachment action owns error feedback; this row only owns its busy state.
    } finally {
      pendingAttachmentsRef.current.delete(identity);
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
        <Paperclip accessible={false} size={22} color="#d5e2f5" strokeWidth={1.8} />
        <Text accessibilityRole="header" style={styles.attachmentTitle}>
          {authoredTitle || 'ملفات الكورس'}
        </Text>
      </View>
      {!!authoredBody && (
        <Text style={styles.attachmentBody}>{authoredBody}</Text>
      )}
      <View style={styles.attachmentList}>
        {files.map(({attachment, identity}) => {
          const direct = attachment.external && Boolean(attachment.sourceUrl);
          const typeLabel = shortType(attachmentDisplayType(attachment));
          const copyLabel = 'نسخ رابط التحميل';
          const copied =
            copyReceipt?.visit === attachmentVisit &&
            copyReceipt.key === identity;
          const cancelDownload = cancellationForAttachment(attachment);
          const busy = Boolean(cancelDownload) || pendingAttachments.has(identity);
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
                cancelDownload ||
                (() => void handleAttachment(attachment, identity))
              }
              style={({pressed}) => [
                styles.attachmentRow,
                pressed && styles.pressed,
              ]}>
              <View style={styles.attachmentGlyph}>
                {typeLabel ? (
                  <Text
                    style={{fontSize: 11, fontWeight: '700', color: '#b8cfff'}}>
                    {typeLabel}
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
                      : 'ملف للكمبيوتر · رابط تحميل مؤقت'
                    : attachment.fileSize ||
                      (!typeLabel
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
                  <Download accessible={false} size={21} color="#d5e2f5" strokeWidth={1.8} />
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
