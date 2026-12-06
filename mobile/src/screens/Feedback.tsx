import Svg, {Path} from 'react-native-svg';
import React, {useEffect, useState} from 'react';
import {Pressable, Text, View} from 'react-native';
import {useIsFocused, useRoute} from '@react-navigation/native';
import {useTranslation} from 'react-i18next';
import {useSelector} from 'react-redux';

import {Container, Content} from '../components/containers/Containers';
import {ResponsiveFrame, StatusView} from '../components/ui/PremiumUI';
import HeaderWithBack from '../components/view/HeaderWithBack';
import {sessionIdentityKey} from '../services/accountStorage';
import type {RootRoute} from '../navigation/types';
import type {RootState} from '../store/store';
import {FeedbackConversation} from './feedback/FeedbackConversation';
import {FeedbackForm} from './feedback/FeedbackForm';
import {styles} from './feedback/styles';
import {useFeedbackCases} from './feedback/useFeedbackCases';
import {useFeedbackComposer} from './feedback/useFeedbackComposer';

export default function Feedback() {
  const route = useRoute<RootRoute<'Feedback'>>();
  const focused = useIsFocused();
  const {i18n} = useTranslation();
  const storedUser = useSelector((state: RootState) => state.auth.userData);
  const identityKey = sessionIdentityKey(storedUser);
  const requestedCaseId = route.params?.caseId?.trim().toUpperCase() || '';
  const [showComposer, setShowComposer] = useState(false);
  useEffect(() => {
    if (requestedCaseId) setShowComposer(false);
  }, [requestedCaseId, route.params?.refreshSequence]);
  const composer = useFeedbackComposer({
    focused,
    identityKey,
    locale: i18n.resolvedLanguage || i18n.language || 'ar',
    sourceScreen: route.params?.sourceScreen || 'feedback',
  });
  const cases = useFeedbackCases(
    identityKey,
    requestedCaseId,
    focused && !showComposer,
    route.params?.refreshSequence,
  );

  const openComposer = () => {
    if (composer.sent && !composer.trackingRecoveryNeeded) composer.dismissReceipt();
    setShowComposer(true);
  };

  if (showComposer && composer.sent) {
    return (
      <Container noPadding>
        <Content noPadding>
          <ResponsiveFrame>
            <HeaderWithBack title="تواصل معنا" />
            <View
              style={{
                alignItems: 'center',
                paddingHorizontal: 16,
                paddingTop: 40,
                gap: 12,
              }}>
              <View
                style={{
                  width: 52,
                  height: 52,
                  borderRadius: 26,
                  backgroundColor: '#122921',
                  alignItems: 'center',
                  justifyContent: 'center',
                }}>
                <Svg
                  accessible={false}
                  width={26}
                  height={26}
                  viewBox="0 0 24 24">
                  <Path
                    d="m5 12 4.5 4.5L19 7"
                    stroke="#80d5ab"
                    fill="none"
                    strokeWidth={2}
                    strokeLinecap="round"
                    strokeLinejoin="round"
                  />
                </Svg>
              </View>
              <Text
                accessibilityRole="header"
                style={[styles.caseHeading, {textAlign: 'center'}]}>
                وصلت رسالتك للدعم
              </Text>
              {!!composer.receiptId && (
                <Text
                  selectable
                  style={[
                    styles.caseMuted,
                    {textAlign: 'center', marginTop: 0},
                  ]}>
                  رقم الطلب {composer.receiptId}
                </Text>
              )}
              {composer.trackingRecoveryNeeded && (
                <>
                  <Text
                    accessibilityRole="alert"
                    style={[styles.caseMuted, {textAlign: 'center'}]}>
                    تعذّر حفظ بيانات متابعة الطلب على الموبايل
                  </Text>
                  <Pressable
                    accessibilityRole="button"
                    disabled={composer.busy}
                    accessibilityState={{
                      busy: composer.busy,
                      disabled: composer.busy,
                    }}
                    onPress={() => void composer.retryTracking()}
                    style={{minHeight: 48, justifyContent: 'center'}}>
                    <Text style={styles.attachmentButtonText}>
                      {composer.busy ? 'جارٍ الحفظ' : 'إعادة محاولة الحفظ'}
                    </Text>
                  </Pressable>
                </>
              )}
              <Pressable
                accessibilityRole="button"
                style={[styles.submit, {alignSelf: 'stretch', marginTop: 8}]}
                onPress={() => {
                  setShowComposer(false);
                  composer.dismissReceipt();
                  void cases.reloadCases(
                    composer.receiptPublicId,
                    composer.receipt,
                  );
                }}>
                <Text style={styles.submitText}>
                  {composer.receiptPublicId ? 'فتح الطلب' : 'طلبات الدعم'}
                </Text>
              </Pressable>
            </View>
          </ResponsiveFrame>
        </Content>
      </Container>
    );
  }

  return (
    <Container noPadding>
      <Content noPadding>
        <ResponsiveFrame style={styles.frame}>
          <HeaderWithBack
            title={
              showComposer
                ? 'رسالة جديدة'
                : cases.selectedCase
                ? 'الطلب ' + cases.selectedCase.caseNumber
                : 'تواصل معنا'
            }
            onPress={
              showComposer
                ? () => setShowComposer(false)
                : cases.selectedCase
                ? () => cases.selectCase('')
                : undefined
            }
            styleTitle={{textAlign: 'right'}}
            leftContent={
              !showComposer &&
              !cases.selectedCase &&
              (cases.supportCases.length > 0 || cases.casesError)
                ? () => (
                    <Pressable
                      accessibilityRole="button"
                      onPress={openComposer}
                      style={{minHeight: 48, justifyContent: 'center'}}>
                      <Text style={styles.attachmentButtonText}>
                        رسالة جديدة
                      </Text>
                    </Pressable>
                  )
                : undefined
            }
          />
          {!showComposer && (
            <FeedbackConversation
              onCompose={openComposer}
              cases={cases.supportCases}
              casesBusy={cases.casesBusy}
              casesError={cases.casesError}
              onArtifactLoadError={cases.markArtifactLoadFailed}
              onChooseReplyAttachment={() => void cases.chooseReplyScreenshot()}
              onCloseArtifact={cases.closeArtifact}
              onOpenArtifact={(artifact, forceRefresh) =>
                void cases.openArtifact(artifact, forceRefresh)
              }
              onRefresh={() =>
                void cases.reloadCases(
                  '',
                  composer.trackingRecoveryNeeded
                    ? composer.receipt
                    : undefined,
                )
              }
              onRemoveReplyAttachment={cases.removeReplyScreenshot}
              onReplyChange={cases.setReply}
              onLoadMore={cases.loadMoreCases}
              onSelectCase={cases.selectCase}
              onSendReply={() => void cases.sendReply()}
              previewArtifact={cases.previewArtifact}
              previewLoadFailed={cases.previewLoadFailed}
              previewBusy={cases.previewBusy}
              previewRequestKey={cases.previewRequestKey}
              replyAttachment={cases.replyAttachment}
              replyAttachmentBusy={cases.replyAttachmentBusy}
              replyBusy={cases.replyBusy}
              replyError={cases.replyError}
              replyReady={cases.replyReady}
              replyRestoreError={cases.replyRestoreError}
              onRetryReplyRestore={cases.retryReplyRestore}
              replyMessage={cases.replyMessage}
              selectedCase={cases.selectedCase}
              selectedCaseId={cases.selectedCaseId}
            />
          )}
          {showComposer &&
            (composer.trackingRecoveryNeeded ? (
              <StatusView
                title="رسالتك وصلت"
                description="تعذّر حفظ رقم المتابعة على الجهاز\nاحفظ المتابعة قبل إرسال رسالة جديدة"
                actionLabel={composer.busy ? 'جارٍ الحفظ' : 'إعادة المحاولة'}
                onAction={() => void composer.retryTracking()}
              />
            ) : (
              <FeedbackForm
                attachment={composer.attachment}
                preparingAttachment={composer.preparingAttachment}
                busy={composer.busy}
                canSubmit={composer.canSubmit}
                category={composer.category}
                draftSaveError={composer.draftSaveError}
                draftRestoreError={composer.draftRestoreError}
                onRetryRestore={composer.retryDraftRestore}
                error={composer.error}
                includeDiagnostics={composer.includeDiagnostics}
                message={composer.message}
                onChooseAttachment={() => void composer.chooseScreenshot()}
                onMessageChange={composer.setMessage}
                onRemoveAttachment={composer.removeScreenshot}
                onSelectCategory={composer.selectCategory}
                onToggleDiagnostics={composer.setIncludeDiagnostics}
                onSubmit={() => void composer.submit()}
                ready={composer.ready}
              />
            ))}
        </ResponsiveFrame>
      </Content>
    </Container>
  );
}
