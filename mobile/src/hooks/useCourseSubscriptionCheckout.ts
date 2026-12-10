import {useCallback, useEffect, useRef, useState} from 'react';
import {
  openCourseBrowserCheckoutSurface,
  parseCoinCheckoutCallback,
} from '../services/coinCheckoutProvider';
import {
  acknowledgePendingCheckoutReturn,
  claimPendingCheckoutReturn,
  savePendingCheckoutReturn,
} from '../navigation/checkoutReturn';
import {AppState} from 'react-native';
import {
  captureAccountSessionBoundary,
  assertAccountSessionBoundary,
  type AccountSessionBoundary,
} from '../services/accountStorage';
import {
  notifyWalletSettlement,
  subscribeWalletSettlements,
} from '../services/walletSettlement';
import {
  asRecord,
  errorCode,
  errorPayload,
  learnerErrorMessage,
} from '../utils/errorPayload';
import {
  authorizeCourseCheckout,
  cancelCourseCheckout,
  getCourseCheckout,
  getLatestCourseCheckout,
  quoteCourseCheckout,
  resumeCourseCheckout,
  type CourseCheckout,
  type CourseCheckoutMode,
  type CourseCheckoutFeature,
} from '../services/api/courseCheckout';
import {courseCheckoutTransport} from '../services/checkoutRouting';
import {isTransientAvailabilityFailure} from '../services/networkExperience';
import {trackProductEvent} from '../services/productAnalytics';
import {serverNowMs} from '../utils/serverClock';
import {learnerCopy} from '../constants/learnerCopy';

const CONFIRMING_NOTICE = 'لا تدفع مرة أخرى';
// The learner left the hosted page without a provider callback and the server
// still reports the order as not captured: "not paid yet", not "under review".
const UNPAID_NOTICE = 'تقدر تكمّل من صفحة الدفع';
const VERIFICATION_FAILED_NOTICE =
  'تعذّر تأكيد النتيجة\nلا تشحن مرة أخرى قبل التحقق';

/** The server reports the hosted payment as open and not captured. */
const unpaidOpenPayment = (checkout: CourseCheckout) =>
  courseCheckoutTransport.kind === 'external' &&
  checkout.status === 'pending_payment' &&
  checkout.channel === 'direct' &&
  checkout.canResumePayment === true;

const blockingCheckoutFrom = (error: unknown) => {
  if (errorCode(error) !== 'checkout_already_pending') return null;
  const active = asRecord(asRecord(errorPayload(error).data)?.active_checkout);
  const id = typeof active?.id === 'string' ? active.id : '';
  const activeCourseId = Number(active?.course_id);
  return /^[a-zA-Z0-9-]{1,100}$/.test(id) &&
    Number.isSafeInteger(activeCourseId) &&
    activeCourseId > 0
    ? {id, courseId: String(activeCourseId)}
    : null;
};

type Params = {
  courseId: string;
  mode?: CourseCheckoutMode;
  planCode?: string;
  courseRevision?: number;
  requiredFeature?: CourseCheckoutFeature;
  visible: boolean;
  onCompleted: () => void | Promise<void>;
  onPaymentRecovery?: () => void;
};

/** A learner tap authorizes the course order. Recovery only checks its status. */
export function useCourseSubscriptionCheckout({
  courseId,
  mode = 'purchase',
  planCode,
  courseRevision,
  requiredFeature,
  visible,
  onCompleted,
  onPaymentRecovery,
}: Params) {
  const [quote, setQuote] = useState<CourseCheckout | null>(null);
  const [loading, setLoading] = useState(false);
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState('');
  const [blockingCheckout, setBlockingCheckout] = useState<{
    id: string;
    courseId: string;
  } | null>(null);
  const [reloadKey, setReloadKey] = useState(0);
  const [refreshRequest, setRefreshRequest] = useState<{
    generation: number;
    boundary?: AccountSessionBoundary;
  } | null>(null);
  const generation = useRef(0);
  const flight = useRef(false);
  const current = useRef({courseId, planCode, visible});
  const quoteRef = useRef(quote);
  const openingRecoveryRef = useRef<{
    id: string;
    boundary: AccountSessionBoundary;
  } | null>(null);
  const completedRef = useRef(new Set<string>());
  const viewedRef = useRef<string | null>(null);
  const callback = useRef(onCompleted);
  const recoveryCallback = useRef(onPaymentRecovery);
  current.current = {courseId, planCode, visible};
  quoteRef.current = quote;
  callback.current = onCompleted;
  recoveryCallback.current = onPaymentRecovery;
  const owns = useCallback(
    (token: number) =>
      generation.current === token &&
      current.current.visible &&
      current.current.courseId === courseId &&
      current.current.planCode === planCode,
    [courseId, planCode],
  );
  const reportedOrder = useRef<string | undefined>(undefined);
  const canReopen = useCallback(
    (order: CourseCheckout) =>
      unpaidOpenPayment(order) &&
      !!order.orderRef &&
      reportedOrder.current !== order.orderRef,
    [],
  );
  const showPendingCheckout = useCallback(
    (next: CourseCheckout) => {
      setQuote(next);
      setNotice(canReopen(next) ? UNPAID_NOTICE : CONFIRMING_NOTICE);
    },
    [canReopen],
  );
  const returnClaimRef = useRef<Awaited<ReturnType<typeof savePendingCheckoutReturn>>>(undefined);
  const clearSettledReturn = useCallback(async (next: CourseCheckout) => {
    if (next.status === 'pending_payment' || next.status === 'quoted') return;
    const claim = returnClaimRef.current ?? await claimPendingCheckoutReturn().catch(() => undefined);
    if (claim?.checkoutId === next.id) {
      returnClaimRef.current = undefined;
      await acknowledgePendingCheckoutReturn(claim).catch(() => undefined);
    }
  }, []);
  const acceptCompleted = useCallback(async (next: CourseCheckout) => {
    await clearSettledReturn(next);
    const isCompleted = next.status === 'completed';
    const target = current.current;
    const matchesSelection =
      next.courseId === target.courseId && next.planCode === target.planCode;
    if (isCompleted && !matchesSelection) {
      // Recovering an earlier payment may change the balance and access, but
      // only a receipt for the selected plan can complete this sheet.
      setQuote(null);
      setReloadKey(value => value + 1);
    } else {
      setQuote(next);
    }
    if (isCompleted && !completedRef.current.has(next.id)) {
      completedRef.current.add(next.id);
      // Refresh the reward balance after the order redeems coins.
      void captureAccountSessionBoundary()
        .then(notifyWalletSettlement)
        .catch(() => undefined);
      // The server records the receipt transition even when this sheet is
      // closed or the process is gone. This callback only updates learner UI.
      if (matchesSelection) await callback.current();
    }
  }, [clearSettledReturn]);

  useEffect(() => {
    const token = ++generation.current;
    setQuote(null);
    openingRecoveryRef.current = null;
    setNotice('');
    setBlockingCheckout(null);
    setRefreshRequest(null);
    setBusy(false);
    flight.current = false;
    if (!visible || !planCode) {
      if (!visible) viewedRef.current = null;
      setLoading(false);
      return;
    }
    setLoading(true);
    void (async () => {
      try {
        const boundary = await captureAccountSessionBoundary();
        assertAccountSessionBoundary(boundary);
        if (!owns(token)) return;
        const viewKey = `${boundary.scope}:${courseId}`;
        if (mode === 'purchase' && viewedRef.current !== viewKey) {
          viewedRef.current = viewKey;
          void trackProductEvent({
            event_name: 'paywall_viewed',
            screen_key: 'course_details',
            course_id: courseId,
          });
        }
        let latest = await getLatestCourseCheckout(courseId);
        assertAccountSessionBoundary(boundary);
        if (!owns(token)) return;
        if (
          latest?.status === 'completed' &&
          latest.purchaseAccessActive === true &&
          latest.courseId === courseId &&
          latest.planCode === planCode &&
          (!requiredFeature || latest.requiredFeature === requiredFeature)
        ) {
          recoveryCallback.current?.();
          await acceptCompleted(latest);
          return;
        }
        if (latest?.status === 'pending_payment') {
          // Own this evidence before resume can cancel/requote or throw; the
          // final UI state need not ever contain the original pending quote.
          recoveryCallback.current?.();
          const id = latest.id;
          try {
            latest = await resumeCourseCheckout(id);
          } catch (error) {
            assertAccountSessionBoundary(boundary);
            if (!owns(token)) return;
            if (!isTransientAvailabilityFailure(error)) throw error;
            // Remember the verified order identity, but wait for a current
            // response before making the old quote actionable again.
            openingRecoveryRef.current = {id, boundary};
            setNotice(VERIFICATION_FAILED_NOTICE);
            return;
          }
          assertAccountSessionBoundary(boundary);
          if (!owns(token)) return;
          if (latest.status === 'completed') {
            await acceptCompleted(latest);
            return;
          }
          if (latest.status === 'pending_payment') {
            showPendingCheckout(latest);
            return;
          }
        }
        // A completed old purchase may precede a new upgrade. A fresh quote
        // remains authoritative for whether this requested target is available.
        const input = {courseId, planCode, mode, requiredFeature};
        const next = await quoteCourseCheckout(input);
        assertAccountSessionBoundary(boundary);
        if (!owns(token)) return;
        if (
          courseRevision !== undefined &&
          next.courseRevision !== courseRevision
        )
          throw new Error('COURSE_CHECKOUT_TERMS_CHANGED');
        setQuote(next);
      } catch (error) {
        if (!owns(token)) return;
        setNotice(
          errorCode(error) === 'COURSE_CHECKOUT_TERMS_CHANGED'
            ? 'تغيّرت الاشتراكات\nأغلق النافذة وحدّث الكورس لعرض التفاصيل الجديدة'
            : learnerErrorMessage(
                error,
                `تعذّر تجهيز الاشتراك\n${learnerCopy.retry}`,
              ),
        );
      } finally {
        if (owns(token)) setLoading(false);
      }
    })();
    return () => {
      generation.current += 1;
    };
  }, [
    acceptCompleted,
    courseId,
    courseRevision,
    mode,
    owns,
    planCode,
    reloadKey,
    requiredFeature,
    showPendingCheckout,
    visible,
  ]);

  // A pending checkout belongs to the account, not necessarily this course.
  // Resolve it separately so its receipt can never mark this course as bought.
  const resolveBlockingCheckout = useCallback(
    async (action: 'resume' | 'cancel', owner?: AccountSessionBoundary) => {
      if (!blockingCheckout || flight.current) return;
      const token = generation.current;
      flight.current = true;
      setBusy(true);
      try {
        const boundary = owner ?? (await captureAccountSessionBoundary());
        assertAccountSessionBoundary(boundary);
        if (!owns(token)) return;
        const next =
          action === 'cancel'
            ? await cancelCourseCheckout(blockingCheckout.id)
            : await resumeCourseCheckout(blockingCheckout.id);
        assertAccountSessionBoundary(boundary);
        if (!owns(token)) return;
        if (
          next.id !== blockingCheckout.id ||
          next.courseId !== blockingCheckout.courseId
        )
          throw new Error('CHECKOUT_RECOVERY_MISMATCH');
        if (next.status === 'pending_payment') {
          setNotice(
            'الدفع السابق قيد التأكيد\nتحقق منه أو ألغِ طلبه قبل اشتراك جديد',
          );
          return;
        }
        setBlockingCheckout(null);
        if (next.courseId === courseId && next.status === 'completed') {
          await acceptCompleted(next);
        } else {
          await clearSettledReturn(next);
          // Requote the current course against the authoritative updated balance.
          setReloadKey(value => value + 1);
        }
      } catch {
        if (owns(token))
          setNotice(`تعذّر تأكيد حالة الدفع السابق\n${learnerCopy.retry}`);
      } finally {
        if (owns(token)) {
          flight.current = false;
          setBusy(false);
        }
      }
    },
    [acceptCompleted, blockingCheckout, clearSettledReturn, courseId, owns],
  );

  const refreshPending = useCallback(
    async (owner?: AccountSessionBoundary) => {
      if (blockingCheckout) {
        await resolveBlockingCheckout('resume', owner);
        return;
      }
      const previous = quoteRef.current;
      const openingRecovery = openingRecoveryRef.current;
      const checkoutId =
        previous?.status === 'pending_payment'
          ? previous.id
          : openingRecovery?.id;
      if (!checkoutId || flight.current) return;
      const token = generation.current;
      flight.current = true;
      setBusy(true);
      try {
        const boundary =
          openingRecovery?.boundary ??
          owner ??
          (await captureAccountSessionBoundary());
        assertAccountSessionBoundary(boundary);
        if (!owns(token)) return;
        const next = await resumeCourseCheckout(checkoutId);
        assertAccountSessionBoundary(boundary);
        if (!owns(token)) return;
        openingRecoveryRef.current = null;
        if (next.status === 'pending_payment') {
          showPendingCheckout(next);
          return;
        }
        await acceptCompleted(next);
        if (next.status === 'reconfirm_required') {
          setNotice(
            'تغيّرت تفاصيل الاشتراك\nرصيد الشحن محفوظ ويمكنك مراجعة الاختيار',
          );
        } else if (
          openingRecovery &&
          (next.status === 'expired' || next.status === 'cancelled')
        ) {
          setReloadKey(value => value + 1);
        }
      } catch (error) {
        if (!owns(token)) return;
        if (!isTransientAvailabilityFailure(error)) {
          openingRecoveryRef.current = null;
        }
        setNotice(VERIFICATION_FAILED_NOTICE);
      } finally {
        if (owns(token)) {
          flight.current = false;
          setBusy(false);
        }
      }
    },
    [
      acceptCompleted,
      blockingCheckout,
      owns,
      resolveBlockingCheckout,
      showPendingCheckout,
    ],
  );

  useEffect(() => {
    if (!visible) return;
    const app = AppState.addEventListener('change', state => {
      if (state === 'active')
        setRefreshRequest({generation: generation.current});
    });
    const credits = subscribeWalletSettlements(boundary => {
      setRefreshRequest({generation: generation.current, boundary});
    });
    return () => {
      app.remove();
      credits();
    };
  }, [visible]);

  // Keep one reconciliation request while the sheet is loading or another
  // operation owns it. A settlement can land after the in-flight server read
  // saw the order as pending. Only the next server response can complete it.
  useEffect(() => {
    if (!visible || busy || loading || flight.current || !refreshRequest)
      return;
    setRefreshRequest(null);
    if (refreshRequest.generation !== generation.current) return;
    const {boundary} = refreshRequest;
    try {
      if (boundary) assertAccountSessionBoundary(boundary);
    } catch {
      return;
    }
    void refreshPending(boundary);
  }, [busy, loading, refreshPending, refreshRequest, visible]);

  const confirm = useCallback(async () => {
    if (!quote || loading || flight.current) return;
    if (blockingCheckout) {
      await resolveBlockingCheckout('resume');
      return;
    }
    if (
      quote.status === 'pending_payment' &&
      !(canReopen(quote) && quote.paymentUrl)
    ) {
      await refreshPending();
      return;
    }
    if (quote.status !== 'quoted' && quote.status !== 'pending_payment') {
      setReloadKey(value => value + 1);
      return;
    }
    if (
      quote.status === 'quoted' &&
      Date.parse(quote.expiresAt) <= serverNowMs()
    ) {
      setReloadKey(value => value + 1);
      return;
    }
    const token = generation.current;
    flight.current = true;
    setBusy(true);
    setNotice('');
    let authorized = false;
    try {
      const boundary = await captureAccountSessionBoundary();
      assertAccountSessionBoundary(boundary);
      if (!owns(token)) return;
      let next: CourseCheckout;
      try {
        next = await authorizeCourseCheckout(quote.id);
      } catch (error) {
        // One tap: an earlier hosted order that was never paid must not make
        // the learner cancel it by hand. Settle or release it on the server,
        // then authorize these unchanged terms once more.
        const blocker = blockingCheckoutFrom(error);
        if (!blocker || courseCheckoutTransport.kind !== 'external')
          throw error;
        let previous = await resumeCourseCheckout(blocker.id);
        assertAccountSessionBoundary(boundary);
        if (!owns(token)) return;
        if (previous.id !== blocker.id || previous.courseId !== blocker.courseId)
          throw error;
        if (previous.status === 'pending_payment' && canReopen(previous)) {
          previous = await cancelCourseCheckout(blocker.id);
          assertAccountSessionBoundary(boundary);
          if (!owns(token)) return;
          if (previous.id !== blocker.id || previous.courseId !== blocker.courseId)
            throw error;
        }
        if (previous.status === 'completed') {
          await acceptCompleted(previous);
          return;
        }
        if (!['cancelled', 'expired', 'reconfirm_required'].includes(previous.status))
          throw error;
        next = await authorizeCourseCheckout(quote.id);
      }
      assertAccountSessionBoundary(boundary);
      if (!owns(token)) return;
      authorized = next.status === 'pending_payment';
      if (next.status === 'completed') {
        await acceptCompleted(next);
        return;
      }
      setQuote(next);
      if (
        next.status === 'pending_payment' &&
        next.fundingMode === 'course_payment' &&
        next.paymentUrl &&
        next.orderRef
      ) {
        returnClaimRef.current = await savePendingCheckoutReturn(
          {
            name: 'CourseDetails',
            params: {
              courseId,
              ...(mode === 'upgrade'
                ? {openFullTrackUpgrade: next.requiredFeature ?? true}
                : {openPurchase: true, purchasePlanCode: planCode}),
            },
          },
          boundary,
          next.id,
        );
        assertAccountSessionBoundary(boundary);
        if (!owns(token)) return;
        const returned = await openCourseBrowserCheckoutSurface(
          next.paymentUrl,
          next.orderRef,
        );
        assertAccountSessionBoundary(boundary);
        const result = parseCoinCheckoutCallback(returned);
        if (
          result.valid &&
          result.orderRef === next.orderRef &&
          (result.status === 'success' || result.status === 'pending')
        ) {
          reportedOrder.current = next.orderRef;
        }
        next = await resumeCourseCheckout(next.id);
        assertAccountSessionBoundary(boundary);
        if (!owns(token)) return;
        if (next.status === 'pending_payment') {
          showPendingCheckout(next);
        } else {
          await acceptCompleted(next);
        }
        return;
      }
      if (next.status === 'pending_payment') showPendingCheckout(next);
      else setNotice('تغيّرت تفاصيل الاشتراك\nراجعها قبل المتابعة');
    } catch (error) {
      if (!owns(token)) return;
      const blocker = blockingCheckoutFrom(error);
      if (blocker) {
        setBlockingCheckout(blocker);
        setNotice(
          'عندك طلب اشتراك سابق لم يُحسم\nتحقق من الدفع أو ألغِ الطلب السابق',
        );
        return;
      }
      // A lost authorization response can still represent a committed debit.
      // Read its durable result before allowing another payment attempt.
      try {
        const next = await getCourseCheckout(quote.id);
        if (!owns(token)) return;
        await acceptCompleted(next);
        if (next.status === 'completed') return;
        authorized = next.status === 'pending_payment';
      } catch {}
      if (!owns(token)) return;
      setNotice(
        authorized
          ? 'تعذّر تأكيد النتيجة\nتحقق من الدفع قبل محاولة جديدة'
          : learnerErrorMessage(
              error,
              errorCode(error).includes('changed')
                ? 'تغيّرت التفاصيل\nراجع الاشتراك من جديد'
                : `لم تكتمل العملية\n${learnerCopy.retry}`,
            ),
      );
    } finally {
      if (owns(token)) {
        flight.current = false;
        setBusy(false);
      }
    }
  }, [
    acceptCompleted,
    blockingCheckout,
    canReopen,
    courseId,
    loading,
    mode,
    owns,
    planCode,
    quote,
    refreshPending,
    resolveBlockingCheckout,
    showPendingCheckout,
  ]);

  const retry = useCallback(() => {
    if (flight.current) return;
    if (openingRecoveryRef.current) {
      void refreshPending();
      return;
    }
    setReloadKey(value => value + 1);
  }, [refreshPending]);
  const cancelPending = useCallback(async () => {
    if (blockingCheckout) {
      await resolveBlockingCheckout('cancel');
      return;
    }
    const previous = quoteRef.current;
    if (!previous || previous.status !== 'pending_payment' || flight.current)
      return;
    const token = generation.current;
    flight.current = true;
    setBusy(true);
    try {
      // "Choose another way" leaves an unpaid hosted order through the same
      // provider-checked abandon path, so a racing capture is never lost.
      const next = await cancelCourseCheckout(previous.id);
      if (!owns(token)) return;
      if (next.status === 'pending_payment') {
        showPendingCheckout(next);
        return;
      }
      if (next.status === 'completed') {
        await acceptCompleted(next);
        return;
      }
      await clearSettledReturn(next);
      setQuote(next);
      setReloadKey(value => value + 1);
    } catch {
      if (owns(token))
        setNotice('تعذّر إلغاء الطلب\nتحقق من حالته قبل محاولة جديدة');
    } finally {
      if (owns(token)) {
        flight.current = false;
        setBusy(false);
      }
    }
  }, [
    acceptCompleted,
    clearSettledReturn,
    blockingCheckout,
    owns,
    resolveBlockingCheckout,
    showPendingCheckout,
  ]);
  const awaitingPayment = quote !== null && canReopen(quote);
  return {
    quote,
    loading,
    busy,
    notice,
    confirm,
    cancelPending,
    retry,
    blockedByPreviousCheckout: Boolean(blockingCheckout),
    verificationFailed: notice === VERIFICATION_FAILED_NOTICE,
    pending: quote?.status === 'pending_payment',
    awaitingPayment,
    canResumePayment: awaitingPayment && Boolean(quote?.paymentUrl),
  };
}
