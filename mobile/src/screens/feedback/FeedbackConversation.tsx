import ImageIcon from 'lucide-react-native/icons/image';
import RotateCw from 'lucide-react-native/icons/rotate-cw';
import X from 'lucide-react-native/icons/x';
import {limitFeedbackText} from '../../services/productFeedback/contracts';
import React from 'react';
import {
  ActivityIndicator,
  Modal,
  Pressable,
  Text,
  View,
} from 'react-native';
import {ImageZoomViewport} from '../../components/ui/ImageZoomViewport';
import {RasterImage as Image} from '../../components/ui/RasterImage';

import {CoachConversation} from '../../components/ui/CoachConversation';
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
  onRemoveReplyAttachment: () => void;
  onReplyChange: (value: string) => void;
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
};

export const FeedbackConversation = ({
  casesBusy,
  casesError,
  onChooseReplyAttachment,
  onCloseArtifact,
  onArtifactLoadError,
  onOpenArtifact,
  onRefresh,
  onRemoveReplyAttachment,
  onReplyChange,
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
}: Props) => {
  const renderAttachment = (file: ProductFeedbackArtifact) => (
    <Pressable
      accessibilityLabel={
        file.mime.startsWith('image/') ? 'فتح الصورة المرفقة' : file.name
      }
      accessibilityRole="button"
      key={file.id}
      onPress={() => onOpenArtifact(file)}
      style={({pressed}) => [
        styles.timelineAttachment,
        pressed && styles.pressed,
      ]}>
      {file.mime.startsWith('image/') && (
        <Image
          accessibilityIgnoresInvertColors
          source={{uri: file.url}}
          style={styles.timelineAttachmentImage}
        />
      )}
      <Text style={styles.timelineAttachmentLabel}>
        {file.mime.startsWith('image/') ? 'فتح الصورة' : file.name}
      </Text>
    </Pressable>
  );
  const originalAttachments = selectedCase?.attachments ?? [];
  const timeline = selectedCase?.messages.map(item => ({
    _id: item.publicId,
    text: item.text,
    createdAt: new Date(item.createdAt),
    user: {_id: item.author === 'support' ? 'support' : 'user'},
    source: item.attachments,
  })) ?? [];
  if (selectedCase && originalAttachments.length) {
    timeline.unshift({
      _id: 'attachments-' + selectedCase.publicId,
      text: '',
      createdAt: new Date(selectedCase.createdAt),
      user: {_id: 'user'},
      source: originalAttachments,
    });
  }
  const attachmentDisabled = casesBusy || replyBusy || replyAttachmentBusy;
  return (
    <>
      <View style={[styles.casesCard, {flex: 1}]}>
        <View style={styles.casesHeader}>
          <View style={styles.casesHeadingCopy}>
            <Text accessibilityRole="header" style={styles.caseHeading}>
              {selectedCase
                ? CASE_STATUS[selectedCase.status] || 'قيد المتابعة'
                : 'البلاغ'}
            </Text>
          </View>

          <Pressable
            accessibilityLabel="تحديث البلاغ"
            accessibilityRole="button"
            disabled={casesBusy || replyBusy}
            onPress={onRefresh}
            style={styles.caseHeaderAction}>
            {casesBusy ? (
              <ActivityIndicator color={Palette.textMuted} />
            ) : (
              <RotateCw size={20} color={Palette.textMuted} strokeWidth={1.7} />
            )}
          </Pressable>
        </View>
        {casesBusy && !selectedCase && (
          <Text style={styles.caseMuted}>جارٍ تحميل البلاغ</Text>
        )}
        {!!casesError && (
          <Text accessibilityRole="alert" style={styles.error}>
            {casesError}
          </Text>
        )}

        {selectedCase?.supportRepliesUnavailable && (
          <Text accessibilityRole="alert" style={styles.error}>
            تعذّر تحميل ردود فريق الدعم دلوقتي
          </Text>
        )}
        {!!selectedCase && (
          <>
            {!replyReady && (
              <StatusView
                state={replyRestoreError ? 'error' : 'loading'}
                title={replyRestoreError ? 'تعذّر استعادة مسودة الرد' : 'جارٍ استعادة مسودة الرد'}
                actionLabel={replyRestoreError ? 'إعادة المحاولة' : undefined}
                onAction={replyRestoreError ? onRetryReplyRestore : undefined}
              />
            )}
            {!!replyError && <Text accessibilityRole="alert" style={styles.error}>{replyError}</Text>}
            {replyAttachmentBusy && <Text accessibilityLiveRegion="polite">جارٍ تجهيز الصورة</Text>}
            <CoachConversation
              key={selectedCase.publicId}
              messages={timeline}
              extra={files => files.map(renderAttachment)}
              onCopy={() => true}
              placeholder="اكتب ردك"
              inputLabel="ردك"
              sendLabel="إرسال الرد"
              attachLabel="إضافة صورة إلى الرد"
              draft={replyMessage}
              onChange={value => onReplyChange(limitFeedbackText(value))}
              editable={replyReady && !replyBusy}
              canSend={replyReady && !attachmentDisabled && !!replyMessage.trim()}
              onSend={onSendReply}
              showComposer={replyReady}
              onAttach={replyAttachment ? undefined : onChooseReplyAttachment}
              canAttach={!attachmentDisabled}
              removingDisabled={attachmentDisabled}
              onRemove={onRemoveReplyAttachment}
              attachments={replyAttachment ? [{
                uri: replyAttachment.uri,
                type: replyAttachment.type || 'image/jpeg',
                name: replyAttachment.fileName || 'صورة الرد',
                uploadId: replyAttachment.uri,
              }] : []}
            />
          </>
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
              <X size={22} color="#eef2f8" strokeWidth={1.8} />
            </Pressable>
          </View>
          <View
            style={{
              flex: 1,
              justifyContent: 'center',
              alignItems: 'center',
              marginBottom: 48,
            }}>
            {previewArtifact?.mime.startsWith('image/') &&
              !previewBusy &&
              !previewLoadFailed && (
                <ImageZoomViewport key={previewRequestKey}>
                  {viewport => (
                    <Image
                      resizeMethod="resize"
                      accessibilityLabel={previewArtifact.name}
                      accessibilityIgnoresInvertColors
                      onError={() => onArtifactLoadError(previewArtifact.id)}
                      resizeMode="contain"
                      source={{uri: previewArtifact.url}}
                      style={viewport}
                    />
                  )}
                </ImageZoomViewport>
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
                <ImageIcon size={30} color="#8e9db2" strokeWidth={1.5} />
                <Text accessibilityRole="alert" style={styles.previewRetryText}>
                  تعذّر فتح المرفق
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
                  <RotateCw accessible={false} size={22} color="#edf4ff" strokeWidth={1.8} />
                </Pressable>
              </View>
            )}
          </View>
        </View>
      </Modal>
    </>
  );
};
