import {isAccountChangedDuringRequest} from '../../services/accountSessionErrors';
import {useQuery, useQueryClient} from '@tanstack/react-query';
import {
  useAccountQueryScope,
  captureScopedBoundary,
} from '../../services/query/accountQueryScope';
import {accountQueryKeys} from '../../services/query/queryKeys';
import {useEffect, useMemo, useRef, useState} from 'react';

import {
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
} from '../../services/accountStorage';
import {
  loadProductFeedbackCase,
  type ProductFeedbackCase,
  replyToProductFeedback,
} from '../../services/productFeedback';
import {settleWithin} from '../../utils/settleWithin';
import {useFeedbackArtifactPreview} from './useFeedbackArtifactPreview';
import {useFeedbackReplyDraft} from './useFeedbackReplyDraft';
import {useFeedbackScreenshotPreparation} from './useFeedbackScreenshotPreparation';
import {learnerCopy} from '../../constants/learnerCopy';

const keepNewerCase = (previous: unknown, next: unknown) => {
  const current = previous as ProductFeedbackCase | undefined;
  const incoming = next as ProductFeedbackCase;
  if (!current || current.publicId !== incoming.publicId) return next;
  const older =
    current.version !== undefined && incoming.version !== undefined
      ? incoming.version < current.version
      : Date.parse(incoming.updatedAt) < Date.parse(current.updatedAt);
  return older ? current : incoming;
};

export const useFeedbackCases = (
  identityKey: string,
  requestedCaseId: string,
  focused = true,
  refreshSequence = 0,
) => {
  const [replyPendingCaseIds, setReplyPendingCaseIds] = useState<Set<string>>(
    new Set(),
  );
  const [replyError, setReplyError] = useState('');
  const mountedRef = useRef(true);
  const dataOwnerRef = useRef(identityKey);
  const routeOwner = useMemo(
    () => ({identityKey, requestedCaseId}),
    [identityKey, requestedCaseId],
  );
  const routeOwnerRef = useRef(routeOwner);
  routeOwnerRef.current = routeOwner;
  const client = useQueryClient();
  const {
    scope,
    failed: scopeFailed,
    retry: retryScope,
  } = useAccountQueryScope(identityKey);
  const caseKey = accountQueryKeys(scope).supportCase(requestedCaseId);
  const report = useQuery({
    queryKey: caseKey,
    enabled: false,
    gcTime: 0,
    structuralSharing: keepNewerCase,
    queryFn: async ({signal}) => {
      const boundary = await captureScopedBoundary(scope!);
      if (signal.aborted || routeOwnerRef.current !== routeOwner)
        throw new Error('Support case changed');
      return loadProductFeedbackCase(requestedCaseId, boundary, signal);
    },
  });
  const replyGenerationRef = useRef(0);
  const replyFlightsRef = useRef(new Map<string, symbol>());

  const selectedCase = scope ? report.data : undefined;
  const casesBusy =
    !!requestedCaseId && ((!scope && !scopeFailed) || report.isFetching);
  const casesError =
    scopeFailed || report.isError ? 'تعذّر تحديث البلاغ الآن' : '';
  const replyBusy = replyPendingCaseIds.size > 0;
  const artifactPreview = useFeedbackArtifactPreview(
    identityKey,
    dataOwnerRef.current === identityKey ? selectedCase : undefined,
    focused,
  );
  const replyDraft = useFeedbackReplyDraft(
    identityKey,
    requestedCaseId,
    focused,
  );
  const screenshot = useFeedbackScreenshotPreparation({
    ownerKey: `${identityKey}:${requestedCaseId}`,
    canPrepare: () =>
      routeOwnerRef.current === routeOwner &&
      dataOwnerRef.current === identityKey &&
      Boolean(requestedCaseId) &&
      replyDraft.canEdit() &&
      !replyBusy &&
      replyFlightsRef.current.size === 0,
    onPrepared: selected => {
      replyDraft.change({attachment: selected});
      setReplyError('');
    },
  });
  const invalidateScreenshot = screenshot.invalidate;

  useEffect(() => {
    if (dataOwnerRef.current === identityKey) return;
    dataOwnerRef.current = identityKey;
    replyGenerationRef.current += 1;
    replyFlightsRef.current.clear();
    setReplyPendingCaseIds(new Set());
    setReplyError('');
  }, [identityKey]);

  const reloadCases = async () => {
    if (
      !requestedCaseId ||
      !mountedRef.current ||
      routeOwnerRef.current !== routeOwner ||
      dataOwnerRef.current !== identityKey
    )
      return;
    if (!scope) return retryScope();
    await report.refetch();
  };

  const refetch = report.refetch;
  const previousCase = useRef(requestedCaseId);
  useEffect(() => {
    const changed = previousCase.current !== requestedCaseId;
    previousCase.current = requestedCaseId;
    if (!focused || !requestedCaseId) return;
    if (scope) void refetch();
    else if (changed) retryScope();
  }, [focused, scope, requestedCaseId, refreshSequence, refetch, retryScope]);

  useEffect(() => {
    invalidateScreenshot();
    replyGenerationRef.current += 1;
    setReplyError('');
  }, [identityKey, requestedCaseId, invalidateScreenshot]);

  useEffect(() => {
    if (!replyDraft.ready) invalidateScreenshot();
  }, [replyDraft.ready, invalidateScreenshot]);

  useEffect(() => {
    mountedRef.current = true;
    return () => {
      mountedRef.current = false;
      replyGenerationRef.current += 1;
    };
  }, []);

  const removeReplyScreenshot = () => {
    if (
      screenshot.isPreparing() ||
      replyBusy ||
      replyFlightsRef.current.size > 0 ||
      !replyDraft.canEdit()
    )
      return;
    replyDraft.change({attachment: undefined});
  };

  const setReply = (value: string) => {
    if (replyBusy || replyFlightsRef.current.size > 0) return;
    replyDraft.change({message: value});
    setReplyError('');
  };

  const sendReply = async () => {
    if (
      !selectedCase ||
      !replyDraft.canEdit() ||
      replyBusy ||
      casesBusy ||
      screenshot.isPreparing() ||
      !mountedRef.current ||
      routeOwnerRef.current !== routeOwner ||
      dataOwnerRef.current !== identityKey ||
      replyFlightsRef.current.has(selectedCase.publicId)
    ) {
      return;
    }
    const submission = replyDraft.beginSend();
    if (!submission) return;
    if (!submission.snapshot.message.trim()) {
      replyDraft.finishSubmission(submission);
      return;
    }
    const generation = replyGenerationRef.current;
    const ownerIdentity = identityKey;
    const caseId = selectedCase.publicId;
    const messageToSend = submission.snapshot.message;
    const attachmentToSend = submission.snapshot.attachment;
    const requestId = submission.snapshot.clientRequestId;
    const flight = Symbol(`support-reply-${caseId}`);
    replyFlightsRef.current.set(caseId, flight);
    setReplyPendingCaseIds(current => new Set(current).add(caseId));
    setReplyError('');
    try {
      const boundary = await captureAccountSessionBoundary();
      try {
        await replyDraft.persistSubmission(submission, boundary);
      } catch {
        if (
          mountedRef.current &&
          generation === replyGenerationRef.current &&
          dataOwnerRef.current === ownerIdentity
        ) {
          setReplyError(
            `تعذّر حفظ الرد على الجهاز\nحرر مساحة و${learnerCopy.retry}`,
          );
        }
        return;
      }
      const updated = await replyToProductFeedback(
        {
          attachment: attachmentToSend,
          clientRequestId: requestId,
          message: messageToSend,
          publicId: caseId,
        },
        boundary,
      );
      assertAccountSessionBoundary(boundary);
      await settleWithin(
        replyDraft.acceptSubmission(submission, boundary),
        undefined,
      );
      assertAccountSessionBoundary(boundary);
      if (!mountedRef.current) return;
      if (routeOwnerRef.current !== routeOwner || boundary.scope !== scope)
        return;
      client.setQueryData<ProductFeedbackCase>(caseKey, current => {
        if (!current || current.publicId !== updated.publicId) return current;
        const messages = new Map(
          current.messages.map(message => [message.publicId, message]),
        );
        for (const message of updated.messages)
          messages.set(message.publicId, message);
        return {
          ...updated,
          // Sending only confirms the local write, not the staff channel read.
          supportRepliesUnavailable: current.supportRepliesUnavailable,
          messages: [...messages.values()].sort(
            (left, right) =>
              Date.parse(left.createdAt) - Date.parse(right.createdAt),
          ),
        };
      });
    } catch (replyFailure: unknown) {
      if (
        mountedRef.current &&
        generation === replyGenerationRef.current &&
        dataOwnerRef.current === ownerIdentity &&
        !isAccountChangedDuringRequest(replyFailure)
      ) {
        setReplyError(`تعذّر تأكيد وصول الرد\n${learnerCopy.retry}\nنصك محفوظ`);
      }
    } finally {
      replyDraft.finishSubmission(submission);
      const ownsFlight = replyFlightsRef.current.get(caseId) === flight;
      if (ownsFlight) replyFlightsRef.current.delete(caseId);
      if (
        ownsFlight &&
        mountedRef.current &&
        dataOwnerRef.current === ownerIdentity
      ) {
        setReplyPendingCaseIds(current => {
          const next = new Set(current);
          next.delete(caseId);
          return next;
        });
      }
    }
  };

  return {
    casesBusy,
    casesError,
    chooseReplyScreenshot: screenshot.choose,
    replyAttachmentBusy: screenshot.preparing,
    ...artifactPreview,
    reloadCases,
    removeReplyScreenshot,
    replyAttachment: replyDraft.attachment,
    replyBusy,
    replyError:
      replyError ||
      (replyDraft.saveError
        ? `تعذّر حفظ الرد على الجهاز\nحرر مساحة و${learnerCopy.retry}`
        : ''),
    replyReady: replyDraft.ready,
    replyRestoreError: replyDraft.restoreError,
    retryReplyRestore: replyDraft.retryRestore,
    replyMessage: replyDraft.message,
    selectedCase,
    sendReply,
    setReply,
  };
};
