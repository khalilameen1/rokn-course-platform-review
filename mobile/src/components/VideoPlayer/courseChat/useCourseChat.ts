import {courseChatUnavailable} from '../courseLearning/chatAccess';
import {useCallback, useEffect, useMemo, useRef, useState} from 'react';
import {useSelector} from 'react-redux';

import {courseIncludesAssistant} from '../../../services/courseLearningApi';
import {isGrantCourseAccess} from '../courseEntitlements';
import type {CourseLearningData, CourseReel} from '../types';
import {useAppForegroundState} from '../../../hooks/useAppActiveState';
import {
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
  sessionIdentityKey,
} from '../../../services/accountStorage';
import type {RootState} from '../../../store/store';
import {assistantPresenceFor} from './conversation';
export type {AssistantPresence} from './conversation';
import {courseChatTurnIsUnresolved} from './policy';
import {useCourseChatConversation} from './useCourseChatConversation';
import {useCourseChatAttachments} from './useCourseChatAttachments';
import {useCourseChatTurn} from './useCourseChatTurn';
import {useCourseChatUpgrade} from './useCourseChatUpgrade';

export const useCourseChat = ({
  visible,
  course,
  reel,
}: {
  visible: boolean;
  course: CourseLearningData;
  reel?: CourseReel;
}) => {
  const courseId = course.id;
  const lessonId = reel?.lessonId;
  const storedUser = useSelector((state: RootState) => state.auth.userData);
  const accountKey = sessionIdentityKey(storedUser);
  const conversationScope = `${accountKey}:${courseId}:${lessonId || 'course'}`;
  const appIsActive = useAppForegroundState();
  const interactive = visible && appIsActive;
  const inFlightAttachmentIdsRef = useRef(new Set<string>());
  const inFlightRequestIdRef = useRef<() => string | undefined>(
    () => undefined,
  );
  const upgrade = useCourseChatUpgrade({
    accountKey,
    accessType: course.accessType,
    chatAvailable: course.chatAvailable,
    chatEntitlementRevision: course.chatEntitlementRevision,
    courseId,
    active: interactive,
  });
  const assistantEntitled = courseIncludesAssistant(course);
  const assistantIncluded = assistantEntitled && !upgrade.serverBlockCode;
  const conversation = useCourseChatConversation({
    courseId,
    lessonId,
    conversationScope,
    inFlightAttachmentIds: inFlightAttachmentIdsRef,
    inFlightRequestId: inFlightRequestIdRef,
    active: interactive,
    remoteEnabled: assistantEntitled,
    onCoachStatus: upgrade.updateCoachStatus,
  });
  const {
    activeAccountScopeRef,
    conversationGenerationRef,
    commitAttachments,
    setInput: setConversationInput,
  } = conversation;
  const turn = useCourseChatTurn({
    activeAccountScope: conversation.activeAccountScopeRef,
    activeConversation: conversation.activeConversationRef,
    assistantIncluded,
    attachmentsRef: conversation.attachmentsRef,
    commitAttachments: conversation.commitAttachments,
    commitMessages: conversation.commitMessages,
    conversationGeneration: conversation.conversationGenerationRef,
    conversationScope,
    course,
    hydratedConversation: conversation.hydratedConversationRef,
    hydrationRecoveryRevision: conversation.recoveryRevision,
    inFlightAttachmentIds: inFlightAttachmentIdsRef,
    input: conversation.input,
    interactive,
    lessonId,
    messagesRef: conversation.messagesRef,
    recordServerBlock: upgrade.recordServerBlock,
    reel,
    setInput: conversation.setInput,
  });
  const {
    isSendInFlight: turnIsSendInFlight,
    send: sendTurn,
    retry: retryTurn,
  } = turn;
  inFlightRequestIdRef.current = turn.getInFlightRequestId;
  const available = interactive && assistantIncluded && conversation.hydrated;
  const sendVisitRef = useRef({scope: conversationScope, available});
  if (
    sendVisitRef.current.scope !== conversationScope ||
    sendVisitRef.current.available !== available
  ) {
    sendVisitRef.current = {scope: conversationScope, available};
  }
  const sendVisit = sendVisitRef.current;
  const sendMountedRef = useRef(false);
  const sendFlightRef = useRef<{visit: typeof sendVisit} | null>(null);
  const [preparingSend, setPreparingSend] = useState(false);
  useEffect(() => {
    sendMountedRef.current = true;
    setPreparingSend(false);
    return () => {
      sendMountedRef.current = false;
      if (sendFlightRef.current?.visit === sendVisit)
        sendFlightRef.current = null;
    };
  }, [sendVisit]);

  const ownsSendVisit = useCallback(
    () => sendMountedRef.current && sendVisitRef.current === sendVisit,
    [sendVisit],
  );
  const isSendInFlight = useCallback(
    () => Boolean(sendFlightRef.current) || turnIsSendInFlight(),
    [turnIsSendInFlight],
  );
  const setInput = useCallback(
    (value: Parameters<typeof setConversationInput>[0]) => {
      if (ownsSendVisit() && !sendFlightRef.current) setConversationInput(value);
    },
    [ownsSendVisit, setConversationInput],
  );
  const setAttachments = useCallback(
    (value: Parameters<typeof commitAttachments>[0]) => {
      if (!sendFlightRef.current) commitAttachments(value);
    },
    [commitAttachments],
  );
  const {pickAttachments, pickerIsActive} = useCourseChatAttachments({
    appIsActive,
    attachmentsRef: conversation.attachmentsRef,
    conversationScope,
    enabled:
      conversation.hydrated &&
      assistantIncluded &&
      Boolean(course.chatAttachmentsEnabled),
    isSendInFlight,
    limit: Math.max(0, course.chatAttachmentMaxFiles || 0),
    maximumBytes: course.chatAttachmentMaxBytes,
    sending: turn.sending,
    setAttachments,
    visible,
  });

  // A closed conversation cannot hand a pending tap to the next visit.
  const prepareSend = useCallback(
    async (action: () => void) => {
      if (
        !ownsSendVisit() ||
        !sendVisit.available ||
        sendFlightRef.current ||
        turnIsSendInFlight() ||
        pickerIsActive()
      )
        return;
      const flight = {visit: sendVisit};
      const generation = conversationGenerationRef.current;
      sendFlightRef.current = flight;
      setPreparingSend(true);
      const ownsAction = () =>
        ownsSendVisit() &&
        sendFlightRef.current === flight &&
        conversationGenerationRef.current === generation;
      try {
        const boundary = await captureAccountSessionBoundary();
        if (!ownsAction() || activeAccountScopeRef.current !== boundary.scope)
          return;
        if (!boundary.scope.startsWith('user-')) return;
        assertAccountSessionBoundary(boundary);
        action();
      } finally {
        if (sendFlightRef.current === flight) {
          sendFlightRef.current = null;
          setPreparingSend(false);
        }
      }
    },
    [
      activeAccountScopeRef,
      conversationGenerationRef,
      ownsSendVisit,
      pickerIsActive,
      sendVisit,
      turnIsSendInFlight,
    ],
  );
  const send = useCallback(() => {
    void prepareSend(sendTurn).catch(() => undefined);
  }, [sendTurn, prepareSend]);
  const retry = useCallback(
    (requestId: string) => {
      void prepareSend(() => retryTurn(requestId)).catch(() => undefined);
    },
    [retryTurn, prepareSend],
  );
  const {messages} = conversation;
  const answerPending = useMemo(
    () =>
      messages.some(
        message =>
          message.role === 'assistant' &&
          Boolean(message.clientRequestId) &&
          courseChatTurnIsUnresolved(message.deliveryStatus),
      ),
    [messages],
  );
  const assistantPresence = useMemo(
    () => assistantPresenceFor(messages),
    [messages],
  );

  return {
    answerPending,
    assistantPresence,
    assistantIncluded,
    preparingSend,
    attachments: conversation.attachments,
    coachPaused: upgrade.serverBlockCode === 'student_coach_paused',
    chatAccessUnavailable: courseChatUnavailable(upgrade.serverBlockCode),
    hydrated: conversation.hydrated,
    hydrationError: conversation.hydrationError,
    retryHydration: conversation.retryHydration,
    input: conversation.input,
    isSendInFlight,
    messages: conversation.messages,
    pickAttachments,
    planLimitReached: upgrade.serverBlockCode === 'chat_plan_limit_reached',
    retry,
    scholarshipAccess: isGrantCourseAccess(course.accessType),
    send,
    sending: turn.sending,
    setAttachments,
    setInput,
    stop: turn.stop,
    upgradeStatus: upgrade.upgradeStatus,
    retryUpgradeQuote: upgrade.retryUpgradeQuote,
  };
};
