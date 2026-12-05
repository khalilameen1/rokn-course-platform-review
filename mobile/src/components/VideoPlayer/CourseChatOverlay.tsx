import Svg, {Path} from 'react-native-svg';
import {Image} from 'react-native';
import React, {useEffect, useRef, useState} from 'react';
import {
  Alert,
  Dimensions,
  KeyboardAvoidingView,
  Modal,
  Platform,
  Pressable,
  Text,
  useWindowDimensions,
  View,
} from 'react-native';
import {
  SafeAreaListener,
  useSafeAreaInsets,
} from 'react-native-safe-area-context';
import {useCourseChat} from './courseChat/useCourseChat';
import type {CourseLearningData, CourseReel} from './types';
import type {AssistantPresence} from './courseChat/useCourseChat';
import {useReducedMotion} from '../../hooks/useReducedMotion';
import coachMessageLimits from '../../config/contracts/coach_message_limits.json';
import {cleanUnicodeText, truncateGraphemes} from '../../utils/unicodeText';
import {removeLearnerDraftFile} from '../../services/learnerDraftFiles';
import {openCourseAssistantAttachment} from './courseLearningApi';
import {courseChatStyles as styles} from './courseChat/styles';
import {CourseChatGate} from './courseChat/CourseChatGate';
import FirstCourseFeatureCheckout from '../FirstCourseFeatureCheckout';
import FullTrackUpgradeSheet from '../FullTrackUpgradeSheet';
import {CourseChatConversation} from './courseChat/CourseChatConversation';
import {CourseNoticeModal} from '../CourseAccessNotice';
import {
  courseAssistantEntryMode,
  isGrantCourseAccess,
} from './courseEntitlements';
import {courseChatSheetLayout} from './courseChat/layout';
import {StatusView} from '../ui/PremiumUI';
import {learnerCopy} from '../../constants/learnerCopy';

interface CourseChatOverlayProps {
  visible: boolean;
  course: CourseLearningData;
  reel?: CourseReel;
  onClose: () => void;
  onEntitlementChanged: () => void | Promise<void>;
}

const openMessageAttachment = (file: Parameters<typeof openCourseAssistantAttachment>[0]) => {
  void openCourseAssistantAttachment(file).catch(() => Alert.alert('تعذّر فتح الملف', learnerCopy.retry));
};

const presenceLabel = (presence: AssistantPresence): string => {
  switch (presence) {
    case 'working':
      return 'يكتب الآن';
    case 'connected':
      return 'جاهز لسؤالك';
    case 'submitting':
      return 'نرسل سؤالك';
    case 'checking':
      return 'نتحقق من الرد';
    case 'recoverable':
      return 'بنتأكد من حالة الرد';
    default:
      return 'اسأل عن الكورس';
  }
};

const CourseChatOverlay = ({
  visible,
  course,
  reel,
  onClose,
  onEntitlementChanged,
}: CourseChatOverlayProps) => {
  const parentInsets = useSafeAreaInsets();
  const [insets, setInsets] = useState(parentInsets);
  const reducedMotion = useReducedMotion();
  const {height: windowHeight, fontScale} = useWindowDimensions();
  const [viewportHeight, setViewportHeight] = useState(windowHeight);
  const [choosingUpgrade, setChoosingUpgrade] = useState(false);
  const sheetLayout = courseChatSheetLayout(
    Dimensions.get('screen').height,
    viewportHeight,
    insets.top,
    fontScale,
  );
  const previousVisibleRef = useRef(false);
  const previousAssistantIncludedRef = useRef(true);
  const previousCourseIdRef = useRef(String(course.id));
  const {
    answerPending,
    assistantPresence,
    assistantIncluded,
    preparingSend,
    attachments,
    chatAccessUnavailable,
    input,
    hydrated,
    hydrationError,
    retryHydration,
    messages,
    pickAttachments,
    planLimitReached,
    upgradeStatus,
    retryUpgradeQuote,
    retry,
    scrollRef,
    send,
    isSendInFlight,
    sending,
    stop,
    setInput,
    setAttachments,
  } = useCourseChat({
    visible,
    course,
    reel,
  });
  const entryMode = courseAssistantEntryMode(course);
  const courseAccessRequired = entryMode === 'course_access';
  const courseChatUnavailable =
    entryMode === 'unavailable' ||
    (courseAccessRequired && course.hasChatOffer === false);
  const hasSendableInput =
    cleanUnicodeText(input).length > 0 || attachments.length > 0;
  const turnBusy = preparingSend || sending || isSendInFlight();
  const attachmentLimit = Math.max(0, course.chatAttachmentMaxFiles || 0);

  useEffect(() => {
    const courseChanged = previousCourseIdRef.current !== String(course.id);
    const opened = visible && !previousVisibleRef.current;
    const becameGated =
      visible && previousAssistantIncludedRef.current && !assistantIncluded;
    previousCourseIdRef.current = String(course.id);
    previousVisibleRef.current = visible;
    previousAssistantIncludedRef.current = assistantIncluded;

    // The existing checkout loads a fresh quote after choosing to upgrade.
    if (opened || becameGated || courseChanged || !visible)
      setChoosingUpgrade(false);
  }, [
    assistantIncluded,
    chatAccessUnavailable,
    courseAccessRequired,
    courseChatUnavailable,
    course.id,
    visible,
  ]);

  const sendCurrentMessage = () => {
    if (!hasSendableInput) return;
    send();
  };

  if (!assistantIncluded && choosingUpgrade && courseAccessRequired) {
    return (
      <FirstCourseFeatureCheckout
        courseId={String(course.id)}
        courseTitle={course.title}
        feature="chat"
        onClose={onClose}
        onCompleted={onEntitlementChanged}
      />
    );
  }
  if (
    !assistantIncluded &&
    choosingUpgrade &&
    !chatAccessUnavailable &&
    !courseAccessRequired &&
    !courseChatUnavailable
  ) {
    return (
      <FullTrackUpgradeSheet
        requiredFeature="chat"
        quotaExhausted={planLimitReached}
        visible={visible}
        courseId={String(course.id)}
        courseTitle={course.title}
        onClose={onClose}
        onUpgraded={onEntitlementChanged}
      />
    );
  }
  if (!assistantIncluded) {
    return (
      <CourseNoticeModal visible={visible} onClose={onClose}>
        {afterDismiss => (
          <CourseChatGate
            accessUnavailable={chatAccessUnavailable}
            courseAccessRequired={courseAccessRequired}
            courseChatUnavailable={courseChatUnavailable}
            grant={
              isGrantCourseAccess(course.accessType) ||
              course.accessType === 'course_code'
            }
            onClose={onClose}
            onUpgrade={() => afterDismiss(() => setChoosingUpgrade(true))}
            onOpenCourseAccess={() =>
              afterDismiss(() => setChoosingUpgrade(true))
            }
            planLimitReached={planLimitReached}
            upgradeStatus={upgradeStatus}
            onRetryUpgrade={retryUpgradeQuote}
          />
        )}
      </CourseNoticeModal>
    );
  }
  return (
    <Modal
      visible={visible}
      transparent
      animationType={reducedMotion ? 'none' : 'slide'}
      presentationStyle="overFullScreen"
      hardwareAccelerated={Platform.OS === 'android'}
      statusBarTranslucent
      onRequestClose={onClose}>
      <View style={styles.modal}>
        {/* The scrim belongs to the whole Dialog, including the area exposed
            while Android animates the IME. Only the sheet avoids the keyboard. */}
        <Pressable
          accessible={false}
          importantForAccessibility="no-hide-descendants"
          style={styles.backdrop}
          onPress={onClose}
        />
        <KeyboardAvoidingView
          pointerEvents="box-none"
          style={styles.modal}
          behavior="padding">
          {/* Measure this Dialog, not the Activity behind it. Insets inside the
            avoided viewport exclude a keyboard that already covers the bars. */}
          <SafeAreaListener
            pointerEvents="box-none"
            style={[
              styles.modal,
              {paddingLeft: insets.left, paddingRight: insets.right},
            ]}
            onChange={metrics => setInsets(metrics.insets)}>
            <View
              pointerEvents="box-none"
              style={styles.modal}
              onLayout={event =>
                setViewportHeight(event.nativeEvent.layout.height)
              }>
              <View
                accessibilityViewIsModal
                style={[
                  styles.sheet,
                  {
                    height: '100%',
                    paddingTop: insets.top,
                    backgroundColor: '#10161b',
                    borderRadius: 0,
                    borderTopRightRadius: 0,
                    borderTopLeftRadius: 0,
                  },
                ]}>
                <View
                  style={[
                    styles.header,
                    {
                      backgroundColor: '#1b232b',
                      minHeight: 64,
                      paddingHorizontal: 6,
                      gap: 6,
                    },
                    sheetLayout.compact && styles.compactHeader,
                  ]}>
                  <Pressable
                    accessibilityRole="button"
                    accessibilityLabel="إغلاق"
                    onPress={onClose}
                    style={{
                      minWidth: 44,
                      minHeight: 48,
                      alignItems: 'center',
                      justifyContent: 'center',
                    }}>
                    <Svg width={24} height={24} viewBox="0 0 24 24">
                      <Path
                        d="m11 5 7 7-7 7m6-7H4"
                        fill="none"
                        stroke="#e9edef"
                        strokeWidth={2}
                        strokeLinecap="round"
                        strokeLinejoin="round"
                      />
                    </Svg>
                  </Pressable>
                  {course.image && (
                    <Image
                      accessibilityIgnoresInvertColors
                      source={
                        typeof course.image === 'string'
                          ? {uri: course.image}
                          : course.image
                      }
                      style={{width: 38, height: 38, borderRadius: 19}}
                    />
                  )}
                  <View style={styles.headerCopy}>
                    <Text style={styles.title} numberOfLines={1}>
                      {course.title}
                    </Text>
                    {hydrated && (
                      <Text style={styles.presenceText} numberOfLines={1}>
                        {['working', 'submitting', 'checking'].includes(
                          assistantPresence,
                        )
                          ? presenceLabel(assistantPresence)
                          : reel?.title || ''}
                      </Text>
                    )}
                  </View>
                </View>

                {!hydrated ? (
                  <StatusView
                    state={hydrationError ? 'error' : 'loading'}
                    title={
                      hydrationError
                        ? 'تعذّر استعادة المحادثة'
                        : 'جارٍ استعادة المحادثة'
                    }
                    actionLabel={hydrationError ? 'إعادة المحاولة' : undefined}
                    onAction={hydrationError ? retryHydration : undefined}
                  />
                ) : (
                  <CourseChatConversation
                    onLeaveChat={onClose}
                    courseId={String(course.id)}
                    answerPending={answerPending}
                    assistantPresence={assistantPresence}
                    attachmentLimit={attachmentLimit}
                    attachments={attachments}
                    attachmentsEnabled={Boolean(course.chatAttachmentsEnabled)}
                    bottomInset={insets.bottom}
                    inputMaxHeight={sheetLayout.inputMaxHeight}
                    hasSendableInput={hasSendableInput}
                    input={input}
                    composerLocked={preparingSend}
                    messages={messages}
                    onInputChange={value =>
                      setInput(truncateGraphemes(value, coachMessageLimits.course_question_graphemes))
                    }
                    onOpenAttachment={openMessageAttachment}
                    onPickAttachments={() => void pickAttachments()}
                    onRemoveAttachment={file => {
                      if (isSendInFlight()) return;
                      setAttachments(current =>
                        current.filter(item => item.uploadId !== file.uploadId),
                      );
                      void removeLearnerDraftFile(file);
                    }}
                    onRetry={retry}
                    onSend={sendCurrentMessage}
                    onStop={() => void stop()}
                    scrollRef={scrollRef}
                    sending={turnBusy}
                  />
                )}
              </View>
            </View>
          </SafeAreaListener>
        </KeyboardAvoidingView>
      </View>
    </Modal>
  );
};

export default CourseChatOverlay;
