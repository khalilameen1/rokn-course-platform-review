import {useCallback, useEffect, useRef, useState} from 'react';
import type {MutableRefObject} from 'react';

import {loadCourseAssistantHistory} from '../../../services/courseLearningApi';
import type {ChatAttachmentDraft, ChatMessage} from '../types';
import {
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
  getCurrentAccountStorageScope,
} from '../../../services/accountStorage';
import {courseChatDraftStorage} from '../../../services/courseChatHistoryStorage';
import {removeLearnerDraftFile} from '../../../services/learnerDraftFiles';
import {
  conversationNeedsTrimming,
  trimConversation,
  welcomeMessage,
} from './conversation';
import {
  loadCourseChatHistory,
  mergeCourseChatHistories,
  saveCourseChatHistory,
} from './persistence';
import {isRecoverableChatMessage} from './policy';
import {learnerCopy} from '../../../constants/learnerCopy';

type Params = {
  courseId: string;
  lessonId?: string;
  conversationScope: string;
  inFlightAttachmentIds: MutableRefObject<Set<string>>;
  inFlightRequestId: MutableRefObject<() => string | undefined>;
  active: boolean;
  remoteEnabled: boolean;
  onCoachStatus?: (paused: boolean) => void;
};

const hasRecoverableTurn = (messages: ChatMessage[]) =>
  messages.some(isRecoverableChatMessage);

/**
 * Owns the account/course-scoped transcript and composer draft. Server history
 * is reconciled into the same state; it never replaces a newer local outbox.
 */
export const useCourseChatConversation = ({
  courseId,
  lessonId,
  conversationScope,
  inFlightAttachmentIds,
  inFlightRequestId,
  active,
  remoteEnabled,
  onCoachStatus,
}: Params) => {
  const [messages, setMessages] = useState<ChatMessage[]>(() => [
    welcomeMessage(courseId),
  ]);
  const [input, renderInput] = useState('');
  const draft = useRef<{key: string; text: string; dirty: boolean} | null>(
    null,
  );
  const setInput = useCallback((text: string) => {
    if (draft.current) {
      draft.current.text = text;
      draft.current.dirty = true;
      if (!text) {
        void courseChatDraftStorage
          .save(draft.current.key, '')
          .catch(() => undefined);
      }
    }
    renderInput(text);
  }, []);
  const [attachments, setAttachments] = useState<ChatAttachmentDraft[]>([]);
  const [hydrated, setHydrated] = useState(false);
  const [hydrationError, setHydrationError] = useState('');
  const [hydrationAttempt, setHydrationAttempt] = useState(0);
  const [recoveryRevision, setRecoveryRevision] = useState(0);
  const messagesRef = useRef(messages);
  const attachmentsRef = useRef(attachments);
  const conversationGenerationRef = useRef(0);
  const activeConversationRef = useRef(conversationScope);
  const hydratedConversationRef = useRef<string | null>(null);
  const activeAccountScopeRef = useRef<string | null>(null);
  const historyVisitRef = useRef({conversationScope, active, remoteEnabled});
  if (
    historyVisitRef.current.conversationScope !== conversationScope ||
    historyVisitRef.current.active !== active ||
    historyVisitRef.current.remoteEnabled !== remoteEnabled
  ) {
    historyVisitRef.current = {conversationScope, active, remoteEnabled};
  }
  const historyVisit = historyVisitRef.current;

  const openedScope = useRef<string | null>(null);
  if (active) openedScope.current = conversationScope;
  else if (openedScope.current !== conversationScope)
    openedScope.current = null;
  const shouldHydrate = openedScope.current === conversationScope;

  activeConversationRef.current = conversationScope;
  messagesRef.current = messages;
  attachmentsRef.current = attachments;

  const commitMessages = useCallback(
    (
      update:
        | ChatMessage[]
        | ((currentMessages: ChatMessage[]) => ChatMessage[]),
    ) => {
      const nextMessages =
        typeof update === 'function' ? update(messagesRef.current) : update;
      messagesRef.current = nextMessages;
      setMessages(nextMessages);
    },
    [],
  );

  const commitAttachments = useCallback(
    (
      update:
        | ChatAttachmentDraft[]
        | ((currentFiles: ChatAttachmentDraft[]) => ChatAttachmentDraft[]),
    ) => {
      const nextFiles =
        typeof update === 'function' ? update(attachmentsRef.current) : update;
      attachmentsRef.current = nextFiles;
      setAttachments(nextFiles);
    },
    [],
  );

  useEffect(() => {
    conversationGenerationRef.current += 1;
    const generation = conversationGenerationRef.current;
    hydratedConversationRef.current = null;
    activeAccountScopeRef.current = null;
    setHydrated(false);
    setHydrationError('');
    commitMessages([welcomeMessage(courseId)]);
    renderInput('');
    const abandonedDrafts = attachmentsRef.current.filter(
      file => !inFlightAttachmentIds.current.has(file.uploadId),
    );
    commitAttachments([]);
    void Promise.all(abandonedDrafts.map(removeLearnerDraftFile));

    if (!shouldHydrate) return;

    const ownsConversation = async (accountScope: string) =>
      generation === conversationGenerationRef.current &&
      activeConversationRef.current === conversationScope &&
      (await getCurrentAccountStorageScope()) === accountScope;

    void (async () => {
      const boundary = await captureAccountSessionBoundary();
      const accountScope = boundary.scope;
      const key = courseChatDraftStorage.key(accountScope, courseId);
      const [localHistory, text] = await Promise.all([
        loadCourseChatHistory(courseId, lessonId, boundary),
        courseChatDraftStorage.read(key),
      ]);
      if (!(await ownsConversation(accountScope))) return;

      draft.current = {key, text: text || '', dirty: false};
      renderInput(text || '');
      activeAccountScopeRef.current = accountScope;
      hydratedConversationRef.current = conversationScope;
      const initialMessages = [
        welcomeMessage(courseId),
        ...trimConversation(localHistory),
      ];
      commitMessages(initialMessages);
      setHydrated(true);
      if (hasRecoverableTurn(initialMessages)) {
        setRecoveryRevision(value => value + 1);
      }
    })().catch(() => {
      if (
        generation === conversationGenerationRef.current &&
        activeConversationRef.current === conversationScope
      ) {
        setHydrationError(
          `تعذّر استعادة المحادثة المحفوظة\n${learnerCopy.retry}`,
        );
      }
    });

    return () => {
      const previous = draft.current;
      draft.current = null;
      if (previous?.dirty && previous.text) {
        void courseChatDraftStorage
          .save(previous.key, previous.text)
          .catch(() => undefined);
      }
      conversationGenerationRef.current += 1;
      hydratedConversationRef.current = null;
      activeAccountScopeRef.current = null;
    };
  }, [
    commitAttachments,
    commitMessages,
    conversationScope,
    courseId,
    inFlightAttachmentIds,
    lessonId,
    hydrationAttempt,
    shouldHydrate,
  ]);

  // The transcript/composer belongs to the conversation, not its open visit.
  // Each open/foreground visit refreshes canonical history independently of
  // local hydration. Retiring a read must never reset the draft or paid outbox.
  useEffect(() => {
    if (
      !active ||
      !remoteEnabled ||
      !hydrated ||
      hydratedConversationRef.current !== conversationScope
    ) {
      return;
    }
    const generation = conversationGenerationRef.current;
    let ownsRead = true;
    const isCurrentRead = () =>
      ownsRead &&
      historyVisitRef.current === historyVisit &&
      conversationGenerationRef.current === generation &&
      activeConversationRef.current === conversationScope &&
      hydratedConversationRef.current === conversationScope;

    void (async () => {
      const boundary = await captureAccountSessionBoundary();
      if (!isCurrentRead() || activeAccountScopeRef.current !== boundary.scope)
        return;
      assertAccountSessionBoundary(boundary);
      let paused: boolean | undefined;
      const remoteHistory = await loadCourseAssistantHistory(
        courseId,
        lessonId,
        value => {
          paused = value;
        },
      );
      assertAccountSessionBoundary(boundary);
      if (!isCurrentRead()) return;
      if (paused !== undefined) onCoachStatus?.(paused);
      // Only the live turn owner may checkpoint its own bubbles. The GET can
      // still restore other turns without swapping the live owner's ids or
      // regressing its state with a snapshot from before Retry/Stop.
      const ownedRequestId = inFlightRequestId.current();
      const reconciled = [
        welcomeMessage(courseId),
        ...trimConversation(
          mergeCourseChatHistories(
            remoteHistory.filter(
              message =>
                !ownedRequestId || message.clientRequestId !== ownedRequestId,
            ),
            messagesRef.current.filter(
              message => !message.id.startsWith('welcome-'),
            ),
          ),
        ),
      ];
      commitMessages(reconciled);
      if (hasRecoverableTurn(reconciled)) {
        setRecoveryRevision(value => value + 1);
      }
    })().catch(() => {
      // Keep the current conversation and recoverable requests during an
      // outage. Opening or returning to the app retries the history fetch.
    });
    return () => {
      ownsRead = false;
    };
  }, [
    active,
    commitMessages,
    conversationScope,
    courseId,
    historyVisit,
    hydrated,
    inFlightRequestId,
    lessonId,
    remoteEnabled,
    onCoachStatus,
  ]);

  useEffect(() => {
    if (
      !hydrated ||
      hydratedConversationRef.current !== conversationScope ||
      !activeAccountScopeRef.current
    ) {
      return;
    }
    const generation = conversationGenerationRef.current;
    void (async () => {
      const boundary = await captureAccountSessionBoundary();
      if (
        generation !== conversationGenerationRef.current ||
        activeConversationRef.current !== conversationScope ||
        activeAccountScopeRef.current !== boundary.scope
      ) {
        return;
      }
      await saveCourseChatHistory(courseId, messages, lessonId, boundary);
    })().catch(() => undefined);
  }, [conversationScope, courseId, hydrated, lessonId, messages]);

  useEffect(() => {
    if (!conversationNeedsTrimming(messages)) return;
    commitMessages(current => {
      const trimmed = trimConversation(current);
      const retained = new Set(trimmed.map(message => message.id));
      const discardedFiles = current
        .filter(message => !retained.has(message.id))
        .flatMap(message => message.attachments || [])
        .filter(file => !file.serverId);
      void Promise.all(discardedFiles.map(removeLearnerDraftFile));
      return trimmed;
    });
  }, [commitMessages, messages]);

  const hydrationOwner = conversationGenerationRef.current;
  return {
    activeAccountScopeRef,
    activeConversationRef,
    attachments,
    attachmentsRef,
    commitAttachments,
    commitMessages,
    conversationGenerationRef,
    hydrated,
    hydrationError,
    retryHydration: () => {
      if (
        hydrationError &&
        !hydrated &&
        hydrationOwner === conversationGenerationRef.current &&
        activeConversationRef.current === conversationScope
      )
        setHydrationAttempt(value => value + 1);
    },
    hydratedConversationRef,
    input,
    messages,
    messagesRef,
    recoveryRevision,
    setInput,
  };
};

export type CourseChatConversationOwner = ReturnType<
  typeof useCourseChatConversation
>;
